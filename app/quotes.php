<?php
declare(strict_types=1);

function saveBusinessBrand(array $u,int $companyId): void {
    allow($u['role']==='Admin');
    $company=field('company');
    $address=field('address',3000,true);
    $tax=field('tax_id',80,true);
    $font=choice('font',array_keys(QUOTE_FONTS));
    $org=(int)$u['org'];
    $upload=$_FILES['logo']??[];
    $error=$upload['error']??UPLOAD_ERR_NO_FILE;
    $logo=null; $mime=null;
    if ($error!==UPLOAD_ERR_NO_FILE) {
        if ($error!==UPLOAD_ERR_OK || $upload['size']>1024*1024) fail('Choose a PNG or JPEG logo up to 1 MB.');
        $image=@getimagesize($upload['tmp_name']);
        if (!$image || $image[0]>2400 || $image[1]>2400 || !in_array($image['mime'],['image/png','image/jpeg'],true)) fail('Choose a PNG or JPEG up to 2400 pixels wide and tall.');
        $logo=file_get_contents($upload['tmp_name']);
        $mime=$image['mime'];
    }
    $clear=field('clear_logo',1,true)==='1';
    txn(function() use($org,$companyId,$company,$address,$tax,$font,$logo,$mime,$clear) {
        one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$org]);
        if (one('SELECT company FROM business_companies WHERE org=? AND name=? AND company<>?',[$org,$company,$companyId])) fail('That company name is in use.');
        if (one('SELECT company FROM business_companies WHERE org=? AND company=?',[$org,$companyId])) {
            query('UPDATE business_companies SET name=?,address=?,tax_id=?,font=? WHERE org=? AND company=?',[$company,$address,$tax,$font,$org,$companyId]);
            if ($clear || $logo!==null) query('UPDATE business_companies SET logo=?,logo_mime=? WHERE org=? AND company=?',[$logo,$mime,$org,$companyId]);
        } else {
            query('INSERT INTO business_companies(org,company,name,address,tax_id,font,logo,logo_mime) VALUES(?,?,?,?,?,?,?,?)',[$org,$companyId,$company,$address,$tax,$font,$logo,$mime]);
        }
        advanceBusinessWorkspace($org);
    });
}

function saveBusinessOffer(array $job,int $actor): void {
    $jobId=(int)$job['id'];
    $vendor=businessCatalogItem((int)$job['org'],number('vendor'),['vendor'],(int)$job['company']);
    $specs=field('specs',500);
    // A supplied configuration key gives team members a stable comparison label for differently worded offers.
    $configuration=field('configuration_key',180,true)?:$specs;
    $normalized=trim(preg_replace('/[^\pL\pN]+/u',' ',strtolower($configuration))??'');
    if ($normalized==='') fail('Enter a meaningful configuration or part number.');
    $hash=hash('sha256',$normalized);
    $unit=businessMoney(field('unit_amount'));
    $valid=day('valid_until');
    $different=$valid>=indiaToday() && one('SELECT id FROM business_offers WHERE job=? AND vendor=? AND spec_hash=? AND unit_amount<>? AND valid_until>=DATE(UTC_TIMESTAMP() + INTERVAL 330 MINUTE) LIMIT 1',[$jobId,$vendor['id'],$hash,$unit]);
    query('INSERT INTO business_offers(job,vendor,author,unit_amount,specs,spec_hash,valid_until,lead_time,note,created) VALUES(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
        [$jobId,$vendor['id'],$actor,$unit,$specs,$hash,$valid,field('lead',180,true),field('details',4000,true)]);
    businessEvent($job,$actor,$different?'Vendor price discrepancy':'Vendor offer recorded',$vendor['name'].' · '.$job['currency'].' '.businessAmount($unit));
    if ($different) addAlerts(platformRecipients(),'operations','Vendor price discrepancy','/?p=operations','Same vendor and configuration reported different active prices.');
    if ($different) query("INSERT INTO operational_incidents(fingerprint,component,first_seen,last_seen,last_notified) VALUES(?,'Vendor price discrepancy',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_seen=VALUES(last_seen),occurrences=occurrences+1,resolved=NULL",
        [hash('sha256','vendor-offer|'.$job['org'].'|'.$jobId.'|'.$vendor['id'].'|'.$hash)]);
}

function quoteLine(string $name,string $specs,int $unit,int $quantity): array {
    if ($quantity>10000) fail('Use a quantity of 10,000 or less per line.');
    return ['name'=>$name,'specs'=>$specs,'unit'=>$unit,'quantity'=>$quantity,'amount'=>$unit*$quantity];
}

function issueBusinessQuote(array $u,array $job): void {
    $id=(int)$job['id'];
    $org=(int)$u['org'];
    $offerId=number('offer',0);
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
    $cost=(int)($offer['unit_amount']??0);
    $unit=$custom!==''?businessMoney($custom):intdiv($cost*(10000+$markup)+5000,10000);
    $specs=field('customer_specs',1500,true)?:($offer['specs']??$product['details']);
    $lines=[quoteLine($product['name'],$specs,$unit,number('quantity'))];
    for ($index=1;$index<=3;$index++) {
        $label=field('line_name_'.$index,180,true);
        if ($label==='') continue;
        $lines[]=quoteLine($label,field('line_specs_'.$index,500,true),businessMoney(field('line_price_'.$index)),number('line_qty_'.$index));
    }
    $subtotal=array_sum(array_column($lines,'amount'));
    // Split quotient and remainder to keep fixed-point calculations within the integer range.
    $taxAmount=intdiv($subtotal,10000)*$tax+intdiv(($subtotal%10000)*$tax+5000,10000);
    $brand=businessCompany($org,(int)$job['company'],true);
    $valid=day('valid_until');
    if ($valid<indiaToday()) fail('Enter a quotation expiry date on or after today.');
    $snapshot=[
        'company'=>$brand['name'],'address'=>$brand['address']??'','tax_id'=>$brand['tax_id']??'','font'=>$brand['font']??'sans',
        'customer'=>$customer['name'],'customer_address'=>field('customer_address',3000,true),
        'customer_email'=>$customer['email'],'currency'=>$job['currency'],'valid_until'=>$valid,
        'lines'=>$lines,'subtotal'=>$subtotal,'tax_rate'=>$tax,'tax'=>$taxAmount,'total'=>$subtotal+$taxAmount,
        'terms'=>field('terms',5000,true),
        'tax_mode'=>isset($_POST['tax_mode'])?choice('tax_mode',['GST','IGST','CGST_SGST']):'GST',
        'place_of_supply'=>field('place_of_supply',100,true),
        'customer_tax_id'=>field('customer_tax_id',80,true),
    ];
    query('INSERT INTO business_quotes(job,author,snapshot,logo,logo_mime,created) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',
        [$id,$u['id'],json_encode($snapshot,JSON_THROW_ON_ERROR),$brand['logo']??null,$brand['logo_mime']??null]);
    $quote=(int)db()->lastInsertId();
    query("UPDATE business_jobs SET state='Quoted',party=? WHERE id=?",[$customer['id'],$id]);
    businessEvent($job,(int)$u['id'],'Quotation issued','Quotation AZ-'.str_pad((string)$quote,6,'0',STR_PAD_LEFT).($offer?' · Vendor offer #'.$offerId:''));
}

function businessQuoteRecord(array $u,int $id): array {
    $quote=one('SELECT q.* FROM business_quotes q JOIN business_jobs j ON j.id=q.job WHERE q.id=? AND j.org=?',[$id,$u['org']]);
    if (!$quote) fail('Quotation unavailable.');
    businessJob($u,(int)$quote['job'],'quote');
    return $quote;
}

function businessQuoteLogo(array $u,int $id): never {
    $quote=businessQuoteRecord($u,$id);
    if (!$quote['logo'] || !in_array($quote['logo_mime'],['image/png','image/jpeg'],true)) {
        http_response_code(404); exit;
    }
    header('Content-Type: '.$quote['logo_mime']);
    echo $quote['logo']; exit;
}

function businessQuoteDocument(array $u,int $id): void {
    $row=businessQuoteRecord($u,$id);
    $quote=json_decode($row['snapshot'],true,512,JSON_THROW_ON_ERROR);
    $reference='AZ-'.str_pad((string)$id,6,'0',STR_PAD_LEFT);
    $font=isset(QUOTE_FONTS[$quote['font']])?$quote['font']:'sans';
    $embedded=androidBusinessView();
    echo '<main class="quote-document quote-'.h($font).($embedded?' embedded':'').'"><nav class="quote-actions"><a href="/?p=quote&amp;id='.(int)$row['job'].'">Back to pricing request</a>';
    if (!$embedded) echo '<button type="button" data-print>Print or save PDF</button>';
    echo '</nav><article class="quote-paper"><header class="quote-head"><div>';
    if ($row['logo']) echo '<img class="quote-logo" alt="" src="/?p=quote_logo&amp;id='.(int)$id.'">';
    echo '<h2>'.h($quote['company']).'</h2><p>'.nl2br(h($quote['address'])).'</p>';
    if ($quote['tax_id']) echo '<p>Tax registration '.h($quote['tax_id']).'</p>';
    echo '</div><div><h1>Quotation</h1><strong>'.h($reference).'</strong><p>Issued '.h(indiaTime($row['created'],'j M Y')).'<br>Valid through '.h(indiaDate($quote['valid_until'])).'</p></div></header>';
    echo '<section class="quote-customer"><h3>Prepared for</h3><strong>'.h($quote['customer']).'</strong><p>'.nl2br(h($quote['customer_address'])).'<br>'.h($quote['customer_email']).'</p>';
    if (!empty($quote['customer_tax_id'])) echo '<p>Customer GSTIN '.h($quote['customer_tax_id']).'</p>';
    if (!empty($quote['place_of_supply'])) echo '<p>Place of supply '.h($quote['place_of_supply']).'</p>';
    echo '</section>';
    echo '<div class="table-scroll"><table class="business-table"><thead><tr><th scope="col">Item / configuration</th><th scope="col">Qty</th><th scope="col">Unit price</th><th scope="col">Amount</th></tr></thead><tbody>';
    foreach ($quote['lines'] as $line) {
        echo '<tr><td><strong>'.h($line['name']).'</strong><small>'.nl2br(h($line['specs'])).'</small></td><td>'.(int)$line['quantity'].'</td><td>'.h(businessAmount($line['unit'])).'</td><td>'.h(businessAmount($line['amount'])).'</td></tr>';
    }
    echo '</tbody></table></div><dl class="quote-totals"><dt>Taxable value</dt><dd>'.h(businessAmount($quote['subtotal'])).'</dd>';
    $mode=$quote['tax_mode']??'Tax';
    if ($mode==='CGST_SGST') {
        $split=intdiv($quote['tax'],2);
        $rate=rtrim(rtrim(number_format($quote['tax_rate']/200,3,'.',''),'0'),'.');
        echo '<dt>CGST ('.h($rate).'%)</dt><dd>'.h(businessAmount($split)).'</dd><dt>SGST ('.h($rate).'%)</dt><dd>'.h(businessAmount($quote['tax']-$split)).'</dd>';
    } else {
        echo '<dt>'.h($mode).' ('.h(businessAmount($quote['tax_rate'])).'%)</dt><dd>'.h(businessAmount($quote['tax'])).'</dd>';
    }
    echo '<dt>Total '.h($quote['currency']).'</dt><dd>'.h(businessAmount($quote['total'])).'</dd></dl>';
    if ($quote['terms']) echo '<section class="quote-terms"><h3>Commercial terms</h3><p>'.nl2br(h($quote['terms'])).'</p></section>';
    echo '</article></main>';
}
