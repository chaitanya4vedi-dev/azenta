<?php
declare(strict_types=1);

const ACCOUNTING_MAPPING_FIELDS=['party_name','first_name','last_name','contact_company','contact_designation','city','state','postal_code','country','website','gstin','pan'];

function rawBusinessSheet(string $path,int $sheet=1): Generator {
    $prefix=file_get_contents($path,false,null,0,64);
    if ($prefix===false) fail('The export could not be read.');
    if (vcardHeader($prefix)) yield from vcardContactRows($path);
    elseif (str_starts_with($prefix,"PK\x03\x04")) yield from excelImportRows($path,$sheet);
    else yield from csvImportRows($path);
}

function vcardHeader(string $prefix): bool {
    return stripos(ltrim(str_replace("\xEF\xBB\xBF",'',$prefix)),'BEGIN:VCARD')===0;
}

function vcardLines(string $path): Generator {
    $stream=fopen($path,'rb');
    if (!$stream) fail('The contact file could not be read.');
    try {
        $previous=null;
        while (($line=fgets($stream))!==false) {
            $line=rtrim($line,"\r\n");
            if ($previous===null) $line=ltrim(str_replace("\xEF\xBB\xBF",'',$line));
            if ($previous!==null && ($line[0]??'')!=='' && str_contains(" \t",$line[0])) {
                $previous.=substr($line,1);
                continue;
            }
            if ($previous!==null) yield $previous;
            $previous=$line;
        }
        if ($previous!==null) yield $previous;
    } finally { fclose($stream); }
}

function vcardContactRows(string $path): Generator {
    yield ['External ID','Name','Phone','Email','Organization Name','Job Title','Notes'];
    $card=null;
    foreach (vcardLines($path) as $line) {
        if (strcasecmp(trim($line),'BEGIN:VCARD')===0) {
            $card=[];
            continue;
        }
        if ($card===null) continue;
        if (strcasecmp(trim($line),'END:VCARD')===0) {
            $name=$card['FN']??$card['ORG']??'';
            yield [$card['UID']??'',$name,$card['TEL']??'',$card['EMAIL']??'',$card['ORG']??'',$card['TITLE']??'',$card['NOTE']??''];
            $card=null;
            continue;
        }
        [$label,$value]=array_pad(explode(':',$line,2),2,'');
        [$name]=explode(';',strtoupper($label),2);
        $name=substr($name,strrpos('.'.$name,'.'));
        if (!in_array($name,['UID','FN','TEL','EMAIL','ORG','TITLE','NOTE'],true) || $value==='') continue;
        if (stripos($label,'ENCODING=QUOTED-PRINTABLE')!==false) $value=quoted_printable_decode($value);
        if ($name==='TEL') $value=preg_replace('/^tel:/i','',$value);
        if ($name==='EMAIL') $value=preg_replace('/^mailto:/i','',$value);
        if ($name==='ORG') $value=preg_replace('/(?<!\\\\);/',' · ',$value);
        $value=strtr($value,['\\n'=>"\n",'\\N'=>"\n",'\\,'=>',','\\;'=>';','\\\\'=>'\\']);
        if (!isset($card[$name]) || preg_match('/(?:;TYPE=|,)PREF(?:[;,]|$)|;PREF=1(?:;|$)/i',$label)) $card[$name]=$value;
    }
    if ($card!==null) fail('The contact export contains an incomplete vCard.');
}

function accountingExportIsXml(string $path): bool {
    $prefix=file_get_contents($path,false,null,0,64);
    if ($prefix===false) fail('The export could not be read.');
    return str_starts_with(ltrim(str_replace("\xEF\xBB\xBF",'',$prefix)),'<') || tallyUnicodeEncoding($prefix)!==null;
}

function accountingMapping(string $header,string $kind): string {
    $column=strtolower(trim(preg_replace('/[^a-z0-9]+/i','_',trim($header)),'_'));
    if (in_array($kind,['contact','customer','vendor'],true)) {
        $contactField=match($column) {
            'first_name','given_name'=>'first_name','last_name','family_name'=>'last_name',
            'organization_name','organization_1_name','organization','company'=>'contact_company',
            'organization_title','organization_1_title','job_title','designation'=>'contact_designation',
            'e_mail_1_value','email_1_value'=>'email','phone_1_value'=>'phone',
            default=>null,
        };
        if ($contactField!==null) return $contactField;
    }
    if (in_array($kind,['bill','auto'],true)) {
        if (in_array($column,['customer_name','vendor_name','party_name','party','account_name','customer','vendor','ledger_name','ledger','name_of_party','party_ledger','particulars','supplier_name'],true)) return 'party_name';
        if (in_array($column,['customer_id','vendor_id','ledger_id','contact_id'],true)) return 'party_id';
    }
    if ($kind==='combined' && in_array($column,['contact_type','party_type'],true)) return 'kind';
    return importHeader($header);
}

function inspectAccountingSheet(string $path,int $sheet,string $kind): array {
    $rows=rawBusinessSheet($path,$sheet);
    $header=[]; $samples=[];
    foreach ($rows as $row) {
        if (!array_filter($row,fn($v)=>trim((string)$v)!=='')) continue;
        if (!$header) {
            $recognized=count(array_filter($row,fn($v)=>in_array(accountingMapping((string)$v,$kind==='auto'?'contact':$kind),[...IMPORT_COLUMNS,...ACCOUNTING_MAPPING_FIELDS],true)));
            if ($recognized<2) continue;
            $header=$row;
            continue;
        }
        $samples[]=$row;
        if (count($samples)===3) break;
    }
    if (!$header || count($header)>100) fail('A header row could not be recognized. Include source column headings or use the template.');
    $normalized=array_map(fn($v)=>strtolower(trim(preg_replace('/[^a-z0-9]+/i','_',trim((string)$v)),'_')),$header);
    if ($kind==='auto') {
        $inferred=array_map('importHeader',$header);
        $kind=match(true) {
            in_array('kind',$inferred,true)=>'combined',
            in_array('balance',$inferred,true) || in_array('invoice_id',$normalized,true) || in_array('bill_id',$normalized,true)=>'bill',
            (bool)array_intersect($normalized,['contact_type','party_type'])=>'combined',
            (bool)array_intersect($normalized,['product_id','product_name','item_id','item_name','item','stock_item','sku','internal_reference'])=>'product',
            (bool)array_intersect($normalized,['vendor_id','vendor_name','supplier','supplier_name'])=>'vendor',
            (bool)array_intersect($normalized,['customer_id','customer_name','customer'])=>'customer',
            default=>'contact',
        };
    }
    $mapping=[]; $used=[];
    $priority=['id'=>10,'external_id'=>12,'guid'=>11,'invoice_id'=>9,'bill_id'=>9,'product_id'=>9,'item_id'=>9,'customer_id'=>9,'vendor_id'=>9,'contact_id'=>9];
    foreach ($header as $index=>$value) {
        $target=accountingMapping((string)$value,$kind);
        if (!in_array($target,[...IMPORT_COLUMNS,...ACCOUNTING_MAPPING_FIELDS],true)) $target='';
        if ($target!=='' && isset($used[$target])) {
            $other=$used[$target];
            if ($target==='external_id' && ($priority[$normalized[$index]]??0)>($priority[$normalized[$other]]??0)) $mapping[$other]='';
            else $target='';
        }
        if ($target!=='') $used[$target]=$index;
        $mapping[$index]=$target;
    }
    if ($kind==='bill' && !isset($used['name']) && isset($used['external_id'])) {
        foreach ($normalized as $index=>$name) {
            if (in_array($name,['reference_number','invoice_number','bill_number','invoice_no','bill_no','voucher_no'],true) && $index!==$used['external_id']) {
                $mapping[$index]='name'; break;
            }
        }
    }
    return [$kind,$header,$samples,$mapping];
}

function mappedAccountingRows(string $path,int $sheet,array $header,array $mapped,string $kind,string $currency,string $source,?string $direction): array {
    if (count($header)!==count($mapped)) fail('The column mapping is incomplete.');
    $allowed=[...IMPORT_COLUMNS,...ACCOUNTING_MAPPING_FIELDS];
    $active=array_values(array_filter($mapped,fn($v)=>$v!==''));
    if (count(array_unique($active))!==count($active) || array_diff($active,$allowed)) fail('Map each Azenta field to at most one source column.');
    $useTallyName=$source==='tally' && in_array($kind,array_keys(CATALOG_TYPES),true) && in_array('name',$active,true);
    $contactImport=isset(CONTACT_IMPORT_SOURCES[$source]) && in_array($kind,['contact','customer','vendor'],true);
    if (isset(CONTACT_IMPORT_SOURCES[$source]) && !$contactImport && ($kind!=='product' || $source!=='spreadsheet')) {
        fail('Choose Customer, Vendor or Contact for contact exports. Spreadsheets can also contain products.');
    }
    if (!in_array('external_id',$active,true) && !$useTallyName && !$contactImport) fail('Map a stable ID, SKU or invoice reference to External ID.');
    if ($kind==='combined' && !in_array('kind',$active,true)) fail('Map a record type for combined exports.');
    $found=false; $result=[]; $currentParty='';
    foreach (rawBusinessSheet($path,$sheet) as $values) {
        if (!$found) {
            $found=$values===$header;
            continue;
        }
        if (!array_filter($values,fn($v)=>trim((string)$v)!=='')) continue;
        if (count($values)>count($mapped) || count($result)>=IMPORT_LIMIT) fail('Check the number of columns or split the export into smaller files.');
        $record=[];
        foreach ($mapped as $index=>$target) {
            $original=trim((string)$header[$index]);
            $record[$target?:'source_'.$index.'_'.$original]=$values[$index]??'';
        }
        if ($kind!=='combined') $record['kind']=$kind;
        if ($useTallyName && empty($record['external_id'])) $record['external_id']=$record['name']??'';
        if ($contactImport) {
            $record['name']=trim((string)($record['name']??''))?:trim(($record['first_name']??'').' '.($record['last_name']??''));
            if ($record['name']==='') $record['name']=$record['contact_company']??'';
            if (trim((string)($record['external_id']??''))==='') {
                $email=strtolower(trim((string)($record['email']??'')));
                $phone=preg_replace('/\D/','',(string)($record['phone']??''));
                if (strlen($phone)===10) $phone='91'.$phone;
                $identity=filter_var($email,FILTER_VALIDATE_EMAIL)?'email:'.$email
                    :(strlen($phone)>=7 && strlen($phone)<=15?'phone:'.$phone:'');
                if ($identity==='') fail('For each contact, include an external ID, valid email address or phone number.');
                $record['external_id']='contact-'.hash('sha256',$identity);
            }
        }
        $record['kind']=match(strtolower(trim((string)($record['kind']??'')))) {
            'customers','customer','debtor'=>'customer','vendors','vendor','creditor','supplier'=>'vendor',
            'contacts','contact','person'=>'contact','items','item','products','product','stock item'=>'product',
            'bill','invoice','bills','invoices','outstanding','receivable','payable'=>'bill',default=>$record['kind']??'',
        };
        if ($record['kind']==='bill') {
            if ($source==='tally' && trim((string)($record['external_id']??''))==='') {
                $heading=trim((string)($record['party_name']??''));
                if (preg_match('/^(grand total|total|sub total)$/iD',$heading)) continue;
                if ($heading!=='' && ($record['due']??'')==='') { $currentParty=$heading; continue; }
            }
            if ($source==='tally' && empty($record['party_id']) && empty($record['party_name']) && $currentParty!=='') $record['party_name']=$currentParty;
            $record['party_kind']=($record['party_kind']??'')?:($direction??'');
            $record['currency']=($record['currency']??'')?:$currency;
            $record['name']=($record['name']??'')?:($record['external_id']??'');
            $record['party_id']=($record['party_id']??'')?:($record['party_name']??'');
            if (empty($record['party_kind']) && isset($record['party_name'])) {
                $record['party_kind']='customer';
                foreach ($mapped as $index=>$target) {
                    if ($target==='party_name' && preg_match('/vendor|supplier|payable/i',(string)$header[$index])) $record['party_kind']='vendor';
                }
            }
        }
        $result[]=$record;
    }
    return $result;
}

function stageAccountingImport(int $company): void {
    $file=$_FILES['import']??[];
    if (($file['error']??null)!==UPLOAD_ERR_OK || $file['size']<1 || $file['size']>8*1024*1024) fail('Choose an export up to 8 MB.');
    $source=choice('source',array_keys(BUSINESS_SOURCES));
    $kind=choice('kind',['auto','combined',...array_keys(CATALOG_TYPES),'bill']);
    $prefix=file_get_contents($file['tmp_name'],false,null,0,64);
    if ($prefix!==false && vcardHeader($prefix) && (!isset(CONTACT_IMPORT_SOURCES[$source]) || !in_array($kind,['auto','contact','customer','vendor'],true))) {
        fail('Choose a contact source and record type for a vCard export.');
    }
    $sheet=number('sheet');
    if ($sheet>20) fail('Choose a sheet number from 1 to 20.');
    $currency=businessCurrency(field('currency',3));
    $direction=isset($_POST['bill_direction'])?choice('bill_direction',['auto','customer','vendor']):'auto';
    $direction=$direction==='auto'?null:$direction;
    $xml=$source==='tally' && accountingExportIsXml($file['tmp_name']);
    if ($xml) readBusinessExport($file['tmp_name'],$kind==='auto'?'combined':$kind,$source,$currency,$direction);
    else inspectAccountingSheet($file['tmp_name'],$sheet,$kind);
    clearAccountingPreview();
    $token=bin2hex(random_bytes(24));
    if (!move_uploaded_file($file['tmp_name'],folder().'/import-'.$token)) fail('Import storage is unavailable.');
    $_SESSION['business_import_preview']=['token'=>$token,'company'=>$company,'direction'=>$direction,'source'=>$source,'kind'=>$kind,'sheet'=>$sheet,'currency'=>$currency,'xml'=>$xml,'created'=>time()];
}

function clearAccountingPreview(): void {
    $preview=$_SESSION['business_import_preview']??null;
    if ($preview && preg_match('/^[a-f0-9]{48}$/D',$preview['token'])) {
        $path=folder().'/import-'.$preview['token'];
        if (is_file($path)) unlink($path);
    }
    unset($_SESSION['business_import_preview']);
}

function accountingPreview(): ?array {
    $preview=$_SESSION['business_import_preview']??null;
    if (!$preview) return null;
    $preview['path']=folder().'/import-'.$preview['token'];
    if ($preview['created']<time()-3600 || !is_file($preview['path'])) { clearAccountingPreview(); return null; }
    return $preview;
}

function commitAccountingPreview(int $org,int $actor,int $company): int {
    $preview=accountingPreview();
    if (!$preview || (int)($preview['company']??0)!==$company || !hash_equals($preview['token'],field('preview',48))) fail('Upload the accounting export again.');
    $kind=choice('kind',['combined',...array_keys(CATALOG_TYPES),'bill']);
    if ($preview['xml']) $records=readBusinessExport($preview['path'],$kind,$preview['source'],$preview['currency'],$preview['direction']??null);
    else {
        [, $header]=inspectAccountingSheet($preview['path'],$preview['sheet'],$kind);
        $mapping=$_POST['mapping']??[];
        if (!is_array($mapping) || array_filter($mapping,fn($v)=>!is_string($v))) fail('Check the import mapping.');
        $records=mappedAccountingRows($preview['path'],$preview['sheet'],$header,array_values($mapping),$kind,$preview['currency'],$preview['source'],$preview['direction']??null);
    }
    $count=importBusinessRows($org,$actor,$preview['source'],$records,false,null,$company);
    clearAccountingPreview();
    return $count;
}
