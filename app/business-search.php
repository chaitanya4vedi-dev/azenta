<?php
declare(strict_types=1);

function businessSearchQuery(mixed $value): string {
    if (!is_string($value) || preg_match('//u',$value)!==1) return '';
    return trim(implode('',array_slice(preg_split('//u',$value,-1,PREG_SPLIT_NO_EMPTY)?:[],0,100)));
}

function businessSearchTerms(string $query): array {
    return array_slice(array_values(array_unique(preg_split('/[^\pL\pN]+/u',$query,-1,PREG_SPLIT_NO_EMPTY)?:[])),0,8);
}

function businessSearchText(string $expression): string {
    return "CONVERT($expression USING utf8mb4) COLLATE utf8mb4_unicode_ci";
}

function businessSearchMatches(array $terms,array $columns): string {
    if (!$terms) return '';
    $fields=implode(',',array_map('businessSearchText',$columns));
    $needle=businessSearchText('?');
    return ' AND '.implode(' AND ',array_fill(0,count($terms),"LOCATE($needle, CONCAT_WS(' ',$fields))>0"));
}

function businessCatalogSearch(array $u,?int $company,array $kinds,string $query,int $limit=20): array {
    if (($u['staff_company']??null)!==null) $company=requestedCompany($u,$company??0);
    $kinds=array_values(array_intersect(array_keys(CATALOG_TYPES),$kinds));
    if (!$kinds) return [];
    $terms=businessSearchTerms($query);
    $marks=implode(',',array_fill(0,count($kinds),'?'));
    $sku="COALESCE(JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.sku')),'')";
    $codes="JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.gstin')) AS gstin,
        JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.company_registration')) AS registration,
        JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.hsn')) AS hsn";
    $matches=businessSearchMatches($terms,['name','external_id','details','attributes','phone','email']);
    $limit=max(1,min($limit,100));
    $scope=$company===null?'':' AND company=?';
    $args=$company===null?[$u['org']]:[$u['org'],$company];
    return rows("SELECT id,company,name,kind,source,external_id,$sku AS sku,$codes FROM business_catalog
        WHERE org=?$scope AND kind IN ($marks)$matches
        ORDER BY CASE WHEN $sku<>'' AND $sku=? THEN 0 WHEN external_id=? THEN 0 WHEN gstin=? OR registration=? OR hsn=? THEN 0 WHEN name=? THEN 1
            WHEN LOCATE(?,name)=1 THEN 2 ELSE 3 END,name,id LIMIT $limit",
        [...$args,...$kinds,...$terms,$query,$query,$query,$query,$query,$query,$query]);
}

function businessSearchResults(array $u,?int $company,string $query): array {
    $terms=businessSearchTerms($query);
    if (!$terms) return [];
    $results=[];
    $profiles=array_column(permittedCompanyProfiles($u),'name','company');
    $add=function(string $title,string $type,string $detail,string $path,array $references=[]) use(&$results,$query): void {
        $rank=3;
        foreach ([$title,...$references] as $value) {
            if ($value==='' || $value===null) continue;
            if (strcasecmp($value,$query)===0) { $rank=0; break; }
            if (stripos($value,$query)===0) $rank=min($rank,1);
            elseif (stripos($value,$query)!==false) $rank=min($rank,2);
        }
        $results[]=['title'=>$title,'type'=>$type,'detail'=>$detail,'path'=>$path,'rank'=>$rank];
    };
    if (businessCanBrowseCatalog($u)) {
        foreach (businessCatalogSearch($u,$company,array_keys(CATALOG_TYPES),$query,24) as $row) {
            $add($row['name'],CATALOG_TYPES[$row['kind']],implode(' · ',array_filter([
                $row['sku'],$row['hsn']?'HSN '.$row['hsn']:'',$row['gstin'],$row['registration'],BUSINESS_SOURCES[$row['source']],$profiles[$row['company']]??''])),
                '/?p=catalog_item&id='.(int)$row['id'],[$row['sku'],$row['external_id'],$row['hsn'],$row['gstin'],$row['registration']]);
        }
    }
    [$scope,$args]=businessScope($u);
    $companyFilter=$company===null?'':' AND j.company=?';
    $companyArgs=$company===null?[]:[$company];
    $fields=['j.title','j.external_id','j.details','party.name','product.name','j.invoice_date','j.due',
        "JSON_EXTRACT(party.attributes,'$.gstin','$.company_registration')",
        "JSON_EXTRACT(product.attributes,'$.sku','$.hsn')"];
    foreach (['voucher_number','party_gstin','source_reference','dispatch_document','transport_document','vehicle_number',
        'destination','carrier','lines[*].name','lines[*].hsn','lines[*].order_number','lines[*].batch_number'] as $path) {
        $fields[]="JSON_EXTRACT(j.attributes,'$.$path')";
    }
    $matches=businessSearchMatches($terms,$fields);
    foreach (rows("SELECT j.id,j.company,j.kind,j.title,j.external_id,j.state,party.name AS party FROM business_jobs j
        LEFT JOIN business_catalog party ON party.id=j.party LEFT JOIN business_catalog product ON product.id=j.product
        WHERE j.org=?$companyFilter$scope$matches
        ORDER BY CASE WHEN j.external_id=? OR j.title=? THEN 0 WHEN LOCATE(?,j.title)=1 THEN 1 ELSE 2 END,j.id DESC LIMIT 20",
        [$u['org'],...$companyArgs,...$args,...$terms,$query,$query,$query]) as $row) {
        $page=$row['kind']==='bill'?'bill':'quote';
        $add($row['title'],$page==='bill'?'Invoice':'Pricing request',implode(' · ',array_filter([
            $row['party'],$row['state'],$profiles[$row['company']]??''])),
            '/?p='.$page.'&id='.(int)$row['id'],[$row['external_id']]);
    }
    $identities=array_column(rows('SELECT company,tax_id,registration FROM business_companies WHERE org=?',[$u['org']]),null,'company');
    foreach($profiles as $id=>$name) {
        if ($company!==null && (int)$id!==$company) continue;
        $codes=[$identities[$id]['tax_id']??'',$identities[$id]['registration']??''];
        if (!businessSearchAllWords($terms,implode(' ',[$name,...$codes]))) continue;
        $path=$u['role']==='Admin'?'companies':'bills';
        $add($name,'Company',implode(' · ',array_filter(['Workspace company',...$codes])),'/?p='.$path.'&company='.(int)$id,$codes);
    }
    $members=people($u);
    foreach($members as $person) {
        if (!$person['enabled'] || !businessSearchAllWords($terms,$person['name'].' '.$person['role'].' '.$person['email'])) continue;
        $add($person['name'],'Teammate',$person['role'],'/?p=team',[$person['email']]);
    }
    workspaceSearchWork($u,$members,$query,$terms,$add);
    usort($results,fn($left,$right)=>$left['rank']<=>$right['rank']);
    return array_map(function(array $item): array {
        unset($item['rank']); return $item;
    },array_slice($results,0,60));
}

function workspaceSearchWork(array $u,array $members,string $query,array $terms,callable $add): void {
    $visible=visibleObjectiveScope($members);
    $work=[
        ['Objective', 'objective', 'objectives o JOIN users owner ON owner.id=o.owner',
            'o.id', 'o.title', 'owner.name', ['o.title','o.unit','owner.name']],
        ['Task', 'task_discussion', 'tasks t JOIN objectives o ON o.id=t.objective JOIN users owner ON owner.id=t.owner',
            't.id', 't.title', 'o.title', ['t.title','t.instructions','o.title','owner.name']],
        ['Document', 'objective', 'documents d JOIN objectives o ON o.id=d.objective',
            'o.id', 'd.title', 'o.title', ['d.title']],
    ];
    foreach($work as [$type,$page,$tables,$id,$title,$detail,$fields]) {
        $matches=businessSearchMatches($terms,$fields);
        foreach(rows("SELECT $id AS id,$title AS title,$detail AS detail FROM $tables WHERE o.org=? AND $visible$matches
            ORDER BY CASE WHEN $title=? THEN 0 WHEN LOCATE(?,$title)=1 THEN 1 ELSE 2 END,id DESC LIMIT 16",
            [$u['org'],...$terms,$query,$query]) as $row) {
            $add($row['title'],$type,$row['detail'],'/?p='.$page.'&id='.(int)$row['id']);
        }
    }
    $matches=businessSearchMatches($terms,['m.title','m.agenda','m.minutes','host.name']);
    foreach(rows("SELECT m.id,m.title,m.starts FROM meetings m JOIN users host ON host.id=m.host WHERE m.org=?$matches
        ORDER BY CASE WHEN m.title=? THEN 0 WHEN LOCATE(?,m.title)=1 THEN 1 ELSE 2 END,m.starts DESC LIMIT 16",
        [$u['org'],...$terms,$query,$query]) as $row) {
        $id=(int)$row['id'];
        $add($row['title'],'Meeting',indiaTime($row['starts']).' IST','/?p=meetings&id='.$id.'#meeting-'.$id);
    }
    $matches=businessSearchMatches($terms,['m.body','author.name','f.filename']);
    foreach(rows("SELECT m.author,m.recipient,m.body,author.name,f.filename FROM messages m JOIN users author ON author.id=m.author
        LEFT JOIN chat_files f ON f.message=m.id
        WHERE m.org=? AND (m.recipient IS NULL OR m.recipient=? OR m.author=?)$matches ORDER BY m.id DESC LIMIT 12",
        [$u['org'],$u['id'],$u['id'],...$terms]) as $row) {
        $peer=$row['recipient']===null?0:(int)((int)$row['author']===(int)$u['id']?$row['recipient']:$row['author']);
        $excerpt=implode('',array_slice(preg_split('//u',trim(preg_replace('/\s+/u',' ',$row['body'])),-1,PREG_SPLIT_NO_EMPTY),0,110));
        $add($row['filename']??$excerpt,$peer?'Direct message':'Workspace chat',$row['name'],'/?p=chat'.($peer?'&id='.$peer:''));
    }
}

function businessSearchAllWords(array $terms,string $value): bool {
    foreach ($terms as $term) if (stripos($value,$term)===false) return false;
    return true;
}

function businessSearchApi(array $u): never {
    $query=businessSearchQuery($_GET['q']??'');
    if (($_GET['mode']??'')==='quotation_customer') {
        $company=requestedCompany($u,$_GET['company']??0);
        $jobId=(int)($_GET['job']??0);
        if ($jobId>0) {
            $job=businessJob($u,$jobId,'quote');
            allow((int)$job['company']===$company && businessCanIssue($u,$job));
        } else allow(businessLead($u));
        $customer=businessCatalogItem((int)$u['org'],(int)($_GET['customer']??0),['customer','contact'],$company);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(quotationCustomerDefaults($customer),JSON_THROW_ON_ERROR);
        exit;
    }
    if (($_GET['mode']??'')==='vendor_contact') {
        $job=businessJob($u,(int)($_GET['job']??0),'quote');
        $vendor=businessCatalogItem((int)$u['org'],(int)($_GET['vendor']??0),['vendor'],(int)$job['company']);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['routes'=>businessContactRoutes($vendor)],JSON_THROW_ON_ERROR);
        exit;
    }
    if (($_GET['mode']??'')==='picker') {
        $company=requestedCompany($u,$_GET['company']??0);
        $kinds=explode(',',(string)($_GET['kinds']??''));
        if (!businessLead($u)) {
            $job=businessJob($u,(int)($_GET['job']??0),'quote');
            allow((int)$job['company']===$company && ($kinds===['vendor'] || ($kinds===['customer','contact'] && businessCanIssue($u,$job))));
        }
        $items=businessCatalogSearch($u,$company,$kinds,$query,30);
        $items=array_map(fn($item)=>['sourceLabel'=>BUSINESS_SOURCES[$item['source']]]+array_diff_key($item,['company'=>true,'external_id'=>true]),$items);
    } else {
        $company=($_GET['scope']??'')==='all'?null:requestedCompany($u,$_GET['company']??0);
        $items=businessSearchResults($u,$company,$query);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['items'=>$items,'companies'=>permittedCompanyProfiles($u)],JSON_THROW_ON_ERROR);
    exit;
}

function businessSearchPage(array $u): void {
    $query=businessSearchQuery($_GET['q']??'');
    $company=($_GET['company']??'all')==='all'?null:requestedCompany($u,$_GET['company']);
    intro('Workspace','Search workspace','Find work, messages, meetings, teammates and business records.');
    echo '<form class="panel workspace-search-form" method="get" role="search" aria-label="Search workspace"><input type="hidden" name="p" value="business_search">';
    pageSizeField();
    echo '<div class="workspace-search-entry"><label>Search terms<input type="search" name="q" value="'.h($query).'" placeholder="GSTIN, CIN, HSN, SKU or invoice number" enterkeyhint="search" required></label><button type="submit">Search</button></div>';
    selectBox('Company scope','company',['all'=>'All companies']+array_column(permittedCompanyProfiles($u),'name','company'),$company??'all');
    echo '</form>';
    if (!businessSearchTerms($query)) return;
    $items=businessSearchResults($u,$company,$query);
    echo '<section class="panel workspace-search-results" aria-labelledby="workspace-search-results"><h2 id="workspace-search-results">Results</h2>';
    if (!$items) emptyBox('No matches. Try a shorter search or a different company.');
    $list=pagination(count($items));
    foreach(pageItems($items,$list) as $item) {
        echo '<a class="goalrow" href="'.h($item['path']).'"><div><strong>'.h($item['title']).'</strong><small>'.h($item['detail']).'</small></div><span class="tag">'.h($item['type']).'</span></a>';
    }
    webPagination($list,label:'Search results'); echo '</section>';
}
