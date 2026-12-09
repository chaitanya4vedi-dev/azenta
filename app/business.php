<?php
declare(strict_types=1);

const BUSINESS_SOURCES=['tally'=>'Tally','odoo'=>'Odoo','zoho'=>'Zoho Books','manual'=>'Manual'];
const CATALOG_TYPES=['customer'=>'Customer','vendor'=>'Vendor','product'=>'Product','contact'=>'Contact'];
const BUSINESS_CURRENCIES=['INR','USD','EUR','GBP','AED','SGD','CAD','AUD'];
const BUSINESS_CONTACT_CHANNELS=['call'=>'Call','whatsapp'=>'WhatsApp'];
const BUSINESS_CONTACT_OUTCOMES=['Reached','No answer','Left voicemail','Message sent','Reply received','Other'];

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
            'additional_units'=>'Additional units','hsn'=>'HSN','closing_balance'=>'Stock balance','opening_balance'=>'Opening stock']
        : ['contact_person'=>'Contact person','mailing_name'=>'Mailing name','gstin'=>'GSTIN','parent'=>'Ledger group',
            'city'=>'City','state'=>'State','postal_code'=>'Postal code','country'=>'Country','website'=>'Website',
            'gst_registration_type'=>'GST registration type'];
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
        AND (u.role<>'Employee' OR EXISTS(SELECT 1 FROM business_assignees a WHERE a.job=j.id AND a.member=u.id)) ORDER BY u.id",[$job,$org]),'id');
}

function businessEvent(array $job,?int $actor,string $event,string $notes='',?string $promise=null,bool $notify=true): void {
    query('INSERT INTO business_events(job,author,event,details,happened,promised) VALUES(?,?,?,?,UTC_TIMESTAMP(),?)',[$job['id'],$actor,$event,$notes,$promise]);
    if (!$notify) return; // Accounting batch imports publish one workspace alert after all rows are applied.
    advanceBusinessWorkspace((int)$job['org']);
    $bill=$job['kind']==='bill';
    addAlerts(businessRecipients((int)$job['org'],(int)$job['id']),$bill?'collections':'quotations',$event,'/?p='.($bill?'bill':'quote').'&id='.$job['id'],businessCompany((int)$job['org'],(int)($job['company']??0))['name'].' · '.$job['title']);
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
    txn(function() use($u,$id,$kind,$vendor,$quotation,$channel,$request,$outcome,$notes,$automatic) {
        $job=businessJob($u,$id,$kind,true);
        $party=$job['party'];
        $contactName=null;
        if ($vendor) {
            allow($kind==='quote');
            $party=businessCatalogItem((int)$u['org'],$vendor,['vendor'],(int)$job['company'])['id'];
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
        if ($added) advanceBusinessWorkspace((int)$u['org']);
    });
    if ($automatic) { http_response_code(204); exit; }
    notice('Contact follow-up saved.'); jump($kind,$id);
}

function businessAction(array $u,string $op): never {
    if (in_array($op,['business_contact_tap','business_contact_log'],true)) businessContactAction($u,$op==='business_contact_tap');
    if (in_array($op,['business_catalog','business_import','business_brand','business_create','business_assign','business_status'],true)) allow(businessLead($u));
    $org=(int)$u['org'];
    $actor=(int)$u['id'];
    $company=requestedCompany($u,$_POST['company_id']??0);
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
    if ($op==='business_brand') { saveBusinessBrand($u,$company); notice('Company profile saved.'); companyJump(($_POST['return_page']??'')==='companies'?'companies':'quotes',$company); }
    $kind=choice('kind',['bill','quote']);
    $page=$kind==='bill'?'bill':'quote';
    $id=txn(function() use($u,$op,$kind,$org,$actor,$company) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        if (!$workspace || !businessWritable($workspace)) fail('Your workspace is read-only.');
        $member=one('SELECT role,enabled FROM users WHERE id=?',[$actor]);
        allow((bool)$member['enabled']);
        $u['role']=$member['role'];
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
        } elseif ($op==='business_followup' && $kind==='bill') {
            if (in_array($job['state'],['Paid','Balance unknown'],true)) fail('A known outstanding balance is required to log collections.');
            $method=choice('method',['Phone','WhatsApp','Email','Message','Meeting','Other']);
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
            allow(businessCanIssue($u,$job));
            businessExpected('offer_revision',(string)businessOfferRevision($id));
            issueBusinessQuote($u,$job);
        } else fail('Unknown action.');
        return $id;
    });
    register_shutdown_function('dispatchAfterResponse',$org);
    notice('Changes saved.'); jump($page,$id);
}
