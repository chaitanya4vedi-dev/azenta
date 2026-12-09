<?php
declare(strict_types=1);
function validatePeer(array $u,int $peer): ?array {
    if (!$peer) return null;
    $p=one('SELECT id,name FROM users WHERE org=? AND id=?',[$u['org'],$peer]);
    allow($p && $peer!==(int)$u['id']); return $p;
}
function chatChannel(array $u,int $peer): string {
    $id=(int)$u['id'];
    return 'private-org-'.$u['org'].($peer?'-dm-'.min($peer,$id).'-'.max($peer,$id):'-all');
}
function realtime(): array {
    $path=dirname(__DIR__).'/config.php'; $cfg=is_file($path)?require $path:[];
    $r=$cfg['realtime']??[];
    foreach(['key','cluster','secret','app_id'] as $k) {
        if (!is_string($r[$k]??null) || !preg_match('/^[a-zA-Z0-9_-]+$/D',$r[$k])) return [];
    }
    return $r;
}
function signalChat(array $u,int $peer): void {
    $r=realtime(); if (!$r) return;
    $body=json_encode(['name'=>'message-saved','channels'=>[chatChannel($u,$peer)],'data'=>'{}']);
    $path='/apps/'.$r['app_id'].'/events';
    $params=http_build_query(['auth_key'=>$r['key'],'auth_timestamp'=>time(),'auth_version'=>'1.0','body_md5'=>md5($body)]);
    $sig=hash_hmac('sha256',"POST\n$path\n$params",$r['secret']);
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\n",'content'=>$body,'timeout'=>1,'follow_location'=>0]]);
    if (@file_get_contents('https://api-'.$r['cluster'].'.pusher.com'.$path.'?'.$params.'&auth_signature='.$sig,false,$ctx)===false) error_log('Azenta realtime signal unavailable');
}
function chatScope(array $u,int $peer): array {
    $params=[$u['org']]; $scope='m.recipient IS NULL';
    if ($peer) { $scope='((m.author=? AND m.recipient=?) OR (m.author=? AND m.recipient=?))'; array_push($params,$u['id'],$peer,$peer,$u['id']); }
    return [$scope,$params];
}
function chatHistoryPage(array $u,int $peer): array {
    [$scope,$args]=chatScope($u,$peer);
    [$items,$page]=queryPage('SELECT m.id,m.author,m.body,m.created,u.name AS author_name',
        " FROM messages m JOIN users u ON u.id=m.author WHERE m.org=? AND $scope",' ORDER BY m.id DESC',$args);
    return ['messages'=>array_reverse($items),'hasMore'=>$page['page']<$page['pages'],'pagination'=>$page];
}
function chatBatch(array $u,int $peer,int $after,int $before,bool $forward,int $limit=60): array {
    [$scope,$params]=chatScope($u,$peer);
    $order=$forward?'ASC':'DESC';
    if ($forward) { $scope.=' AND m.id>?'; $params[]=$after; }
    elseif ($before) { $scope.=' AND m.id<?'; $params[]=$before; }
    $messages=rows("SELECT m.id,m.author,m.body,m.created,u.name AS author_name FROM messages m JOIN users u ON u.id=m.author WHERE m.org=? AND $scope ORDER BY m.id $order LIMIT ".($limit+1),$params);
    $hasMore=count($messages)>$limit;
    if ($hasMore) array_pop($messages);
    return ['messages'=>$forward?$messages:array_reverse($messages),'hasMore'=>$hasMore];
}
function chatMessages(array $u,int $peer=0,int $after=0,int $before=0,bool $forward=false): void {
    validatePeer($u,$peer);
    $batch=chatBatch($u,$peer,$after,$before,$forward,100);
    $messages=$batch['messages'];
    if ($forward) header('X-Azenta-More: '.($batch['hasMore']?'1':'0'));
    elseif ($batch['hasMore']) echo '<a href="/?p=chat&amp;id='.$peer.'&amp;before='.(int)$messages[0]['id'].'">Earlier messages</a>';
    chatArticles($messages);
}
function chatArticles(array $messages): void {
    foreach($messages as $m) echo '<article data-id="'.(int)$m['id'].'"><strong>'.h($m['author_name']).'</strong><small>'.h(indiaTime($m['created'])).' IST</small><p>'.nl2br(h($m['body'])).'</p></article>';
}
function chatPage(array $u): void {
    $peer=(int)($_GET['id']??0); $person=validatePeer($u,$peer); $before=(int)($_GET['before']??0);
    intro('Communication',$person?'Chat with '.$person['name']:'Workspace chat',$person?'Private conversation':'Shared with everyone in '.$u['workspace'].'.');
    echo '<form class="chatpick" method="get"><input type="hidden" name="p" value="chat">';
    pageSizeField();
    $directory=rows('SELECT id,name FROM users WHERE org=? AND id<>? AND enabled=1 ORDER BY name',[$u['org'],$u['id']]);
    selectBox('Conversation','id',[0=>'Everyone']+array_column($directory,'name','id'),$peer); endform('Open conversation');
    $batch=$before?null:chatHistoryPage($u,$peer);
    $historical=$before!==0 || $batch['pagination']['page']>1;
    panel('Messages');
    if ($batch) webPagination($batch['pagination'],label:'Messages',query:['p'=>'chat','id'=>$peer]);
    $r=realtime(); echo '<div id="messages" data-peer="'.$peer.'" data-history="'.(int)$historical.'" data-channel="'.h(chatChannel($u,$peer)).'" data-key="'.h($r['key']??'').'" data-cluster="'.h($r['cluster']??'').'" data-csrf="'.h($_SESSION['csrf']).'">';
    if ($batch) chatArticles($batch['messages']); else chatMessages($u,$peer,0,$before);
    echo '</div>';
    if ($historical) echo '<a href="/?p=chat&amp;id='.$peer.'&amp;size='.($batch['pagination']['size']??25).'">Return to latest messages</a>';
    else {
        echo '<small id="delivery" role="status">Checking for messages</small>';
        if ($u['expires']>=indiaToday()) { form('message',['recipient'=>$peer,'nonce'=>bin2hex(random_bytes(16))]); area('Message','body'); endform('Send message'); }
    }
    echo '</section>';
}

