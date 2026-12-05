<?php
declare(strict_types=1);
function nativeFeed(?array $u): never {
    header('Content-Type: application/json');
    if (!$u) {http_response_code(401); echo '{}'; exit;}
    $after=max(0,(int)($_GET['after']??0));
    $user=(int)($_GET['user']??0);
    $latest=(int)one('SELECT COALESCE(MAX(id),0) AS id FROM alerts WHERE user_id=?',[$u['id']])['id'];
    $events=$user===(int)$u['id']?rows('SELECT id,kind,destination FROM alerts WHERE user_id=? AND id>? ORDER BY id LIMIT 50',[$u['id'],$after]):[];
    echo json_encode(['user'=>(int)$u['id'],'csrf'=>$_SESSION['csrf'],'latest'=>$latest,'events'=>$events]); exit;
}

function nativeApi(?array $u,string $view,int $id=0,int $peer=0,int $after=0,int $before=0): never {
    header('Content-Type: application/json; charset=utf-8');
    if (!$u) {http_response_code(401); echo json_encode(['authenticated'=>false,'csrf'=>$_SESSION['csrf']]); exit;}
    $members=array_values(array_filter(people($u),fn($person)=>(bool)$person['enabled']));
    $base=['user'=>['id'=>(int)$u['id'],'name'=>$u['name'],'email'=>$u['email'],'role'=>$u['role'],'workspace'=>$u['workspace']],'people'=>$members,'csrf'=>$_SESSION['csrf']];
    if ($view==='home') {
        $gs=goals($u);
        $tasks=rows("SELECT t.id,t.objective,t.title,t.due,t.status,t.priority,t.instructions,o.title AS objective_title FROM tasks t JOIN objectives o ON o.id=t.objective WHERE o.org=? AND t.owner=? ORDER BY t.due,t.id LIMIT 100",[$u['org'],$u['id']]);
        $alerts=rows('SELECT id,kind,destination,created,read_at FROM alerts WHERE user_id=? ORDER BY id DESC LIMIT 6',[$u['id']]);
        $done=count(array_filter($gs,fn($g)=>$g['achieved']>=$g['target']));
        echo json_encode($base+['date'=>gmdate('l, j F Y'),'metrics'=>['active'=>count($gs)-$done,'late'=>count(array_filter($gs,fn($g)=>$g['due']<gmdate('Y-m-d')&&$g['achieved']<$g['target'])),'complete'=>$done,'openTasks'=>count(array_filter($tasks,fn($t)=>$t['status']!=='Done'))],'objectives'=>array_slice($gs,0,5),'tasks'=>array_slice($tasks,0,6),'activity'=>$alerts],JSON_THROW_ON_ERROR); exit;
    }
    if ($view==='objectives') {echo json_encode($base+['items'=>goals($u)],JSON_THROW_ON_ERROR);exit;}
    if ($view==='task_discussion') {
        echo json_encode($base+taskDiscussion($u,$id)+['readOnly'=>$u['expires']<gmdate('Y-m-d')],JSON_THROW_ON_ERROR);
        exit;
    }
    if ($view==='tasks') {
        $visible=array_map('intval',array_column(goals($u),'id'));
        $tasks=[];
        if ($visible) {
            $marks=implode(',',array_fill(0,count($visible),'?'));
            $tasks=rows("SELECT t.id,t.objective,t.owner,t.title,t.due,t.status,t.priority,t.instructions,o.title AS objective_title,u.name AS owner_name FROM tasks t JOIN objectives o ON o.id=t.objective JOIN users u ON u.id=t.owner WHERE o.org=? AND t.objective IN ($marks) ORDER BY t.due,t.id LIMIT 300",array_merge([$u['org']],$visible));
        }
        echo json_encode($base+['today'=>gmdate('Y-m-d'),'items'=>$tasks],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='inbox') {
        $unreadOnly=($_GET['unread']??'')==='1';
        $scope=$unreadOnly?' AND read_at IS NULL':'';
        $items=rows("SELECT id,kind,destination,created,read_at FROM alerts WHERE user_id=?$scope ORDER BY id DESC LIMIT 100",[$u['id']]);
        $unread=(int)one('SELECT COUNT(*) AS n FROM alerts WHERE user_id=? AND read_at IS NULL',[$u['id']])['n'];
        echo json_encode($base+['items'=>$items,'unread'=>$unread],JSON_THROW_ON_ERROR);
        exit;
    }
    if ($view==='chat') {
        $person=validatePeer($u,$peer);
        $directory=rows('SELECT id,name,role FROM users WHERE org=? AND id<>? AND enabled=1 ORDER BY name',[$u['org'],$u['id']]);
        $params=[$u['org']];$scope='m.recipient IS NULL';
        if ($peer) {$scope='((m.author=? AND m.recipient=?) OR (m.author=? AND m.recipient=?))';array_push($params,$u['id'],$peer,$peer,$u['id']);}
        $forward=$after>0;
        if ($forward) {$scope.=' AND m.id>?';$params[]=$after;}
        elseif ($before>0) {$scope.=' AND m.id<?';$params[]=$before;}
        $order=$forward?'ASC':'DESC';
        $messages=rows("SELECT m.id,m.author,m.body,m.created,u.name AS author_name FROM messages m JOIN users u ON u.id=m.author WHERE m.org=? AND $scope ORDER BY m.id $order LIMIT 61",$params);
        $hasMore=count($messages)>60;
        if ($hasMore) array_pop($messages);
        if (!$forward) $messages=array_reverse($messages);
        echo json_encode($base+['peer'=>$peer,'peerName'=>$person['name']??'Workspace','directory'=>$directory,'messages'=>$messages,'hasMore'=>$hasMore,'readOnly'=>$u['expires']<gmdate('Y-m-d')],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='meetings') {
        $items=rows('SELECT m.id,m.title,m.starts,m.url,m.agenda,m.minutes,u.name AS host_name,a.response FROM meetings m JOIN users u ON u.id=m.host LEFT JOIN attendance a ON a.meeting=m.id AND a.member_id=? WHERE m.org=? ORDER BY m.starts DESC LIMIT 100',[$u['id'],$u['org']]);
        echo json_encode($base+['items'=>$items,'nativeCalling'=>$u['expires']>=gmdate('Y-m-d')&&conferenceConfig()!==null],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='team') {echo json_encode($base+['items'=>people($u)],JSON_THROW_ON_ERROR);exit;}
    if ($view==='account') {
        $used=(int)one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$u['org']])['n'];
        $cfgPath=dirname(__DIR__).'/config.php';$cfg=is_file($cfgPath)?require $cfgPath:[];$credential=$cfg['firebase_service_account']??dirname(__DIR__,3).'/shared/firebase-service-account.json';if(!is_readable($credential)&&is_readable(dirname(__DIR__).'/azenta-firebase-service-account.json'))$credential=dirname(__DIR__).'/azenta-firebase-service-account.json';
        echo json_encode($base+['pushConfigured'=>is_string($credential)&&$credential!==''&&is_readable($credential),'license'=>['plan'=>$u['plan'],'expires'=>$u['expires'],'seats'=>(int)$u['seats'],'used'=>$used]],JSON_THROW_ON_ERROR);exit;
    }
    if ($view==='objective') {
        $g=goal($u,$id);$lead=manages($u,(int)$g['owner']);
        $tasks=rows('SELECT t.id,t.objective,t.owner,t.title,t.due,t.status,t.priority,t.instructions,u.name AS owner_name FROM tasks t JOIN users u ON u.id=t.owner WHERE t.objective=? ORDER BY t.due,t.id',[$id]);
        $updates=rows('SELECT a.amount,a.note,a.created,u.name AS author_name FROM updates a JOIN users u ON u.id=a.author WHERE a.objective=? ORDER BY a.id DESC LIMIT 30',[$id]);
        $docs=rows('SELECT d.id,d.title,v.id AS version_id,v.filename,v.created,v.review,v.feedback,u.name AS author_name FROM documents d LEFT JOIN versions v ON v.id=(SELECT v2.id FROM versions v2 WHERE v2.document=d.id ORDER BY v2.id DESC LIMIT 1) LEFT JOIN users u ON u.id=v.author WHERE d.objective=? ORDER BY d.id DESC',[$id]);
        echo json_encode($base+['item'=>$g,'canManage'=>$lead,'tasks'=>$tasks,'updates'=>$updates,'documents'=>$docs],JSON_THROW_ON_ERROR);exit;
    }
    http_response_code(404);echo json_encode(['error'=>'View not found']);exit;
}
function bindDevice(array $u): never {
    $token=field('token',2048); $hash=hash('sha256',$token);
    $latest=(int)one('SELECT COALESCE(MAX(id),0) AS id FROM alerts WHERE user_id=?',[$u['id']])['id'];
    query('INSERT INTO devices(token_hash,device_token,user_id,delivered) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE delivered=IF(user_id=VALUES(user_id),delivered,VALUES(delivered)),user_id=VALUES(user_id)',[$hash,$token,$u['id'],$latest]);
    http_response_code(204); exit;
}
