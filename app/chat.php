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
const CHAT_COLUMNS='m.id,m.author,m.body,m.created,u.name AS author_name,f.filename AS file_name,f.bytes AS file_bytes';
const CHAT_MESSAGES=' FROM messages m JOIN users u ON u.id=m.author LEFT JOIN chat_files f ON f.message=m.id';

function workspaceFileUpload(array $file): array {
    $error=$file['error']??UPLOAD_ERR_NO_FILE;
    if ($error!==UPLOAD_ERR_OK) fail('Choose a file within the server upload limit.');
    $path=$file['tmp_name']??'';
    if (!is_string($path) || !is_uploaded_file($path)) fail('This attachment could not be uploaded.');
    $filename=basename(str_replace('\\','/',(string)($file['name']??'')));
    if ($filename==='' || strlen($filename)>200 || !preg_match('//u',$filename) || preg_match('/[\x00-\x1f\x7f]/',$filename)) fail('Choose a file with a valid name.');
    $extension=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
    $types=[
        'pdf'=>['application/pdf'], 'txt'=>['text/plain'], 'csv'=>['text/plain','text/csv'],
        'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'],
        'xlsx'=>['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip'],
        'pptx'=>['application/vnd.openxmlformats-officedocument.presentationml.presentation','application/zip'],
        'jpg'=>['image/jpeg'], 'jpeg'=>['image/jpeg'], 'png'=>['image/png'], 'webp'=>['image/webp'],
        'mp4'=>['video/mp4'], 'mov'=>['video/quicktime','video/mp4'], 'webm'=>['video/webm'],
    ];
    if (!isset($types[$extension])) fail('Choose a PDF, Office document, text file, supported photo or video.');
    $bytes=filesize($path);
    $type=(new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!in_array($type,$types[$extension],true)) fail('The attachment format does not match its filename.');
    $max=str_starts_with($type,'video/')?48:(str_starts_with($type,'image/')?12:24);
    if (!$bytes || $bytes>$max*1024*1024) fail('This attachment type has a '.$max.' MB limit.');
    $office=['docx'=>'word/document.xml','xlsx'=>'xl/workbook.xml','pptx'=>'ppt/presentation.xml'];
    if (isset($office[$extension])) {
        $zip=new ZipArchive();
        if ($zip->open($path)!==true) fail('This Office document is invalid.');
        $valid=$zip->locateName('[Content_Types].xml')!==false && $zip->locateName($office[$extension])!==false;
        $zip->close();
        if (!$valid) fail('This Office document does not match its filename.');
    }
    return ['temporary'=>$path,'filename'=>$filename,'bytes'=>$bytes,'sha256'=>hash_file('sha256',$path)];
}

function chatSend(array $u,bool $withFile): never {
    $recipient=number('recipient',0); validatePeer($u,$recipient);
    $nonce=field('nonce',32);
    if (!preg_match('/^[a-f0-9]{32}$/D',$nonce)) fail('Reload the conversation and try again.');
    $body=field('body',4000,$withFile);
    $file=$withFile?workspaceFileUpload($_FILES['chat_file']??[]):null;
    $savedPath=null;
    try {
        $created=txn(function() use($u,$recipient,$nonce,$body,$file,&$savedPath): bool {
            // Serialize message IDs and commits so incremental readers see every saved message.
            one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$u['org']]);
            $saved=one('SELECT m.recipient,m.body,f.filename,f.sha256 FROM messages m LEFT JOIN chat_files f ON f.message=m.id WHERE m.org=? AND m.author=? AND m.nonce=?',[$u['org'],$u['id'],$nonce]);
            if ($saved) {
                if ((int)$saved['recipient']!==$recipient || $saved['body']!==$body
                    || $saved['filename']!==($file['filename']??null) || $saved['sha256']!==($file['sha256']??null)) {
                    fail('This send was already used for another message. Try again.');
                }
                return false;
            }
            query('INSERT INTO messages(org,author,recipient,nonce,body,created) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',[$u['org'],$u['id'],$recipient?:null,$nonce,$body]);
            if ($file) {
                $id=(int)db()->lastInsertId();
                $key=bin2hex(random_bytes(24));
                $path=folder().'/chat-'.$key;
                if (!move_uploaded_file($file['temporary'],$path)) fail('Attachment storage is unavailable.');
                $savedPath=$path;
                query('INSERT INTO chat_files(message,filename,storage_key,bytes,sha256) VALUES(?,?,?,?,?)',[$id,$file['filename'],$key,$file['bytes'],$file['sha256']]);
            }
            return true;
        });
    } catch (Throwable $error) {
        if ($savedPath!==null) @unlink($savedPath);
        throw $error;
    }
    if ($created) register_shutdown_function('dispatchAfterResponse',(int)$u['org'],$recipient,$u);
    if (($_SERVER['HTTP_ACCEPT']??'')==='application/json') {
        header('Content-Type: application/json');
        echo json_encode(['nonce'=>bin2hex(random_bytes(16))],JSON_THROW_ON_ERROR);
        exit;
    }
    jump($withFile && ($_POST['return_to']??null)==='chat_files'?'chat_files':'chat',$recipient);
}

function chatDownload(?array $u,int $id): never {
    $file=$u?one('SELECT f.filename,f.storage_key,f.bytes FROM chat_files f JOIN messages m ON m.id=f.message
        WHERE m.id=? AND m.org=? AND (m.recipient IS NULL OR m.recipient=? OR m.author=?)',[$id,$u['org'],$u['id'],$u['id']]):null;
    if (!$file) { http_response_code(404); exit; }
    workspaceFileDownload($file,'chat-');
}

function workspaceFileDownload(array $file,string $prefix,string $type='application/octet-stream',bool $inline=false): never {
    $path=folder().'/'.$prefix.$file['storage_key'];
    $stream=is_file($path)?fopen($path,'rb'):false;
    if (!$stream) { http_response_code(404); exit; }
    session_write_close();
    ob_end_clean();
    header('Content-Type: '.$type);
    header('Content-Disposition: '.($inline?'inline':'attachment')."; filename*=UTF-8''".rawurlencode($file['filename']));
    header('Content-Length: '.(int)$file['bytes']);
    header('Cache-Control: private, no-store');
    if ($_SERVER['REQUEST_METHOD']!=='HEAD') fpassthru($stream);
    fclose($stream);
    exit;
}

function chatHistoryPage(array $u,int $peer): array {
    [$scope,$args]=chatScope($u,$peer);
    [$items,$page]=queryPage('SELECT '.CHAT_COLUMNS,CHAT_MESSAGES." WHERE m.org=? AND $scope",' ORDER BY m.id DESC',$args);
    return ['messages'=>array_reverse($items),'hasMore'=>$page['page']<$page['pages'],'pagination'=>$page];
}
function chatBatch(array $u,int $peer,int $after,int $before,bool $forward,int $limit=60): array {
    [$scope,$params]=chatScope($u,$peer);
    $order=$forward?'ASC':'DESC';
    if ($forward) { $scope.=' AND m.id>?'; $params[]=$after; }
    elseif ($before) { $scope.=' AND m.id<?'; $params[]=$before; }
    $messages=rows('SELECT '.CHAT_COLUMNS.CHAT_MESSAGES." WHERE m.org=? AND $scope ORDER BY m.id $order LIMIT ".($limit+1),$params);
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
    foreach ($messages as $m) {
        echo '<article data-id="'.(int)$m['id'].'"><strong>'.h($m['author_name']).'</strong><small>'.h(indiaTime($m['created'])).' IST</small>';
        if ($m['body']!=='') echo '<p>'.nl2br(h($m['body'])).'</p>';
        if ($m['file_name']!==null) echo '<a class="chat-file" href="/?p=chat_file&amp;id='.(int)$m['id'].'&amp;name='.rawurlencode($m['file_name']).'">'.h($m['file_name']).'</a>';
        echo '</article>';
    }
}
function chatPage(array $u,bool $files=false): void {
    $peer=(int)($_GET['id']??0); $person=validatePeer($u,$peer); $before=(int)($_GET['before']??0);
    intro('Communication',$person?'Chat with '.$person['name']:'Workspace chat',$person?'Private conversation':'Shared with everyone in '.$u['workspace'].'.');
    $page=$files?'chat_files':'chat';
    echo '<form class="chatpick" method="get"><input type="hidden" name="p" value="'.$page.'">';
    pageSizeField();
    $directory=rows('SELECT id,name FROM users WHERE org=? AND id<>? AND enabled=1 ORDER BY name',[$u['org'],$u['id']]);
    selectBox('Conversation','id',[0=>'Everyone']+array_column($directory,'name','id'),$peer); endform('Open conversation');
    $batch=$before?null:chatHistoryPage($u,$peer);
    $historical=$before!==0 || $batch['pagination']['page']>1;
    panel('Messages');
    if ($batch) webPagination($batch['pagination'],label:'Messages',query:['p'=>$page,'id'=>$peer]);
    $r=realtime(); echo '<div id="messages" data-peer="'.$peer.'" data-history="'.(int)$historical.'" data-channel="'.h(chatChannel($u,$peer)).'" data-key="'.h($r['key']??'').'" data-cluster="'.h($r['cluster']??'').'" data-csrf="'.h($_SESSION['csrf']).'">';
    if ($batch) chatArticles($batch['messages']); else chatMessages($u,$peer,0,$before);
    echo '</div>';
    if ($historical) echo '<a href="/?p='.$page.'&amp;id='.$peer.'&amp;size='.($batch['pagination']['size']??25).'">Return to latest messages</a>';
    else {
        echo '<small id="delivery" role="status">Checking for messages</small>';
        if ($u['expires']>=indiaToday()) {
            if (!$files) { form('message',['recipient'=>$peer,'nonce'=>bin2hex(random_bytes(16))]); area('Message','body'); endform('Send message'); }
            drawer('Attach a file');
            form('chat_file_send',['recipient'=>$peer,'nonce'=>bin2hex(random_bytes(16)),'return_to'=>$page],true);
            echo '<label>File <small>PDF, Office, text, photos or video. Up to 24 MB for documents, 12 MB for photos and 48 MB for videos, subject to server limits.</small><input type="file" name="chat_file" required accept=".pdf,.docx,.xlsx,.pptx,.txt,.csv,.jpg,.jpeg,.png,.webp,.mp4,.mov,.webm"></label>';
            area('Message (optional)','body','',false);
            endform('Send file');
            echo '</details>';
        }
    }
    echo '</section>';
}

