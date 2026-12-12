<?php
declare(strict_types=1);

const TALLY_PAYLOAD_LIMIT=8*1024*1024;
const TALLY_PDF_LIMIT=12*1024*1024;

function tallyInvoicePdfIngress(): never {
    header('Content-Type: application/json; charset=utf-8');
    $org=filter_var($_SERVER['HTTP_X_AZENTA_WORKSPACE']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $company=filter_var($_SERVER['HTTP_X_AZENTA_COMPANY']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $time=filter_var($_SERVER['HTTP_X_AZENTA_TIMESTAMP']??'',FILTER_VALIDATE_INT);
    $key=$_SERVER['HTTP_X_AZENTA_CONNECTOR_KEY']??'';
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !$org || $company===false || !$time || abs(time()-$time)>300
        || !preg_match('/^[a-f0-9]{64}$/D',$key)) {
        http_response_code(401); echo '{"error":"Invalid connector authentication."}'; exit;
    }
    $binding=one('SELECT tally_key_hash FROM business_companies WHERE org=? AND company=?',[$org,$company]);
    $hash=$binding['tally_key_hash']??null;
    if (!is_string($hash) || !hash_equals($hash,hash('sha256',$key))) {
        http_response_code(401); echo '{"error":"Invalid connector authentication."}'; exit;
    }
    $guid=$_SERVER['HTTP_X_AZENTA_VOUCHER_GUID']??'';
    if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$guid)) fail('Invalid Tally voucher GUID.');
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>TALLY_PDF_LIMIT) {
        http_response_code(413); echo '{"error":"Invoice PDF exceeds the upload limit."}'; exit;
    }
    $body=file_get_contents('php://input',false,null,0,TALLY_PDF_LIMIT+1);
    if (!is_string($body) || strlen($body)>TALLY_PDF_LIMIT) fail('Invoice PDF exceeds the upload limit.');
    session_write_close();
    $id=storeInvoicePdf($org,function() use($org,$company,$guid) {
        $matches=rows("SELECT * FROM business_jobs WHERE org=? AND company=? AND kind='bill' AND source='tally'
            AND JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.voucher_guid'))=? LIMIT 2 FOR UPDATE",[$org,$company,$guid]);
        if (count($matches)!==1) fail('The voucher must match exactly one Tally bill in this company.');
        return $matches[0];
    },null,'Tally invoice '.$guid.'.pdf',$body,tallyOriginal:true);
    register_shutdown_function('dispatchAfterResponse',$org);
    echo json_encode(['document'=>$id],JSON_THROW_ON_ERROR);
    exit;
}

function tallyDeliverySignature(int $org,int $time,string $body,string $key): string {
    return hash_hmac('sha256',$org."\n".$time."\n".hash('sha256',$body),$key);
}

function tallyIngress(): never {
    header('Content-Type: application/json; charset=utf-8');
    $org=filter_var($_SERVER['HTTP_X_AZENTA_WORKSPACE']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $time=filter_var($_SERVER['HTTP_X_AZENTA_TIMESTAMP']??'',FILTER_VALIDATE_INT);
    $signature=$_SERVER['HTTP_X_AZENTA_SIGNATURE']??'';
    $managedKey=$_SERVER['HTTP_X_AZENTA_CONNECTOR_KEY']??'';
    $company=filter_var($_SERVER['HTTP_X_AZENTA_COMPANY']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
    $path=dirname(__DIR__).'/config.php';
    $config=is_readable($path)?require $path:[];
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !$org || $company===false || !$time || abs(time()-$time)>300) {
        http_response_code(401); echo '{"error":"Invalid connector authentication."}'; exit;
    }
    $limit=TALLY_PAYLOAD_LIMIT;
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>$limit) { http_response_code(413); echo '{"error":"Accounting payload too large."}'; exit; }
    $body=file_get_contents('php://input',false,null,0,$limit+1);
    $authorized=false;
    if (is_string($body) && strlen($body)<=$limit) {
        if ($managedKey!=='') {
            $binding=one('SELECT tally_key_hash FROM business_companies WHERE org=? AND company=?',[$org,$company]);
            $hash=$binding['tally_key_hash']??null;
            $authorized=is_string($hash) && preg_match('/^[a-f0-9]{64}$/D',$managedKey) && hash_equals($hash,hash('sha256',$managedKey));
            $signature=hash('sha256',$org.'|'.$company.'|'.$time.'|'.hash('sha256',$body));
        } elseif ($company===0) {
            $key=$config['accounting'][$org]['tally']['ingress_key']??'';
            $authorized=is_string($key) && strlen($key)>=32 && hash_equals(tallyDeliverySignature($org,$time,$body,$key),$signature);
        }
    }
    if (!$authorized) {
        http_response_code(401); echo '{"error":"Invalid connector authentication."}'; exit;
    }
    session_write_close();
    try {
        $records=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        fail('The accounting payload is not valid JSON.');
    }
    if (!is_array($records) || !array_is_list($records)) fail('Invalid accounting records.');
    if ($managedKey==='') {
        foreach ($records as &$record) {
            if (is_array($record)) unset($record['logo_base64']);
        }
        unset($record);
    }
    $workspace=one('SELECT expires FROM organizations WHERE id=?',[$org]);
    if (!$workspace || $workspace['expires']<indiaToday()) fail('The workspace is read-only.');
    $count=importBusinessRows($org,null,'tally',$records,true,$signature,$company);
    register_shutdown_function('dispatchAfterResponse',$org);
    // The push callback flushes the response before the scoped PDF batch runs.
    if ($managedKey!=='' && (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request'))
        && in_array('sync_status',array_column($records,'kind'),true)) {
        register_shutdown_function(static function() use($org,$company): void {
            try { backfillTallyInvoiceCopies($org,$company); }
            catch (Throwable $error) { error_log('Azenta Tally invoice PDF batch failed ('.get_class($error).').'); }
        });
    }
    echo json_encode(['records'=>$count],JSON_THROW_ON_ERROR);
    exit;
}
