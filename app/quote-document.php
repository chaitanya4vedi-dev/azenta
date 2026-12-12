<?php
declare(strict_types=1);

function quoteStamp(array $row): never {
    if (empty($row['stamp']) || !in_array($row['stamp_mime'],['image/png','image/jpeg'],true)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: '.$row['stamp_mime']);
    echo $row['stamp'];
    exit;
}

function quoteImageSource(array $row,string $asset,?string $shareKey,bool $pdf): string {
    if (empty($row[$asset]) || !in_array($row[$asset.'_mime']??null,['image/png','image/jpeg'],true)) return '';
    if ($pdf) return 'data:'.$row[$asset.'_mime'].';base64,'.base64_encode($row[$asset]);
    return $shareKey===null?'/?p=quote_'.$asset.'&id='.$row['id']:'/?p=quote_shared_'.$asset.'&key='.$shareKey;
}

function quoteAmount(int $minor,string $currency): string {
    if ($currency!=='INR') return businessAmount($minor);
    $whole=(string)intdiv($minor,100);
    if (strlen($whole)>3) {
        $tail=substr($whole,-3);
        $lead=substr($whole,0,-3);
        $whole=preg_replace('/\B(?=(\d{2})+$)/',',',$lead).','.$tail;
    }
    return $whole.'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT);
}

function quoteDetailsList(array $fields): void {
    foreach ($fields as $label=>$value) {
        if ($value===null || $value==='') continue;
        echo '<p class="qdl-field"><strong>'.h($label).'</strong> '.h($value).'</p>';
    }
}

function quoteTotalLines(array $quote): array {
    $totals=['Taxable value'=>$quote['subtotal']];
    $mode=$quote['tax_mode']??'Tax';
    if ($mode==='CGST_SGST') {
        $split=intdiv($quote['tax'],2);
        $rate=rtrim(rtrim(number_format($quote['tax_rate']/200,3,'.',''),'0'),'.');
        $totals['CGST ('.$rate.'%)']=$split;
        $totals['SGST ('.$rate.'%)']=$quote['tax']-$split;
    } else {
        $rate=rtrim(rtrim(number_format($quote['tax_rate']/100,2,'.',''),'0'),'.');
        $totals[$mode.' ('.$rate.'%)']=$quote['tax'];
    }
    $totals['Total '.$quote['currency']]=$quote['total'];
    return $totals;
}

function quoteNeedsFlowingText(string $text): bool {
    // Dompdf can paginate paragraphs but cannot split table cells across pages.
    return strlen($text)>600 || substr_count($text,"\n")>12;
}

function printQuotePaper(array $row,array $quote,?string $shareKey=null,bool $pdf=false): void {
    $reference=quoteReference((int)$row['id']);
    $currency=$quote['currency'];
    $logo=quoteImageSource($row,'logo',$shareKey,$pdf);
    $stamp=quoteImageSource($row,'stamp',$shareKey,$pdf);
    $issuer=$quote['prepared_by']??[];
    $signatory=$quote['signatory']??'';
    $companyAddress=$quote['address']??'';
    $customerAddress=$quote['customer_address']??'';
    $extendedCompanyAddress=$pdf && quoteNeedsFlowingText($companyAddress);
    $extendedCustomerAddress=$pdf && quoteNeedsFlowingText($customerAddress);
    echo '<article class="quote-paper qdl-paper" aria-labelledby="quotation-title">';
    echo '<header class="qdl-header"><div class="qdl-company">';
    if ($logo!=='') echo '<img class="qdl-logo" alt="" src="'.h($logo).'">';
    echo '<h2>'.h($quote['company']).'</h2>';
    if ($companyAddress!=='' && !$extendedCompanyAddress) echo '<p class="qdl-address">'.nl2br(h($companyAddress)).'</p>';
    quoteDetailsList([
        'GSTIN / Tax ID'=>$quote['tax_id']??'','Company registration'=>$quote['company_registration']??'',
        'Email'=>$quote['company_email']??'','Phone'=>$quote['company_phone']??'','Website'=>$quote['company_website']??'',
    ]);
    echo '</div><div class="qdl-identity"><h1 id="quotation-title">Quotation</h1><p class="qdl-reference">'.h($reference).'</p>';
    quoteDetailsList(['Issued'=>indiaTime($row['created'],'j M Y'),'Valid through'=>indiaDate($quote['valid_until']),'Currency'=>$currency]);
    echo '</div></header>';
    if ($extendedCompanyAddress) echo '<section class="qdl-terms"><h3 class="qdl-kicker">Company address</h3><p>'.nl2br(h($companyAddress)).'</p></section>';

    echo '<section class="qdl-parties"><div class="qdl-party"><h3 class="qdl-kicker">Prepared for</h3><p class="qdl-party-name">'.h($quote['customer']).'</p>';
    if ($customerAddress!=='' && !$extendedCustomerAddress) echo '<p class="qdl-address">'.nl2br(h($customerAddress)).'</p>';
    quoteDetailsList([
        'GSTIN / Tax ID'=>$quote['customer_tax_id']??'','Email'=>$quote['customer_email']??'','Phone'=>$quote['customer_phone']??'',
    ]);
    echo '</div><div class="qdl-party"><h3 class="qdl-kicker">Quotation details</h3>';
    if (!empty($issuer['name']) || !empty($row['issuer_name'])) {
        quoteDetailsList([
            'Prepared by'=>$issuer['name']??$row['issuer_name']??'',
            'Designation'=>$issuer['designation']??'','Employee ID'=>$issuer['employee_id']??'',
            'Email'=>$issuer['email']??'','Phone'=>$issuer['phone']??'',
        ]);
    }
    quoteDetailsList(['Place of supply'=>$quote['place_of_supply']??'','Buyer reference'=>$quote['buyer_reference']??'']);
    echo '</div></section>';
    if ($extendedCustomerAddress) echo '<section class="qdl-terms"><h3 class="qdl-kicker">Customer address</h3><p>'.nl2br(h($customerAddress)).'</p></section>';

    echo '<section class="qdl-items"><h3 class="qdl-kicker">Items and pricing</h3>';
    echo '<table class="qdl-lines" role="table"><thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">Item / description</th><th scope="col" role="columnheader">HSN / SAC</th><th scope="col" role="columnheader">Qty</th><th scope="col" role="columnheader">Unit price</th><th scope="col" role="columnheader">Amount</th></tr></thead><tbody role="rowgroup">';
    $extendedItems=[];
    foreach ($quote['lines'] as $index=>$line) {
        echo '<tr role="row"><td class="qdl-item" role="cell"><strong>'.($index+1).'. '.h($line['name']).'</strong>';
        $specs=$line['specs']??'';
        if ($pdf && quoteNeedsFlowingText($specs)) {
            $extendedItems[$index]=$line;
            echo '<small>See detailed specifications.</small>';
        } elseif ($specs!=='') echo '<small>'.nl2br(h($specs)).'</small>';
        echo '</td><td class="qdl-code" role="cell" data-label="HSN / SAC">'.h(($line['hsn']??'')?:'–').'</td>';
        echo '<td role="cell" data-label="Quantity">'.h($line['quantity']).(!empty($line['unit_label'])?' '.h($line['unit_label']):'').'</td>';
        echo '<td role="cell" data-label="Unit price">'.h(quoteAmount($line['unit'],$currency)).'</td>';
        echo '<td role="cell" data-label="Amount">'.h(quoteAmount($line['amount'],$currency)).'</td></tr>';
    }
    echo '</tbody></table></section>';

    echo '<section class="qdl-finance" aria-label="Quotation totals"><table class="qdl-totals">';
    foreach (quoteTotalLines($quote) as $label=>$value) {
        echo '<tr><th scope="row">'.h($label).'</th><td>'.h(quoteAmount($value,$currency)).'</td></tr>';
    }
    echo '</table></section>';

    if ($extendedItems) {
        echo '<section class="qdl-terms"><h3 class="qdl-kicker">Detailed specifications</h3>';
        foreach ($extendedItems as $index=>$line) {
            echo '<p><strong>'.($index+1).'. '.h($line['name']).'</strong></p><p>'.nl2br(h($line['specs'])).'</p>';
        }
        echo '</section>';
    }
    if (!empty($quote['payment_terms']) || !empty($quote['delivery_terms']) || !empty($quote['terms'])) {
        echo '<section class="qdl-terms"><h3 class="qdl-kicker">Commercial terms</h3>';
        quoteDetailsList(['Payment'=>$quote['payment_terms']??'','Delivery'=>$quote['delivery_terms']??'']);
        if (!empty($quote['terms'])) echo '<p>'.nl2br(h($quote['terms'])).'</p>';
        echo '</section>';
    }
    echo '<footer class="qdl-attestation"><div><strong>For '.h($quote['company']).'</strong>';
    if ($stamp!=='') echo '<div><img class="qdl-stamp" alt="Company stamp" src="'.h($stamp).'"></div>';
    if ($signatory!=='') echo '<p>'.h($signatory).'</p>';
    echo '<p class="qdl-signature">Authorised signatory</p>';
    echo '</div></footer></article>';
}

function businessQuoteDocument(array $row,?array $u,?string $shareKey=null): void {
    $id=(int)$row['id'];
    $quote=json_decode($row['snapshot'],true,512,JSON_THROW_ON_ERROR);
    $embedded=androidBusinessView();
    $pdf=$shareKey===null?'/?p=quote_pdf&id='.$id:'/?p=quote_shared_pdf&key='.$shareKey;
    echo '<main class="quote-document'.($embedded?' embedded':'').'"><nav class="quote-actions" aria-label="Quotation actions">';
    if ($u) echo '<a href="/?p=quote&amp;id='.(int)$row['job'].'">Back to quotation work</a><a href="#share-quotation">Customer link</a><a href="#quotation-delivery">Quotation delivery</a><a href="#product-shipment">Product shipment</a>';
    if ($embedded && $u) {
        echo '<a class="qdl-download" href="'.h($pdf.'&preview=1').'">Preview A4 PDF</a>';
        echo '<a href="'.h($pdf.'&share=1').'">Share PDF</a>';
        echo '<a href="'.h($pdf).'">Save PDF</a>';
    } elseif (!$embedded) {
        echo '<a class="qdl-download" href="'.h($pdf).'" download>Download PDF</a>';
        echo '<button type="button" data-print>Print</button>';
    }
    echo '</nav>';
    printQuotePaper($row,$quote,$shareKey);
    if ($u) {
        echo '<div id="share-quotation">';
        quoteShareControls($u,$id,(int)$row['job'],$quote);
        echo '</div>';
        quotationDeliveryPanel($u,$id,(int)$row['job']);
        quotationShipmentPanel($u,$id,(int)$row['job'],$quote);
    }
    echo '</main>';
}

function quotationShipmentPanel(array $u,int $id,int $jobId,array $quote): void {
    $job=businessJob($u,$jobId,'quote');
    $events=quotationShipments($jobId,$id);
    $last=$events[0]??null;
    echo '<section class="panel" id="product-shipment"><div class="command-section-heading"><h2>Product shipment</h2><span class="command-state">'
        .h($last['event']??'Awaiting dispatch').'</span></div>';
    quoteDetailsList(['Destination company'=>$quote['customer'],'Destination address'=>$quote['customer_address']??'']);
    if (businessWritable($u) && businessCanWork($u,$job) && ($last['event']??null)!=='Products delivered') {
        $dispatch=$last===null;
        form('quote_record_shipment',['quotation'=>$id,'request_id'=>bin2hex(random_bytes(16)),
            'shipment_revision'=>$last['id']??0,'stage'=>$dispatch?'dispatch':'deliver']);
        input($dispatch?'Carrier and tracking reference':'Received by or proof of delivery reference','details');
        area('Notes','remark','',false);
        endform($dispatch?'Record dispatch':'Record delivery');
    }
    foreach ($events as $event) presentBusinessEvent($event);
    echo '</section>';
}

function quotationDeliveryPanel(array $u,int $id,int $jobId): void {
    $job=businessJob($u,$jobId,'quote');
    echo '<section class="panel" id="quotation-delivery"><h2>Customer delivery</h2>';
    if (businessWritable($u) && businessCanWork($u,$job)) {
        echo '<p>Share the PDF or customer link, then record when you sent it. Your team will receive an update.</p>';
        form('quote_record_delivery',['quotation'=>$id,'request_id'=>bin2hex(random_bytes(16))]);
        selectBox('Delivery method','method',choices(['Email','WhatsApp','In person','Other']));
        input('Recipient name or address','contact_person');
        input('Sent date and time (IST, defaults to now)','contact_at','datetime-local',false);
        area('Delivery remark or message reference','details','',false);
        endform('Done · Record delivery');
    }
    [$events,$page]=queryPage('SELECT e.*,u.name',' FROM business_events e LEFT JOIN users u ON u.id=e.author
        WHERE e.job=? AND e.event=\'Quotation delivery recorded\' AND JSON_UNQUOTE(JSON_EXTRACT(e.metadata,\'$.quotation\'))=?',
        ' ORDER BY e.id DESC',[$jobId,$id],'delivery_page');
    if (!$events) echo '<p>No delivery recorded yet.</p>';
    foreach ($events as $event) presentBusinessEvent($event);
    webPagination($page,'delivery_page','Delivery history');
    echo '</section>';
}

function businessQuotePdf(array $row): never {
    $quote=json_decode($row['snapshot'],true,512,JSON_THROW_ON_ERROR);
    $reference=quoteReference((int)$row['id']);
    session_write_close();
    $pdf=renderBusinessPdf(fn()=>printQuotePaper($row,$quote,null,true),'Quotation '.$reference,$reference);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="Azenta-Quotation-'.$reference.'.pdf"');
    header('Content-Length: '.strlen($pdf));
    echo $pdf;
    exit;
}

function renderBusinessPdf(callable $printPaper,string $title,string $reference,string $extraStyles=''): string {
    $temp=sys_get_temp_dir().'/azenta-document-'.bin2hex(random_bytes(10));
    if (!mkdir($temp,0700)) throw new RuntimeException('PDF storage unavailable.');
    try {
        require_once dirname(__DIR__).'/vendor/autoload.php';
        $renderer=new Dompdf\Dompdf([
            'isRemoteEnabled'=>false,'isPhpEnabled'=>false,'isJavascriptEnabled'=>false,
            'isFontSubsettingEnabled'=>true,
            'fontDir'=>$temp,'fontCache'=>$temp,'tempDir'=>$temp,
            'chroot'=>[__DIR__.'/fonts',$temp],
            'defaultFont'=>'ManropePrint',
            'fontHeightRatio'=>0.93,
        ]);
        $styles=file_get_contents(__DIR__.'/quote-pdf.css');
        $fontUrl='file://'.__DIR__.'/fonts/';
        $styles='@font-face{font-family:ManropePrint;src:url("'.$fontUrl.'Manrope-Regular.ttf")} '.
            '@font-face{font-family:ManropePrint;src:url("'.$fontUrl.'Manrope-Bold.ttf");font-weight:700} '.$styles;
        ob_start();
        try {
            $printPaper();
            $paper=ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $renderer->setPaper('A4','portrait');
        $renderer->loadHtml('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>'.h($title).
            '</title><style>'.$styles.$extraStyles.'</style></head><body>'.$paper.'</body></html>','UTF-8');
        $renderer->render();
        $canvas=$renderer->getCanvas();
        $font=$renderer->getFontMetrics()->getFont('ManropePrint','normal');
        $canvas->page_text(43,$canvas->get_height()-32,$reference.'   /   {PAGE_NUM} of {PAGE_COUNT}',$font,8,[0.33,0.39,0.44]);
        $pdf=$renderer->output();
    } finally {
        foreach (new FilesystemIterator($temp) as $path) {
            if ($path->isFile() || $path->isLink()) unlink($path->getPathname());
        }
        rmdir($temp);
    }
    return $pdf;
}
