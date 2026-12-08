<?php
declare(strict_types=1);
function action(): never {
    if (!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??''))) fail('This form expired. Reload and try again.');
    $op=field('action',30);
    if ($op==='logout') {
        $token=field('token',2048,true);
        if ($token!=='' && ($user=me())) query('DELETE FROM devices WHERE token_hash=? AND user_id=?',[hash('sha256',$token),$user['id']]);
        $_SESSION=[]; session_destroy(); jump();
    }
    if (in_array($op,['register','join','login','recover'],true)) {
        throttle($op);
        $email=emailField();
        if ($op==='login') {
            $u=one('SELECT * FROM users WHERE email=? AND enabled=1',[$email]);
            if (!password_verify((string)($_POST['password']??''),$u['pass']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi') || !$u) fail('Email or password is incorrect.');
            signedIn((int)$u['id']); jump();
        }
        $pass=passwordField(); $code=bin2hex(random_bytes(18)); $hash=hash('sha256',$code);
        if ($op==='recover') {
            $n=query('UPDATE users SET pass=?,recovery=? WHERE email=? AND recovery=?',[$pass,$hash,$email,hash('sha256',field('code',100))])->rowCount();
            if (!$n) fail('Email or recovery code is incorrect.');
            $id=(int)one('SELECT id FROM users WHERE email=?',[$email])['id'];
        } else {
            if (field('privacy_ack',1,true)!=='1' || field('privacy_version',20,true)!==PRIVACY_VERSION) fail('Read and acknowledge the current privacy notice to create an account.');
            $name=field('name',120);
            $id=txn(function() use($op,$name,$email,$pass,$hash) {
                $manager=null; $role='Admin';
                if ($op==='join') {
                    $token=hash('sha256',field('token',100));
                    $i=one('SELECT * FROM invites WHERE token=? AND email=? AND expires>? FOR UPDATE',[$token,$email,gmdate('Y-m-d H:i:s')]);
                    if (!$i) fail('This invitation has expired or belongs to another email.');
                    $org=(int)$i['org']; $manager=$i['manager']; $role=$i['role'];
                    $lic=one('SELECT * FROM organizations WHERE id=? FOR UPDATE',[$org]);
                    if ($lic['expires']<indiaToday() || (int)one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$org])['n'] >= (int)$lic['seats']) fail('Ask your administrator to check the workspace license.');
                    query('DELETE FROM invites WHERE token=?',[$token]);
                } else {
                    query('INSERT INTO organizations(name,expires) VALUES(?,?)',[field('workspace',120),gmdate('Y-m-d',strtotime('+13 days'))]);
                    $org=(int)db()->lastInsertId();
                }
                if (one('SELECT id FROM users WHERE email=?',[$email])) fail('This email is already registered.');
                query('INSERT INTO users(org,manager,name,email,pass,recovery,role) VALUES(?,?,?,?,?,?,?)',[$org,$manager,$name,$email,$pass,$hash,$role]);
                $id=(int)db()->lastInsertId();
                recordPrivacyAcknowledgement($id);
                return $id;
            });
        }
        signedIn($id); $_SESSION['secret']='Save your private account recovery code: '.$code; jump();
    }
    $u=me(); allow((bool)$u);
    if (in_array($op,['task','objective','meeting','device'],true)) {
        register_shutdown_function('dispatchAfterResponse',(int)$u['org'],$op==='device'?(int)$u['id']:0);
    }
    if ($op==='password') {
        throttle('password');
        if (!password_verify(field('current_password',72),$u['pass'])) fail('Current password is incorrect.');
        $new=passwordField();
        if (password_verify((string)$_POST['password'],$u['pass'])) fail('Choose a different password.');
        $code=bin2hex(random_bytes(18));
        $updated=query('UPDATE users SET pass=?,recovery=? WHERE id=? AND pass=?',[$new,hash('sha256',$code),$u['id'],$u['pass']])->rowCount();
        if (!$updated) fail('Sign in again before changing your password.');
        signedIn((int)$u['id']);
        $_SESSION['secret']='Save your new private recovery code: '.$code;
        notice('Password changed. Other sessions will need to sign in again.');
        jump('account');
    }
    if ($op==='device') bindDevice($u);
    if ($op==='read_alert') {
        $id=number('alert');
        query('UPDATE alerts SET read_at=COALESCE(read_at,?) WHERE id=? AND user_id=?',[gmdate('Y-m-d H:i:s'),$id,$u['id']]);
        jump('activity');
    }
    if ($op==='read_all_alerts') {
        query('UPDATE alerts SET read_at=COALESCE(read_at,?) WHERE user_id=?',[gmdate('Y-m-d H:i:s'),$u['id']]);
        jump('activity');
    }
    if ($op==='subscribe') {
        $peer=number('recipient',0); validatePeer($u,$peer); $r=realtime(); allow((bool)$r);
        $socket=field('socket',64); if (!preg_match('/^\d+\.\d+$/D',$socket)) fail('Invalid socket.');
        $channel=chatChannel($u,$peer);
        header('Content-Type: application/json'); echo json_encode(['auth'=>$r['key'].':'.hash_hmac('sha256',$socket.':'.$channel,$r['secret'])]); exit;
    }
    if ($op==='license') {
        allow((bool)$u['platform']);
        txn(function(){
            $id=number('org'); $lic=one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$id]); allow((bool)$lic);
            $seats=number('seats'); if ($seats<(int)one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$id])['n']) fail('Seat count must cover current members.');
            query('UPDATE organizations SET plan=?,expires=?,seats=? WHERE id=?',[choice('plan',['Trial','Licensed']),day('expires'),$seats,$id]);
        });
        notice('Workspace license updated.'); jump('platform');
    }
    if (in_array($op,['privacy_ack','privacy_open','privacy_reply'],true)) privacyAction($u,$op);
    if ($op==='notification_test') sendTestNotification($u);
    if ($op==='notification_settings') saveNotificationSettings($u);
    if ($op==='resolve_incident') {
        allow((bool)$u['platform']);
        query('UPDATE operational_incidents SET resolved=UTC_TIMESTAMP() WHERE fingerprint=?',[field('fingerprint',64)]);
        jump('operations');
    }
    if ($u['expires']<indiaToday()) fail('Your workspace is read-only. Contact the license administrator for renewal.');
    if (str_starts_with($op,'business_')) businessAction($u,$op);
    if ($op==='conference_token') issueConferenceToken($u,number('meeting'));
    if ($op==='rsvp') rsvp($u);
    if ($op==='member') changeMember($u);
    if ($op==='invite') {
        allow($u['role']==='Admin');
        $manager=number('manager'); allow(manages($u,$manager));
        $role=choice('role',ROLES); $m=one('SELECT role FROM users WHERE id=?',[$manager]);
        if ($m['role']!=='Admin' && array_search($m['role'],ROLES)<=array_search($role,ROLES)) fail('Choose a reporting manager with a higher role.');
        $token=bin2hex(random_bytes(24)); $email=emailField();
        query('INSERT INTO invites(token,org,manager,role,email,expires) VALUES(?,?,?,?,?,?)',[hash('sha256',$token),$u['org'],$manager,$role,$email,gmdate('Y-m-d H:i:s',strtotime('+7 days'))]);
        $_SESSION['secret']='Invitation for '.$email.' (valid 7 days): /?p=join&token='.$token; jump('team');
    }
    if ($op==='objective') {
        $owner=number('owner'); allow(manages($u,$owner));
        query('INSERT INTO objectives(org,title,owner,due,target,unit) VALUES(?,?,?,?,?,?)',[$u['org'],field('title'),$owner,day('due'),number('target'),field('unit',50)]);
        jump('objective',(int)db()->lastInsertId());
    }
    if ($op==='message') {
        $recipient=number('recipient',0); validatePeer($u,$recipient);
        $nonce=field('nonce',32); if (!preg_match('/^[a-f0-9]{32}$/D',$nonce)) fail('Reload the conversation and try again.');
        $body=field('body',4000);
        try {
            txn(function() use($u,$recipient,$nonce,$body) {
                // Commit message IDs in order within each workspace so incremental readers cannot skip a late commit.
                one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$u['org']]);
                query('INSERT INTO messages(org,author,recipient,nonce,body,created) VALUES(?,?,?,?,?,?)',[$u['org'],$u['id'],$recipient?:null,$nonce,$body,gmdate('Y-m-d H:i:s')]);
            });
            register_shutdown_function('dispatchAfterResponse',(int)$u['org'],$recipient,$u);
        } catch(PDOException $e) {
            $saved=$e->getCode()==='23000'?one('SELECT recipient,body FROM messages WHERE author=? AND nonce=?',[$u['id'],$nonce]):null;
            if (!$saved) throw $e;
            if ((int)$saved['recipient']!==$recipient || $saved['body']!==$body) fail('This send was already used for another message. Try again.');
        }
        if (($_SERVER['HTTP_ACCEPT']??'')==='application/json') { header('Content-Type: application/json'); echo json_encode(['nonce'=>bin2hex(random_bytes(16))]); exit; }
        jump('chat',$recipient);
    }
    if ($op==='meeting') {
        $url=field('url',500,true);
        if ($url && (!filter_var($url,FILTER_VALIDATE_URL)||parse_url($url,PHP_URL_SCHEME)!=='https')) fail('Use an HTTPS meeting link.');
        $timezone=isset($_POST['timezone'])?choice('timezone',['Asia/Kolkata','UTC']):'UTC';
        $start=localInputTime(field('starts',16),$timezone);
        $duration=isset($_POST['duration'])?number('duration',5):60;
        if ($duration>480) fail('Meeting duration must be between 5 and 480 minutes.');
        query("INSERT INTO meetings(org,title,starts,duration_minutes,url,agenda,minutes,host) VALUES(?,?,?,?,?,?,'',?)",
            [$u['org'],field('title'),$start,$duration,$url,field('agenda',4000,true),$u['id']]);
        $id=(int)db()->lastInsertId();
        notice('Meeting scheduled.');
        header('Location: /?p=meetings&id='.$id.'#meeting-'.$id,true,303); exit;
    }
    if ($op==='minutes') {
        $m=one('SELECT * FROM meetings WHERE org=? AND id=?',[$u['org'],number('meeting')]); allow($m && manages($u,(int)$m['host']));
        query('UPDATE meetings SET minutes=? WHERE id=?',[field('minutes',8000),$m['id']]); jump('meetings');
    }
    if ($op==='task_comment') {
        $task=discussionTask($u,number('task'));
        query('INSERT INTO task_comments(task,author,body,created) VALUES(?,?,?,?)',
            [$task['id'],$u['id'],field('body',4000),gmdate('Y-m-d H:i:s')]);
        notifyObjectiveActivity($u,(int)$task['objective'],'Task comment added',(int)$task['id']);
        jump('task_discussion',(int)$task['id']);
    }
    $g=goal($u,number('objective')); $id=(int)$g['id']; $lead=manages($u,(int)$g['owner']);
    switch($op) {
        case 'edit_goal':
            $owner=number('owner'); allow($lead && manages($u,$owner));
            query('UPDATE objectives SET title=?,owner=?,target=?,unit=?,due=? WHERE id=?',[field('title'),$owner,number('target'),field('unit',50),day('due'),$id]); break;
        case 'update':
            allow($lead); query('INSERT INTO updates(objective,author,amount,note,created) VALUES(?,?,?,?,?)',[$id,$u['id'],number('amount',0),field('note',4000),gmdate('Y-m-d H:i:s')]); break;
        case 'task':
            $owner=number('owner'); allow($lead && manages($u,$owner));
            $priority=isset($_POST['priority'])?choice('priority',TASK_PRIORITIES):'Normal';
            query('INSERT INTO tasks(objective,title,owner,due,priority,instructions) VALUES(?,?,?,?,?,?)',
                [$id,field('title'),$owner,day('due'),$priority,field('instructions',4000,true)]);
            break;
        case 'edit_task':
            allow($lead);
            $task=one('SELECT id FROM tasks WHERE id=? AND objective=?',[number('task'),$id]);
            allow((bool)$task);
            query('UPDATE tasks SET title=?,due=?,priority=?,instructions=? WHERE id=? AND objective=?',
                [field('title'),day('due'),choice('priority',TASK_PRIORITIES),field('instructions',4000,true),$task['id'],$id]);
            break;
        case 'status':
            updateTask($u,$id,$lead); break;
        case 'upload':
            $file=$_FILES['file']??[]; if (($file['error']??1)!==UPLOAD_ERR_OK || $file['size']>8388608 || !$file['size']) fail('Choose a file up to 8 MB.');
            $filename=basename(str_replace('\\','/',$file['name'])); if (strlen($filename)>200 || preg_match('/[\x00-\x1F]/',$filename)) fail('Rename the file and try again.');
            $key=bin2hex(random_bytes(24)); $path=folder().'/'.$key;
            if (!move_uploaded_file($file['tmp_name'],$path)) fail('Document storage is unavailable.');
            try {
                txn(function()use($id,$filename,$key,$u){
                    $doc=number('document',0);
                    if ($doc) allow((bool)one('SELECT id FROM documents WHERE id=? AND objective=?',[$doc,$id]));
                    else { query('INSERT INTO documents(objective,title) VALUES(?,?)',[$id,field('title')]); $doc=(int)db()->lastInsertId(); }
                    query("INSERT INTO versions(document,author,filename,storage_key,created,feedback) VALUES(?,?,?,?,?,'')",[$doc,$u['id'],$filename,$key,gmdate('Y-m-d H:i:s')]);
                });
            } catch(Throwable $e){ unlink($path); throw $e; } break;
        case 'review':
            allow($lead); $v=one('SELECT v.id FROM versions v JOIN documents d ON d.id=v.document WHERE v.id=? AND d.objective=?',[number('version'),$id]); allow((bool)$v);
            query('UPDATE versions SET review=?,feedback=? WHERE id=?',[choice('review',['Approved','Changes requested']),field('feedback',4000),$v['id']]); break;
        default: fail('Unknown action.');
    }
    $event=match($op) {
        'edit_goal'=>'Objective updated','update'=>'Progress posted','edit_task'=>'Task details updated',
        'status'=>'Task status changed','upload'=>'Document version uploaded','review'=>'Document reviewed',
        default=>null,
    };
    if ($event) notifyObjectiveActivity($u,$id,$event);
    notice('Changes saved.'); jump('objective',$id);
}
function download(array $u,int $id): never {
    $v=one('SELECT v.*,d.objective FROM versions v JOIN documents d ON d.id=v.document WHERE v.id=?',[$id]);
    if (!$v) fail('File unavailable.'); goal($u,(int)$v['objective']);
    $path=folder().'/'.$v['storage_key']; if (!is_file($path)) fail('File unavailable.');
    header('Content-Type: application/octet-stream'); header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($v['filename']));
    header('Content-Length: '.filesize($path)); session_write_close(); readfile($path); exit;
}

