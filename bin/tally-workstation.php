<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
$preview=$argc===3 && $argv[1]==='--preview';
$configPath=$preview?$argv[2]:($argv[1]??'');
if (($argc!==2 && !$preview) || !is_readable($configPath)) {
    fwrite(STDERR,"Usage: php bin/tally-workstation.php [--preview] /path/to/private-tally-config.php\n");
    exit(1);
}
foreach (['core','business','companies','imports','connectors','tally-ingress'] as $module) require dirname(__DIR__).'/app/'.$module.'.php';
if (!extension_loaded('simplexml') || !extension_loaded('dom')) {
    fwrite(STDERR,"Enable the PHP SimpleXML and DOM extensions before running this connector.\n");
    exit(1);
}
if (!$preview && !in_array('https',stream_get_wrappers(),true)) {
    fwrite(STDERR,"Enable the PHP OpenSSL extension for HTTPS synchronization.\n");
    exit(1);
}
try {
    $config=require $configPath;
    if (!is_array($config) || !is_string($config['company']??null) || trim($config['company'])==='') {
        throw new RuntimeException('An exact Tally company name is required.');
    }
    $org=(int)($config['workspace']??0);
    $key=$config['connector_key']??$config['ingress_key']??'';
    $company=(int)($config['azenta_company']??0);
    if (!$preview && ($org<1 || !is_string($key) || strlen($key)<32 || empty($config['azenta_url']))) {
        throw new RuntimeException('Configure the Azenta workspace, URL and ingress key.');
    }
    $records=[];
    foreach (tallyBusinessRows($config) as $record) {
        if (count($records)>=IMPORT_LIMIT) throw new RuntimeException('Tally returned more than the allowed import size.');
        $records[]=$record;
    }
    if ($preview) {
        $counts=array_count_values(array_column($records,'kind'));
        ksort($counts);
        echo count($records)." records matched. No data was sent.\n";
        $coverage=[];
        foreach ($records as $record) {
            foreach ($record as $field=>$value) {
                if ($field==='kind' || $value===null || $value==='' || $value===[]) continue;
                $coverage[$record['kind']][$field]=1+($coverage[$record['kind']][$field]??0);
            }
        }
        foreach ($counts as $kind=>$count) {
            echo $kind.': '.$count."\n";
            $fields=$coverage[$kind]??[];
            ksort($fields);
            foreach ($fields as $field=>$populated) echo '  '.$field.': '.$populated.'/'.$count." populated\n";
        }
        exit(0);
    }
    if (!$records) throw new RuntimeException('No supported records found. Check the company and Tally reports.');
    $body=json_encode($records,JSON_THROW_ON_ERROR);
    if (strlen($body)>TALLY_PAYLOAD_LIMIT && isset($records[0]['logo_base64'])) {
        unset($records[0]['logo_base64']);
        $body=json_encode($records,JSON_THROW_ON_ERROR);
        fwrite(STDERR,"Skipped the company logo to fit the Tally record batch within the upload limit.\n");
    }
    if (strlen($body)>TALLY_PAYLOAD_LIMIT) {
        throw new RuntimeException('The Tally batch exceeds the upload size limit.');
    }
    $time=time();
    $headers=['Content-Type: application/json','Accept: application/json','X-Azenta-Workspace: '.$org,'X-Azenta-Timestamp: '.$time];
    if (isset($config['connector_key'])) {
        $headers[]='X-Azenta-Company: '.$company;
        $headers[]='X-Azenta-Connector-Key: '.$key;
    } else {
        $headers[]='X-Azenta-Signature: '.tallyDeliverySignature($org,$time,$body,$key);
    }
    $endpoint=rtrim($config['azenta_url'],'/').'/?p=tally_sync';
    // Keep the authenticated batch identical across retries so the server can reuse its receipt.
    for ($attempt=1; ; $attempt++) {
        try {
            $response=json_decode(connectorRequest($endpoint,$headers,$body),true,512,JSON_THROW_ON_ERROR);
            break;
        } catch (ConnectorHttpError $error) {
            if ($attempt===3 || !in_array($error->status,[0,408,429,500,502,503,504],true)) throw $error;
            sleep(2*$attempt);
        }
    }
    if (($response['records']??null)!==count($records)) throw new RuntimeException('Azenta did not acknowledge the complete batch.');
    echo 'Azenta accepted '.(int)$response['records']." Tally records\n";
    if (isset($config['invoice_pdf_directory'])) {
        if (!isset($config['connector_key'])) throw new RuntimeException('Invoice PDFs require a company-scoped connector key.');
        $directory=realpath($config['invoice_pdf_directory']);
        if (!$directory || !is_dir($directory)) throw new RuntimeException('The invoice PDF export directory is unavailable.');
        $receiptPath=$configPath.'.pdf-receipts.json';
        $cache=is_readable($receiptPath)?json_decode(file_get_contents($receiptPath),true):[];
        $cache=is_array($cache)?$cache:[];
        $next=[];
        $accepted=$deferred=0;
        $pdfUrl=rtrim($config['azenta_url'],'/').'/?p=tally_invoice_pdf';
        foreach (new DirectoryIterator($directory) as $file) {
            if (!$file->isFile() || $file->isLink() || !preg_match('/^([a-zA-Z0-9_-]{1,100})\.pdf$/Di',$file->getFilename(),$parts)) continue;
            $guid=$parts[1];
            $path=$file->getPathname();
            $size=$file->getSize();
            $modified=$file->getMTime();
            if (!$size || $size>TALLY_PDF_LIMIT || $modified>time()-2) { $deferred++; continue; }
            $pdf=@file_get_contents($path,false,null,0,TALLY_PDF_LIMIT+1);
            clearstatcache(true,$path);
            if (!is_string($pdf) || strlen($pdf)!==$size || !str_starts_with($pdf,'%PDF-')
                || !preg_match('/%%EOF[\x00\x09\x0A\x0C\x0D\x20]*$/D',substr($pdf,-4096))
                || @filesize($path)!==$size || @filemtime($path)!==$modified) { $deferred++; continue; }
            $digest=hash('sha256',$pdf);
            if (($cache[$guid]??null)===$digest) { $next[$guid]=$digest; continue; }
            if ($accepted>=20) {
                if (isset($cache[$guid])) $next[$guid]=$cache[$guid];
                $deferred++;
                continue;
            }
            try {
                $reply=json_decode(connectorRequest($pdfUrl,[
                    'Content-Type: application/pdf','Accept: application/json',
                    'X-Azenta-Workspace: '.$org,'X-Azenta-Timestamp: '.time(),'X-Azenta-Company: '.$company,
                    'X-Azenta-Connector-Key: '.$key,'X-Azenta-Voucher-Guid: '.$guid,
                ],$pdf),true,512,JSON_THROW_ON_ERROR);
            } catch (ConnectorHttpError $error) {
                if ($error->status!==422) throw $error;
                $deferred++;
                continue;
            }
            if (!is_int($reply['document']??null)) throw new RuntimeException('Azenta did not acknowledge an invoice PDF.');
            $next[$guid]=$digest;
            $accepted++;
        }
        if (file_put_contents($receiptPath,json_encode($next,JSON_THROW_ON_ERROR),LOCK_EX)===false) {
            throw new RuntimeException('Could not save invoice PDF receipts.');
        }
        echo "$accepted invoice PDFs accepted; $deferred PDFs deferred.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR,'Tally '.($preview?'preview':'synchronization').' failed ('.get_class($error)."). Check that the exact configured company is open, the local HTTP listener is enabled and the export reports are available.\n");
    exit(1);
}
