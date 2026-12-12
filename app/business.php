<?php
declare(strict_types=1);

const CONTACT_IMPORT_SOURCES=['spreadsheet'=>'Spreadsheet','phonebook'=>'Phone contacts','google'=>'Google Contacts'];
const BUSINESS_SOURCES=['tally'=>'Tally','odoo'=>'Odoo','zoho'=>'Zoho Books','manual'=>'Manual']+CONTACT_IMPORT_SOURCES;
const CATALOG_TYPES=['customer'=>'Customer','vendor'=>'Vendor','product'=>'Product','contact'=>'Contact'];
const BUSINESS_CURRENCIES=['INR','USD','EUR','GBP','AED','SGD','CAD','AUD'];
const BUSINESS_CONTACT_CHANNELS=['call'=>'Call','whatsapp'=>'WhatsApp'];
const BUSINESS_CONTACT_OUTCOMES=['Reached','No answer','Left voicemail','Message sent','Reply received','Other'];
const BUSINESS_REMARK_METHODS=['Phone','WhatsApp','Email','Message','Meeting','Other'];
const COLLECTION_OUTCOMES=['No answer','Reached','Payment promised','Disputed','Payment reported','Invoice copy requested','Invoice copy sent','Awaiting approval','Callback requested','Other'];

function businessLead(array $u): bool {
    return $u['role']!=='Employee';
}

function businessCanReview(array $u): bool {
    return ($u['staff_company']??null)!==null && !empty($u['company_review']);
}

function businessCanBrowseCatalog(array $u): bool {
    return businessLead($u) || ($u['staff_company']??null)!==null;
}

function businessCanWork(array $u,array $job): bool {
    return businessLead($u) || !businessCanReview($u)
        || (bool)one('SELECT member FROM business_assignees WHERE job=? AND member=?',[$job['id'],$u['id']]);
}

function businessCanIssue(array $u,array $job): bool {
    return businessLead($u) || ((bool)$job['assignees_can_issue'] && businessCanWork($u,$job));
}

function businessWritable(array $u): bool {
    return $u['expires']>=indiaToday();
}

function businessMoney(string $value,bool $zero=false): int {
    if (!preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D',trim($value),$parts)) fail('Enter an amount with up to two decimal places.');
    $amount=(int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
    if (!$zero && !$amount) fail('Enter a positive amount.');
    return $amount;
}

function businessAmount(int $minor): string {
    return number_format(intdiv($minor,100),0,'.',',').'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT);
}

function businessCurrency(string $currency): string {
    $currency=strtoupper($currency);
    if (!in_array($currency,BUSINESS_CURRENCIES,true)) fail('Currency is missing or unsupported.');
    return $currency;
}

function businessScope(array $u,bool $writing=false): array {
    $staffCompany=$u['staff_company']??null;
    $sql=$staffCompany===null?'':' AND j.company=?';
    $args=$staffCompany===null?[]:[$staffCompany];
    if (businessLead($u) || (!$writing && businessCanReview($u))) return [$sql,$args];
    return [$sql.' AND EXISTS(SELECT 1 FROM business_assignees a WHERE a.job=j.id AND a.member=?)',[...$args,$u['id']]];
}

function businessJob(array $u,int $id,string $kind,bool $lock=false): array {
    [$scope,$params]=businessScope($u,$lock);
    $job=one("SELECT j.* FROM business_jobs j WHERE j.org=? AND j.id=? AND j.kind=?$scope".($lock?' FOR UPDATE':''),[$u['org'],$id,$kind,...$params]);
    if (!$job) fail('Record unavailable.');
    return $job;
}

function attachInvoiceFile(array $u): never {
    $jobId=number('job');
    $job=businessJob($u,$jobId,'bill',false);
    allow(businessLead($u) && businessWritable($u));
    $file=workspaceFileUpload($_FILES['invoice_file']??[]);
    if (strtolower(pathinfo($file['filename'],PATHINFO_EXTENSION))!=='pdf') fail('Choose an invoice PDF.');
    $pdf=file_get_contents($file['temporary']);
    if (!is_string($pdf)) fail('Invoice PDF could not be read.');
    $tallyOriginal=$job['source']==='tally' && ($_POST['tally_original']??null)==='1';
    storeInvoicePdf((int)$u['org'],fn()=>businessJob($u,$jobId,'bill',true),(int)$u['id'],$file['filename'],$pdf,tallyOriginal:$tallyOriginal);
    register_shutdown_function('dispatchAfterResponse',(int)$u['org']);
    notice('Invoice PDF available to the collections team.');
    jump('bill',$jobId,'invoice-documents');
}

function storeInvoicePdf(int $org,callable $findJob,?int $author,string $filename,string $pdf,?string $snapshot=null,bool $tallyOriginal=false,bool $onlyIfMissing=false): int {
    if (!str_starts_with($pdf,'%PDF-')) fail('Choose a valid invoice PDF.');
    $sha=hash('sha256',$pdf);
    $savedPath=null;
    try {
        return txn(function() use($org,$findJob,$author,$filename,$pdf,$sha,$snapshot,$tallyOriginal,$onlyIfMissing,&$savedPath): int {
            $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
            if (!$workspace || !businessWritable($workspace)) fail('The workspace is read-only.');
            $job=$findJob();
            if ($onlyIfMissing) {
                $existing=one('SELECT id FROM invoice_files WHERE job=? LIMIT 1',[$job['id']]);
                if ($existing) return (int)$existing['id'];
            }
            if ($snapshot!==null) {
                $existing=one('SELECT id FROM invoice_files WHERE job=? AND generated_snapshot=?',[$job['id'],$snapshot]);
                if ($existing) return (int)$existing['id'];
            }
            $existing=one('SELECT id,author,tally_original,generated_snapshot FROM invoice_files WHERE job=? AND sha256=?',[$job['id'],$sha]);
            if ($existing) {
                if ($tallyOriginal && $existing['author']!==null && !$existing['tally_original'] && $existing['generated_snapshot']===null) {
                    query('UPDATE invoice_files SET tally_original=1 WHERE id=?',[$existing['id']]);
                    businessEvent($job,$author,'Invoice marked as an original Tally export',$filename);
                }
                return (int)$existing['id'];
            }
            $key=bin2hex(random_bytes(24));
            $savedPath=folder().'/invoice-'.$key;
            if (file_put_contents($savedPath,$pdf,LOCK_EX)!==strlen($pdf)) fail('Invoice document storage is unavailable.');
            query('INSERT INTO invoice_files(job,author,filename,storage_key,bytes,sha256,generated_snapshot,tally_original,created) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
                [$job['id'],$author,$filename,$key,strlen($pdf),$sha,$snapshot,(int)$tallyOriginal]);
            $id=(int)db()->lastInsertId();
            businessEvent($job,$author,$snapshot===null?'Invoice PDF attached':'Invoice copy generated',$filename,notify:!$onlyIfMissing);
            return $id;
        });
    } catch (Throwable $error) {
        if ($savedPath!==null && is_file($savedPath)) @unlink($savedPath);
        throw $error;
    }
}

function invoiceShareAction(array $u,bool $revoke): never {
    $id=number('invoice_file_id');
    $token=$revoke?null:bin2hex(random_bytes(32));
    $jobId=txn(function() use($u,$id,$token) {
        one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$u['org']]);
        $file=one('SELECT f.job,f.filename FROM invoice_files f JOIN business_jobs j ON j.id=f.job WHERE f.id=? AND j.org=?',[$id,$u['org']]);
        if (!$file) fail('Invoice document unavailable.');
        $job=businessJob($u,(int)$file['job'],'bill',true);
        $existing=one('SELECT token_hash FROM invoice_file_shares WHERE file=?',[$id]);
        businessExpected('share_revision',(string)($existing['token_hash']??''));
        if ($token===null) {
            query('DELETE FROM invoice_file_shares WHERE file=?',[$id]);
            businessEvent($job,(int)$u['id'],'Invoice link revoked',$file['filename']);
        } else {
            query('INSERT INTO invoice_file_shares(file,token_hash,expires) VALUES(?,?,UTC_TIMESTAMP()+INTERVAL 1 DAY)
                ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires=VALUES(expires)',[$id,hash('sha256',$token)]);
            businessEvent($job,(int)$u['id'],'Invoice sharing link prepared',$file['filename']);
        }
        return (int)$job['id'];
    });
    if ($token===null) unset($_SESSION['invoice_shares'][$id]);
    else $_SESSION['invoice_shares'][$id]=$token;
    notice($revoke?'Customer link revoked.':'24-hour customer link created.');
    register_shutdown_function('dispatchAfterResponse',(int)$u['org']);
    jump('bill',$jobId,'invoice-document-'.$id);
}

function sharedInvoiceFile(): never {
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    $token=$_GET['key']??null;
    $file=is_string($token) && preg_match('/^[a-f0-9]{64}$/D',$token)
        ?one('SELECT f.filename,f.storage_key,f.bytes FROM invoice_file_shares s JOIN invoice_files f ON f.id=s.file
            WHERE s.token_hash=? AND s.expires>UTC_TIMESTAMP()',[hash('sha256',$token)]):null;
    if (!$file) { http_response_code(404); exit; }
    workspaceFileDownload($file,'invoice-','application/pdf');
}

function invoiceFileDownload(?array $u,int $id): never {
    if (!$u) { http_response_code(404); exit; }
    [$scope,$args]=businessScope($u);
    $file=one("SELECT f.filename,f.storage_key,f.bytes FROM invoice_files f JOIN business_jobs j ON j.id=f.job
        WHERE f.id=? AND j.org=? AND j.kind='bill'$scope",[$id,$u['org'],...$args]);
    if (!$file) { http_response_code(404); exit; }
    workspaceFileDownload($file,'invoice-','application/pdf',($_GET['preview']??'')==='1');
}

function businessWorkspaceRevision(int $org): int {
    return (int)one('SELECT business_revision FROM organizations WHERE id=?',[$org])['business_revision'];
}

function advanceBusinessWorkspace(int $org): void {
    query('UPDATE organizations SET business_revision=business_revision+1 WHERE id=?',[$org]);
}

function businessExpected(string $field,string $current): void {
    if (!hash_equals($current,(string)($_POST[$field]??''))) {
        fail('This record changed since you opened it. Refresh the page and review the latest values before saving.');
    }
}

function assignmentRevision(array $ids,bool $canIssue=false): string {
    $ids=array_map('intval',$ids);
    sort($ids,SORT_NUMERIC);
    return hash('sha256',implode(',',$ids).($canIssue?'|issue':''));
}

function paymentCommitmentRevision(array $job): string {
    return hash('sha256',$job['state'].'|'.($job['promised']??''));
}

function businessOfferRevision(int $job): int {
    return (int)one('SELECT COALESCE(MAX(id),0) AS revision FROM business_offers WHERE job=?',[$job])['revision'];
}

function businessRevisionResponse(?array $u,int $id): never {
    header('Content-Type: application/json');
    if (!$u) { http_response_code(401); echo '{}'; exit; }
    $kind=(string)($_GET['kind']??'');
    session_write_close();
    if ($id>0 && in_array($kind,['bill','quote'],true)) {
        businessJob($u,$id,$kind);
        $revision=businessWorkspaceRevision((int)$u['org']);
    } elseif ($kind==='catalog_item' && $id>0) {
        allow(businessCanBrowseCatalog($u));
        $company=isset($u['staff_company'])?(int)$u['staff_company']:null;
        businessCatalogItem((int)$u['org'],$id,array_keys(CATALOG_TYPES),$company);
        $revision=businessWorkspaceRevision((int)$u['org']);
    } elseif ($id===0 && in_array($kind,['bills','quotes','catalog','imports'],true)) {
        if ($kind==='catalog') allow(businessCanBrowseCatalog($u));
        if ($kind==='imports') allow($u['role']==='Admin');
        $revision=businessWorkspaceRevision((int)$u['org']);
    } else fail('Unknown record type.');
    echo json_encode(['revision'=>$revision],JSON_THROW_ON_ERROR);
    exit;
}

function businessCatalogItem(int $org,int $id,array $types,?int $company=null): array {
    $item=one('SELECT * FROM business_catalog WHERE org=? AND id=?',[$org,$id]);
    if (!$item || ($company!==null && (int)$item['company']!==$company) || !in_array($item['kind'],$types,true)) fail('Choose a valid catalog entry.');
    return $item;
}

function catalogRevision(array $record): string {
    return hash('sha256',json_encode([$record['name'],$record['phone'],$record['email'],$record['details'],$record['attributes'],$record['overrides']],JSON_THROW_ON_ERROR));
}

function catalogExtraFields(string $kind): array {
    return $kind==='product'
        ? ['sku'=>'SKU','alias'=>'Alternate name','category'=>'Category','group'=>'Product group','unit'=>'Unit',
            'additional_units'=>'Additional units','hsn'=>'HSN','closing_balance'=>'Stock balance','opening_balance'=>'Opening stock','standard_selling_rate'=>'Standard selling rate','standard_cost_rate'=>'Standard cost rate','opening_rate'=>'Opening rate','opening_value'=>'Opening value','closing_value'=>'Closing value','closing_rate'=>'Closing rate','gst_applicable'=>'GST applicable','gst_type_of_supply'=>'GST supply type','gst_taxability'=>'GST taxability','gst_supply_classification'=>'GST classification','costing_method'=>'Costing method','valuation_method'=>'Valuation method']
        : ['contact_company'=>'Company','contact_person'=>'Contact person','contact_designation'=>'Designation','mailing_name'=>'Mailing name','gstin'=>'GSTIN','pan'=>'PAN','parent'=>'Ledger group',
            'city'=>'City','state'=>'State','postal_code'=>'Postal code','country'=>'Country','website'=>'Website',
            'gst_registration_type'=>'GST registration type','mobile'=>'Mobile','landline'=>'Landline','fax'=>'Fax','credit_period'=>'Credit period','credit_limit'=>'Credit limit','bill_wise'=>'Bill-wise accounting','opening_balance'=>'Opening balance','closing_balance'=>'Closing balance','ledger_currency'=>'Ledger currency','company_registration'=>'Company registration (CIN)'];
}

function catalogInput(string $kind): array {
    $values=['name'=>field('name',180)];
    $limits=['phone'=>60,'email'=>254,'details'=>4000]+array_fill_keys(array_keys(catalogExtraFields($kind)),160);
    foreach ($limits as $key=>$limit) if (array_key_exists($key,$_POST)) $values[$key]=field($key,$limit,true);
    foreach ($values as $key=>$value) if (preg_match('//u',$value)!==1) fail('Check the text in the '.str_replace('_',' ',$key).' field.');
    if (!empty($values['email']) && !filter_var($values['email'],FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address.');
    return $values;
}

function businessRecipients(int $org,int $job): array {
    return array_column(rows("SELECT u.id FROM users u JOIN business_jobs j ON j.org=u.org AND j.id=?
        WHERE u.org=? AND u.enabled=1 AND (u.staff_company IS NULL OR u.staff_company=j.company)
        AND (u.role<>'Employee' OR (u.staff_company=j.company AND u.company_review=1)
             OR EXISTS(SELECT 1 FROM business_assignees a WHERE a.job=j.id AND a.member=u.id)) ORDER BY u.id",[$job,$org]),'id');
}

function businessEvent(array $job,?int $actor,string $event,string $notes='',?string $promise=null,bool $notify=true,array $metadata=[]): void {
    query('INSERT INTO business_events(job,author,event,details,happened,promised,metadata) VALUES(?,?,?,?,UTC_TIMESTAMP(),?,?)',
        [$job['id'],$actor,$event,$notes,$promise,$metadata?json_encode($metadata,JSON_THROW_ON_ERROR):null]);
    if (!$notify) return; // Accounting batch imports publish one workspace alert after all rows are applied.
    advanceBusinessWorkspace((int)$job['org']);
    $bill=$job['kind']==='bill';
    $destination=isset($metadata['quotation'])?'/?p=quote_document&id='.$metadata['quotation']:'/?p='.($bill?'bill':'quote').'&id='.$job['id'];
    addAlerts(businessRecipients((int)$job['org'],(int)$job['id']),$bill?'collections':'quotations',$event,$destination,businessCompany((int)$job['org'],(int)($job['company']??0))['name'].' · '.$job['title']);
}

function businessAssignees(array $u,int $company): array {
    $submitted=$_POST['assignees']??[];
    if (!is_array($submitted) || count($submitted)>250) fail('Check the assignments.');
    $available=array_column(rows('SELECT id FROM users WHERE org=? AND enabled=1 AND (staff_company IS NULL OR staff_company=?)',[$u['org'],$company]),'id');
    $ids=[];
    foreach ($submitted as $id) {
        if (!is_string($id) || !ctype_digit($id) || !in_array((int)$id,array_map('intval',$available),true)) fail('Choose active workspace members.');
        $ids[]=(int)$id;
    }
    return array_unique($ids);
}

function saveBusinessAssignees(int $job,array $ids): void {
    query('DELETE FROM business_assignees WHERE job=?',[$job]);
    foreach ($ids as $id) query('INSERT INTO business_assignees(job,member) VALUES(?,?)',[$job,$id]);
}

function businessPromise(): ?string {
    $value=field('promised',16,true);
    if ($value==='') return null;
    $zone=isset($_POST['timezone'])?choice('timezone',['Asia/Kolkata','UTC']):'Asia/Kolkata';
    return localInputTime($value,$zone);
}

function businessRemarkMetadata(string $method,string $outcome): array {
    $time=field('contact_at',16,true);
    $when=$time===''?gmdate('Y-m-d H:i:s'):localInputTime($time,'Asia/Kolkata');
    if ($when>gmdate('Y-m-d H:i:s',time()+300)) fail('Enter the date and time the contact took place.');
    $next=field('next_contact_at',16,true);
    $next=$next===''?null:localInputTime($next,'Asia/Kolkata');
    if ($next && $next<$when) fail('The next follow-up must be after the recorded contact.');
    return ['method'=>$method,'outcome'=>$outcome,'contact_at'=>$when,'contact_person'=>field('contact_person',120,true),'next_contact_at'=>$next];
}

function latestCollectionUpdate(int $job): ?array {
    $event=one("SELECT e.id,e.happened,e.metadata,u.name AS author_name FROM business_events e LEFT JOIN users u ON u.id=e.author
        WHERE e.job=? AND e.event IN ('Collection follow-up','Payment promised','Contact remark recorded') ORDER BY e.id DESC LIMIT 1",[$job]);
    if (!$event) return null;
    $metadata=json_decode($event['metadata']??'{}',true,512,JSON_THROW_ON_ERROR);
    return ['id'=>(int)$event['id'],'recorded'=>$event['happened'],'author'=>$event['author_name']??'Former member',
        'outcome'=>$metadata['outcome']??'Follow-up recorded','method'=>$metadata['method']??'',
        'contact_at'=>$metadata['contact_at']??$event['happened'],'next_contact_at'=>$metadata['next_contact_at']??null];
}

function collectionFollowupDueCondition(): string {
    return " AND j.balance>0 AND j.state NOT IN ('Paid','Balance unknown')
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.attributes,'$.tally_outstanding_unconfirmed')),'false')<>'true'
        AND (SELECT IF(JSON_TYPE(JSON_EXTRACT(e.metadata,'$.next_contact_at'))='STRING',
            JSON_UNQUOTE(JSON_EXTRACT(e.metadata,'$.next_contact_at')),NULL)
            FROM business_events e WHERE e.job=j.id AND e.event IN ('Collection follow-up','Payment promised','Contact remark recorded')
            ORDER BY e.id DESC LIMIT 1)<=UTC_TIMESTAMP()";
}

function remindCollectionFollowups(): void {
    $candidates=rows("SELECT j.id,j.org FROM business_jobs j JOIN business_events e ON e.id=(
        SELECT e2.id FROM business_events e2 WHERE e2.job=j.id AND e2.event IN ('Collection follow-up','Payment promised','Contact remark recorded') ORDER BY e2.id DESC LIMIT 1)
        WHERE j.kind='bill' AND j.balance>0 AND j.state NOT IN ('Paid','Balance unknown')
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.attributes,'$.tally_outstanding_unconfirmed')),'false')<>'true'
        AND JSON_TYPE(JSON_EXTRACT(e.metadata,'$.next_contact_at'))='STRING'
        AND JSON_UNQUOTE(JSON_EXTRACT(e.metadata,'$.next_contact_at'))<=UTC_TIMESTAMP()
        AND NOT EXISTS(SELECT 1 FROM business_reminders r WHERE r.job=j.id AND r.reminder='Follow-up due'
            AND r.target=JSON_UNQUOTE(JSON_EXTRACT(e.metadata,'$.next_contact_at')))
        ORDER BY j.id LIMIT 100");
    foreach ($candidates as $candidate) txn(function() use($candidate) {
        one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$candidate['org']]);
        $job=one('SELECT * FROM business_jobs WHERE id=? FOR UPDATE',[$candidate['id']]);
        if (!$job || !$job['balance'] || in_array($job['state'],['Paid','Balance unknown'],true)) return;
        $attributes=json_decode($job['attributes'],true,512,JSON_THROW_ON_ERROR);
        if (!empty($attributes['tally_outstanding_unconfirmed'])) return;
        $latest=latestCollectionUpdate((int)$job['id']);
        $target=$latest['next_contact_at']??null;
        if (!is_string($target) || $target>gmdate('Y-m-d H:i:s')) return;
        if (query("INSERT IGNORE INTO business_reminders(job,reminder,target) VALUES(?,'Follow-up due',?)",[$job['id'],$target])->rowCount()) {
            businessEvent($job,null,'Follow-up due','Scheduled contact is due.');
        }
    });
}

function businessRemarkRequest(): ?string {
    $request=field('request_id',32,true);
    if ($request!=='' && !preg_match('/\A[0-9a-f]{32}\z/',$request)) fail('Open the form again before saving.');
    return $request?:null;
}

function businessRemarkSaved(int $job,int $actor,?string $request): bool {
    return $request!==null && (bool)one("SELECT id FROM business_events WHERE job=? AND author=?
        AND JSON_UNQUOTE(JSON_EXTRACT(metadata,'$.request'))=? LIMIT 1",[$job,$actor,$request]);
}

function assignBillBatch(array $u,int $company): never {
    allow(businessLead($u));
    $submitted=$_POST['bills']??[];
    if (!is_array($submitted) || !$submitted || count($submitted)>100) fail('Select up to 100 outstanding invoices.');
    $ids=[];
    foreach ($submitted as $value) {
        $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        if (!$id) fail('Choose valid outstanding invoices.');
        $ids[$id]=$id;
    }
    sort($ids);
    $org=(int)$u['org'];
    $count=txn(function() use($u,$org,$company,$ids) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        $member=one('SELECT role,enabled,staff_company FROM users WHERE id=? AND org=?',[$u['id'],$org]);
        allow($workspace && businessWritable($workspace) && $member && $member['enabled']);
        $u=array_replace($u,$member);
        allow(businessLead($u) && requestedCompany($u,$company)===$company);
        $members=businessAssignees($u,$company);
        if (!$members) fail('Choose at least one member.');
        $recipients=[]; $changed=0;
        foreach ($ids as $id) {
            $job=businessJob($u,$id,'bill',true);
            allow((int)$job['company']===$company && (int)$job['balance']>0 && !in_array($job['state'],['Paid','Balance unknown'],true));
            $existing=array_column(rows('SELECT member FROM business_assignees WHERE job=?',[$id]),'member');
            $added=array_diff($members,$existing);
            if (!$added) continue;
            foreach ($added as $assignee) query('INSERT INTO business_assignees(job,member) VALUES(?,?)',[$id,$assignee]);
            businessEvent($job,(int)$u['id'],'Collections team updated',count($added).' teammate(s) added.',notify:false);
            $recipients=[...$recipients,...businessRecipients($org,$id)];
            $changed++;
        }
        if ($changed) {
            advanceBusinessWorkspace($org);
            addAlerts($recipients,'collections','Collections assignments updated','/?p=bills&company='.$company,
                businessCompany($org,$company)['name'].' · '.$changed.' invoice(s) assigned');
        }
        return $changed;
    });
    if ($count) register_shutdown_function('dispatchAfterResponse',$org);
    notice($count?$count.' invoice(s) updated.':'The selected members were already assigned.');
    companyJump('bills',$company);
}

function businessContactAction(array $u,bool $automatic): never {
    $id=number('job');
    $kind=choice('kind',['bill','quote']);
    $vendor=number('vendor',0);
    $quotation=isset($_POST['quotation'])?number('quotation',0):0;
    $channel=choice('channel',array_keys(BUSINESS_CONTACT_CHANNELS));
    $request=field('request_id',32);
    if (!preg_match('/\A[0-9a-f]{32}\z/',$request)) fail('Invalid contact activity reference.');
    $outcome=$automatic?null:choice('outcome',BUSINESS_CONTACT_OUTCOMES);
    $notes=$automatic?'':field('details',2000,true);
    if (preg_match('//u',$notes)!==1) fail('Check the follow-up notes.');
    $metadata=$automatic?[]:businessRemarkMetadata(BUSINESS_CONTACT_CHANNELS[$channel],$outcome);
    txn(function() use($u,$id,$kind,$vendor,$quotation,$channel,$request,$outcome,$notes,$automatic,$metadata) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$u['org']]);
        allow($workspace && businessWritable($workspace));
        $member=one('SELECT role,enabled,staff_company,company_review FROM users WHERE org=? AND id=?',[$u['org'],$u['id']]);
        allow($member && $member['enabled']);
        $u=array_replace($u,$member);
        $job=businessJob($u,$id,$kind,true);
        $party=$job['party'];
        $contactName=null;
        if ($vendor) {
            allow($kind==='quote');
            $selected=businessCatalogItem((int)$u['org'],$vendor,['vendor'],(int)$job['company']);
            $party=$selected['id'];
            $contactName=$selected['name'];
        }
        if ($quotation) {
            allow($automatic && $kind==='quote' && !$vendor && $channel==='whatsapp');
            $document=businessQuoteRecord($u,$quotation);
            $snapshot=json_decode($document['snapshot'],true,512,JSON_THROW_ON_ERROR);
            allow((int)$document['job']===$id && whatsappNumber(contactPhone($snapshot['customer_phone']??''))!=='');
            $contactName=$snapshot['customer'];
            $party=null;
        } elseif ($automatic) {
            allow((bool)$party);
            $contact=businessCatalogItem((int)$u['org'],(int)$party,['customer','vendor','contact'],(int)$job['company']);
            allow(isset(businessContactRoutes($contact)[BUSINESS_CONTACT_CHANNELS[$channel]]));
        }
        $added=query('INSERT INTO business_contact_activity(job,contact,author,channel,outcome,contact_name,notes,request_id,happened)
            VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=id',
            [$id,$party,$u['id'],$channel,$outcome,$contactName,$notes,$request])->rowCount();
        if ($added && $automatic) advanceBusinessWorkspace((int)$u['org']);
        elseif ($added) businessEvent($job,(int)$u['id'],'Contact remark recorded',$notes,metadata:$metadata+['company_contact'=>$contactName]);
    });
    if ($automatic) { http_response_code(204); exit; }
    register_shutdown_function('dispatchAfterResponse',(int)$u['org']);
    notice('Contact follow-up saved.'); jump($kind,$id);
}

function businessAction(array $u,string $op): never {
    if (in_array($op,['business_contact_tap','business_contact_log'],true)) businessContactAction($u,$op==='business_contact_tap');
    if (in_array($op,['business_catalog','business_import','business_brand','business_create','business_assign','business_status'],true)) allow(businessLead($u));
    $org=(int)$u['org'];
    $actor=(int)$u['id'];
    $company=requestedCompany($u,$_POST['company_id']??0);
    if ($op==='business_assign_bills') assignBillBatch($u,$company);
    if ($op==='business_direct_quote') issueDirectQuotation($u,$company);
    if (in_array($op,['business_company_create','business_tally_key','business_tally_revoke'],true)) manageCompany($u,$op,$company);
    if ($op==='business_catalog') {
        $kind=choice('kind',array_keys(CATALOG_TYPES));
        $id=number('record',0);
        if ($id) $company=(int)businessCatalogItem($org,$id,[$kind],isset($_POST['company_id']) || ($u['staff_company']??null)!==null?$company:null)['company'];
        $values=catalogInput($kind);
        txn(function() use($org,$company,$kind,$id,$values) {
            one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$org]);
            $columns=['name'=>'','phone'=>'','email'=>'','details'=>''];
            $attributes=array_diff_key($values,$columns);
            if ($id) {
                $record=one('SELECT * FROM business_catalog WHERE org=? AND company=? AND id=? AND kind=? FOR UPDATE',[$org,$company,$id,$kind]);
                allow((bool)$record);
                businessExpected('catalog_revision',catalogRevision($record));
                $sourceDetails=json_decode($record['attributes'],true,512,JSON_THROW_ON_ERROR);
                $overrides=json_decode($record['overrides']??'{}',true,512,JSON_THROW_ON_ERROR);
                $existing=array_intersect_key($record,$columns)+$sourceDetails;
                foreach ($values as $key=>$value) {
                    if ($record['source']!=='manual' && (string)($existing[$key]??'')!==$value) $overrides[$key]=$value;
                }
                $fields=array_values(array_replace($columns,array_intersect_key($record,$columns),array_intersect_key($values,$columns)));
                query('UPDATE business_catalog SET name=?,phone=?,email=?,details=?,attributes=?,overrides=?,updated=UTC_TIMESTAMP() WHERE org=? AND id=?',
                    [...$fields,json_encode((object)array_replace($sourceDetails,$attributes),JSON_THROW_ON_ERROR),$overrides?json_encode($overrides,JSON_THROW_ON_ERROR):null,$org,$id]);
            } else {
                $fields=array_values(array_replace($columns,array_intersect_key($values,$columns)));
                query("INSERT INTO business_catalog(org,company,kind,source,external_id,name,phone,email,details,attributes,updated) VALUES(?,?,?,'manual',?,?,?,?,?,?,UTC_TIMESTAMP())",
                    [$org,$company,$kind,bin2hex(random_bytes(12)),...$fields,json_encode((object)$attributes,JSON_THROW_ON_ERROR)]);
            }
            advanceBusinessWorkspace($org);
        });
        notice('Catalog entry saved.');
        companyJump($id?'catalog_item':'catalog',$company,$id);
    }
    if (in_array($op,['business_import','business_import_commit','business_import_cancel'],true)) {
        allow($u['role']==='Admin');
        if ($op==='business_import') stageAccountingImport($company);
        elseif ($op==='business_import_cancel') clearAccountingPreview();
        else {
            $count=commitAccountingPreview($org,$actor,$company);
            register_shutdown_function('dispatchAfterResponse',$org);
            notice($count.' source records processed.');
        }
        companyJump('imports',$company);
    }
    if ($op==='business_brand') {
        saveBusinessBrand($u,$company);
        notice('Company profile saved.');
        $return=$_POST['return_page']??'';
        companyJump(in_array($return,['companies','quote_create'],true)?$return:'quotes',$company);
    }
    $kind=choice('kind',['bill','quote']);
    $page=$kind==='bill'?'bill':'quote';
    $id=txn(function() use($u,$op,$kind,$org,$actor,$company) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        if (!$workspace || !businessWritable($workspace)) fail('Your workspace is read-only.');
        $member=one('SELECT role,enabled,staff_company,company_review FROM users WHERE id=? AND org=?',[$actor,$org]);
        allow($member && $member['enabled']);
        $u=array_replace($u,$member);
        if (in_array($op,['business_create','business_assign','business_status'],true)) allow(businessLead($u));
        if ($op==='business_create') {
            $party=number('party',0);
            if ($party) businessCatalogItem($org,$party,['customer','vendor','contact'],$company);
            $product=$kind==='quote'?number('product'):null;
            if ($product) businessCatalogItem($org,$product,['product'],$company);
            $reference=field('reference',160,true);
            $reference=$reference!==''?$reference:bin2hex(random_bytes(12));
            if (one("SELECT id FROM business_jobs WHERE org=? AND company=? AND kind=? AND source='manual' AND external_id=?",[$org,$company,$kind,$reference])) fail('This reference already exists.');
            $amount=$kind==='bill'?businessMoney(field('amount')):0;
            $currency=businessCurrency(field('currency',3));
            $title=field('title');
            $due=$kind==='bill'?day('due'):null;
            $invoiceDate=$kind==='bill'?importDate($_POST['invoice_date']??null,'invoice date'):null;
            query("INSERT INTO business_jobs(org,company,kind,source,external_id,title,party,product,currency,amount,balance,due,invoice_date,details,attributes,created) VALUES(?,?,?,'manual',?,?,?,?,?,?,?,?,?,?,JSON_OBJECT(),UTC_TIMESTAMP())",[$org,$company,$kind,$reference,$title,$party?:null,$product,$currency,$amount,$amount,$due,$invoiceDate,field('details',4000,true)]);
            $id=(int)db()->lastInsertId();
            saveBusinessAssignees($id,businessAssignees($u,$company));
            businessEvent(businessJob($u,$id,$kind),$actor,$kind==='bill'?'Bill created':'Pricing request created');
            return $id;
        }
        $id=number('job');
        $job=businessJob($u,$id,$kind,true);
        if ($op==='business_assign') {
            $assigned=array_column(rows('SELECT member FROM business_assignees WHERE job=?',[$id]),'member');
            businessExpected('assignment_revision',assignmentRevision($assigned,(bool)$job['assignees_can_issue']));
            $members=businessAssignees($u,(int)$job['company']);
            $canIssue=$kind==='quote' && $members && field('can_issue',1,true)==='1';
            saveBusinessAssignees($id,$members);
            query('UPDATE business_jobs SET assignees_can_issue=? WHERE id=?',[(int)$canIssue,$id]);
            businessEvent($job,$actor,'Assignments updated',$kind==='quote'?($canIssue?'Assigned members can issue quotations.':'Quotation issuance is reserved for leads and admins.'):'');
        } elseif ($op==='business_invoice_note' && $kind==='bill') {
            $request=businessRemarkRequest();
            if (!$request) fail('Open the invoice again before posting a note.');
            if (!businessRemarkSaved($id,$actor,$request)) {
                businessEvent($job,$actor,'Invoice team note',field('details',4000),metadata:['request'=>$request]);
            }
        } elseif ($op==='business_followup' && $kind==='bill') {
            $request=businessRemarkRequest();
            if (businessRemarkSaved($id,$actor,$request)) return $id;
            if (in_array($job['state'],['Paid','Balance unknown'],true)) fail('A known outstanding balance is required to log collections.');
            $method=choice('method',BUSINESS_REMARK_METHODS);
            $outcome=choice('outcome',COLLECTION_OUTCOMES);
            $metadata=businessRemarkMetadata($method,$outcome);
            $notes=field('details',4000,$outcome==='No answer');
            $promise=businessPromise();
            if ($outcome==='Payment promised' && !$promise) fail('Enter when the customer promised to pay.');
            if ($promise && field('contact_at',16,true)!=='' && $promise<$metadata['contact_at']) fail('The promised payment time must follow the customer contact.');
            if ($outcome!=='Payment promised' && $promise) fail('Select Payment promised to save a promise date.');
            if ($promise || $outcome==='Disputed') businessExpected('commitment_revision',paymentCommitmentRevision($job));
            if ($promise) query("UPDATE business_jobs SET promised=?,state='Promised' WHERE id=?",[$promise,$id]);
            if ($outcome==='Disputed') query("UPDATE business_jobs SET state='Disputed',promised=NULL WHERE id=?",[$id]);
            businessEvent($job,$actor,$outcome==='Payment promised'?'Payment promised':'Collection follow-up',$notes,$promise,metadata:$metadata+['request'=>$request]);
        } elseif ($op==='business_status' && $kind==='bill') {
            allow($job['source']==='manual');
            businessExpected('previous_balance',(string)$job['balance']);
            $balance=businessMoney(field('balance'),true);
            if ($balance>(int)$job['amount']) fail('Balance cannot exceed the original amount.');
            query("UPDATE business_jobs SET balance=?,state=?,promised=NULL WHERE id=?",[$balance,$balance?'Open':'Paid',$id]);
            businessEvent($job,$actor,$balance?'Invoice balance updated':'Invoice paid',field('details',4000));
        } elseif ($op==='business_offer' && $kind==='quote') {
            saveBusinessOffer($job,$actor);
        } elseif ($op==='business_select_offer' && $kind==='quote') {
            allow(businessCanIssue($u,$job));
            businessExpected('selected_offer',(string)($job['selected_offer']??0));
            businessExpected('offer_revision',(string)businessOfferRevision($id));
            $offer=one('SELECT o.id,o.unit_amount+o.unit_extra_cost AS total_unit_cost,c.name FROM business_offers o JOIN business_catalog c ON c.id=o.vendor WHERE o.job=? AND o.id=? AND o.valid_until>=?',[$id,number('offer'),indiaToday()]);
            if (!$offer) fail('Choose an offer that is still valid.');
            if ((int)$job['selected_offer']!==(int)$offer['id']) {
                query('UPDATE business_jobs SET selected_offer=? WHERE id=?',[$offer['id'],$id]);
                businessEvent($job,$actor,'Supplier offer selected',$offer['name'].' · '.$job['currency'].' '.businessAmount((int)$offer['total_unit_cost']).' total cost per unit',metadata:['remark'=>field('details',2000,true)]);
            }
        } elseif ($op==='business_issue' && $kind==='quote') {
            allow(businessCanIssue($u,$job));
            businessExpected('offer_revision',(string)businessOfferRevision($id));
            $document=issueBusinessQuote($u,$job);
            return androidBusinessView()?['quote_document',$document]:$id;
        } else fail('Unknown action.');
        return $id;
    });
    register_shutdown_function('dispatchAfterResponse',$org);
    if (is_array($id)) { notice('Customer quotation generated.'); jump($id[0],$id[1]); }
    notice('Changes saved.'); jump($page,$id);
}
