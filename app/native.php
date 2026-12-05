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
function bindDevice(array $u): never {
    $token=field('token',2048); $hash=hash('sha256',$token);
    $latest=(int)one('SELECT COALESCE(MAX(id),0) AS id FROM alerts WHERE user_id=?',[$u['id']])['id'];
    query('INSERT INTO devices(token_hash,device_token,user_id,delivered) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE delivered=IF(user_id=VALUES(user_id),delivered,VALUES(delivered)),user_id=VALUES(user_id)',[$hash,$token,$u['id'],$latest]);
    http_response_code(204); exit;
}

