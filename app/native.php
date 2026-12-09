<?php
declare(strict_types=1);
function nativeFeed(?array $u): never {
    header('Content-Type: application/json');
    if (!$u) {http_response_code(401); echo '{}'; exit;}
    $after=max(0,(int)($_GET['after']??0));
    $user=(int)($_GET['user']??0);
    $csrf=$_SESSION['csrf'];
    session_write_close();
    $latest=(int)one('SELECT COALESCE(MAX(id),0) AS id FROM alerts WHERE user_id=?',[$u['id']])['id'];
    $events=$user===(int)$u['id']?rows('SELECT a.id,a.kind,a.category,a.detail,a.destination,a.read_at,COALESCE(n.device_enabled,1) AS device_enabled FROM alerts a LEFT JOIN notification_preferences n ON n.user_id=a.user_id AND n.category=a.category WHERE a.user_id=? AND a.id>? ORDER BY a.id LIMIT 50',[$u['id'],$after]):[];
    $unread=(int)one('SELECT COUNT(*) AS n FROM alerts WHERE user_id=? AND read_at IS NULL',[$u['id']])['n'];
    echo json_encode(['user'=>(int)$u['id'],'csrf'=>$csrf,'latest'=>$latest,'unread'=>$unread,'events'=>$events]); exit;
}

function nativeApi(?array $u,string $view,int $id=0,int $peer=0,int $after=0,int $before=0): never {
    header('Content-Type: application/json; charset=utf-8');
    if (!$u) {http_response_code(401); echo json_encode(['authenticated'=>false,'csrf'=>$_SESSION['csrf'],'privacyVersion'=>PRIVACY_VERSION]); exit;}
    $csrf=$_SESSION['csrf'];
    session_write_close();
    if ($view==='chat' && ($_GET['delta']??'')==='1') {
        validatePeer($u,$peer);
        echo json_encode(chatBatch($u,$peer,$after,$before,$before<=0),JSON_THROW_ON_ERROR); exit;
    }
    $people=people($u);
    $members=array_values(array_filter($people,fn($person)=>(bool)$person['enabled']));
    $base=['user'=>['id'=>(int)$u['id'],'name'=>$u['name'],'email'=>$u['email'],'role'=>$u['role'],'roleLabel'=>workspaceRole($u,(int)$u['owner_id']),'workspace'=>$u['workspace'],'platform'=>(bool)$u['platform'],'companyReview'=>businessCanReview($u),'catalogAccess'=>businessCanBrowseCatalog($u)],'people'=>$members,'csrf'=>$csrf];
    if ($view==='home') {
        $gs=goals($u);
        $tasks=rows("SELECT t.id,t.objective,t.title,t.due,t.status,t.priority,t.instructions,o.title AS objective_title FROM tasks t JOIN objectives o ON o.id=t.objective WHERE o.org=? AND t.owner=? ORDER BY t.due,t.id LIMIT 100",[$u['org'],$u['id']]);
        $alerts=rows('SELECT id,kind,category,detail,destination,created,read_at FROM alerts WHERE user_id=? ORDER BY id DESC LIMIT 6',[$u['id']]);
        $done=count(array_filter($gs,fn($g)=>$g['achieved']>=$g['target']));
        echo json_encode($base+['date'=>indiaToday('l, j F Y'),'metrics'=>['active'=>count($gs)-$done,'late'=>count(array_filter($gs,fn($g)=>$g['due']<indiaToday()&&$g['achieved']<$g['target'])),'complete'=>$done,'openTasks'=>count(array_filter($tasks,fn($t)=>$t['status']!=='Done'))],'objectives'=>array_slice($gs,0,5),'tasks'=>array_slice($tasks,0,6),'activity'=>$alerts],JSON_THROW_ON_ERROR); exit;
    }
    if ($view==='objectives' || $view==='team') {
        $items=$view==='team'?$people:goals($u);
        $page=pagination(count($items));
        echo json_encode($base+['items'=>pageItems($items,$page),'pagination'=>$page],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='task_discussion') {
        echo json_encode($base+taskDiscussion($u,$id)+['readOnly'=>$u['expires']<indiaToday()],JSON_THROW_ON_ERROR);
        exit;
    }
    if ($view==='tasks') {
        $visible=visibleObjectiveScope($people);
        $today=indiaToday();
        $args=[$u['org']];
        $filter=match($_GET['filter']??'All') {
            'Open'=>" AND t.status<>'Done' AND t.owner=".(int)$u['id'],
            'Today'=>" AND t.due=?",
            'Overdue'=>" AND t.status<>'Done' AND t.due<?",
            'Urgent'=>" AND t.status<>'Done' AND t.priority='Urgent'",
            'Blocked'=>" AND t.status='Blocked'",
            'Done'=>" AND t.status='Done'",
            default=>'',
        };
        if (in_array($_GET['filter']??'', ['Today','Overdue'],true)) $args[]=$today;
        $terms=businessSearchTerms(businessSearchQuery($_GET['q']??''));
        $filter.=businessSearchMatches($terms,['t.title','o.title','u.name','t.instructions']);
        [$tasks,$page]=queryPage('SELECT t.id,t.objective,t.owner,t.title,t.due,t.status,t.priority,t.instructions,o.title AS objective_title,u.name AS owner_name',
            " FROM tasks t JOIN objectives o ON o.id=t.objective JOIN users u ON u.id=t.owner WHERE o.org=? AND $visible$filter",
            ' ORDER BY t.due,t.id',[...$args,...$terms]);
        echo json_encode($base+['today'=>$today,'items'=>$tasks,'pagination'=>$page],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='inbox') {
        [$unreadOnly,$category,$scope]=activityScope();
        $args=$category!==''?[$u['id'],$category]:[$u['id']];
        [$items,$page]=queryPage('SELECT id,kind,category,detail,destination,created,read_at'," FROM alerts WHERE user_id=?$scope",' ORDER BY id DESC',$args);
        $unread=(int)one('SELECT COUNT(*) AS n FROM alerts WHERE user_id=? AND read_at IS NULL',[$u['id']])['n'];
        echo json_encode($base+['items'=>$items,'pagination'=>$page,'unread'=>$unread,'categories'=>ALERT_CATEGORIES],JSON_THROW_ON_ERROR);
        exit;
    }
    if ($view==='chat') {
        $person=validatePeer($u,$peer);
        $directory=rows('SELECT id,name,role FROM users WHERE org=? AND id<>? AND enabled=1 ORDER BY name',[$u['org'],$u['id']]);
        $batch=isset($_GET['page']) && !$after && !$before?chatHistoryPage($u,$peer):chatBatch($u,$peer,$after,$before,$after>0);
        echo json_encode($base+$batch+['peer'=>$peer,'peerName'=>$person['name']??'Workspace','directory'=>$directory,'readOnly'=>$u['expires']<indiaToday()],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='meetings') {
        $page=pagination((int)one('SELECT COUNT(*) AS n FROM meetings WHERE org=?',[$u['org']])['n']);
        $items=rows('SELECT m.id,m.host,m.title,m.starts,m.duration_minutes,m.url,m.agenda,m.minutes,m.revision,m.cancelled_at,u.name AS host_name,a.response,
            (m.cancelled_at IS NOT NULL OR TIMESTAMPADD(MINUTE,m.duration_minutes,m.starts)<=UTC_TIMESTAMP()) AS past
            FROM meetings m JOIN users u ON u.id=m.host LEFT JOIN attendance a ON a.meeting=m.id AND a.member_id=?
            WHERE m.org=? ORDER BY (m.id=?) DESC,past,CASE WHEN past=0 THEN m.starts END,m.starts DESC,m.id DESC LIMIT '.$page['size'].' OFFSET '.$page['offset'],[$u['id'],$u['org'],$id]);
        $readOnly=$u['expires']<indiaToday();
        $managed=array_fill_keys(array_column($members,'id'),true);
        $now=gmdate('Y-m-d H:i:s');
        foreach ($items as &$item) {
            $item['cancelled']=$item['cancelled_at']!==null;
            $item['canEditMinutes']=!$readOnly && !$item['cancelled'] && isset($managed[$item['host']]);
            $item['canManage']=$item['canEditMinutes'] && $item['starts']>$now;
            $item['minutesRevision']=hash('sha256',$item['minutes']);
        }
        unset($item);
        echo json_encode($base+['items'=>$items,'pagination'=>$page,'focus'=>$id,'readOnly'=>$readOnly,'nativeCalling'=>!$readOnly&&conferenceConfig()!==null],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='account') {
        $used=(int)one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$u['org']])['n'];
        $days=licenseDaysRemaining($u['expires']);
        echo json_encode($base+['pushConfigured'=>pushCredential()!==null,'license'=>['plan'=>$u['plan'],'expires'=>$u['expires'],'seats'=>(int)$u['seats'],'used'=>$used,'daysRemaining'=>$days,'status'=>licenseStatus($days)]],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='objective') {
        $g=goal($u,$id);$lead=manages($u,(int)$g['owner']);
        [$tasks,$taskPage]=queryPage('SELECT t.id,t.objective,t.owner,t.title,t.due,t.status,t.priority,t.instructions,u.name AS owner_name',
            ' FROM tasks t JOIN users u ON u.id=t.owner WHERE t.objective=?',' ORDER BY t.due,t.id',[$id],'tasks_page');
        [$updates,$progressPage]=queryPage('SELECT a.amount,a.note,a.created,u.name AS author_name',
            ' FROM updates a JOIN users u ON u.id=a.author WHERE a.objective=?',' ORDER BY a.id DESC',[$id],'progress_page');
        [$docs,$docPage]=queryPage('SELECT d.id,d.title,v.id AS version_id,v.filename,v.created,v.review,v.feedback,u.name AS author_name',
            ' FROM documents d LEFT JOIN versions v ON v.id=(SELECT v2.id FROM versions v2 WHERE v2.document=d.id ORDER BY v2.id DESC LIMIT 1) LEFT JOIN users u ON u.id=v.author WHERE d.objective=?',
            ' ORDER BY d.id DESC',[$id],'docs_page');
        echo json_encode($base+['item'=>$g,'canManage'=>$lead,'taskAssignees'=>$lead?taskAssignees($u):[],'tasks'=>$tasks,'updates'=>$updates,'documents'=>$docs,
            'sections'=>['tasks_page'=>$taskPage,'progress_page'=>$progressPage,'docs_page'=>$docPage]],JSON_THROW_ON_ERROR);exit;
    }
    http_response_code(404);echo json_encode(['error'=>'View not found']);exit;
}
function bindDevice(array $u): never {
    $token=field('token',2048); $hash=hash('sha256',$token);
    $latest=(int)one('SELECT COALESCE(MAX(id),0) AS id FROM alerts WHERE user_id=?',[$u['id']])['id'];
    $cursor=field('cursor',20,true);
    if ($cursor!=='' && !ctype_digit($cursor)) fail('Invalid inbox cursor.');
    $baseline=$cursor===''?$latest:min($latest,(int)$cursor);
    $appVersion=isset($_POST['app_version'])?number('app_version'):null;
    $channel=isset($_POST['release_channel'])?(int)choice('release_channel',['0','1']):null;
    $alert=field('release_alert',20,true);
    if ($alert!=='' && !ctype_digit($alert)) fail('Invalid release alert.');
    $acknowledged=$alert!==''?(int)(one("SELECT id FROM alerts WHERE id=? AND user_id=? AND category='updates'",[$alert,$u['id']])['id']??0):0;
    txn(function() use($hash,$token,$u,$baseline,$appVersion,$channel,$acknowledged) {
        query("INSERT INTO devices(token_hash,device_token,user_id,delivered,seen_at) VALUES(?,?,?,?,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE delivered=IF(user_id=VALUES(user_id),GREATEST(delivered,VALUES(delivered)),VALUES(delivered)),
            retry_at=IF(user_id=VALUES(user_id),retry_at,'1970-01-01 00:00:00'),
            last_push_at=IF(user_id=VALUES(user_id),last_push_at,NULL),last_push_code=IF(user_id=VALUES(user_id),last_push_code,NULL),
            app_version=IF(user_id=VALUES(user_id),app_version,NULL),release_channel=IF(user_id=VALUES(user_id),release_channel,NULL),
            last_release_alert=IF(user_id=VALUES(user_id),last_release_alert,NULL),last_release_post_at=IF(user_id=VALUES(user_id),last_release_post_at,NULL),
            seen_at=VALUES(seen_at),user_id=VALUES(user_id)",[$hash,$token,$u['id'],$baseline]);
        if ($appVersion!==null && $channel!==null) {
            query('UPDATE devices SET app_version=?,release_channel=? WHERE token_hash=? AND user_id=?',[$appVersion,$channel,$hash,$u['id']]);
        }
        if ($acknowledged) {
            query('UPDATE devices SET last_release_alert=?,last_release_post_at=UTC_TIMESTAMP() WHERE token_hash=? AND user_id=?
                AND (last_release_alert IS NULL OR last_release_alert<?)',[$acknowledged,$hash,$u['id'],$acknowledged]);
        }
    });
    http_response_code(204); exit;
}
