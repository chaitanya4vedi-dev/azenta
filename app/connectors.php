<?php
declare(strict_types=1);

final class ConnectorHttpError extends RuntimeException {
    public function __construct(public readonly int $status) {
        parent::__construct('Connector response failed with HTTP '.$status.'.');
    }
}

// Only the operator's private PHP configuration can supply connection addresses or credentials.
function connectorRequest(string $url,array $headers=[],?string $body=null,bool $localTally=false): string {
    $parts=parse_url($url);
    $host=$parts['host']??'';
    $scheme=$parts['scheme']??'';
    if (!$host || isset($parts['user']) || isset($parts['fragment']) || ($scheme!=='https' && !($localTally && $scheme==='http' && in_array($host,['localhost','127.0.0.1','[::1]'],true)))) {
        throw new RuntimeException('Use an HTTPS connector URL or a local Tally listener.');
    }
    foreach ($headers as $header) if (strpbrk($header,"\r\n")!==false) throw new RuntimeException('Invalid connector header.');
    $options=['method'=>$body===null?'GET':'POST','header'=>implode("\r\n",$headers),'timeout'=>20,'follow_location'=>0,'ignore_errors'=>true];
    if ($body!==null) $options['content']=$body;
    $limit=($localTally?24:12)*1024*1024;
    $data=@file_get_contents($url,false,stream_context_create(['http'=>$options]),0,$limit+1);
    $status=(int)substr($http_response_header[0]??'',9,3);
    if ($status<200 || $status>=300 || $data===false) throw new ConnectorHttpError($status);
    if (strlen($data)>$limit) throw new RuntimeException('Connector response exceeded the size limit.');
    return $data;
}

function connectorJson(string $url,array $headers=[],?array $body=null): array {
    return json_decode(connectorRequest($url,$headers,$body===null?null:json_encode($body,JSON_THROW_ON_ERROR)),true,512,JSON_THROW_ON_ERROR);
}

function odooRpc(string $base,string $service,string $method,array $args): mixed {
    $response=connectorJson($base.'/jsonrpc',['Content-Type: application/json'],[
        'jsonrpc'=>'2.0','method'=>'call','params'=>['service'=>$service,'method'=>$method,'args'=>$args],'id'=>1,
    ]);
    if (!array_key_exists('result',$response)) throw new RuntimeException('Odoo JSON-RPC request failed.');
    return $response['result'];
}

function odooLogin(array $config): int {
    static $sessions=[];
    $key=hash('sha256',$config['url'].'|'.$config['database'].'|'.$config['login'].'|'.$config['api_key']);
    if (!isset($sessions[$key])) {
        $uid=odooRpc(rtrim($config['url'],'/'),'common','authenticate',[$config['database'],$config['login'],$config['api_key'],(object)[]]);
        if (!is_int($uid) || $uid<1) throw new RuntimeException('Odoo authorization failed.');
        $sessions[$key]=$uid;
    }
    return $sessions[$key];
}

function odooRecords(array $config,string $model,array $domain,array $fields,array $context=[]): Generator {
    $base=rtrim($config['url'],'/');
    $legacy=($config['api']??'json2')==='jsonrpc';
    $headers=['Content-Type: application/json','Authorization: bearer '.$config['api_key'],'X-Odoo-Database: '.$config['database']];
    $uid=$legacy?odooLogin($config):null;
    $last=0;
    do {
        $criteria=[...$domain,['id','>',$last]];
        $options=['fields'=>$fields,'limit'=>250,'order'=>'id','context'=>(object)$context];
        $batch=$legacy?odooRpc($base,'object','execute_kw',[$config['database'],$uid,$config['api_key'],$model,'search_read',[$criteria],$options]):
            connectorJson($base.'/json/2/'.$model.'/search_read',$headers,['domain'=>$criteria]+$options);
        if (!array_is_list($batch)) throw new RuntimeException('Unexpected Odoo response.');
        foreach ($batch as $row) {
            if ((int)$row['id']<=$last || (int)$row['id']>2147483647) throw new RuntimeException('Unexpected Odoo record ID.');
            $last=(int)$row['id'];
            yield $row;
        }
    } while (count($batch)===250);
}

function odooBusinessRows(array $config): Generator {
    $company=(int)($config['company_id']??0);
    if (!$company) throw new RuntimeException('Configure an Odoo company ID.');
    $context=['allowed_company_ids'=>[$company],'active_test'=>false];
    foreach (odooRecords($config,'res.partner',[['company_id','in',[false,$company]]],
        ['id','name','parent_id','customer_rank','supplier_rank','phone','email','street','street2','city','zip','country_id','vat','active'],$context) as $row) {
        $kinds=[];
        if ($row['customer_rank']) $kinds[]='customer';
        if ($row['supplier_rank']) $kinds[]='vendor';
        if (!$kinds || $row['parent_id']) $kinds[]='contact';
        foreach ($kinds as $kind) yield ['kind'=>$kind,'external_id'=>$row['id'],'name'=>$row['name'],'phone'=>$row['phone'],'email'=>$row['email'],
            'details'=>implode("\n",array_filter([$row['street'],$row['street2'],$row['city'],$row['zip'],$row['country_id'][1]??''])),'odoo'=>$row];
    }
    foreach (odooRecords($config,'product.product',[['company_id','in',[false,$company]]],
        ['id','display_name','default_code','barcode','description_sale','list_price','uom_id','categ_id','active'],$context) as $row) {
        yield ['kind'=>'product','external_id'=>$row['id'],'name'=>$row['display_name'],'details'=>$row['description_sale'],'odoo'=>$row];
    }
    foreach (odooRecords($config,'account.move',[['company_id','=',$company],['state','=','posted'],['move_type','in',['out_invoice','in_invoice']]],
        ['id','name','move_type','partner_id','currency_id','amount_total','amount_residual','invoice_date','invoice_date_due','payment_state','ref'],$context) as $row) {
        yield ['kind'=>'bill','external_id'=>$row['id'],'name'=>$row['name'],'party_id'=>$row['partner_id'][0]??'',
            'party_name'=>$row['partner_id'][1]??'','party_kind'=>$row['move_type']==='in_invoice'?'vendor':'customer',
            'currency'=>$row['currency_id'][1]??'','amount'=>$row['amount_total'],'balance'=>$row['amount_residual'],'due'=>$row['invoice_date_due'],
            'invoice_date'=>$row['invoice_date']??null,'odoo'=>$row];
    }
}

function zohoRecords(array $config,string $token,string $resource): Generator {
    $base=rtrim($config['url'],'/').'/books/v3/';
    $headers=['Authorization: Zoho-oauthtoken '.$token];
    for ($page=1;$page<=100;$page++) {
        $response=connectorJson($base.$resource.'?'.http_build_query(['organization_id'=>$config['organization_id'],'page'=>$page,'per_page'=>200]),$headers);
        if (($response['code']??null)!==0 || !is_array($response[$resource]??null)) throw new RuntimeException('Unexpected Zoho Books response.');
        yield from $response[$resource];
        if (empty($response['page_context']['has_more_page'])) return;
    }
    throw new RuntimeException('Zoho pagination limit reached.');
}

function zohoBusinessRows(array $config): Generator {
    $token=$config['access_token']??'';
    if (!empty($config['refresh_token'])) {
        $body=http_build_query(['grant_type'=>'refresh_token','client_id'=>$config['client_id'],'client_secret'=>$config['client_secret'],'refresh_token'=>$config['refresh_token']]);
        $response=json_decode(connectorRequest(rtrim($config['accounts_url'],'/').'/oauth/v2/token',['Content-Type: application/x-www-form-urlencoded'],$body),true,512,JSON_THROW_ON_ERROR);
        $token=$response['access_token']??'';
    }
    if (!$token) throw new RuntimeException('Zoho authorization failed.');
    foreach (zohoRecords($config,$token,'contacts') as $row) {
        $kind=($row['contact_type']??'')==='vendor'?'vendor':'customer';
        yield ['kind'=>$kind,'external_id'=>$row['contact_id'],'name'=>$row['contact_name'],'phone'=>($row['mobile']??'')?:($row['phone']??''),
            'email'=>$row['email']??'','zoho'=>$row];
        if (empty($config['contact_people'])) continue;
        $detail=connectorJson(rtrim($config['url'],'/').'/books/v3/contacts/'.rawurlencode((string)$row['contact_id']).'?'.http_build_query(['organization_id'=>$config['organization_id']]),['Authorization: Zoho-oauthtoken '.$token]);
        if (($detail['code']??null)!==0) throw new RuntimeException('Zoho contact details are unavailable.');
        foreach ($detail['contact']['contact_persons']??[] as $person) {
            $name=trim(($person['first_name']??'').' '.($person['last_name']??''));
            yield ['kind'=>'contact','external_id'=>$person['contact_person_id'],'name'=>$name?:(($person['email']??'')?:$row['contact_name']),
                'phone'=>($person['mobile']??'')?:($person['phone']??''),'email'=>$person['email']??'','zoho'=>$person,'company'=>$row['contact_id']];
        }
    }
    foreach (zohoRecords($config,$token,'items') as $row) {
        yield ['kind'=>'product','external_id'=>$row['item_id'],'name'=>$row['name'],'details'=>$row['description']??'','zoho'=>$row];
    }
    foreach (['invoices'=>'invoice','bills'=>'bill'] as $resource=>$prefix) {
        $kind=$resource==='invoices'?'customer':'vendor';
        foreach (zohoRecords($config,$token,$resource) as $row) {
            if (in_array(strtolower($row['status']??''),['draft','void'],true)) continue;
            yield ['kind'=>'bill','external_id'=>$prefix.'-'.$row[$prefix.'_id'],'name'=>$row[$prefix.'_number'],
                'party_kind'=>$kind,'party_id'=>$row[$kind.'_id']??'','party_name'=>$row[$kind.'_name']??'',
                'currency'=>$row['currency_code']??$config['currency'],'amount'=>$row['total'],'balance'=>$row['balance'],'due'=>$row['due_date']??'',
                'invoice_date'=>$row['date']??null,'zoho'=>$row];
        }
    }
}

function tallyConnectedCompany(array $config): ?SimpleXMLElement {
    $id='AzentaConnectedCompanies';
    $request=static function(array $fields)use($id):string {
        $methods=implode('',array_map(fn($field)=>'<NATIVEMETHOD>'.$field.'</NATIVEMETHOD>',$fields));
        return '<ENVELOPE><HEADER><VERSION>1</VERSION><TALLYREQUEST>Export</TALLYREQUEST><TYPE>Collection</TYPE><ID>'.$id.'</ID></HEADER>'
            .'<BODY><DESC><TDL><TDLMESSAGE><COLLECTION NAME="'.$id.'"><TYPE>Company</TYPE>'.$methods
            .'</COLLECTION></TDLMESSAGE></TDL></DESC></BODY></ENVELOPE>';
    };
    $fields=['Name','MailingName','Address','StateName','PinCode','Email','PhoneNumber','MobileNumber','Website','GSTIN','GSTRegistrationNumber','GSTRegistrationDetails','CIN'];
    // Keep the established profile fields when additional methods are unavailable.
    try {
        $xml=tallyResponse($config,'Connected Companies',$request([...$fields,'IncomeTaxNumber','CountryName','FaxNumber','BooksFrom','StartingFrom']));
    } catch (RuntimeException $error) {
        try {
            $xml=tallyResponse($config,'Connected Companies',$request($fields));
        } catch (RuntimeException $error) {
            $xml=tallyResponse($config,'Connected Companies',$request(['Name']));
        }
    }
    $expected=trim($config['company']);
    foreach ($xml->xpath('//COMPANY')?:[] as $company) {
        $name=trim((string)$company['NAME']);
        if ($name==='' && isset($company->NAME)) $name=trim((string)$company->NAME);
        if ($name==='') $name=trim((string)($company->xpath('./NAME.LIST/NAME')[0]??''));
        if ($name==='') $name=trim((string)$company);
        if ($name===$expected) return $company;
    }
    return null;
}

function tallyWorkstationCompanyIsLoaded(array $config): bool {
    return tallyConnectedCompany($config)!==null;
}

function tallyCompanyProfileRow(SimpleXMLElement $node,string $name): ?array {
    $address=implode("\n",array_filter(array_map(fn($part)=>trim((string)$part),$node->xpath('./ADDRESS.LIST/ADDRESS | ./ADDRESS[not(*)]')?:[])));
    $gstins=[];
    foreach ($node->xpath('.//GSTIN | .//GSTREGISTRATIONNUMBER | .//GSTINNUMBER')?:[] as $part) {
        $value=strtoupper(trim((string)$part));
        if (preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]{3}$/D',$value)) $gstins[$value]=true;
    }
    $gst=count($gstins)===1?array_key_first($gstins):'';
    $cin=strtoupper(tallyTag($node,['CIN','CORPORATEIDENTITYNUMBER']));
    if (!preg_match('/^[LU][0-9]{5}[A-Z]{2}[0-9]{4}[A-Z]{3}[0-9]{6}$/D',$cin)) $cin='';
    $fields=array_filter(['address'=>$address,'tax_id'=>$gst,'registration'=>$cin,'pan'=>tallyPan($node),
        'gst_registrations'=>array_keys($gstins),'state'=>tallyTag($node,['STATENAME']),
        'postal_code'=>tallyTag($node,['PINCODE']),'country'=>tallyTag($node,['COUNTRYNAME']),
        'fax'=>tallyTag($node,['FAXNUMBER']),'books_from'=>tallyTag($node,['BOOKSFROM']),
        'financial_year_from'=>tallyTag($node,['STARTINGFROM']),
        'profile_email'=>tallyTag($node,['EMAIL']),'profile_phone'=>tallyTag($node,['PHONENUMBER','MOBILENUMBER','PHONE']),
        'mobile'=>tallyTag($node,['MOBILENUMBER']),'website'=>tallyTag($node,['WEBSITE'])]);
    if (!$fields) return null;
    return ['kind'=>'company','external_id'=>hash('sha256',$name),'name'=>$name,'mailing_name'=>tallyTag($node,['MAILINGNAME'])]+$fields;
}

function tallyBusinessRows(array $config): Generator {
    $historyOnly=($config['history_only']??false)===true;
    if ($historyOnly && (!isset($config['voucher_from'],$config['voucher_to']) || isset($config['requests']['Day Book']))) {
        throw new RuntimeException('Use explicit voucher dates and the built-in Day Book export for a history-only run.');
    }
    $window=tallyVoucherWindow($config);
    $connected=tallyConnectedCompany($config);
    if ($connected===null) throw new RuntimeException('The configured Tally company is not open.');
    $profile=tallyCompanyProfileRow($connected,trim($config['company']));
    $company=htmlspecialchars($config['company'],ENT_XML1|ENT_QUOTES,'UTF-8');
    $currency=businessCurrency($config['currency']??'INR');
    $variables='<STATICVARIABLES><SVEXPORTFORMAT>$$SysName:XML</SVEXPORTFORMAT><SVCURRENTCOMPANY>'.$company.'</SVCURRENTCOMPANY></STATICVARIABLES>';
    if (!$historyOnly) {
        if (isset($config['company_logo_file'])) {
            $path=$config['company_logo_file'];
            $logo=null;
            if (!empty($config['connector_key']) && is_string($path) && is_file($path) && is_readable($path)) {
                $logo=@file_get_contents($path,false,null,0,1024*1024+1);
            }
            if (is_string($logo) && tallyCompanyLogo($logo)) {
                $profile??=['kind'=>'company','external_id'=>hash('sha256',$config['company']),'name'=>trim($config['company'])];
                $profile['logo_base64']=base64_encode($logo);
            } else {
                error_log('Skipped Tally company logo. Use a company-scoped key and a readable PNG or JPEG up to 1 MB and 2400 pixels on each side.');
            }
        }
        if ($profile!==null) yield $profile;
        $groups=tallyHierarchy(tallyCollection($config,'Groups','Group',['Name','Parent'],$variables),'GROUP');
        $ledgers=tallyEnrichedCollection($config,'Ledgers','Ledger',['Name','GUID','Parent','LedgerMobile','LedgerPhone','LedgerContact','Email','Address','PartyGSTIN',...array_values(TALLY_PARTY_DETAILS)],array_values(TALLY_PARTY_EXTRA),$variables,['IncomeTaxNumber','LedgerFax','LedgerDesignation']);
        yield from tallyExportRows($ledgers,'combined',$currency,groups:$groups);
        $stock=tallyEnrichedCollection($config,'Stock Items','Stock Item',['Name','GUID','Parent','Category','PartNo','Description','BaseUnits','AdditionalUnits','GSTHSNCode','HSNDetails','GSTDetails','OpeningBalance','ClosingBalance',...array_values(TALLY_STOCK_DETAILS)],array_values(TALLY_STOCK_EXTRA),$variables,['GSTClassification','CostingMethod','ValuationMethod']);
        yield from tallyExportRows($stock,'product',$currency);
    }
    if ($window) {
        [$from,$to]=$window;
        $voucherTypes=tallyHierarchy(tallyCollection($config,'Voucher Types','Voucher Type',['Name','Parent'],$variables),'VOUCHERTYPE');
        $dates='<SVFROMDATE TYPE="Date">'.$from->format('d-M-Y').'</SVFROMDATE><SVTODATE TYPE="Date">'.$to->format('d-M-Y').'</SVTODATE>';
        $parameters=str_replace('</STATICVARIABLES>',$dates.'</STATICVARIABLES>',$variables);
        $request='<ENVELOPE><HEADER><VERSION>1</VERSION><TALLYREQUEST>Export</TALLYREQUEST><TYPE>Data</TYPE><ID>DayBook</ID></HEADER>'
            .'<BODY><DESC>'.$parameters.'</DESC></BODY></ENVELOPE>';
        foreach (tallyVoucherRows(tallyResponse($config,'Day Book',$request),$currency,$voucherTypes) as $row) {
            if ($historyOnly) {
                $date=importDate($row['invoice_date'], 'invoice date');
                if (!$date || $date<$from->format('Y-m-d') || $date>$to->format('Y-m-d')) {
                    throw new RuntimeException('Tally returned an invoice outside the requested backfill period.');
                }
            }
            yield $row;
        }
    }
    if ($historyOnly) {
        yield ['kind'=>'sync_status','external_id'=>'tally-history-v1'];
        return;
    }
    $outstandingCount=0; $complete=true;
    foreach (['Bills Receivable'=>'customer','Bills Payable'=>'vendor'] as $report=>$type) {
        $request='<ENVELOPE><HEADER><TALLYREQUEST>Export Data</TALLYREQUEST></HEADER><BODY><EXPORTDATA><REQUESTDESC><REPORTNAME>'.$report.'</REPORTNAME>'.$variables.'</REQUESTDESC></EXPORTDATA></BODY></ENVELOPE>';
        foreach (tallyExportRows(tallyResponse($config,$report,$request),'bill',$currency,$type) as $record) {
            if (!empty($record['balance_unavailable']) || ($record['party_kind']??null)!==$type) $complete=false;
            else {
                $record['tally_outstanding_report']=true;
                $record['tally_outstanding_unconfirmed']=false;
                $outstandingCount++;
            }
            yield $record;
        }
    }
    // The receiver must never infer payment solely from absence in an outstanding report.
    if ($complete) yield ['kind'=>'sync_status','external_id'=>'tally-outstanding-v1','outstanding_count'=>$outstandingCount];
}

function tallyEnrichedCollection(array $config,string $report,string $type,array $fields,array $extra,string $variables,array $newMethods): SimpleXMLElement {
    try {
        return tallyCollection($config,$report,$type,array_merge($fields,$extra),$variables);
    } catch (RuntimeException $error) {
        try {
            return tallyCollection($config,$report,$type,[...$fields,...array_diff($extra,$newMethods)],$variables);
        } catch (RuntimeException $error) {
            return tallyCollection($config,$report,$type,$fields,$variables);
        }
    }
}

function tallyCollection(array $config,string $report,string $type,array $fields,string $variables): SimpleXMLElement {
    $id='Azenta'.str_replace(' ','',$type).'Import';
    $methods=implode('',array_map(fn($field)=>'<NATIVEMETHOD>'.$field.'</NATIVEMETHOD>',$fields));
    $request='<ENVELOPE><HEADER><VERSION>1</VERSION><TALLYREQUEST>Export</TALLYREQUEST><TYPE>Collection</TYPE><ID>'.$id.'</ID></HEADER><BODY><DESC>'.$variables
        .'<TDL><TDLMESSAGE><COLLECTION NAME="'.$id.'"><TYPE>'.$type.'</TYPE>'.$methods.'</COLLECTION></TDLMESSAGE></TDL></DESC></BODY></ENVELOPE>';
    return tallyResponse($config,$report,$request);
}

function tallyVoucherWindow(array $config): ?array {
    if (isset($config['voucher_from']) || isset($config['voucher_to'])) {
        $from=tallyVoucherDate($config['voucher_from']??null);
        $to=tallyVoucherDate($config['voucher_to']??null);
        if ($to<$from || $from->diff($to)->days>366) throw new RuntimeException('Choose an invoice history period of up to 366 days.');
        return [$from,$to];
    }
    $days=filter_var($config['voucher_days']??90,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>366]]);
    if ($days===false) throw new RuntimeException('Use a rolling invoice history of 1 to 366 days, or 0 to omit voucher history.');
    if ($days===0) return null;
    $to=new DateTimeImmutable('today',new DateTimeZone('Asia/Kolkata'));
    return [$to->modify('-'.($days-1).' days'),$to];
}

function tallyVoucherDate(mixed $value): DateTimeImmutable {
    $date=is_string($value)?DateTimeImmutable::createFromFormat('!Y-m-d',$value):false;
    if (!$date || $date->format('Y-m-d')!==$value) throw new RuntimeException('Use YYYY-MM-DD for the Tally invoice history dates.');
    return $date;
}

function tallyResponse(array $config,string $report,string $request): SimpleXMLElement {
    $configured=$config['requests'][$report]??null;
    $body=$configured?file_get_contents($configured):$request;
    if (!$body) throw new RuntimeException('Tally request template could not be read.');
    $encoding=$config['encoding']??'utf-16';
    if ($encoding==='utf-16') {
        if (!function_exists('iconv')) throw new RuntimeException('PHP iconv is required for Unicode Tally connections.');
        $encoded=tallyUnicodeEncoding($body)?$body:iconv('UTF-8','UTF-16LE',$body);
        if ($encoded===false) throw new RuntimeException('The Tally XML request could not be encoded.');
        $body=tallyUnicodeEncoding($body)?$encoded:"\xFF\xFE".$encoded;
    } elseif ($encoding!=='utf-8') throw new RuntimeException('Use utf-16 or utf-8 for the Tally connection.');
    $result=tallyExportXml(connectorRequest($config['url'],['Content-Type: text/xml; charset='.$encoding],$body,true));
    if (strtoupper($result->getName())!=='ENVELOPE' || $result->xpath('//LINEERROR | //RESPONSE[not(*) and normalize-space(text())="0"] | //HEADER/STATUS[normalize-space(text())="0"]')) {
        throw new RuntimeException('Tally rejected an export request.');
    }
    return $result;
}

function runBusinessConnector(int $org,string $source,array $config,int $company=0): int {
    $generator=match($source) {
        'tally'=>tallyBusinessRows($config),
        'zoho'=>zohoBusinessRows($config),
        'odoo'=>odooBusinessRows($config),
        default=>throw new RuntimeException('Unknown connector.'),
    };
    $records=[];
    foreach ($generator as $row) {
        if (count($records)>=IMPORT_LIMIT) throw new RuntimeException('Connector exceeded the configured import size.');
        $records[]=$row;
    }
    return importBusinessRows($org,null,$source,$records,true,null,$company);
}
