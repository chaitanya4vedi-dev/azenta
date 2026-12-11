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
            [$id,$org]=txn(function() use($op,$name,$email,$pass,$hash) {
                $manager=null; $role='Admin'; $staff=null;
                if ($op==='join') {
                    $token=hash('sha256',field('token',100));
                    $invitation=one('SELECT org FROM staff_onboarding WHERE token_hash=? AND expires>UTC_TIMESTAMP()',[$token]);
                    $invitation??=one('SELECT org FROM invites WHERE token=? AND email=? AND expires>UTC_TIMESTAMP()',[$token,$email]);
                    if (!$invitation) fail('This invitation is invalid, expired, or already used.');
                    $lic=one('SELECT * FROM organizations WHERE id=? FOR UPDATE',[$invitation['org']]);
                    $staff=one('SELECT * FROM staff_onboarding WHERE org=? AND token_hash=? AND claimed_user IS NULL AND expires>UTC_TIMESTAMP() FOR UPDATE',[$lic['id'],$token]);
                    $i=$staff??one('SELECT * FROM invites WHERE org=? AND token=? AND email=? AND expires>UTC_TIMESTAMP() FOR UPDATE',[$lic['id'],$token,$email]);
                    if (!$i) fail('This invitation is invalid, expired, or already used.');
                    $org=(int)$i['org']; $manager=$staff?staffClaimManager($staff):$i['manager']; $role=$i['role'];
                    if ($lic['expires']<indiaToday() || (int)one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$org])['n'] >= (int)$lic['seats']) fail('Ask your administrator to check the workspace license.');
                    if ($staff) {
                        if (strcasecmp($name,$staff['name'])!==0) fail('Enter your name as it appears on the staff invitation.');
                        $name=$staff['name'];
                    } else query('DELETE FROM invites WHERE token=?',[$token]);
                } else {
                    query('INSERT INTO organizations(name,expires) VALUES(?,?)',[field('workspace',120),gmdate('Y-m-d',strtotime('+13 days'))]);
                    $org=(int)db()->lastInsertId();
                }
                if (one('SELECT id FROM users WHERE email=?',[$email])) fail('This email is already registered.');
                query('INSERT INTO users(org,manager,name,email,pass,recovery,role,staff_company) VALUES(?,?,?,?,?,?,?,?)',[$org,$manager,$name,$email,$pass,$hash,$role,$staff['company']??null]);
                $id=(int)db()->lastInsertId();
                if ($staff) completeStaffClaim($staff,$id,$email);
                if ($op==='register') query('UPDATE organizations SET owner_id=? WHERE id=?',[$id,$org]);
                recordPrivacyAcknowledgement($id);
                if ($op==='join') {
                    $members=workspaceAlertRecipients($org);
                    addAlerts(array_diff($members,[$id]),'team','New member joined','/?p=team',$name.' joined your workspace.');
                }
                return [$id,$org];
            });
            if ($op==='join') register_shutdown_function('dispatchAfterResponse',$org);
        }
        signedIn($id); $_SESSION['secret']='Save your private account recovery code: '.$code; jump();
    }
    $u=me(); allow((bool)$u);
    if (in_array($op,['task','objective','device'],true)) {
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
        $licensedOrg=txn(function(): ?int {
            $id=number('org');
            $lic=one('SELECT id,owner_id,plan,expires FROM organizations WHERE id=? FOR UPDATE',[$id]);
            allow((bool)$lic);
            $seats=number('seats');
            if ($seats<(int)one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$id])['n']) fail('Seat count must cover current members.');
            $plan=choice('plan',['Trial','Licensed']);
            $expiry=day('expires');
            query('UPDATE organizations SET plan=?,expires=?,seats=? WHERE id=?',[$plan,$expiry,$seats,$id]);
            if ($plan!=='Licensed' || $expiry<indiaToday() || ($lic['plan']==='Licensed' && $lic['expires']>=indiaToday())) return null;
            $adminIds=array_column(rows("SELECT id FROM users WHERE org=? AND enabled=1 AND (role='Admin' OR id=?)",[$id,$lic['owner_id']]),'id');
            addAlerts($adminIds,'work','Workspace license activated','/?p=companies',
                'Complete the company profile, add a logo or stamp, and invite your quotation team.');
            return $id;
        });
        if ($licensedOrg!==null) register_shutdown_function('dispatchAfterResponse',$licensedOrg);
        notice('Workspace license updated.'); jump('platform');
    }
    if (in_array($op,['privacy_ack','privacy_open','privacy_reply'],true)) privacyAction($u,$op);
    if ($op==='notification_test') sendTestNotification($u);
    if ($op==='notification_settings') saveNotificationSettings($u);
    if ($op==='employee_profile') saveEmployeeProfile($u);
    if ($op==='business_company_switch') switchBusinessCompany($u);
    if (in_array($op,['quote_share_create','quote_share_revoke'],true)) quoteShareAction($u,$op);
    if ($op==='quote_record_delivery') recordQuotationDelivery($u);
    if ($op==='quote_record_shipment') recordQuotationShipment($u);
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
    if ($op==='invite') inviteMember($u);
    if ($op==='staff_invite') inviteStaff($u);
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
    if (in_array($op,['meeting','meeting_reschedule','meeting_cancel'],true)) changeMeeting($u,$op);
    if ($op==='minutes') saveMeetingMinutes($u);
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
            $owner=number('owner'); allow($lead && canAssignTask($u,$owner));
            $priority=isset($_POST['priority'])?choice('priority',TASK_PRIORITIES):'Normal';
            txn(function()use($u,$id,$owner,$priority) {
                $title=field('title');
                query('INSERT INTO tasks(objective,title,owner,due,priority,instructions) VALUES(?,?,?,?,?,?)',
                    [$id,$title,$owner,day('due'),$priority,field('instructions',4000,true)]);
                $task=(int)db()->lastInsertId();
                if ($owner!==(int)$u['id']) addAlerts([$owner],'work','Task assigned','/?p=task_discussion&id='.$task,$title);
            });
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

