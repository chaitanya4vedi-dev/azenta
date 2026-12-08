<?php
declare(strict_types=1);

const BUSINESS_SOURCES=['tally'=>'Tally','odoo'=>'Odoo','zoho'=>'Zoho Books','manual'=>'Manual'];
const CATALOG_TYPES=['customer'=>'Customer','vendor'=>'Vendor','product'=>'Product','contact'=>'Contact'];
const BUSINESS_CURRENCIES=['INR','USD','EUR','GBP','AED','SGD','CAD','AUD'];
const QUOTE_FONTS=['sans'=>'Manrope','serif'=>'Serif','mono'=>'Monospace'];

function businessLead(array $u): bool {
    return $u['role']!=='Employee';
}

function businessWritable(array $u): bool {
    return $u['expires']>=gmdate('Y-m-d');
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

function businessScope(array $u): array {
    return businessLead($u)?['',[]]:[' AND EXISTS(SELECT 1 FROM business_assignees a WHERE a.job=j.id AND a.member=?)',[$u['id']]];
}

function businessJob(array $u,int $id,string $kind,bool $lock=false): array {
    [$scope,$params]=businessScope($u);
    $job=one("SELECT j.* FROM business_jobs j WHERE j.org=? AND j.id=? AND j.kind=?$scope".($lock?' FOR UPDATE':''),[$u['org'],$id,$kind,...$params]);
    if (!$job) fail('Record unavailable.');
    return $job;
}

function businessRevision(int $id): int {
    return (int)one('SELECT COALESCE(MAX(id),0) AS version FROM business_events WHERE job=?',[$id])['version'];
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

function assignmentRevision(array $ids): string {
    $ids=array_map('intval',$ids);
    sort($ids,SORT_NUMERIC);
    return hash('sha256',implode(',',$ids));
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
        $revision=businessRevision($id);
    } elseif ($id===0 && in_array($kind,['bills','quotes','catalog'],true)) {
        if ($kind==='catalog') allow(businessLead($u));
        $revision=businessWorkspaceRevision((int)$u['org']);
    } else fail('Unknown record type.');
    echo json_encode(['revision'=>$revision],JSON_THROW_ON_ERROR);
    exit;
}

function businessCatalogItem(int $org,int $id,array $types): array {
    $item=one('SELECT * FROM business_catalog WHERE org=? AND id=?',[$org,$id]);
    if (!$item || !in_array($item['kind'],$types,true)) fail('Choose a valid catalog entry.');
    return $item;
}

function catalogRevision(array $record): string {
    return hash('sha256',json_encode([$record['name'],$record['phone'],$record['email'],$record['details'],$record['attributes']],JSON_THROW_ON_ERROR));
}

function businessRecipients(int $org,int $job): array {
    return array_column(rows("SELECT u.id FROM users u WHERE u.org=? AND u.enabled=1 AND (u.role<>'Employee' OR EXISTS(SELECT 1 FROM business_assignees a WHERE a.job=? AND a.member=u.id)) ORDER BY u.id",[$org,$job]),'id');
}

function businessEvent(array $job,?int $actor,string $event,string $notes='',?string $promise=null): void {
    query('INSERT INTO business_events(job,author,event,details,happened,promised) VALUES(?,?,?,?,UTC_TIMESTAMP(),?)',[$job['id'],$actor,$event,$notes,$promise]);
    advanceBusinessWorkspace((int)$job['org']);
    $bill=$job['kind']==='bill';
    addAlerts(businessRecipients((int)$job['org'],(int)$job['id']),$bill?'collections':'quotations',$event,'/?p='.($bill?'bill':'quote').'&id='.$job['id'],$job['title']);
}

function businessAssignees(array $u): array {
    $submitted=$_POST['assignees']??[];
    if (!is_array($submitted) || count($submitted)>250) fail('Check the assignments.');
    $available=array_column(rows('SELECT id FROM users WHERE org=? AND enabled=1',[$u['org']]),'id');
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
    $zone=choice('timezone',['Asia/Kolkata','UTC']);
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new DateTimeZone($zone));
    if (!$date || $date->format('Y-m-d\TH:i')!==$value || (int)substr($value,0,4)<1000) fail('Enter a valid payment promise date and time.');
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function businessAction(array $u,string $op): never {
    if (in_array($op,['business_catalog','business_import','business_brand','business_create','business_assign','business_issue','business_status'],true)) allow(businessLead($u));
    $org=(int)$u['org'];
    $actor=(int)$u['id'];
    if ($op==='business_catalog') {
        $kind=choice('kind',array_keys(CATALOG_TYPES));
        $id=number('record',0);
        if ($id) businessCatalogItem($org,$id,[$kind]);
        $values=[field('name'),field('phone',60,true),field('email',254,true),field('details',4000,true)];
        if ($values[2]!=='' && !filter_var($values[2],FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address.');
        txn(function() use($org,$kind,$id,$values) {
            one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$org]);
            if ($id) {
                $record=one('SELECT * FROM business_catalog WHERE org=? AND id=? FOR UPDATE',[$org,$id]);
                allow((bool)$record);
                businessExpected('catalog_revision',catalogRevision($record));
                query('UPDATE business_catalog SET name=?,phone=?,email=?,details=?,updated=UTC_TIMESTAMP() WHERE org=? AND id=?',[...$values,$org,$id]);
            } else query("INSERT INTO business_catalog(org,kind,source,external_id,name,phone,email,details,attributes,updated) VALUES(?,?,'manual',?, ?,?,?,?,JSON_OBJECT(),UTC_TIMESTAMP())",[$org,$kind,bin2hex(random_bytes(12)),...$values]);
            advanceBusinessWorkspace($org);
        });
        notice('Catalog entry saved.'); jump('catalog');
    }
    if (in_array($op,['business_import','business_import_commit','business_import_cancel'],true)) {
        allow($u['role']==='Admin');
        if ($op==='business_import') stageAccountingImport();
        elseif ($op==='business_import_cancel') clearAccountingPreview();
        else {
            $count=commitAccountingPreview($org,$actor);
            register_shutdown_function('dispatchAfterResponse',$org);
            notice($count.' source records processed.');
        }
        jump('imports');
    }
    if ($op==='business_brand') { saveBusinessBrand($u); notice('Quotation branding saved.'); jump('quotes'); }
    $kind=choice('kind',['bill','quote']);
    $page=$kind==='bill'?'bill':'quote';
    $id=txn(function() use($u,$op,$kind,$org,$actor) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        if (!$workspace || !businessWritable($workspace)) fail('Your workspace is read-only.');
        if ($op==='business_create') {
            $party=number('party',0);
            if ($party) businessCatalogItem($org,$party,['customer','vendor','contact']);
            $product=$kind==='quote'?number('product'):null;
            if ($product) businessCatalogItem($org,$product,['product']);
            $reference=field('reference',160,true);
            $reference=$reference!==''?$reference:bin2hex(random_bytes(12));
            if (one("SELECT id FROM business_jobs WHERE org=? AND kind=? AND source='manual' AND external_id=?",[$org,$kind,$reference])) fail('This reference already exists.');
            $amount=$kind==='bill'?businessMoney(field('amount')):0;
            $currency=businessCurrency(field('currency',3));
            $title=field('title');
            $due=$kind==='bill'?day('due'):null;
            query("INSERT INTO business_jobs(org,kind,source,external_id,title,party,product,currency,amount,balance,due,details,attributes,created) VALUES(?,?,'manual',?,?,?,?,?,?,?,?,?,JSON_OBJECT(),UTC_TIMESTAMP())",[$org,$kind,$reference,$title,$party?:null,$product,$currency,$amount,$amount,$due,field('details',4000,true)]);
            $id=(int)db()->lastInsertId();
            saveBusinessAssignees($id,businessAssignees($u));
            businessEvent(businessJob($u,$id,$kind),$actor,$kind==='bill'?'Bill created':'Pricing request created');
            return $id;
        }
        $id=number('job');
        $job=businessJob($u,$id,$kind,true);
        if ($op==='business_assign') {
            $assigned=array_column(rows('SELECT member FROM business_assignees WHERE job=?',[$id]),'member');
            businessExpected('assignment_revision',assignmentRevision($assigned));
            saveBusinessAssignees($id,businessAssignees($u));
            businessEvent($job,$actor,'Assignments updated');
        } elseif ($op==='business_followup' && $kind==='bill') {
            if (in_array($job['state'],['Paid','Balance unknown'],true)) fail('A known outstanding balance is required to log collections.');
            $method=choice('method',['Phone','Email','Message','Meeting','Other']);
            $outcome=choice('outcome',['No answer','Reached','Payment promised','Disputed','Other']);
            $promise=businessPromise();
            if ($outcome==='Payment promised' && !$promise) fail('Enter when the customer promised to pay.');
            if ($outcome!=='Payment promised' && $promise) fail('Select Payment promised to save a promise date.');
            if ($promise || $outcome==='Disputed') businessExpected('commitment_revision',paymentCommitmentRevision($job));
            if ($promise) query("UPDATE business_jobs SET promised=?,state='Promised' WHERE id=?",[$promise,$id]);
            if ($outcome==='Disputed') query("UPDATE business_jobs SET state='Disputed',promised=NULL WHERE id=?",[$id]);
            businessEvent($job,$actor,$outcome==='Payment promised'?'Payment promised':'Collection follow-up',$method.' · '.$outcome."\n".field('details',4000,true),$promise);
        } elseif ($op==='business_status' && $kind==='bill') {
            allow($job['source']==='manual');
            businessExpected('previous_balance',(string)$job['balance']);
            $balance=businessMoney(field('balance'),true);
            if ($balance>(int)$job['amount']) fail('Balance cannot exceed the original amount.');
            query("UPDATE business_jobs SET balance=?,state=?,promised=NULL WHERE id=?",[$balance,$balance?'Open':'Paid',$id]);
            businessEvent($job,$actor,$balance?'Invoice balance updated':'Invoice paid',field('details',4000));
        } elseif ($op==='business_offer' && $kind==='quote') {
            saveBusinessOffer($job,$actor);
        } elseif ($op==='business_issue' && $kind==='quote') {
            businessExpected('offer_revision',(string)businessOfferRevision($id));
            issueBusinessQuote($u,$job);
        } else fail('Unknown action.');
        return $id;
    });
    register_shutdown_function('dispatchAfterResponse',$org);
    notice('Changes saved.'); jump($page,$id);
}
