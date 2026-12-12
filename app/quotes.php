<?php
declare(strict_types=1);

const QUOTE_MAX_LINES=20;

function quoteBrandImage(string $field,string $label): array {
    $file=$_FILES[$field]??[];
    if (($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) return [null,null];
    if (($file['error']??null)!==UPLOAD_ERR_OK || !is_string($file['tmp_name']??null)
        || !is_uploaded_file($file['tmp_name']) || $file['size']>1024*1024) {
        fail('Choose a PNG or JPEG '.$label.' up to 1 MB.');
    }
    $image=@getimagesize($file['tmp_name']);
    if (!$image || $image[0]>2400 || $image[1]>2400 || !in_array($image['mime'],['image/png','image/jpeg'],true)) {
        fail('Choose a PNG or JPEG '.$label.' up to 2400 pixels wide and tall.');
    }
    $bytes=file_get_contents($file['tmp_name']);
    if ($bytes===false) fail('The '.$label.' could not be read. Try uploading it again.');
    return [$bytes,$image['mime']];
}

function saveBusinessBrand(array $u,int $companyId): void {
    allow($u['role']==='Admin');
    $org=(int)$u['org'];
    $name=field('company');
    $address=field('address',3000);
    $tax=field('tax_id',80,true);
    $email=profileEmail('profile_email');
    $phone=profilePhone('profile_phone');
    if ($email==='' && $phone==='') fail('Enter a company email address or business phone number to complete the profile.');
    $website=field('website',250,true);
    if ($website!=='' && (!filter_var($website,FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($website,PHP_URL_SCHEME)),['http','https'],true))) {
        fail('Enter a company website beginning with https:// or http://.');
    }
    $registration=field('registration',80,true);
    $signatory=field('signatory',120,true);
    [$logo,$logoMime]=quoteBrandImage('logo','company logo');
    [$stamp,$stampMime]=quoteBrandImage('stamp','company stamp');
    $clearLogo=field('clear_logo',1,true)==='1';
    $clearStamp=field('clear_stamp',1,true)==='1';
    txn(function() use($u,$org,$companyId,$name,$address,$tax,$email,$phone,$website,$registration,$signatory,$logo,$logoMime,$stamp,$stampMime,$clearLogo,$clearStamp) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        $member=one('SELECT role,enabled FROM users WHERE org=? AND id=?',[$org,$u['id']]);
        allow($workspace && businessWritable($workspace) && $member && $member['enabled'] && $member['role']==='Admin');
        if (one('SELECT company FROM business_companies WHERE org=? AND name=? AND company<>?',[$org,$name,$companyId])) fail('That company name is in use.');
        if (one('SELECT company FROM business_companies WHERE org=? AND company=?',[$org,$companyId])) {
            query("UPDATE business_companies SET name=?,address=?,tax_id=?,font='sans',profile_email=?,profile_phone=?,website=?,registration=?,signatory=? WHERE org=? AND company=?",
                [$name,$address,$tax,$email,$phone,$website,$registration,$signatory,$org,$companyId]);
            if ($clearLogo || $logo!==null) query('UPDATE business_companies SET logo=?,logo_mime=? WHERE org=? AND company=?',[$logo,$logoMime,$org,$companyId]);
            if ($clearStamp || $stamp!==null) query('UPDATE business_companies SET stamp=?,stamp_mime=? WHERE org=? AND company=?',[$stamp,$stampMime,$org,$companyId]);
        } else {
            query('INSERT INTO business_companies(org,company,name,address,tax_id,profile_email,profile_phone,website,registration,signatory,logo,logo_mime,stamp,stamp_mime) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$org,$companyId,$name,$address,$tax,$email,$phone,$website,$registration,$signatory,$logo,$logoMime,$stamp,$stampMime]);
        }
        advanceBusinessWorkspace($org);
    });
}

function saveBusinessOffer(array $job,int $actor): void {
    $jobId=(int)$job['id'];
    $request=businessRemarkRequest();
    if (businessRemarkSaved($jobId,$actor,$request)) return;
    $vendor=businessCatalogItem((int)$job['org'],number('vendor'),['vendor'],(int)$job['company']);
    $specs=field('specs',500);
    // A supplied configuration key gives team members a stable comparison label for differently worded offers.
    $configuration=field('configuration_key',180,true)?:$specs;
    $normalized=trim(preg_replace('/[^\pL\pN]+/u',' ',strtolower($configuration))??'');
    if ($normalized==='') fail('Enter a meaningful configuration or part number.');
    $hash=hash('sha256',$normalized);
    $unit=businessMoney(field('unit_amount'));
    $extra=businessMoney(field('unit_extra_cost',20,true)?:'0',true);
    $valid=day('valid_until');
    $metadata=businessRemarkMetadata(isset($_POST['method'])?choice('method',BUSINESS_REMARK_METHODS):'Phone','Offer received');
    $notes=field('details',4000,true);
    $different=$valid>=indiaToday() && one('SELECT id FROM business_offers WHERE job=? AND vendor=? AND spec_hash=? AND (unit_amount<>? OR unit_extra_cost<>?) AND valid_until>=? LIMIT 1',[$jobId,$vendor['id'],$hash,$unit,$extra,indiaToday()]);
    query('INSERT INTO business_offers(job,vendor,author,unit_amount,unit_extra_cost,specs,spec_hash,valid_until,lead_time,note,created) VALUES(?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
        [$jobId,$vendor['id'],$actor,$unit,$extra,$specs,$hash,$valid,field('lead',180,true),$notes]);
    businessEvent($job,$actor,$different?'Vendor price discrepancy':'Vendor offer recorded',
        $vendor['name'].' · '.$job['currency'].' '.businessAmount($unit+$extra).' total cost per unit',
        metadata:$metadata+['company_contact'=>$vendor['name'],'remark'=>$notes,'request'=>$request]);
    if ($different) addAlerts(platformRecipients(),'operations','Vendor price discrepancy','/?p=operations','Same vendor and configuration reported different active prices.');
    if ($different) query("INSERT INTO operational_incidents(fingerprint,component,first_seen,last_seen,last_notified) VALUES(?,'Vendor price discrepancy',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_seen=VALUES(last_seen),occurrences=occurrences+1,resolved=NULL",
        [hash('sha256','vendor-offer|'.$job['org'].'|'.$jobId.'|'.$vendor['id'].'|'.$hash)]);
}

function quoteLine(string $name,string $specs,int $unit,int $quantity,string $hsn,string $unitLabel): array {
    if ($quantity>10000) fail('Use a quantity of 10,000 or less per line.');
    if ($hsn!=='' && !preg_match('/^[0-9]{4,8}$/D',$hsn)) fail('Enter a 4–8 digit HSN or SAC code.');
    return ['name'=>$name,'specs'=>$specs,'unit'=>$unit,'quantity'=>$quantity,'amount'=>$unit*$quantity,'hsn'=>$hsn,'unit_label'=>$unitLabel?:'Nos'];
}

function quotationCustomerDefaults(array $customer): array {
    $attributes=json_decode($customer['attributes'],true,512,JSON_THROW_ON_ERROR);
    $address=$customer['source']==='tally'?(is_string($attributes['billing_address']??null)?$attributes['billing_address']:(string)$customer['details']):'';
    $tax=is_string($attributes['gstin']??null)?strtoupper(trim($attributes['gstin'])):'';
    if (strlen($address)>3000) $address='';
    if (!preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]{3}$/D',$tax)) $tax='';
    return ['customer_address'=>$address,'customer_tax_id'=>$tax];
}

function quotationIssueRequest(): ?string {
    $request=field('issue_request',32,true);
    if ($request!=='' && !preg_match('/\A[0-9a-f]{32}\z/',$request)) fail('Invalid quotation form. Open it again.');
    return $request?:null;
}

function issueDirectQuotation(array $u,int $company): never {
    allow(businessLead($u));
    $org=(int)$u['org'];
    $quote=txn(function() use($u,$org,$company) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        $member=one('SELECT role,enabled,staff_company,company_review FROM users WHERE id=? AND org=?',[$u['id'],$org]);
        allow($workspace && businessWritable($workspace) && $member && $member['enabled']);
        $u=array_replace($u,$member);
        allow(businessLead($u) && requestedCompany($u,$company)===$company);
        $request=quotationIssueRequest();
        if ($request) {
            $existing=one('SELECT q.id FROM business_quotes q JOIN business_jobs j ON j.id=q.job
                WHERE q.author=? AND q.issue_request=? AND j.org=? AND j.company=?',[$u['id'],$request,$org,$company]);
            if ($existing) return (int)$existing['id'];
        }
        $product=businessCatalogItem($org,number('product'),['product'],$company);
        $customer=businessCatalogItem($org,number('customer'),['customer','contact'],$company);
        $currency=businessCurrency(field('currency',3));
        query("INSERT INTO business_jobs(org,company,kind,source,external_id,title,party,product,currency,details,attributes,created)
            VALUES(?,?,'quote','manual',?,?,?,?,?,'',JSON_OBJECT(),UTC_TIMESTAMP())",
            [$org,$company,bin2hex(random_bytes(12)),field('title',180,true)?:$product['name'],$customer['id'],$product['id'],$currency]);
        $id=(int)db()->lastInsertId();
        saveBusinessAssignees($id,businessAssignees($u,$company));
        return issueBusinessQuote($u,businessJob($u,$id,'quote',true));
    });
    register_shutdown_function('dispatchAfterResponse',$org);
    jump('quote_document',$quote);
}

function issueBusinessQuote(array $u,array $job): int {
    $id=(int)$job['id'];
    $org=(int)$u['org'];
    $request=quotationIssueRequest();
    if ($request) {
        $existing=one('SELECT id FROM business_quotes WHERE job=? AND author=? AND issue_request=?',[$id,$u['id'],$request]);
        if ($existing) return (int)$existing['id'];
    }
    $brand=businessCompany($org,(int)$job['company'],true);
    if (!companyProfileReady($brand)) fail('Ask a workspace administrator to complete this company profile before issuing quotations.');
    $issuer=employeeProfile($u);
    if (!$issuer) fail('Complete your employee profile under Account before issuing a quotation.');
    $includeStamp=field('include_stamp',1,true)==='1';
    if ($includeStamp && !$brand['stamp']) fail('A company administrator needs to upload a stamp first.');
    $offerId=number('offer',0);
    if ($job['selected_offer'] && (int)$job['selected_offer']!==$offerId) fail('Use the selected supplier offer, or update the team decision first.');
    if (!$job['selected_offer'] && ($offerId || one('SELECT id FROM business_offers WHERE job=? AND valid_until>=? LIMIT 1',[$id,indiaToday()]))) {
        fail('Confirm a supplier offer before generating a quotation for this request.');
    }
    $offer=$offerId?one('SELECT * FROM business_offers WHERE id=? AND job=? AND valid_until>=DATE(UTC_TIMESTAMP() + INTERVAL 330 MINUTE)',[$offerId,$id]):null;
    if ($offerId && !$offer) fail('Choose a current offer from this pricing request.');
    $product=businessCatalogItem($org,(int)$job['product'],['product'],(int)$job['company']);
    $customer=businessCatalogItem($org,number('customer'),['customer','contact'],(int)$job['company']);
    $custom=field('selling_price',20,true);
    $markup=businessMoney(field('markup',10,true)?:'0',true);
    if ($markup>100000) fail('Markup must be between 0 and 1000%.');
    if (!$offer && $custom==='') fail('Choose a vendor offer or enter a selling price.');
    $tax=businessMoney(field('tax_rate',7,true)?:'0',true);
    if ($tax>10000) fail('Tax must be between 0 and 100%.');
    $cost=(int)($offer['unit_amount']??0)+(int)($offer['unit_extra_cost']??0);
    $unit=$custom!==''?businessMoney($custom):intdiv($cost*(10000+$markup)+5000,10000);
    $specs=field('customer_specs',1500,true)?:($offer['specs']??$product['details']);
    $lines=[quoteLine($product['name'],$specs,$unit,number('quantity'),field('hsn',8,true),field('unit_label',24,true))];
    $lineNames=preg_grep('/^line_name_[1-9][0-9]*$/D',array_keys($_POST));
    natsort($lineNames);
    foreach ($lineNames as $key) {
        $index=(int)substr($key,strlen('line_name_'));
        if ($index>=QUOTE_MAX_LINES) fail('A quotation can contain up to '.QUOTE_MAX_LINES.' line items.');
        $label=field($key,180,true);
        if ($label==='') continue;
        $lines[]=quoteLine($label,field('line_specs_'.$index,500,true),businessMoney(field('line_price_'.$index)),number('line_qty_'.$index),field('line_hsn_'.$index,8,true),field('line_unit_'.$index,24,true));
    }
    $subtotal=array_sum(array_column($lines,'amount'));
    // Split quotient and remainder to keep fixed-point calculations within the integer range.
    $taxAmount=intdiv($subtotal,10000)*$tax+intdiv(($subtotal%10000)*$tax+5000,10000);
    $valid=day('valid_until');
    if ($valid<indiaToday()) fail('Enter a quotation expiry date on or after today.');
    $customerDefaults=quotationCustomerDefaults($customer);
    $snapshot=[
        'company'=>$brand['name'],'address'=>$brand['address']??'','tax_id'=>$brand['tax_id']??'','font'=>'sans',
        'company_email'=>$brand['profile_email'],'company_phone'=>$brand['profile_phone'],
        'company_website'=>$brand['website'],'company_registration'=>$brand['registration'],
        'prepared_by'=>$issuer,'signatory'=>$brand['signatory'],
        'customer'=>$customer['name'],'customer_address'=>field('customer_address',3000,true)?:$customerDefaults['customer_address'],
        'customer_email'=>$customer['email'],'customer_phone'=>$customer['phone'],'currency'=>$job['currency'],'valid_until'=>$valid,
        'lines'=>$lines,'subtotal'=>$subtotal,'tax_rate'=>$tax,'tax'=>$taxAmount,'total'=>$subtotal+$taxAmount,
        'terms'=>field('terms',5000,true),'buyer_reference'=>field('buyer_reference',120,true),
        'payment_terms'=>field('payment_terms',600,true),'delivery_terms'=>field('delivery_terms',600,true),
        'tax_mode'=>isset($_POST['tax_mode'])?choice('tax_mode',['GST','IGST','CGST_SGST']):'GST',
        'place_of_supply'=>field('place_of_supply',100,true),
        'customer_tax_id'=>field('customer_tax_id',80,true)?:$customerDefaults['customer_tax_id'],
    ];
    query('INSERT INTO business_quotes(job,author,snapshot,logo,logo_mime,stamp,stamp_mime,issue_request,created) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
        [$id,$u['id'],json_encode($snapshot,JSON_THROW_ON_ERROR),$brand['logo']??null,$brand['logo_mime']??null,$includeStamp?$brand['stamp']:null,$includeStamp?$brand['stamp_mime']:null,$request]);
    $quote=(int)db()->lastInsertId();
    query("UPDATE business_jobs SET state='Quoted',party=? WHERE id=?",[$customer['id'],$id]);
    businessEvent($job,(int)$u['id'],'Quotation issued','Quotation '.quoteReference($quote).($offer?' · Vendor offer #'.$offerId:''),metadata:['quotation'=>$quote]);
    return $quote;
}

function businessQuoteRecord(array $u,int $id,bool $lock=false): array {
    $quote=one('SELECT q.*,u.name AS issuer_name FROM business_quotes q JOIN business_jobs j ON j.id=q.job LEFT JOIN users u ON u.id=q.author WHERE q.id=? AND j.org=?',[$id,$u['org']]);
    if (!$quote) fail('Quotation unavailable.');
    businessJob($u,(int)$quote['job'],'quote',$lock);
    return $quote;
}

function recordQuotationDelivery(array $u): never {
    $id=number('quotation');
    $request=businessRemarkRequest();
    if (!$request) fail('Open the quotation again before recording delivery.');
    $metadata=businessRemarkMetadata(choice('method',['Email','WhatsApp','In person','Other']),'Sent')+['quotation'=>$id,'request'=>$request];
    $recipient=field('contact_person',120);
    $notes=field('details',2000,true);
    $org=(int)$u['org'];
    txn(function() use($u,$org,$id,$metadata,$recipient,$notes,$request) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        $member=one('SELECT role,enabled,staff_company,company_review FROM users WHERE id=? AND org=?',[$u['id'],$org]);
        allow($workspace && businessWritable($workspace) && $member && $member['enabled']);
        $u=array_replace($u,$member);
        $document=businessQuoteRecord($u,$id,true);
        $job=businessJob($u,(int)$document['job'],'quote',true);
        if (businessRemarkSaved((int)$job['id'],(int)$u['id'],$request)) return;
        businessEvent($job,(int)$u['id'],'Quotation delivery recorded',quoteReference($id).' · '.$recipient,
            metadata:$metadata+['remark'=>$notes]);
    });
    register_shutdown_function('dispatchAfterResponse',$org);
    jump('quote_document',$id);
}

function quotationShipments(int $job,int $quotation): array {
    return rows("SELECT e.*,u.name FROM business_events e LEFT JOIN users u ON u.id=e.author
        WHERE e.job=? AND e.event IN ('Products dispatched','Products delivered')
        AND JSON_UNQUOTE(JSON_EXTRACT(e.metadata,'$.quotation'))=? ORDER BY e.id DESC",[$job,$quotation]);
}

function recordQuotationShipment(array $u): never {
    $id=number('quotation');
    $request=businessRemarkRequest();
    if (!$request) fail('Open the quotation again before recording a shipment.');
    $org=(int)$u['org'];
    txn(function() use($u,$org,$id,$request) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        $member=one('SELECT role,enabled,staff_company,company_review FROM users WHERE id=? AND org=?',[$u['id'],$org]);
        allow($workspace && businessWritable($workspace) && $member && $member['enabled']);
        $u=array_replace($u,$member);
        $document=businessQuoteRecord($u,$id,true);
        $job=businessJob($u,(int)$document['job'],'quote',true);
        if (businessRemarkSaved((int)$job['id'],(int)$u['id'],$request)) return;
        $last=quotationShipments((int)$job['id'],$id)[0]??null;
        businessExpected('shipment_revision',(string)($last['id']??0));
        $stage=choice('stage',['dispatch','deliver']);
        $event=$stage==='dispatch'?'Products dispatched':'Products delivered';
        if (($stage==='dispatch' && $last) || ($stage==='deliver' && ($last['event']??null)!=='Products dispatched')) {
            fail('Open the quotation to check the current shipment status.');
        }
        $details=field('details',500);
        $remark=field('remark',2000,true);
        businessEvent($job,(int)$u['id'],$event,$details,metadata:['quotation'=>$id,'request'=>$request,'remark'=>$remark]);
    });
    register_shutdown_function('dispatchAfterResponse',$org);
    jump('quote_document',$id);
}

function quoteLogo(array $quote): never {
    if (!$quote['logo'] || !in_array($quote['logo_mime'],['image/png','image/jpeg'],true)) {
        http_response_code(404); exit;
    }
    header('Content-Type: '.$quote['logo_mime']);
    echo $quote['logo']; exit;
}

function quoteReference(int $id): string {
    return 'AZ-'.str_pad((string)$id,6,'0',STR_PAD_LEFT);
}

function quoteShareUrl(string $token): string {
    return 'https://azenta.ashki.in/?p=quote_share&key='.$token;
}

function quoteShareRecord(mixed $key): ?array {
    if (!is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/',$key)) return null;
    return one('SELECT q.*,u.name AS issuer_name FROM business_quote_shares s JOIN business_quotes q ON q.id=s.quotation LEFT JOIN users u ON u.id=q.author WHERE s.token_hash=? AND s.expires>UTC_TIMESTAMP()',
        [hash('sha256',$key)]);
}

function quoteShareAction(array $u,string $op): never {
    $id=number('quotation');
    $token=txn(function() use($u,$op,$id) {
        $workspace=one('SELECT expires FROM organizations WHERE id=? FOR UPDATE',[$u['org']]);
        $actor=one('SELECT role,enabled FROM users WHERE id=?',[$u['id']]);
        allow((bool)$actor['enabled']);
        $u['role']=$actor['role'];
        $record=businessQuoteRecord($u,$id,true);
        $share=one('SELECT token_hash FROM business_quote_shares WHERE quotation=? FOR UPDATE',[$id]);
        businessExpected('share_revision',$share['token_hash']??'');
        if ($op==='quote_share_revoke') {
            query('DELETE FROM business_quote_shares WHERE quotation=?',[$id]);
            return null;
        }
        allow(businessWritable($workspace));
        $quote=json_decode($record['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $end=(new DateTimeImmutable($quote['valid_until'],indiaZone()))->modify('+1 day')->getTimestamp();
        $expiry=min($end,time()+7*86400);
        if ($expiry<=time()) fail('This quotation has expired. Issue a new quotation before sharing.');
        $token=bin2hex(random_bytes(32));
        query('INSERT INTO business_quote_shares(quotation,token_hash,expires) VALUES(?,?,?) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires=VALUES(expires)',
            [$id,hash('sha256',$token),gmdate('Y-m-d H:i:s',$expiry)]);
        return $token;
    });
    if ($token===null) unset($_SESSION['quote_shares'][$id]);
    else {
        $_SESSION['quote_shares'][$id]=$token;
        $_SESSION['quote_shares']=array_slice($_SESSION['quote_shares'],-20,null,true);
    }
    header('Location: /?p=quote_document&id='.$id.'#share-quotation',true,303); exit;
}

function contactPhone(string $value): string {
    if (!preg_match('/\A\+?[0-9 ()\.\-]+\z/',$value)) return '';
    $number=preg_replace('/[^0-9+]/','',$value);
    return preg_match('/\A\+?[0-9]{5,15}\z/',$number)?$number:'';
}

function whatsappNumber(string $phone): string {
    if (preg_match('/\A\+[1-9][0-9]{7,14}\z/',$phone)) return substr($phone,1);
    return preg_match('/\A[6-9][0-9]{9}\z/',$phone)?'91'.$phone:'';
}

function businessContactRoutes(array $party): array {
    $phone=contactPhone($party['phone']);
    $whatsapp=whatsappNumber($phone);
    $routes=[];
    if ($phone!=='') $routes['Call']='tel:'.$phone;
    if (filter_var($party['email'],FILTER_VALIDATE_EMAIL)) $routes['Email']='mailto:'.str_replace('%40','@',rawurlencode($party['email']));
    if ($whatsapp!=='') $routes['WhatsApp']='https://wa.me/'.$whatsapp;
    return $routes;
}

function billCollectionRoutes(array $party,array $job): array {
    $routes=businessContactRoutes($party);
    $reference=$job['title'];
    $message='Hello, the outstanding balance for '.$reference.' is '.$job['currency'].' '
        .businessAmount((int)$job['balance']).'.';
    if ($job['due']) $message.=' The due date is '.indiaDate($job['due']).'.';
    $message.=' Please let us know the expected payment date or if you need a copy of the invoice.';
    $body=rawurlencode($message);
    if (isset($routes['WhatsApp'])) $routes['WhatsApp'].='?text='.$body;
    if (isset($routes['Email'])) $routes['Email'].='?subject='.rawurlencode('Payment follow-up for invoice '.$reference).'&body='.$body;
    return $routes;
}

function quoteShareControls(array $u,int $id,int $job,array $quote): void {
    $share=one('SELECT token_hash,expires FROM business_quote_shares WHERE quotation=?',[$id]);
    $live=$share && $share['expires']>gmdate('Y-m-d H:i:s');
    $token=$_SESSION['quote_shares'][$id]??'';
    $available=$live && $token!=='' && hash_equals($share['token_hash'],hash('sha256',$token));
    echo '<section class="panel quote-share-controls"><h2>Share with customer</h2>';
    if ($live) echo '<p>Customer access expires '.h(indiaTime($share['expires'])).' IST. Anyone with the link can open this quotation.</p>';
    if ($available) {
        $url=quoteShareUrl($token);
        $reference=quoteReference($id);
        $subject='Quotation '.$reference.' from '.$quote['company'];
        $message=$subject."\n\nView or save your quotation: ".$url;
        $email=filter_var($quote['customer_email'],FILTER_VALIDATE_EMAIL)?str_replace('%40','@',rawurlencode($quote['customer_email'])):'';
        $phone=whatsappNumber(contactPhone($quote['customer_phone']??''));
        copyableValue('Customer link',$url,'Copy link');
        echo '<div class="quote-share-links">';
        echo '<a class="business-link-primary" href="'.h('mailto:'.$email.'?subject='.rawurlencode($subject).'&body='.rawurlencode($message)).'">Draft email</a>';
        $tracking=$phone!=='' && businessWritable($u) && businessCanWork($u,businessJob($u,$job,'quote'));
        echo '<a href="'.h('https://wa.me/'.$phone.'?text='.rawurlencode($message)).'"'.($tracking?' data-contact-tap="whatsapp" data-contact-job="'.$job.'" data-contact-kind="quote" data-contact-quotation="'.$id.'" data-contact-csrf="'.h($_SESSION['csrf']).'"':'').'>Open WhatsApp</a>';
        if (androidBusinessView()) echo '<a href="/?p=quote_share_android&amp;key='.h($token).'">Share via app</a>';
        else echo '<button type="button" hidden data-share-quote="'.h($url).'" data-share-title="'.h($subject).'">Share via app</button>';
        echo '</div><small class="contact-feedback" role="status" data-contact-feedback></small>';
    }
    echo '<div class="quote-share-links quote-link-settings">';
    $fields=['quotation'=>$id,'share_revision'=>$share['token_hash']??''];
    if (businessWritable($u) && $quote['valid_until']>=indiaToday() && !$available) {
        if ($live) echo '<p>Replacing the link ends access through the previous link.</p>';
        form('quote_share_create',$fields); endform($live?'Replace customer link':'Create customer link');
    }
    if ($live) { form('quote_share_revoke',$fields); endform('Revoke link'); }
    echo '</div>';
    if (!$live && $quote['valid_until']<indiaToday()) echo '<p>Issue a current quotation to create a new link.</p>';
    elseif (!$live && !businessWritable($u)) echo '<p>Link creation is available with an active workspace license.</p>';
    echo '</section>';
}
