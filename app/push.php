<?php
declare(strict_types=1);

function b64url(string $bytes): string { return rtrim(strtr(base64_encode($bytes),'+/','-_'),'='); }
function post(string $url,string $body,string $headers): array {
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>$headers,'content'=>$body,'timeout'=>8,'ignore_errors'=>true,'follow_location'=>0]]);
    $result=@file_get_contents($url,false,$ctx);
    $status=(int)substr($http_response_header[0]??'',9,3);
    return [$status,json_decode($result?:'{}',true)];
}
function pushCredential(): ?string {
    $configPath=dirname(__DIR__).'/config.php';
    $config=is_readable($configPath)?require $configPath:[];
    $credential=$config['firebase_service_account']??dirname(__DIR__,3).'/shared/firebase-service-account.json';
    if (is_string($credential) && is_readable($credential)) return $credential;
    $release=dirname(__DIR__).'/azenta-firebase-service-account.json';
    return is_readable($release)?$release:null;
}
function pushAccessToken(array $key): string {
    $now=time(); $aud='https://oauth2.googleapis.com/token';
    $payload=b64url('{"alg":"RS256","typ":"JWT"}').'.'.b64url(json_encode(['iss'=>$key['client_email'],'scope'=>'https://www.googleapis.com/auth/firebase.messaging','aud'=>$aud,'iat'=>$now,'exp'=>$now+3500]));
    if (!openssl_sign($payload,$sig,$key['private_key'],OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signing failed');
    [$status,$oauth]=post($aud,http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$payload.'.'.b64url($sig)]),'Content-Type: application/x-www-form-urlencoded');
    if ($status!==200 || !is_string($oauth['access_token']??null)) throw new RuntimeException('FCM authorization failed');
    return $oauth['access_token'];
}
function dispatchPendingPush(int $org=0,int $user=0): void {
    $credential=pushCredential();
    if (!$credential) return;
    $scope=''; $params=[];
    if ($org) { $scope.=' AND u.org=?'; $params[]=$org; }
    if ($user) { $scope.=' AND d.user_id=?'; $params[]=$user; }
    $eligible="a.read_at IS NULL AND (a.created>=UTC_TIMESTAMP()-INTERVAL 1 DAY
        OR (a.category='updates' AND a.created>=UTC_TIMESTAMP()-INTERVAL 7 DAY))
        AND NOT EXISTS(SELECT 1 FROM notification_preferences n WHERE n.user_id=a.user_id AND n.category=a.category AND n.device_enabled=0)";
    $devices=rows("SELECT d.token_hash,d.user_id FROM devices d JOIN users u ON u.id=d.user_id AND u.enabled=1 WHERE d.retry_at<=UTC_TIMESTAMP()$scope AND EXISTS(SELECT 1 FROM alerts a WHERE a.user_id=d.user_id AND a.id>d.delivered AND $eligible) ORDER BY d.retry_at,d.delivered LIMIT 100",$params);
    if (!$devices) return;
    $key=json_decode(file_get_contents($credential),true,512,JSON_THROW_ON_ERROR);
    $accessToken=null;
    foreach ($devices as $row) {
        // The hash fits MySQL's 64-character named-lock limit.
        $hash=$row['token_hash'];
        if ((int)query('SELECT GET_LOCK(?,0)',[$hash])->fetchColumn()!==1) continue;
        try {
            // Fetch again under the lock because another dispatcher or a new device binding may have won the race.
            for ($batch=0;$batch<3;$batch++) {
                $device=one("SELECT d.device_token,d.user_id,a.id,a.kind,a.category,a.detail,a.destination FROM devices d
                    JOIN users u ON u.id=d.user_id AND u.enabled=1
                    JOIN alerts a ON a.user_id=d.user_id AND a.id>d.delivered
                    WHERE d.token_hash=? AND d.user_id=? AND d.retry_at<=UTC_TIMESTAMP() AND $eligible ORDER BY a.id LIMIT 1",[$hash,$row['user_id']]);
                if (!$device) break;
                $data=['event'=>'sync','user'=>(string)$device['user_id'],'alert'=>(string)$device['id'],
                    'kind'=>$device['kind'],'category'=>$device['category'],'destination'=>$device['destination']];
                $android=['priority'=>'HIGH','ttl'=>'86400s'];
                if (in_array($device['category'],['chat','updates','licenses','team','accounting'],true)
                    || ($device['category']==='meetings' && $device['kind']==='Push delivery test')) $data['detail']=$device['detail'];
                else $android['collapse_key']='azenta-inbox';
                if ($device['category']==='updates') $android['ttl']='604800s';
                try { $accessToken??=pushAccessToken($key); }
                catch (Throwable $error) {
                    query('UPDATE devices SET retry_at=UTC_TIMESTAMP()+INTERVAL 1 MINUTE,last_push_code=0 WHERE token_hash=? AND user_id=?',[$hash,$device['user_id']]);
                    throw $error;
                }
                [$status,$response]=post('https://fcm.googleapis.com/v1/projects/'.rawurlencode($key['project_id']).'/messages:send',json_encode(['message'=>['token'=>$device['device_token'],'data'=>$data,'android'=>$android]],JSON_THROW_ON_ERROR),"Content-Type: application/json\r\nAuthorization: Bearer ".$accessToken);
                if ($status===200) query("UPDATE devices SET delivered=GREATEST(delivered,?),retry_at='1970-01-01 00:00:00',last_push_at=UTC_TIMESTAMP(),last_push_code=200 WHERE token_hash=? AND user_id=?",[$device['id'],$hash,$device['user_id']]);
                elseif (str_contains(json_encode($response),'"UNREGISTERED"')) {
                    query('DELETE FROM devices WHERE token_hash=? AND user_id=?',[$hash,$device['user_id']]);
                    break;
                } else {
                    query('UPDATE devices SET retry_at=UTC_TIMESTAMP()+INTERVAL 1 MINUTE,last_push_code=? WHERE token_hash=? AND user_id=?',[$status,$hash,$device['user_id']]);
                    error_log('Azenta FCM dispatch deferred, HTTP '.$status);
                    if (function_exists('operationalIncident') && $status!==429) {
                        operationalIncident('Android push delivery','http-'.$status);
                    }
                    break;
                }
            }
        } finally {
            query('SELECT RELEASE_LOCK(?)',[$hash]);
        }
    }
}
function dispatchAfterResponse(int $org,int $user=0,?array $sender=null): void {
    session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    try { dispatchPendingPush($org,$user); }
    catch (Throwable $error) {
        error_log('Azenta push delivery deferred: '.get_class($error));
        try { operationalIncident('Android push delivery','relay'); }
        catch (Throwable $loggingError) { error_log('Azenta push incident could not be recorded.'); }
    }
    if ($sender) {
        try { signalChat($sender,$user); }
        catch (Throwable $error) { error_log('Azenta realtime signal unavailable: '.get_class($error)); }
    }
}
