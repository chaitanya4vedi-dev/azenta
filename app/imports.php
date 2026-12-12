<?php
declare(strict_types=1);

const IMPORT_LIMIT=10000;
const IMPORT_COLUMNS=['kind','external_id','name','phone','email','details','party_id','party_kind','currency','amount','balance','due','invoice_date'];
const TALLY_STOCK_DETAILS=['alias'=>'Alias','standard_selling_rate'=>'StandardPrice',
    'standard_cost_rate'=>'StandardCost','opening_rate'=>'OpeningRate','opening_value'=>'OpeningValue'];
const TALLY_PARTY_DETAILS=['mailing_name'=>'MailingName','city'=>'City','state'=>'LedStateName',
    'postal_code'=>'PinCode','country'=>'CountryName','website'=>'Website','gst_registration_type'=>'GSTRegistrationType'];

const TALLY_PARTY_EXTRA=['credit_period'=>'CreditPeriod','credit_limit'=>'CreditLimit','bill_wise'=>'IsBillWiseOn',
    'opening_balance'=>'OpeningBalance','closing_balance'=>'ClosingBalance','ledger_currency'=>'CurrencyName','company_registration'=>'CIN',
    'pan'=>'IncomeTaxNumber','fax'=>'LedgerFax','contact_designation'=>'LedgerDesignation'];
const TALLY_STOCK_EXTRA=['gst_applicable'=>'GSTApplicable','gst_type_of_supply'=>'GSTTypeOfSupply',
    'gst_taxability'=>'GSTTaxability','closing_value'=>'ClosingValue','closing_rate'=>'ClosingRate',
    'gst_supply_classification'=>'GSTClassification','costing_method'=>'CostingMethod','valuation_method'=>'ValuationMethod'];
const TALLY_COMPANY_FACTS=['name'=>'Tally company name','mailing_name'=>'Mailing name','address'=>'Address','state'=>'State',
    'postal_code'=>'Postal code','country'=>'Country','pan'=>'PAN','registration'=>'CIN','gst_registrations'=>'GST registrations',
    'profile_email'=>'Email','profile_phone'=>'Phone','mobile'=>'Mobile','fax'=>'Fax','website'=>'Website',
    'books_from'=>'Books beginning date','financial_year_from'=>'Financial year start'];

function tallyPan(SimpleXMLElement $node): string {
    $value=strtoupper(tallyTag($node,['INCOMETAXNUMBER','PAN','PANNUMBER']));
    return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/D',$value)?$value:'';
}

function tallyDetailFields(SimpleXMLElement $node,array $mapping): array {
    $details=[];
    foreach ($mapping as $key=>$method) {
        $value=tallyTag($node,[strtoupper($method)]);
        if ($value!=='') $details[$key]=$value;
    }
    return $details;
}

function importText(mixed $value,int $max,bool $required=false): string {
    if (!is_scalar($value) && $value!==null) fail('An import field contains an invalid value.');
    $value=trim((string)$value);
    if (($required && $value==='') || strlen($value)>$max || !preg_match('//u',$value) || str_contains($value,"\0")) fail('An import field is missing, too long or uses an unsupported encoding.');
    return $value;
}

function importHeader(string $name): string {
    $name=strtolower(trim($name));
    $name=preg_replace('/[^a-z0-9]+/','_',$name);
    return match(trim($name,'_')) {
        'id','guid','external_identifier','contact_id','customer_id','vendor_id','item_id','product_id','invoice_id','bill_id','sku','voucher_number','voucher_no','invoice_number','invoice_no','bill_number','bill_no','internal_reference','reference_number','reference_no','ref_no','ref_number','bill_ref','bill_reference','bill_reference_no','transaction_number'=>'external_id',
        'customer_name','vendor_name','contact_name','item_name','product_name','invoice_name','bill_name','ledger_name','display_name','party_name','stock_item','item','product','billing_name','account_name','company_name','name_of_party','party_ledger','particulars','stock_item_name','supplier_name'=>'name',
        'mobile','mobile_phone','phone_number','contact_phone','mobile_number','phone_1','primary_phone','telephone','ledgerphone','ledgermobile'=>'phone',
        'email_address','contact_email'=>'email',
        'description','notes','specifications'=>'details',
        'party_external_id','ledger_id','customer_reference','vendor_reference'=>'party_id',
        'due_date','invoice_date_due','payment_due_date','due_on','due_as_on','bill_due_date'=>'due',
        'bill_date','document_date','issued_on','issue_date','voucher_date','invoice_date'=>'invoice_date',
        'outstanding','outstanding_amount','pending_amount','amount_residual','amount_due','balance_due','closing_balance','outstanding_balance','open_balance','pending','closing_amount','balance_amount','residual_amount'=>'balance',
        'total','total_amount','invoice_amount','bill_amount','amount_total','original_amount','opening_amount','gross_amount','opening_balance','opening_bill_amount'=>'amount',
        'currency_code'=>'currency',
        'record_type','data_type'=>'kind',
        'contact_type'=>'party_kind',
        default=>trim($name,'_'),
    };
}

function importTabular(iterable $rows,string $kind,string $currency): array {
    $header=null; $records=[];
    foreach ($rows as $values) {
        if (!array_filter($values,fn($value)=>trim((string)$value)!=='')) continue;
        if ($header===null) {
            $header=[]; $used=[];
            foreach ($values as $value) {
                $original=importText($value,100,true);
                $name=importHeader($original);
                if (isset($used[$name])) $name='source_'.$original;
                if (isset($used[$name])) fail('Import column names must be unique.');
                $used[$name]=true; $header[]=$name;
            }
            if (count($header)>100 || !isset($used['external_id'])) fail('Include an external ID column containing stable source record IDs.');
            continue;
        }
        if (count($values)>count($header) || count($records)>=IMPORT_LIMIT) fail('Check the column count or split the export into files of up to '.IMPORT_LIMIT.' rows.');
        $record=array_combine($header,array_pad($values,count($header),''));
        if ($kind!=='combined') $record['kind']=$kind;
        $record['currency']=($record['currency']??'')?:$currency;
        $records[]=$record;
    }
    return $records;
}

function csvImportRows(string $path): Generator {
    $stream=fopen($path,'rb');
    if (!$stream) fail('The export could not be read.');
    try {
        $first=fgets($stream);
        if ($first===false) return;
        $delimiters=[","=>count(str_getcsv($first,',','"','')),"\t"=>count(str_getcsv($first,"\t",'"','')),";"=>count(str_getcsv($first,';','"',''))];
        arsort($delimiters);
        $delimiter=array_key_first($delimiters);
        rewind($stream);
        while (($row=fgetcsv($stream,0,$delimiter,'"',''))!==false) {
            $row[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$row[0]);
            yield $row;
        }
    } finally { fclose($stream); }
}

function businessXml(string $data): SimpleXMLElement {
    if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i',str_replace("\0",'',$data))) fail('XML document type declarations are unsupported.');
    $xml=simplexml_load_string($data,SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    if ($xml===false) fail('The XML export is invalid.');
    return $xml;
}

function tallyUnicodeEncoding(string $data): ?string {
    if (str_starts_with($data,"\xFF\xFE") || preg_match('/^(?:[ \r\n\t]\x00)*<\x00/',$data)) return 'UTF-16LE';
    if (str_starts_with($data,"\xFE\xFF") || preg_match('/^(?:\x00[ \r\n\t])*\x00</',$data)) return 'UTF-16BE';
    return null;
}

function tallyExportXml(string $data): SimpleXMLElement {
    $encoding=tallyUnicodeEncoding($data);
    if ($encoding) {
        if (!function_exists('iconv')) fail('PHP iconv is required to read Unicode Tally exports.');
        $bom=substr($data,0,2);
        $converted=@iconv($encoding,'UTF-8',($bom==="\xFF\xFE" || $bom==="\xFE\xFF")?substr($data,2):$data);
        if ($converted===false) fail('Tally returned an invalid Unicode export.');
        $data=preg_replace('/^(<\?xml[^>]*\bencoding\s*=\s*["\x27])UTF-16(?:LE|BE)?(["\x27])/i','${1}UTF-8$2',$converted)??$converted;
    } elseif (preg_match('//u',$data)!==1 && !preg_match('/^\s*<\?xml[^>]*\bencoding\s*=/i',$data)
            && !str_contains($data,"\0") && function_exists('iconv')) {
            // Older exports can mix individual Windows-1252 bytes into an undeclared UTF-8 response.
            $data=preg_replace_callback('/(?:[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3})(*SKIP)(*F)|[\x80-\xFF]/',
                static fn(array $match): string=>@iconv('Windows-1252','UTF-8',$match[0])?:$match[0],$data)??$data;
    }
    // Tally can emit U+0004/U+0005 markers in master and Day Book XML exports.
    return businessXml(preg_replace('/[\x04\x05]|&#(?:0*[45]|x0*[45]);/i','',$data)??$data);
}

function excelImportRows(string $path,int $sheetNumber=1): Generator {
    if (!class_exists(ZipArchive::class)) fail('This server requires PHP Zip support for XLSX. Excel CSV exports are also accepted.');
    $zip=new ZipArchive();
    if ($zip->open($path)!==true) fail('The workbook could not be opened.');
    try {
        $read=static function(string $name,bool $optional=false) use($zip): ?SimpleXMLElement {
            $entry=$zip->statName($name);
            if (!$entry && $optional) return null;
            if (!$entry || $entry['size']>16*1024*1024) fail('The workbook sheet is missing or too large.');
            $contents=$zip->getFromName($name);
            if ($contents===false) fail('The workbook could not be read.');
            return businessXml($contents);
        };
        $shared=[];
        $strings=$read('xl/sharedStrings.xml',true);
        foreach ($strings?->xpath('//*[local-name()="si"]')??[] as $entry) {
            $shared[]=implode('',array_map('strval',$entry->xpath('.//*[local-name()="t"]')));
        }
        $sheet=$read('xl/worksheets/sheet'.$sheetNumber.'.xml');
        foreach ($sheet->xpath('//*[local-name()="row"]') as $entry) {
            $row=[];
            foreach ($entry->xpath('./*[local-name()="c"]') as $cell) {
                if (!preg_match('/^([A-Z]{1,3})[1-9]\d*$/D',(string)$cell['r'],$match)) fail('The workbook contains an invalid cell address.');
                $column=0;
                foreach (str_split($match[1]) as $letter) $column=$column*26+ord($letter)-64;
                if ($column>100) fail('Import up to 100 columns per sheet.');
                $value=(string)($cell->xpath('./*[local-name()="v"]')[0]??'');
                $row[$column-1]=match((string)$cell['t']) {
                    's'=>$shared[(int)$value]??'',
                    'inlineStr'=>implode('',array_map('strval',$cell->xpath('.//*[local-name()="t"]'))),
                    default=>$value,
                };
            }
            if ($row) yield array_replace(array_fill(0,max(array_keys($row))+1,''),$row);
        }
    } finally { $zip->close(); }
}

function importDate(mixed $value,string $label='due date'): ?string {
    if ($value===null || $value===false || $value==='') return null;
    $value=importText($value,32);
    if (ctype_digit($value) && (int)$value>=61 && (int)$value<=2958465 && strlen($value)<8) {
        return (new DateTimeImmutable('1899-12-30'))->modify('+'.(int)$value.' days')->format('Y-m-d');
    }
    foreach (['Y-m-d','Ymd','d-M-Y','j-M-Y','d-M-y','j-M-y','d-m-Y','j-n-Y','d/m/Y','j/n/Y','d/m/y','j/n/y'] as $format) {
        $date=DateTimeImmutable::createFromFormat('!'.$format,$value);
        if ($date && strcasecmp($date->format($format),$value)===0 && (int)$date->format('Y')>=1000) return $date->format('Y-m-d');
    }
    fail('An invoice has an invalid '.$label.'. Use YYYY-MM-DD.');
}

function importAmount(mixed $value): int {
    $value=importText($value,40,true);
    $value=trim(preg_replace('/^(?:[₹$€£]|(?:INR|USD|EUR|GBP|AED|SGD|CAD|AUD)\s+)/u','',$value)??'');
    $value=trim(preg_replace('/\s+(?:Dr|Cr|INR|USD|EUR|GBP|AED|SGD|CAD|AUD)$/iD','',$value)??'');
    if (str_contains($value,',')) {
        if (!preg_match('/^-?(?:\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})+,\d{3})(?:\.\d+)?$/D',$value)) {
            fail('Use a decimal point and recognizable thousands grouping for invoice amounts.');
        }
        $value=str_replace(',','',$value);
    }
    if (preg_match('/^(-?\d+\.\d{2})0+$/D',$value,$match)) $value=$match[1];
    if (str_starts_with($value,'-')) $value=substr($value,1);
    return businessMoney($value,true);
}

function tallyHierarchy(SimpleXMLElement $xml,string $tag): array {
    $parents=[];
    foreach ($xml->xpath('//'.$tag)?:[] as $node) {
        $name=trim((string)$node['NAME'])?:tallyTag($node,['NAME']);
        if ($name==='') $name=trim((string)($node->xpath('./NAME.LIST/NAME')[0]??''));
        if ($name!=='') $parents[strtolower($name)]=strtolower(tallyTag($node,['PARENT']));
    }
    return $parents;
}

function tallyAncestor(string $name,array $parents,array $types): ?string {
    $name=strtolower(trim($name));
    $seen=[];
    while ($name!=='' && !isset($seen[$name])) {
        if (isset($types[$name])) return $types[$name];
        $seen[$name]=true;
        $name=$parents[$name]??'';
    }
    return null;
}

function tallyExportRows(SimpleXMLElement $xml,string $kind,string $currency,?string $partyKind=null,array $groups=[]): array {
    $records=[];
    $groups+=tallyHierarchy($xml,'GROUP');
    $ledgers=$xml->xpath('//LEDGER');
    foreach ($ledgers as $node) {
        $name=trim((string)($node['NAME']?:$node->NAME));
        $parent=(string)$node->PARENT;
        $type=tallyAncestor($parent,$groups,['sundry creditors'=>'vendor','sundry debtors'=>'customer'])??match(true) {
            stripos($parent,'creditor')!==false=>'vendor',
            stripos($parent,'debtor')!==false=>'customer',
            default=>in_array($kind,['customer','vendor','contact'],true)?$kind:null,
        };
        if (!$type || ($kind!=='combined' && $kind!==$type)) continue;
        $primaryAddress=implode("\n",array_map('strval',$node->xpath('./ADDRESS.LIST/ADDRESS | ./ADDRESS[not(*)]')?:[]));
        $addresses=array_map('strval',$node->xpath('.//ADDRESS'));
        $pan=tallyPan($node);
        $extra=tallyDetailFields($node,TALLY_PARTY_DETAILS+TALLY_PARTY_EXTRA);
        unset($extra['pan']);
        if ($pan!=='') $extra['pan']=$pan;
        $gstin=tallyTag($node,['PARTYGSTIN','GSTIN','GSTREGISTRATIONNUMBER']);
        $records[]=['kind'=>$type,'external_id'=>(string)$node->GUID?:$name,'name'=>$name,
            'phone'=>(string)$node->LEDGERMOBILE?:((string)$node->LEDGERPHONE?: (string)$node->PHONE),
            'email'=>(string)$node->EMAIL,'details'=>implode("\n",$addresses),'parent'=>$parent,'gstin'=>$gstin,
            'mobile'=>(string)$node->LEDGERMOBILE,'landline'=>(string)$node->LEDGERPHONE,'contact_person'=>(string)$node->LEDGERCONTACT]
            +($primaryAddress!==''?['billing_address'=>$primaryAddress]:[])+$extra;
    }
    if (in_array($kind,['combined','product'],true)) {
        foreach ($xml->xpath('//STOCKITEM') as $node) {
            $name=trim((string)($node['NAME']?:$node->NAME));
            $partNumber=tallyTag($node,['PARTNO','PARTNUMBER','SKU']);
            if ($partNumber==='') $partNumber=trim((string)($node->xpath('./PARTNO.LIST/PARTNO')[0]??''));
            $product=['external_id'=>(string)$node->GUID?:$name,'name'=>$name,'details'=>(string)$node->DESCRIPTION,
                'sku'=>$partNumber,'group'=>(string)$node->PARENT,'category'=>(string)$node->CATEGORY,
                'unit'=>(string)$node->BASEUNITS,'additional_units'=>(string)$node->ADDITIONALUNITS,
                'hsn'=>tallyStockHsn($node),'opening_balance'=>(string)$node->OPENINGBALANCE,
                'closing_balance'=>(string)$node->CLOSINGBALANCE];
            $taxDetails=[];
            foreach ($node->xpath('./GSTDETAILS.LIST')?:[] as $tax) {
                $rates=[];
                foreach ($tax->xpath('.//RATEDETAILS.LIST')?:[] as $rate) {
                    $head=tallyTag($rate,['GSTRATEDUTYHEAD']);
                    $value=tallyTag($rate,['GSTRATE']);
                    if ($head!=='' && $value!=='') $rates[]=['component'=>$head,'rate'=>$value];
                }
                $entry=tallyDetailFields($tax,['applicable_from'=>'ApplicableFrom','taxability'=>'Taxability','hsn'=>'HSNCode']);
                if ($rates) $entry['rates']=$rates;
                if ($entry) $taxDetails[]=$entry;
            }
            $hsnHistory=[];
            foreach ($node->xpath('./HSNDETAILS.LIST')?:[] as $detail) {
                $code=tallyTag($detail,['HSNCODE','HSN']);
                if (!preg_match('/^(?:\d{4}|\d{6}|\d{8})$/D',$code)) continue;
                try { $date=importDate(tallyTag($detail,['APPLICABLEFROM']),'HSN effective date'); }
                catch (InputError) { continue; }
                $hsnHistory[]=['code'=>$code,'applicable_from'=>$date,'description'=>tallyTag($detail,['HSNDESCRIPTION'])];
            }
            if ($name!=='') $records[]=['kind'=>'product']+$product+tallyDetailFields($node,TALLY_STOCK_DETAILS+TALLY_STOCK_EXTRA)
                +($hsnHistory?['hsn_history'=>$hsnHistory]:[])
                +($taxDetails?['gst_rate_history'=>$taxDetails]:[]);
        }
    }
    if (in_array($kind,['combined','bill'],true)) {
        $records=[...$records,...tallyVoucherRows($xml,$currency)];
        foreach ($xml->xpath('//BILLFIXED') as $node) {
            $name=trim(tallyTag($node,['BILLNAME','BILLREF','REFERENCE']));
            $party=trim(tallyTag($node,['BILLPARTY','PARTYNAME','LEDGERNAME']));
            $line=dom_import_simplexml($node);
            $closing=tallyTag($node,['BILLCL','CLOSINGBALANCE','PENDINGAMOUNT']);
            $original=tallyTag($node,['BILLOP','OPENINGBALANCE','ORIGINALAMOUNT']);
            for ($next=$line->nextSibling;$next;$next=$next->nextSibling) {
                if ($next->nodeType!==XML_ELEMENT_NODE) continue;
                if ($next->nodeName==='BILLFIXED') break;
                if ($next->nodeName==='BILLCL' && $closing==='') $closing=trim($next->textContent);
                if ($next->nodeName==='BILLOP' && $original==='') $original=trim($next->textContent);
            }
            $billDate=tallyTag($node,['BILLDATE','INVOICEDATE','DATE']);
            $due=tallyTag($node,['BILLDUE','DUEDATE','BILLDUEDATE']);
            if (preg_match('/^\d+\s*days?$/iD',$due) && ($start=importDate($billDate))) {
                $due=(new DateTimeImmutable($start))->modify('+'.(int)$due.' days')->format('Y-m-d');
            }
            if ($closing==='' || $party==='') fail('A Tally outstanding line is missing its party or closing balance. Export the bill-wise outstanding detail.');
            $type=$partyKind??(preg_match('/\bCr$/i',trim($closing))?'vendor':'customer');
            $records[]=['kind'=>'bill','external_id'=>tallyBillKey($type,$party,$name,$billDate),
                'name'=>$name,'party_id'=>$party,'party_kind'=>$type,'party_name'=>$party,'currency'=>$currency,
                'amount'=>$original!==''?$original:$closing,'tally_amount_estimated'=>$original==='','balance'=>$closing,'due'=>$due,'invoice_date'=>$billDate];
        }
    }
    return $records;
}

function tallyTag(SimpleXMLElement $node,array $names): string {
    foreach ($names as $name) {
        $value=trim((string)$node->{$name});
        if ($value!=='') return $value;
    }
    return '';
}

function tallyStockHsn(SimpleXMLElement $item): string {
    $direct=tallyTag($item,['GSTHSNCODE','HSNCODE']);
    if (preg_match('/^(?:\d{4}|\d{6}|\d{8})$/D',$direct)) return $direct;
    $today=indiaToday();
    foreach (['HSNDETAILS.LIST','GSTDETAILS.LIST'] as $history) {
        $effective=[];
        foreach ($item->xpath('./'.$history) as $detail) {
            try { $from=importDate(tallyTag($detail,['APPLICABLEFROM']),'HSN effective date')??''; }
            catch (InputError) { continue; }
            if ($from<=$today) $effective[$from]=tallyTag($detail,['HSNCODE','HSN']);
        }
        if (!$effective) continue;
        krsort($effective,SORT_STRING);
        $code=reset($effective);
        if (preg_match('/^(?:\d{4}|\d{6}|\d{8})$/D',$code)) return $code;
        if ($code!=='') return '';
    }
    return '';
}

function tallyBillKey(string $kind,string $party,string $reference,string $date): string {
    $date=importDate($date,'invoice date')??'';
    return hash('sha256',strtolower(trim($kind)."\0".trim($party)."\0".trim($reference)."\0".$date));
}

function tallyVoucherRows(SimpleXMLElement $xml,string $currency,array $types=[]): array {
    $records=[];
    foreach ($xml->xpath('//VOUCHER') as $voucher) {
        $sourceType=tallyTag($voucher,['VOUCHERTYPENAME'])?:trim((string)$voucher['VCHTYPE']);
        $voucherType=tallyAncestor($sourceType,$types,['sales'=>'sales','purchase'=>'purchase']);
        if (!$voucherType || strcasecmp((string)$voucher->ISCANCELLED,'Yes')===0 || strcasecmp((string)$voucher->ISOPTIONAL,'Yes')===0) continue;
        $kind=$voucherType==='sales'?'customer':'vendor';
        $party=tallyTag($voucher,['PARTYLEDGERNAME','PARTYNAME']);
        $date=tallyTag($voucher,['DATE','VOUCHERDATE']);
        $number=tallyTag($voucher,['VOUCHERNUMBER','REFERENCE']);
        if ($party==='' || $number==='') continue;
        $lines=[];
        foreach ($voucher->xpath('./ALLINVENTORYENTRIES.LIST | ./INVENTORYENTRIES.LIST') as $line) {
            $item=['name'=>(string)$line->STOCKITEMNAME,'quantity'=>(string)$line->BILLEDQTY,'rate'=>(string)$line->RATE,'amount'=>(string)$line->AMOUNT];
            $hsn=tallyTag($line,['GSTHSNCODE','HSNCODE','HSN']);
            if ($hsn!=='') $item['hsn']=$hsn;
            $item+=tallyDetailFields($line,['actual_quantity'=>'ActualQty','discount'=>'Discount','order_number'=>'OrderNo',
                'description'=>'BasicUserDescription','gst_classification'=>'GSTClassification','gst_rate'=>'GSTRate']);
            $batches=[];
            $orders=[];
            foreach ($line->xpath('./BATCHALLOCATIONS.LIST') as $allocation) {
                $batch=tallyTag($allocation,['BATCHNAME']);
                $order=tallyTag($allocation,['ORDERNO']);
                if ($batch!=='') $batches[]=$batch;
                if ($order!=='') $orders[]=$order;
            }
            if ($batches) $item['batch_number']=implode(', ',array_unique($batches));
            if ($orders) $item['order_number']=implode(', ',array_unique(array_filter([$item['order_number']??'',...$orders])));
            $lines[]=$item;
        }
        $entries=$voucher->xpath('./ALLLEDGERENTRIES.LIST | ./LEDGERENTRIES.LIST');
        $ledgerLines=[];
        foreach ($entries as $entry) {
            $ledgerName=tallyTag($entry,['LEDGERNAME']);
            $ledgerAmount=tallyTag($entry,['AMOUNT']);
            if ($ledgerName!=='' && $ledgerAmount!=='' && strcasecmp($ledgerName,$party)!==0) $ledgerLines[]=['name'=>$ledgerName,'amount'=>$ledgerAmount];
        }
        foreach ($entries as $entry) {
            if (strcasecmp(tallyTag($entry,['LEDGERNAME']),$party)!==0) continue;
            $allocations=array_filter($entry->xpath('./BILLALLOCATIONS.LIST'),fn($bill)=>strcasecmp((string)$bill->BILLTYPE,'New Ref')===0);
            $allocations=$allocations?:[$entry];
            foreach ($allocations as $allocated) {
                $reference=tallyTag($allocated,['NAME','BILLNAME'])?:$number;
                $amount=tallyTag($allocated,['AMOUNT']);
                if ($amount==='') continue;
                $records[]=['kind'=>'bill','external_id'=>tallyBillKey($kind,$party,$reference,$date),
                    'name'=>$reference,'party_id'=>$party,'party_name'=>$party,'party_kind'=>$kind,'currency'=>$currency,'amount'=>$amount,
                    'details'=>(string)$voucher->NARRATION,'invoice_date'=>$date,'voucher_number'=>$number,
                    'voucher_guid'=>(string)$voucher->GUID,'voucher_type'=>$voucherType,'lines'=>$lines,'balance_unavailable'=>true]
                    +($ledgerLines?['ledger_entries'=>$ledgerLines]:[])
                    +tallyDetailFields($voucher,['party_gstin'=>'PartyGSTIN','place_of_supply'=>'PlaceOfSupply','source_reference'=>'Reference','source_reference_date'=>'ReferenceDate',
                        'carrier'=>'BasicShippedBy','destination'=>'BasicFinalDestination','dispatch_document'=>'BasicShipDocumentNo',
                        'transport_document'=>'BillOfLadingNo','vehicle_number'=>'VehicleNumber','consignee'=>'ConsigneeMailingName'])
                    +tallyDetailFields($voucher,['party_mailing_name'=>'BasicBuyerName','party_state'=>'PartyStateName',
                        'party_country'=>'CountryOfResidence','party_gst_registration_type'=>'GSTRegistrationType',
                        'dispatch_date'=>'BasicShippingDate','purchase_order'=>'BasicPurchaseOrderNo',
                        'payment_terms'=>'BasicDueDateOfPymt','e_invoice_irn'=>'IRN','e_invoice_ack_number'=>'IRNAckNo',
                        'e_invoice_ack_date'=>'IRNAckDate','e_way_bill_number'=>'EWayBillNumber','e_way_bill_date'=>'EWayBillDate',
                        'transaction_effective_date'=>'EffectiveDate','purchase_order_date'=>'BasicOrderDate',
                        'source_created_date'=>'CreatedDate','source_created_time'=>'CreatedTime',
                        'source_altered_date'=>'AlteredDate','source_altered_time'=>'AlteredTime'])
                    +tallyDetailFields($allocated,['bill_credit_period'=>'BillCreditPeriod'])
                    +tallyVoucherAddresses($voucher)
                    +(strcasecmp($sourceType,$voucherType)!==0?['voucher_type_name'=>$sourceType]:[]);
            }
        }
    }
    return $records;
}

function tallyVoucherAddresses(SimpleXMLElement $voucher): array {
    $fields=[];
    foreach (['voucher_address'=>'ADDRESS','buyer_address'=>'BASICBUYERADDRESS'] as $field=>$tag) {
        $parts=array_filter(array_map(fn($node)=>trim((string)$node),$voucher->xpath('./'.$tag.'.LIST/'.$tag.' | ./'.$tag.'[not(*)]')?:[]));
        if ($parts) $fields[$field]=implode("\n",$parts);
    }
    return $fields;
}

function readBusinessExport(string $path,string $kind,string $source,string $currency,?string $partyKind=null): array {
    $prefix=file_get_contents($path,false,null,0,64);
    if ($prefix===false) fail('The export could not be read.');
    if (str_starts_with($prefix,"PK\x03\x04")) return importTabular(excelImportRows($path),$kind,$currency);
    if ($source==='tally' && (str_starts_with(ltrim(str_replace("\xEF\xBB\xBF",'',$prefix)),'<') || tallyUnicodeEncoding($prefix))) return tallyExportRows(tallyExportXml(file_get_contents($path)),$kind,$currency,$partyKind);
    return importTabular(csvImportRows($path),$kind,$currency);
}

function importBusinessRows(int $org,?int $actor,string $source,array $records,bool $allowEmpty=false,?string $receipt=null,int $company=0): int {
    if ((!$records && !$allowEmpty) || count($records)>IMPORT_LIMIT || !isset(BUSINESS_SOURCES[$source])) fail('No supported records found, or the export exceeds the row limit.');
    $seen=[]; $catalog=[]; $bills=[]; $snapshot=null; $tallyMode=null;
    foreach ($records as $index=>$row) {
        try {
            if (!is_array($row)) fail('Invalid record.');
            $kind=strtolower(importText($row['kind']??null,12,true));
            $external=importText($row['external_id']??null,160,true);
            if ($kind==='sync_status') {
                if ($source!=='tally' || $actor!==null || $tallyMode!==null) fail('Invalid Tally sync marker.');
                if ($external==='tally-history-v1') {
                    $tallyMode='history';
                    continue;
                }
                if ($external!=='tally-outstanding-v1' || !is_int($row['outstanding_count']??null) || $row['outstanding_count']<0) fail('Invalid Tally snapshot marker.');
                $tallyMode='outstanding';
                $snapshot=$row['outstanding_count'];
                continue;
            }
            if (!in_array($kind,[...array_keys(CATALOG_TYPES),'bill'],true) && !($kind==='company' && $source==='tally' && $actor===null)) fail('Unsupported record type.');
            $key=$kind.'|'.strtolower($external);
            $row['kind']=$kind; $row['external_id']=$external;
            if (isset($seen[$key])) {
                if ($source!=='tally' || $kind!=='bill' || !isset($bills[$key]) ||
                    !empty($row['balance_unavailable'])===!empty($bills[$key]['balance_unavailable'])) {
                    fail('The same source ID appears more than once.');
                }
                $outstanding=empty($row['balance_unavailable'])?$row:$bills[$key];
                $voucher=empty($row['balance_unavailable'])?$bills[$key]:$row;
                if (!empty($outstanding['tally_amount_estimated'])) {
                    $outstanding['amount']=$voucher['amount'];
                    $outstanding['tally_amount_estimated']=false;
                }
                $bills[$key]=$outstanding+$voucher;
                unset($bills[$key]['balance_unavailable']);
                continue;
            }
            $seen[$key]=true;
            if ($kind==='bill') $bills[$key]=$row;
            else $catalog[]=$row;
        } catch (InputError $error) { fail('Source record '.($index+1).'. '.$error->getMessage()); }
    }
    if ($tallyMode==='history') {
        if ($catalog) fail('A Tally history batch can only contain invoice vouchers.');
        foreach ($bills as $row) {
            if (($row['balance_unavailable']??null)!==true || !empty($row['tally_outstanding_report'])) fail('A Tally history batch cannot update outstanding balances.');
        }
    }
    $reported=[];
    if ($snapshot!==null) {
        foreach ($bills as $row) if (($row['tally_outstanding_report']??false)===true && empty($row['balance_unavailable'])) $reported[strtolower($row['external_id'])]=true;
        if (count($reported)!==$snapshot) fail('The Tally outstanding snapshot is incomplete.');
    }
    return txn(function() use($org,$actor,$source,$catalog,$bills,$records,$receipt,$company,$snapshot,$reported,$tallyMode) {
        $workspace=one('SELECT id,expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        allow((bool)$workspace);
        $profile=businessCompany($org,$company);
        if ($receipt!==null) {
            if ($workspace['expires']<indiaToday()) fail('The workspace is read-only.');
            $received=one('SELECT row_count FROM accounting_ingress WHERE org=? AND company=? AND digest=?',[$org,$company,$receipt]);
            if ($received) return (int)$received['row_count'];
        }

        $changes=[];
        foreach ($catalog as $row) {
            if ($row['kind']==='company') {
                if (importTallyCompanyProfile($org,$company,$profile,$row)) $changes['company']=1;
                continue;
            }
            if (importCatalogRecord($org,$source,$row,$company)) $changes[$row['kind']]=($changes[$row['kind']]??0)+1;
        }
        foreach ($bills as $row) {
            if (importBillRecord($org,$source,$row,$actor,$company)) $changes['bill']=($changes['bill']??0)+1;
        }
        if ($snapshot!==null) {
            // Only previously confirmed report records are candidates; keep their last known balance.
            // Missing references could mean a payment, cancellation, date filter or report mismatch.
            $previous=rows("SELECT id,external_id,attributes FROM business_jobs WHERE org=? AND company=? AND kind='bill' AND source='tally' AND balance>0
                AND JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.tally_outstanding_report'))='true'
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.tally_outstanding_unconfirmed')),'false')<>'true'",[$org,$company]);
            foreach ($previous as $old) {
                if (isset($reported[strtolower($old['external_id'])])) continue;
                $attributes=json_decode($old['attributes'],true,512,JSON_THROW_ON_ERROR);
                $attributes['tally_outstanding_unconfirmed']=true;
                query('UPDATE business_jobs SET attributes=? WHERE id=?',[importAttributes($attributes),$old['id']]);
                $changes['bill']=($changes['bill']??0)+1;
            }
        }
        if ($source==='tally') recordTallyReceiptDates($org,$company,$catalog,$bills);
        query('INSERT INTO business_imports(org,company,author,source,row_count,tally_mode,created) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())',[$org,$company,$actor,$source,count($records),$tallyMode]);
        if ($records) advanceBusinessWorkspace($org);
        if ($changes) notifyAccountingBatch($org,$company,$profile['name'],$changes);
        if ($receipt!==null) query('INSERT INTO accounting_ingress(org,company,digest,received,row_count) VALUES(?,?,?,UTC_TIMESTAMP(),?)',[$org,$company,$receipt,count($records)]);
        return count($records);
    });
}

function recordTallyReceiptDates(int $org,int $company,array $catalog,array $bills): void {
    $byKind=[];
    foreach ($catalog as $row) $byKind[$row['kind']][]=$row['external_id'];
    if (isset($byKind['company'])) {
        query('UPDATE business_companies SET tally_received_at=UTC_TIMESTAMP() WHERE org=? AND company=?',[$org,$company]);
        unset($byKind['company']);
    }
    $byKind['bill']=array_column($bills,'external_id');
    foreach ($byKind as $kind=>$references) {
        $table=$kind==='bill'?'business_jobs':'business_catalog';
        foreach (array_chunk($references,500) as $batch) {
            $parameters=implode(',',array_fill(0,count($batch),'?'));
            query("UPDATE $table SET tally_received_at=UTC_TIMESTAMP() WHERE org=? AND company=? AND kind=? AND source='tally' AND external_id IN ($parameters)",
                [$org,$company,$kind,...$batch]);
        }
    }
}

function tallyCompanyLogo(string $bytes): ?string {
    if ($bytes==='' || strlen($bytes)>1024*1024) return null;
    $image=@getimagesizefromstring($bytes);
    if (!$image || $image[0]<1 || $image[1]<1 || $image[0]>2400 || $image[1]>2400) return null;
    return in_array($image['mime'],['image/png','image/jpeg'],true)?$image['mime']:null;
}

function importTallyCompanyProfile(int $org,int $company,array $profile,array $row): bool {
    $name=$row['name']??'';
    $mailing=$row['mailing_name']??'';
    if (!is_string($name) || !is_string($mailing) || trim($name)==='') return false;
    $previous=json_decode($profile['tally_details']??'{}',true,512,JSON_THROW_ON_ERROR);
    $facts=$previous;
    if (($previous['name']??$name)!==$name) $facts=[];
    if (!isset($row['gst_registrations']) && isset($row['tax_id'])) $row['gst_registrations']=[$row['tax_id']];
    foreach (TALLY_COMPANY_FACTS as $key=>$label) {
        $value=$row[$key]??null;
        if ($key==='gst_registrations' && is_array($value)) {
            $value=array_values(array_unique(array_filter($value,fn($gstin)=>is_string($gstin) && preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]{3}$/D',$gstin))));
            sort($value);
            if ($value && count($value)<=100) $facts[$key]=$value;
        } elseif (is_string($value) && trim($value)!=='' && strlen($value)<=3000 && preg_match('//u',$value) && !str_contains($value,"\0")) {
            if ($key!=='pan' || preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/D',$value)) $facts[$key]=trim($value);
        }
    }
    $factsChanged=importComparableAttributes($previous)!==importComparableAttributes($facts);
    if ($factsChanged) {
        query("INSERT INTO business_companies(org,company,name,address,tally_details) VALUES(?,?,?,'',?)
            ON DUPLICATE KEY UPDATE tally_details=VALUES(tally_details)",[$org,$company,$profile['name'],json_encode($facts,JSON_THROW_ON_ERROR)]);
    }
    if (strcasecmp($profile['name'],trim($name))!==0) return $factsChanged;
    $logoEncoded=$row['logo_base64']??null;
    $logo=is_string($logoEncoded) && strlen($logoEncoded)<=1398104?base64_decode($logoEncoded,true):false;
    $logoMime=is_string($logo)?tallyCompanyLogo($logo):null;
    if ($logoMime && empty($profile['logo_mime'])) {
        $factsChanged=(bool)query('UPDATE business_companies SET logo=?,logo_mime=? WHERE org=? AND company=? AND logo IS NULL',
            [$logo,$logoMime,$org,$company])->rowCount() || $factsChanged;
    }
    $limits=['address'=>3000,'tax_id'=>80,'registration'=>80,'profile_email'=>254,'profile_phone'=>60,'website'=>250];
    $values=[];
    foreach ($limits as $key=>$max) {
        if (trim((string)($profile[$key]??''))!=='') continue;
        $value=$row[$key]??'';
        if (!is_string($value)) continue;
        $value=trim($value);
        if ($value==='' || strlen($value)>$max || !preg_match('//u',$value) || str_contains($value,"\0")) continue;
        if ($key==='tax_id' && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]{3}$/D',$value)) continue;
        if ($key==='tax_id' && count($facts['gst_registrations']??[])>1) continue;
        if ($key==='registration' && !preg_match('/^[LU][0-9]{5}[A-Z]{2}[0-9]{4}[A-Z]{3}[0-9]{6}$/D',$value)) continue;
        if ($key==='profile_email' && !filter_var($value,FILTER_VALIDATE_EMAIL)) continue;
        if ($key==='website' && (!filter_var($value,FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($value,PHP_URL_SCHEME)),['http','https'],true))) continue;
        $values[$key]=$value;
    }
    if (!$values) return $factsChanged;
    query("INSERT INTO business_companies(org,company,name,address) VALUES(?,?,?,'') ON DUPLICATE KEY UPDATE company=company",[$org,$company,$profile['name']]);
    foreach ($values as $key=>$value) query("UPDATE business_companies SET $key=? WHERE org=? AND company=? AND $key=''",[$value,$org,$company]);
    return true;
}

function importAttributes(array $row): string {
    $attributes=array_diff_key($row,array_flip(IMPORT_COLUMNS))+array_intersect_key($row,['invoice_date'=>true]);
    $json=json_encode($attributes,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    if (strlen($json)>32000) fail('A source record has too many additional attributes.');
    return $json;
}

function importComparableAttributes(mixed $value): mixed {
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value,SORT_STRING);
    return array_map('importComparableAttributes',$value);
}

function importSameFields(array $current,array $fields): bool {
    foreach ($fields as $column=>$value) {
        $actual=$current[$column];
        if ($column==='attributes') {
            $left=importComparableAttributes(json_decode($actual,true,512,JSON_THROW_ON_ERROR));
            $right=importComparableAttributes(json_decode($value,true,512,JSON_THROW_ON_ERROR));
            if ($left!==$right) return false;
        } elseif ($value===null ? $actual!==null : $actual===null || (string)$actual!==(string)$value) return false;
    }
    return true;
}

function importCatalogRecord(int $org,string $source,array $row,int $company): bool {
    $key=[$org,$company,$row['kind'],$source,$row['external_id']];
    $current=one('SELECT * FROM business_catalog WHERE org=? AND company=? AND kind=? AND source=? AND external_id=?',$key);
    $rekeyed=false;
    if (!$current && $source==='tally' && $row['external_id']===($row['name']??'')) {
        $matches=rows("SELECT * FROM business_catalog WHERE org=? AND company=? AND kind=? AND source='tally'
            AND JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.tally_name'))=? LIMIT 2",
            [$org,$company,$row['kind'],$row['name']]);
        if (count($matches)>1) fail('Multiple Tally records match this name. Import the Tally master ID to distinguish them.');
        $current=$matches[0]??null;
        if ($current) $key[4]=$current['external_id'];
    }
    if (!$current && $source==='tally' && $row['external_id']!==($row['name']??'')) {
        $name=importText($row['name']??null,180,true);
        $sku=$row['kind']==='product'?importText($row['sku']??null,160):'';
        $legacy=rows("SELECT * FROM business_catalog WHERE org=? AND company=? AND kind=? AND source='tally'
            AND (external_id=? OR (?<>'' AND external_id=?))
            AND (name=? OR JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.tally_name'))=?) LIMIT 2",
            [$org,$company,$row['kind'],$name,$sku,$sku,$name,$name]);
        if (count($legacy)>1) fail('Multiple Tally records match this earlier item. Reconcile the existing records before importing.');
        $current=$legacy[0]??null;
        if ($current) {
            $stored=json_decode($current['attributes'],true,512,JSON_THROW_ON_ERROR);
            $oldSku=trim((string)($stored['sku']??''));
            $newSku=trim((string)($row['sku']??''));
            if ($row['kind']==='product' && $oldSku!=='' && $newSku!=='' && strcasecmp($oldSku,$newSku)!==0
                && empty(json_decode($current['overrides']??'{}',true,512,JSON_THROW_ON_ERROR)['sku'])) {
                fail('A Tally stock item matches an earlier name with a different SKU. Reconcile the item before importing.');
            }
            query('UPDATE business_catalog SET external_id=? WHERE id=?',[$row['external_id'],$current['id']]);
            $rekeyed=true;
        }
    }
    if ($current && $source==='tally') {
        $attributes=json_decode($current['attributes'],true,512,JSON_THROW_ON_ERROR);
        $supplemental=$row['kind']==='product'?(TALLY_STOCK_DETAILS+TALLY_STOCK_EXTRA+['gst_rate_history'=>true,'hsn_history'=>true]):(TALLY_PARTY_DETAILS+TALLY_PARTY_EXTRA+['billing_address'=>true]);
        $row+=array_intersect_key($attributes,$supplemental);
        foreach (['phone','email','details'] as $field) {
            if (($row[$field]??'')==='' && $current[$field]!=='') $row[$field]=$current[$field];
        }
        foreach (['gstin','pan','mobile','landline','contact_person','billing_address','sku','hsn','unit'] as $field) {
            if (($row[$field]??'')==='' && !empty($attributes[$field])) $row[$field]=$attributes[$field];
        }
    }
    $effective=array_replace($row,json_decode($current['overrides']??'{}',true,512,JSON_THROW_ON_ERROR));
    if ($source==='tally') $effective['tally_name']=$row['name'];
    $fields=['name'=>importText($effective['name']??null,180,true),'phone'=>importText($effective['phone']??null,60),
        'email'=>importText($effective['email']??null,254),'details'=>importText($effective['details']??null,4000),'attributes'=>importAttributes($effective)];
    if ($current && importSameFields($current,$fields)) return $rekeyed;
    query('INSERT INTO business_catalog(org,company,kind,source,external_id,name,phone,email,details,attributes,updated) VALUES(?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE name=VALUES(name),phone=VALUES(phone),email=VALUES(email),details=VALUES(details),attributes=VALUES(attributes),updated=VALUES(updated)',
        [...$key,...array_values($fields)]);
    return true;
}

function importBillRecord(int $org,string $source,array $row,?int $actor,int $company): bool {
    $reference=$row['external_id'];
    $title=importText(($row['name']??'')?:($row['source_invoice_number']??$row['source_bill_number']??$reference),180,true);
    $currency=businessCurrency(importText($row['currency']??null,3));
    $amount=importAmount($row['amount']??$row['balance']??null);
    $balanceKnown=empty($row['balance_unavailable']);
    $balance=$balanceKnown?importAmount($row['balance']??null):0;
    $due=importDate($row['due']??null);
    $invoiceDate=importDate($row['invoice_date']??null,'invoice date');
    $details=importText($row['details']??null,4000);
    $party=null;
    $partyReference=importText($row['party_id']??null,160);
    if ($partyReference!=='') {
        $type=importText($row['party_kind']??'customer',12)?:'customer';
        $type=match(strtolower($type)) {'receivable','debtor','customer'=>'customer','payable','creditor','vendor','supplier'=>'vendor','contact'=>'contact',default=>fail('Invalid invoice party type.')};
        $lookup=[$org,$company,$type,$source,$partyReference];
        $party=one('SELECT id FROM business_catalog WHERE org=? AND company=? AND kind=? AND source=? AND external_id=?',$lookup);
        if (!$party && ($source==='tally' || ($row['party_name']??null)===$partyReference)) {
            $matches=$source==='tally'
                ? rows("SELECT id FROM business_catalog WHERE org=? AND company=? AND kind=? AND source=?
                    AND (name=? OR JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.tally_name'))=?) LIMIT 2",[...$lookup,$partyReference])
                : rows('SELECT id FROM business_catalog WHERE org=? AND company=? AND kind=? AND source=? AND name=? LIMIT 2',$lookup);
            if (count($matches)>1) fail('Invoice '.$reference.' matches multiple parties. Supply the party’s external ID.');
            $party=$matches[0]??null;
        }
        if (!$party && !empty($row['party_name'])) {
            importCatalogRecord($org,$source,['kind'=>$type,'external_id'=>$partyReference,'name'=>$row['party_name'],'phone'=>$row['party_phone']??'','email'=>$row['party_email']??''],$company);
            $party=one('SELECT id FROM business_catalog WHERE org=? AND company=? AND kind=? AND source=? AND external_id=?',$lookup);
        }
        if (!$party) fail('Invoice '.$reference.' references a party that has not been imported.');
    }
    $job=one("SELECT * FROM business_jobs WHERE org=? AND company=? AND kind='bill' AND source=? AND external_id=?",[$org,$company,$source,$reference]);
    $rekeyed=false;
    if (!$job && $source==='tally' && $party && !empty($row['invoice_date']) && $reference!==$title && strlen($title)<=160) {
        $legacy=one("SELECT * FROM business_jobs WHERE org=? AND company=? AND kind='bill' AND source='tally'
            AND party=? AND external_id=? AND title=?",[$org,$company,$party['id'],$title,$title]);
        if ($legacy) {
            $attributes=json_decode($legacy['attributes'],true,512,JSON_THROW_ON_ERROR);
            $legacyDate=$legacy['invoice_date']??importDate($attributes['invoice_date']??null,'invoice date');
            if ($legacyDate===$invoiceDate || ($legacyDate===null && empty($row['tally_amount_estimated']) && (int)$legacy['amount']===$amount && $legacy['currency']===$currency)) {
                query('UPDATE business_jobs SET external_id=? WHERE id=?',[$reference,$legacy['id']]);
                $job=$legacy;
                $rekeyed=true;
            } elseif ($legacyDate===null) {
                fail('A Tally invoice matches an earlier reference without a confirmed date or amount. Reconcile the invoice before importing.');
            }
        }
    }
    $invoiceDate??=$job['invoice_date']??null;
    if ($job && !$balanceKnown) {
        $attributes=json_decode($job['attributes'],true,512,JSON_THROW_ON_ERROR);
        unset($row['balance_unavailable']);
        $attributes=array_replace($attributes,array_diff_key($row,array_flip(IMPORT_COLUMNS)));
        // Full vouchers supply their original amount; they do not supply a new outstanding balance.
        if ($source==='tally' && !empty($row['voucher_number']) && !empty($row['voucher_type'])
            && isset($row['amount']) && $row['amount']!=='' && empty($row['tally_amount_estimated'])) {
            unset($attributes['tally_amount_estimated']);
        }
        $fields=['amount'=>$amount,'details'=>$details?:$job['details'],'attributes'=>importAttributes($attributes),'invoice_date'=>$invoiceDate];
        if (importSameFields($job,$fields)) return $rekeyed;
        query('UPDATE business_jobs SET amount=?,details=?,attributes=?,invoice_date=? WHERE id=?',[...array_values($fields),$job['id']]);
        return true;
    }
    $attributes=$job?json_decode($job['attributes'],true,512,JSON_THROW_ON_ERROR):[];
    if ($job && !empty($row['tally_amount_estimated']) && !empty($attributes['voucher_number'])) {
        $amount=(int)$job['amount'];
        $row['tally_amount_estimated']=false;
    }
    unset($attributes['balance_unavailable']);
    $fields=['title'=>$title,'party'=>$party['id']??null,'currency'=>$currency,'amount'=>$amount,'balance'=>$balance,'due'=>$due,
        'details'=>$details?:($job['details']??''),'attributes'=>importAttributes(array_replace($attributes,$row)),'invoice_date'=>$invoiceDate];
    if (!$job) {
        query("INSERT INTO business_jobs(org,company,kind,source,external_id,title,party,currency,amount,balance,due,details,attributes,invoice_date,state,created) VALUES(?,?,'bill',?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())",[$org,$company,$source,$reference,...array_values($fields),$balanceKnown?($balance?'Open':'Paid'):'Balance unknown']);
        $job=['id'=>db()->lastInsertId(),'org'=>$org,'company'=>$company,'kind'=>'bill','title'=>$title];
        if ($balance) businessEvent($job,$actor,'Invoice imported',notify:false);
        return true;
    }
    $state=$balance?(in_array($job['state'],['Paid','Balance unknown'],true)?'Open':$job['state']):'Paid';
    $fields+=['state'=>$state,'promised'=>$balance?$job['promised']:null];
    if (importSameFields($job,$fields)) return $rekeyed;
    query('UPDATE business_jobs SET title=?,party=?,currency=?,amount=?,balance=?,due=?,details=?,attributes=?,invoice_date=?,state=?,promised=? WHERE id=?',
        [...array_values($fields),$job['id']]);
    if ((int)$job['balance']!==$balance || $job['due']!==$due || $job['currency']!==$currency) {
        $job['title']=$title;
        businessEvent($job,$actor,$balance?'Invoice balance updated':'Invoice paid','Source balance '.$currency.' '.businessAmount($balance),notify:false);
    }
    return true;
}
