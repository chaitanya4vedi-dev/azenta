<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
if ($argc!==2 || !is_readable($argv[1])) {
    fwrite(STDERR,"Usage: php bin/tally-workstation.php /path/to/private-tally-config.php\n");
    exit(1);
}
foreach (['core','business','companies','imports','connectors','tally-ingress'] as $module) require dirname(__DIR__).'/app/'.$module.'.php';
try {
    $config=require $argv[1];
    $org=(int)($config['workspace']??0);
    $key=$config['connector_key']??$config['ingress_key']??'';
    $company=(int)($config['azenta_company']??0);
    if ($org<1 || !is_string($key) || strlen($key)<32 || empty($config['azenta_url'])) throw new RuntimeException('Configure the Azenta workspace, URL and ingress key.');
    $records=[];
    foreach (tallyBusinessRows($config) as $record) {
        if (count($records)>=IMPORT_LIMIT) throw new RuntimeException('Tally returned more than the allowed import size.');
        $records[]=$record;
    }
    $body=json_encode($records,JSON_THROW_ON_ERROR);
    $time=time();
    $headers=['Content-Type: application/json','Accept: application/json','X-Azenta-Workspace: '.$org,'X-Azenta-Timestamp: '.$time];
    if (isset($config['connector_key'])) {
        $headers[]='X-Azenta-Company: '.$company;
        $headers[]='X-Azenta-Connector-Key: '.$key;
    } else {
        $headers[]='X-Azenta-Signature: '.tallyDeliverySignature($org,$time,$body,$key);
    }
    $response=json_decode(connectorRequest(rtrim($config['azenta_url'],'/').'/?p=tally_sync',$headers,$body),true,512,JSON_THROW_ON_ERROR);
    if (!isset($response['records'])) throw new RuntimeException('Unexpected Azenta response.');
    echo 'Azenta accepted '.(int)$response['records']." Tally records\n";
} catch (Throwable $error) {
    fwrite(STDERR,'Tally synchronization failed ('.get_class($error)."). Check the workstation and Azenta sync logs.\n");
    exit(1);
}
