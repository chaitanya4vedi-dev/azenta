<?php
declare(strict_types=1);

function tallyDeliverySignature(int $org,int $time,string $body,string $key): string {
    return hash_hmac('sha256',$org."\n".$time."\n".hash('sha256',$body),$key);
}

function tallyIngress(): never {
    header('Content-Type: application/json; charset=utf-8');
    $org=filter_var($_SERVER['HTTP_X_AZENTA_WORKSPACE']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $time=filter_var($_SERVER['HTTP_X_AZENTA_TIMESTAMP']??'',FILTER_VALIDATE_INT);
    $signature=$_SERVER['HTTP_X_AZENTA_SIGNATURE']??'';
    $path=dirname(__DIR__).'/config.php';
    $config=is_readable($path)?require $path:[];
    $key=$org?($config['accounting'][$org]['tally']['ingress_key']??''):'';
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !$org || !$time || abs(time()-$time)>300 ||
        !is_string($key) || strlen($key)<32 || !preg_match('/^[a-f0-9]{64}$/D',$signature)) {
        http_response_code(401); echo '{"error":"Invalid connector authentication."}'; exit;
    }
    $limit=8*1024*1024;
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>$limit) { http_response_code(413); echo '{"error":"Accounting payload too large."}'; exit; }
    $body=file_get_contents('php://input',false,null,0,$limit+1);
    if (!is_string($body) || strlen($body)>$limit || !hash_equals(tallyDeliverySignature($org,$time,$body,$key),$signature)) {
        http_response_code(401); echo '{"error":"Invalid connector authentication."}'; exit;
    }
    session_write_close();
    try {
        $records=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        fail('The accounting payload is not valid JSON.');
    }
    if (!is_array($records) || !array_is_list($records)) fail('Invalid accounting records.');
    $workspace=one('SELECT expires FROM organizations WHERE id=?',[$org]);
    if (!$workspace || $workspace['expires']<gmdate('Y-m-d')) fail('The workspace is read-only.');
    $count=importBusinessRows($org,null,'tally',$records,true,$signature);
    register_shutdown_function('dispatchAfterResponse',$org);
    echo json_encode(['records'=>$count],JSON_THROW_ON_ERROR);
    exit;
}
