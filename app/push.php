<?php
declare(strict_types=1);

function b64url(string $bytes): string { return rtrim(strtr(base64_encode($bytes),'+/','-_'),'='); }
function post(string $url,string $body,string $headers): array {
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>$headers,'content'=>$body,'timeout'=>8,'ignore_errors'=>true,'follow_location'=>0]]);
    $result=@file_get_contents($url,false,$ctx);
    $status=(int)substr($http_response_header[0]??'',9,3);
    return [$status,json_decode($result?:'{}',true)];
}
function dispatchPendingPush(): void {
    $configPath=dirname(__DIR__).'/config.php';
    if (!is_file($configPath)) return;
    $config=require $configPath;
    $credential=$config['firebase_service_account']??dirname(__DIR__,3).'/shared/firebase-service-account.json';
    if (!is_readable($credential)) {
        $releaseCredential=dirname(__DIR__).'/azenta-firebase-service-account.json';
        if (is_readable($releaseCredential)) $credential=$releaseCredential;
    }
    if (!$credential || !is_readable($credential)) return;
    if ((int)query("SELECT GET_LOCK('azenta_push_dispatch',0)")->fetchColumn()!==1) return;
    try {
        $devices=rows('SELECT d.*,(SELECT MAX(a.id) FROM alerts a WHERE a.user_id=d.user_id) AS latest FROM devices d JOIN users u ON u.id=d.user_id AND u.enabled=1 WHERE EXISTS(SELECT 1 FROM alerts a WHERE a.user_id=d.user_id AND a.id>d.delivered) ORDER BY d.delivered LIMIT 100');
        if (!$devices) return;
        $key=json_decode(file_get_contents($credential),true,512,JSON_THROW_ON_ERROR);
        $now=time(); $aud='https://oauth2.googleapis.com/token';
        $payload=b64url('{"alg":"RS256","typ":"JWT"}').'.'.b64url(json_encode(['iss'=>$key['client_email'],'scope'=>'https://www.googleapis.com/auth/firebase.messaging','aud'=>$aud,'iat'=>$now,'exp'=>$now+3500]));
        if (!openssl_sign($payload,$sig,$key['private_key'],OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signing failed');
        [$status,$oauth]=post($aud,http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$payload.'.'.b64url($sig)]),'Content-Type: application/x-www-form-urlencoded');
        if ($status!==200) throw new RuntimeException('FCM authorization failed');
        foreach ($devices as $device) {
            [$status,$response]=post('https://fcm.googleapis.com/v1/projects/'.rawurlencode($key['project_id']).'/messages:send',json_encode(['message'=>['token'=>$device['device_token'],'data'=>['event'=>'sync'],'android'=>['priority'=>'HIGH','collapse_key'=>'azenta-inbox']]]),"Content-Type: application/json\r\nAuthorization: Bearer ".$oauth['access_token']);
            if ($status===200) query('UPDATE devices SET delivered=GREATEST(delivered,?) WHERE token_hash=? AND user_id=?',[$device['latest'],$device['token_hash'],$device['user_id']]);
            elseif (str_contains(json_encode($response),'"UNREGISTERED"')) query('DELETE FROM devices WHERE token_hash=?',[$device['token_hash']]);
            else error_log('Azenta FCM dispatch deferred, HTTP '.$status);
        }
    } finally {
        query("SELECT RELEASE_LOCK('azenta_push_dispatch')");
    }
}
function dispatchAfterResponse(): void {
    session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    try { dispatchPendingPush(); }
    catch (Throwable $error) { error_log('Azenta push delivery deferred: '.get_class($error)); }
}
