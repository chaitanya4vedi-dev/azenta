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

function businessCatalogSearch(array $u,int $company,array $kinds,string $query,int $limit=20): array {
    $kinds=array_values(array_intersect(array_keys(CATALOG_TYPES),$kinds));
    if (!$kinds) return [];
    $terms=businessSearchTerms($query);
    $marks=implode(',',array_fill(0,count($kinds),'?'));
    $sku="COALESCE(JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.sku')),'')";
    $matches=businessSearchMatches($terms,['name','external_id','details','attributes','phone','email']);
    $limit=max(1,min($limit,100));
    return rows("SELECT id,name,kind,source,$sku AS sku FROM business_catalog
        WHERE org=? AND company=? AND kind IN ($marks)$matches
        ORDER BY CASE WHEN $sku<>'' AND $sku=? THEN 0 WHEN external_id=? THEN 0 WHEN name=? THEN 1
            WHEN LOCATE(?,name)=1 THEN 2 ELSE 3 END,name,id LIMIT $limit",
        [$u['org'],$company,...$kinds,...$terms,$query,$query,$query,$query]);
}

function businessSearchResults(array $u,int $company,string $query): array {
    $terms=businessSearchTerms($query);
    if (!$terms) return [];
    $results=[];
    if (businessLead($u)) {
        foreach (businessCatalogSearch($u,$company,array_keys(CATALOG_TYPES),$query,24) as $row) {
            $results[]=['title'=>$row['name'],'type'=>CATALOG_TYPES[$row['kind']],
                'detail'=>trim(implode(' · ',array_filter([$row['sku'],BUSINESS_SOURCES[$row['source']]]))),
                'path'=>'/?p=catalog_item&id='.(int)$row['id']];
        }
    }
    [$scope,$args]=businessScope($u);
    $matches=businessSearchMatches($terms,['j.title','j.external_id','j.details','party.name','product.name']);
    foreach (rows("SELECT j.id,j.kind,j.title,j.state,party.name AS party FROM business_jobs j
        LEFT JOIN business_catalog party ON party.id=j.party LEFT JOIN business_catalog product ON product.id=j.product
        WHERE j.org=? AND j.company=?$scope$matches ORDER BY j.id DESC LIMIT 15",[$u['org'],$company,...$args,...$terms]) as $row) {
        $page=$row['kind']==='bill'?'bill':'quote';
        $results[]=['title'=>$row['title'],'type'=>$page==='bill'?'Invoice':'Pricing request',
            'detail'=>implode(' · ',array_filter([$row['party'],$row['state']])),'path'=>'/?p='.$page.'&id='.(int)$row['id']];
    }
    foreach(companyProfiles((int)$u['org']) as $profile) {
        if (!businessSearchAllWords($terms,$profile['name'])) continue;
        $path=$u['role']==='Admin'?'companies':'bills';
        $results[]=['title'=>$profile['name'],'type'=>'Company','detail'=>'Workspace company','path'=>'/?p='.$path.'&company='.(int)$profile['company']];
    }
    foreach(people($u) as $person) {
        if (!$person['enabled'] || !businessSearchAllWords($terms,$person['name'].' '.$person['role'].' '.$person['email'])) continue;
        $results[]=['title'=>$person['name'],'type'=>'Teammate','detail'=>$person['role'],'path'=>'/?p=team'];
        if (count($results)>=45) break;
    }
    return $results;
}

function businessSearchAllWords(array $terms,string $value): bool {
    foreach ($terms as $term) if (stripos($value,$term)===false) return false;
    return true;
}

function businessSearchApi(array $u): never {
    $query=businessSearchQuery($_GET['q']??'');
    $company=requestedCompany($u,$_GET['company']??0);
    if (($_GET['mode']??'')==='picker') {
        $kinds=explode(',',(string)($_GET['kinds']??''));
        if (!businessLead($u)) {
            $job=businessJob($u,(int)($_GET['job']??0),'quote');
            allow((int)$job['company']===$company && $kinds===['vendor']);
        }
        $items=businessCatalogSearch($u,$company,$kinds,$query,30);
    } else {
        $items=businessSearchResults($u,$company,$query);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['items'=>$items,'companies'=>companyProfiles((int)$u['org'])],JSON_THROW_ON_ERROR);
    exit;
}

function businessSearchPage(array $u): void {
    $query=businessSearchQuery($_GET['q']??'');
    $company=requestedCompany($u,$_GET['company']??0);
    intro('Business workspace','Search workspace','Find a product, SKU, customer, supplier, company, teammate or assigned record.');
    echo '<form class="panel" method="get"><input type="hidden" name="p" value="business_search">';
    selectBox('Search company','company',array_column(companyProfiles((int)$u['org']),'name','company'),$company);
    input('Search','q','search',true,$query);
    endform('Search');
    if (!businessSearchTerms($query)) return;
    $items=businessSearchResults($u,$company,$query);
    panel('Results');
    if (!$items) emptyBox('No matching records in your access scope.');
    foreach($items as $item) {
        echo '<a class="goalrow" href="'.h($item['path']).'"><div><strong>'.h($item['title']).'</strong><small>'.h($item['detail']).'</small></div><span class="tag">'.h($item['type']).'</span></a>';
    }
    echo '</section>';
}
