<?php
declare(strict_types=1);

function businessNav(array $u,string $page,int $company): void {
    $profile=businessCompany((int)$u['org'],$company);
    $profiles=permittedCompanyProfiles($u);
    $compact=androidBusinessView();
    echo '<section class="business-bar"><nav class="business-nav" aria-label="Business workspace">';
    $tools=[];
    foreach (['business'=>'Work queue','bills'=>'Outstanding bills','quotes'=>'Quotations','business_search'=>'Search','catalog'=>'Catalog','imports'=>'Accounting imports','companies'=>'Companies'] as $key=>$label) {
        if (($key==='catalog' && !businessCanBrowseCatalog($u)) || (in_array($key,['imports','companies'],true) && $u['role']!=='Admin')) continue;
        $title=$compact?match($key){'bills'=>'Bills','imports'=>'Imports',default=>$label}:$label;
        $link=' href="/?p='.$key.'&amp;company='.$company.'"'.($page===$key?' aria-current="page"':'').'>'.h($title).'</a>';
        if (in_array($key,['catalog','imports','companies'],true)) {
            $tools[$key]='<a'.$link;
            echo '<a class="business-admin-link"'.$link;
        } else echo '<a'.$link;
    }
    if ($tools && !androidBusinessView()) {
        echo '<details class="business-nav-tools"><summary'.(isset($tools[$page])?' aria-current="page"':'').'>Tools</summary><div>'.implode('',$tools).'</div></details>';
    }
    echo '</nav>';
    if (count($profiles)>1) {
        echo '<details class="company-picker"><summary><span><small>Company</small><strong>'.h($profile['name']).'</strong></span><span class="company-picker-action">Switch</span></summary>';
        echo '<div class="company-picker-options" role="group" aria-label="Switch company">';
        foreach ($profiles as $option) {
            form('business_company_switch',['page'=>$page,'selected_company'=>$option['company']]);
            echo '<button type="submit"'.((int)$option['company']===$company?' aria-current="true"':'').'>'.h($option['name']).'</button></form>';
        }
        echo '</div></details>';
    } else {
        echo '<p class="company-label"><span>Company</span> '.h($profile['name']).'</p>';
    }
    echo '</section>';
    if (in_array($page,['bills','quotes'],true)) businessNotificationPanel($u,$page,$company);
}

function catalogOptions(array $u,int $company,array $types,bool $blank=false): array {
    $options=$blank?[0=>'None']:[];
    $marks=implode(',',array_fill(0,count($types),'?'));
    foreach (rows("SELECT id,name,kind,source FROM business_catalog WHERE org=? AND company=? AND kind IN ($marks) ORDER BY name,id LIMIT 10000",[$u['org'],$company,...$types]) as $row) {
        $options[$row['id']]=$row['name'].' · '.CATALOG_TYPES[$row['kind']].' · '.BUSINESS_SOURCES[$row['source']];
    }
    return $options;
}

function businessCatalogPicker(array $u,int $company,string $label,string $name,array $types,bool $blank=false,mixed $selected=null,int $job=0): void {
    $options=catalogOptions($u,$company,$types,$blank);
    echo '<div class="catalog-picker" data-catalog-picker data-company="'.$company.'" data-kinds="'.h(implode(',',$types)).'" data-job="'.$job.'">';
    echo '<label hidden data-catalog-query>'.h('Find '.$label).'<input type="search" autocomplete="off" placeholder="Type a name or SKU"></label>';
    selectBox($label,$name,$options,$selected);
    if ($types===['vendor'] && $job>0) {
        echo '<div class="business-work-links" data-vendor-contact data-contact-csrf="'.h($_SESSION['csrf']).'" aria-live="polite"></div>';
        echo '<small class="contact-feedback" role="status" data-contact-feedback></small>';
    }
    echo '<small role="status" data-catalog-status></small></div>';
}

function businessAssignmentFields(array $u,int $company,array $selected=[]): void {
    $members=rows('SELECT u.id,u.name,u.role,s.designation,s.responsibilities FROM users u LEFT JOIN staff_onboarding s ON s.claimed_user=u.id
        WHERE u.org=? AND u.enabled=1 AND (u.staff_company IS NULL OR u.staff_company=?) ORDER BY u.name,u.id',[$u['org'],$company]);
    echo '<fieldset class="business-people"><legend>Assigned members</legend>';
    echo '<label hidden data-assignee-search>Find a teammate<input type="search" placeholder="Name, role or responsibility" autocomplete="off"></label><small role="status" data-assignee-status></small>';
    foreach ($members as $member) echo '<label class="check" data-assignee><input type="checkbox" name="assignees[]" value="'.(int)$member['id'].'"'.(in_array((int)$member['id'],$selected,true)?' checked':'').'><span>'.h($member['name']).' <small>'.h(workspaceRole($member,(int)$u['owner_id']).($member['designation']?' · '.$member['designation']:'').($member['responsibilities']?' · '.$member['responsibilities']:'')).'</small></span></label>';
    echo '</fieldset>';
}

function businessRemarkFields(): void {
    input('Person spoken to','contact_person','text',false);
    input('Contact date and time (IST)','contact_at','datetime-local',false);
    echo '<small>Leave the contact time blank to use the time you save this remark.</small>';
    input('Next follow-up date and time (IST)','next_contact_at','datetime-local',false);
}

function businessFilter(string $page,string $search,array $options=[],string $current='',int $company=0,array $assignmentOptions=[],string $assignment='',array $dates=[],string $source=''): void {
    echo '<form method="get" class="business-filter"><input type="hidden" name="p" value="'.h($page).'"><input type="hidden" name="company" value="'.$company.'">';
    input('Search','q','search',false,$search);
    pageSizeField();
    if ($options) selectBox('Filter','filter',$options,$current);
    if ($page==='catalog') selectBox('Source','source',[''=>'All sources']+BUSINESS_SOURCES,$source);
    if ($assignmentOptions) selectBox('Assigned to','assignment',$assignmentOptions,$assignment);
    if ($dates) {
        selectBox('Date type','date_type',['invoice'=>'Invoice date','due'=>'Due date'],$dates['type']);
        input('From date','date_from','date',false,$dates['from']??'');
        input('Through date','date_to','date',false,$dates['to']??'');
    }
    endform('Apply');
}

function businessRefreshMarker(string $kind,int $id,int $revision): void {
    echo '<div class="business-refresh" data-business-refresh="'.h($kind).'" data-business-id="'.$id.'" data-business-revision="'.$revision.'">';
    echo '<button type="button" class="secondary" data-business-refresh-button>Refresh</button><small role="status" data-business-refresh-status></small></div>';
}

function businessWorkPage(array $u): void {
    $company=activeBusinessCompany($u);
    $lead=businessLead($u);
    intro(workspaceRole($u,(int)$u['owner_id']),$lead?'Business work queue':'My business work');
    businessNav($u,'business',$company);
    if ($lead && businessWritable($u)) echo '<div class="business-work-links"><a class="business-link-primary" href="/?p=quote_create&amp;company='.$company.'">Generate quotation</a></div>';
    [$scope,$params]=businessScope($u);
    $counts=rows("SELECT j.kind,COUNT(*) AS active,
        SUM(EXISTS(SELECT 1 FROM business_assignees a JOIN users m ON m.id=a.member WHERE a.job=j.id AND m.enabled=1)) AS assigned,
        SUM(EXISTS(SELECT 1 FROM business_assignees a WHERE a.job=j.id AND a.member=?)) AS mine
        FROM business_jobs j WHERE j.org=? AND j.company=? AND ((j.kind='bill' AND j.balance>0) OR (j.kind='quote' AND j.state='Open'))$scope GROUP BY j.kind",
        [$u['id'],$u['org'],$company,...$params]);
    $counts=array_column($counts,null,'kind');
    $actions=[];
    $dueContacts=(int)one("SELECT COUNT(*) AS n FROM business_jobs j WHERE j.org=? AND j.company=? AND j.kind='bill'$scope"
        .collectionFollowupDueCondition(),[$u['org'],$company,...$params])['n'];
    if ($dueContacts) {
        $actions[]=[number_format($dueContacts).' collection follow-ups due',['p'=>'bills','company'=>$company,'filter'=>'followup_due'],''];
    }
    foreach (['bill'=>['bills','outstanding','outstanding bills'],'quote'=>['quotes','open','pricing requests']] as $kind=>[$page,$filter,$label]) {
        $count=$counts[$kind]??['active'=>0,'assigned'=>0,'mine'=>0];
        $unassigned=(int)$count['active']-(int)$count['assigned'];
        $link=['p'=>$page,'company'=>$company,'filter'=>$filter];
        if ($lead && $unassigned>0) $actions[]=[number_format($unassigned).' unassigned '.$label,$link+['assignment'=>'unassigned'],''];
        if ((int)$count['mine']>0) $actions[]=[number_format((int)$count['mine']).' '.$label.' assigned to me',$link+['assignment'=>'mine'],''];
    }
    if ($u['role']==='Admin') {
        $profile=businessCompany((int)$u['org'],$company);
        if (!companyProfileReady($profile) || !$profile['logo_mime']) {
            $actions[]=[companyProfileReady($profile)?'Add the company logo to quotations':'Complete the company quotation profile',
                ['p'=>'companies','company'=>$company],'#company-profile'];
        }
    }
    if ($actions) {
        echo '<section class="panel business-work-tools"><h2>Suggested next actions</h2><div class="business-work-links">';
        foreach ($actions as [$label,$link,$anchor]) {
            echo '<a href="/?'.h(http_build_query($link).$anchor).'">'.h($label).'</a>';
        }
        echo '</div></section>';
    }
    businessCommandFinance($u,$company,$scope,$params);
    echo '<div class="business-work-grid">';
    foreach (['bill'=>['bills','Collections','Outstanding bills assigned to you','outstanding'],'quote'=>['quotes','Pricing & quotations','Open pricing requests assigned to you','open']] as $kind=>[$page,$label,$mine,$filter]) {
        $count=$counts[$kind]??['active'=>0,'mine'=>0,'assigned'=>0];
        $base='/?'.h(http_build_query(['p'=>$page,'company'=>$company,'filter'=>$filter]));
        echo '<section class="panel business-work-card"><h2>'.h($label).'</h2><div class="business-work-metric"><strong>'.(int)$count['active'].'</strong><span>'.h($lead?($kind==='bill'?'Outstanding bills':'Open pricing requests'):$mine).'</span></div>';
        echo '<div class="business-work-links"><a class="business-link-primary" href="'.$base.'">'.($lead?'View team work':'Open my work').'</a>';
        if ($lead) echo '<a href="'.$base.'&amp;assignment=unassigned">'.((int)$count['active']-(int)$count['assigned']).' unassigned</a><a href="'.$base.'&amp;assignment=mine">My work <span>'.(int)$count['mine'].'</span></a>';
        echo '</div></section>';
    }
    echo '</div>';
    if ($u['role']==='Admin') echo '<section class="panel business-work-tools"><h2>Workspace setup</h2><div class="business-work-links"><a href="/?p=team">Manage people and roles</a><a href="/?p=imports&amp;company='.$company.'">Accounting imports</a><a href="/?p=companies&amp;company='.$company.'">Companies and Tally</a></div></section>';
    if ($u['platform']) echo '<p><a href="/?p=platform">Platform administration</a></p>';
}


function businessCommandFinance(array $u,int $company,string $scope,array $params): void {
    $buckets=rows("SELECT j.currency,CASE c.kind WHEN 'vendor' THEN 'Payable' WHEN 'customer' THEN 'Receivable' ELSE 'Unclassified' END AS direction,
        COUNT(*) AS invoices,SUM(j.balance) AS total,
        SUM(CASE WHEN j.due < DATE(UTC_TIMESTAMP()+INTERVAL 330 MINUTE) THEN j.balance ELSE 0 END) AS overdue,
        SUM(CASE WHEN j.due IS NULL THEN j.balance ELSE 0 END) AS undated,
        SUM(CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(j.attributes,'$.tally_outstanding_unconfirmed'))='true' THEN j.balance ELSE 0 END) AS review_amount
        FROM business_jobs j LEFT JOIN business_catalog c ON c.id=j.party AND c.org=j.org AND c.company=j.company
        WHERE j.org=? AND j.company=? AND j.kind='bill' AND j.balance>0 AND j.state<>'Balance unknown'$scope
        GROUP BY j.currency,direction ORDER BY direction,j.currency",[$u['org'],$company,...$params]);
    echo '<section class="panel command-finance"><div class="command-section-heading"><div><small>FINANCIAL WORKSPACE</small><h2>Outstanding at a glance</h2></div><a href="/?p=bills&amp;company='.$company.'">Open invoices</a></div>';
    echo '<p class="command-muted">Last reported outstanding balances in your permitted records, grouped by currency and party type. Amounts needing reconciliation are identified separately.</p>';
    if (!$buckets) emptyBox('No positive reported outstanding balances in this view.');
    else {
        echo '<div class="command-finance-grid">';
        foreach ($buckets as $bucket) {
            $total=(int)$bucket['total']; $late=(int)$bucket['overdue']; $undated=(int)$bucket['undated'];
            $percent=$total>0?(int)round(100*$late/$total):0;
            $currency=$bucket['currency'];
            echo '<article class="command-finance-card"><small>'.h($bucket['direction'].' · '.$currency).'</small><strong class="command-value">'.h($currency.' '.businessAmount($total)).'</strong><small>'.number_format((int)$bucket['invoices']).' invoices</small>';
            echo '<div class="command-aging"><span>Overdue</span><strong>'.h(businessAmount($late)).'</strong></div><progress max="100" value="'.$percent.'" aria-label="'.h($bucket['direction'].' overdue share in '.$currency).'">'.$percent.'%</progress>';
            echo '<div class="command-aging"><span>'.$percent.'% overdue</span><span>Undated: '.h(businessAmount($undated)).'</span></div>';
            if ((int)$bucket['review_amount']>0) echo '<p class="command-review">Needs review: '.h($currency.' '.businessAmount((int)$bucket['review_amount'])).' included in the reported balance. <a href="/?p=bills&amp;company='.$company.'&amp;filter=reconcile">Review</a></p>';
            echo '</article>';
        }
        echo '</div>';
    }
    if ($u['role']==='Admin') {
        tallySyncCard((int)$u['org'],$company);
    }
    echo '</section>';
}

function tallySyncCard(int $org,int $company): void {
    $status=tallySyncSummary($org,$company);
    echo '<section class="command-sync sync-card"><div><small>ACCOUNTING CONNECTION</small><h3>'.h($status['label']).'</h3><p>'.h($status['detail']).'</p>';
    echo '<p class="command-muted">Accepted batches in the last 24 hours: '.number_format($status['batches']).'.</p>';
    echo '<p class="command-muted">Last complete outstanding report: '.h($status['outstanding_at']?indiaTime($status['outstanding_at']).' IST':'Awaiting a confirmed report').'.</p></div>';
    echo '<a href="/?p=imports&amp;company='.$company.'">Import history</a></section>';
}

function businessList(array $u,string $kind): void {
    $bill=$kind==='bill'; $page=$bill?'bills':'quotes';
    $company=activeBusinessCompany($u);
    $lead=businessLead($u);
    intro(workspaceRole($u,(int)$u['owner_id']),$bill?'Outstanding bills':'Quotations',$bill?'Track receivables, payables and payment commitments.':'Collect vendor offers, compare configurations and issue customer quotations.');
    businessNav($u,$page,$company);
    if (!$bill && $lead && businessWritable($u)) {
        echo '<div class="business-work-links workflow-actions"><a class="business-link-primary" href="/?p=quote_create&amp;company='.$company.'">Generate quotation</a><a href="#new-pricing">Start a pricing request</a></div>';
    }
    businessRefreshMarker($page,0,businessWorkspaceRevision((int)$u['org']));
    $search=is_string($_GET['q']??null)?trim(substr($_GET['q'],0,100)):'';
    $defaultFilter=$bill?'outstanding':'all';
    $options=$bill?['outstanding'=>'Outstanding','overdue'=>'Overdue','followup_due'=>'Follow-ups due','promised'=>'Promised','disputed'=>'Disputed','reconcile'=>'Review Tally balance','paid'=>'Paid','all'=>'All invoices']:['all'=>'All requests','open'=>'Open','quoted'=>'Quoted'];
    $filter=is_string($_GET['filter']??null) && isset($options[$_GET['filter']])?$_GET['filter']:$defaultFilter;
    $assignmentOptions=$lead?[''=>'Everyone','mine'=>'Me','unassigned'=>'Unassigned']+array_column(rows('SELECT id,name FROM users WHERE org=? AND enabled=1 AND id<>? ORDER BY name,id',[$u['org'],$u['id']]),'name','id'):[];
    $assignment=is_string($_GET['assignment']??null) && isset($assignmentOptions[$_GET['assignment']])?$_GET['assignment']:'';
    $dates=$bill?['type'=>($_GET['date_type']??null)==='due'?'due':'invoice',
        'from'=>importDate($_GET['date_from']??null,'start date'),'to'=>importDate($_GET['date_to']??null,'end date')]:[];
    if ($dates && $dates['from'] && $dates['to'] && $dates['from']>$dates['to']) fail('Choose an end date on or after the start date.');
    if (!androidBusinessView()) {
        $quickFilters=$bill?['outstanding','overdue','followup_due','paid','all']:array_keys($options);
        // Keep the selection visible when it came from an option outside the shortcuts.
        $filterKeys=in_array($filter,$quickFilters,true)?$quickFilters:[...$quickFilters,$filter];
        echo '<nav class="business-quick-filters" aria-label="'.($bill?'Invoice status':'Pricing request status').'">';
        foreach ($filterKeys as $key) {
            $url='/?'.http_build_query(['p'=>$page,'company'=>$company,'q'=>$search,'filter'=>$key,'assignment'=>$assignment,'size'=>pagination(0)['size']]
                +($dates?['date_type'=>$dates['type'],'date_from'=>$dates['from'],'date_to'=>$dates['to']]:[]));
            echo '<a href="'.h($url).'"'.($key===$filter?' aria-current="page"':'').'>'.h($options[$key]).'</a>';
        }
        echo '</nav>';
    }
    businessFilter($page,$search,$options,$filter,$company,$assignmentOptions,$assignment,$dates);
    if ($lead && businessWritable($u)) {
        $startingParty=null;
        $startingProduct=null;
        if (!$bill && is_string($_GET['for_contact']??null) && ctype_digit($_GET['for_contact'])) {
            $startingParty=businessCatalogItem((int)$u['org'],(int)$_GET['for_contact'],['customer','contact'],$company)['id'];
        }
        if (!$bill && is_string($_GET['for_product']??null) && ctype_digit($_GET['for_product'])) {
            $startingProduct=businessCatalogItem((int)$u['org'],(int)$_GET['for_product'],['product'],$company)['id'];
        }
        if (!$bill) echo '<details class="drawer" id="new-pricing"'.($startingParty || $startingProduct?' open':'').'><summary>New pricing request</summary>';
        else drawer('Add invoice');
        form('business_create',['kind'=>$kind,'company_id'=>$company]);
        input($bill?'Invoice title':'Request title','title');
        if ($bill) input('Invoice reference','reference','text',false);
        businessCatalogPicker($u,$company,$bill?'customer or vendor':'customer (optional)','party',$bill?['customer','vendor','contact']:['customer','contact'],true,$startingParty);
        if (!$bill) businessCatalogPicker($u,$company,'product','product',['product'],false,$startingProduct);
        selectBox('Currency','currency',choices(BUSINESS_CURRENCIES),'INR');
        if ($bill) { input('Original invoice amount','amount'); input('Invoice date','invoice_date','date',false); input('Due date','due','date'); }
        area($bill?'Invoice notes':'Required configuration','details','',false);
        businessAssignmentFields($u,$company);
        endform($bill?'Add invoice':'Create pricing request'); echo '</details>';
        if (!$bill && $u['role']==='Admin') businessBrandForm($u,$company);
    }
    [$scope,$params]=businessScope($u);
    $condition=match($filter) {
        'outstanding'=>' AND j.balance>0',
        'overdue'=>' AND j.balance>0 AND j.due<DATE(UTC_TIMESTAMP() + INTERVAL 330 MINUTE)',
        'followup_due'=>collectionFollowupDueCondition(),
        'promised'=>" AND j.state='Promised'",
        'disputed'=>" AND j.state='Disputed'",
        'reconcile'=>" AND j.source='tally' AND j.balance>0 AND JSON_UNQUOTE(JSON_EXTRACT(j.attributes,'$.tally_outstanding_unconfirmed'))='true'",
        'paid'=>" AND j.state='Paid'",
        'open'=>" AND j.state='Open'",
        'quoted'=>" AND j.state='Quoted'",
        default=>'',
    };
    if ($assignment==='unassigned') $condition.=' AND NOT EXISTS(SELECT 1 FROM business_assignees a JOIN users m ON m.id=a.member WHERE a.job=j.id AND m.enabled=1)';
    elseif ($assignment!=='') {
        $condition.=' AND EXISTS(SELECT 1 FROM business_assignees a WHERE a.job=j.id AND a.member=?)';
        $params[]=$assignment==='mine'?(int)$u['id']:(int)$assignment;
    }
    if ($search!=='') {
        $condition.=' AND (INSTR(j.title,?)>0 OR INSTR(j.external_id,?)>0 OR INSTR(c.name,?)>0 OR INSTR(c.phone,?)>0 OR INSTR(p.name,?)>0)';
        array_push($params,$search,$search,$search,$search,$search);
    }
    $byDate=$dates && ($dates['from'] || $dates['to']);
    $dateField=($dates['type']??'')==='due'?'j.due':'j.invoice_date';
    if ($byDate && $dates['from']) { $condition.=" AND $dateField>=?"; $params[]=$dates['from']; }
    if ($byDate && $dates['to']) { $condition.=" AND $dateField<=?"; $params[]=$dates['to']; }
    $base=" FROM business_jobs j LEFT JOIN business_catalog c ON c.id=j.party LEFT JOIN business_catalog p ON p.id=j.product WHERE j.org=? AND j.company=? AND j.kind=?$scope$condition";
    $args=[$u['org'],$company,$kind,...$params];
    echo '<div data-refresh-section="workspace">';
    if ($bill) {
        $totals=rows('SELECT j.currency,IF(c.kind=\'vendor\',\'Payable\',\'Receivable\') AS direction,SUM(j.balance) AS due_balance'.$base.' AND j.balance>0 GROUP BY j.currency,direction',$args);
        if ($totals) {
            echo '<div class="business-totals">';
            foreach ($totals as $total) echo '<div><small>'.h($total['direction']).'</small><strong>'.h($total['currency'].' '.businessAmount((int)$total['due_balance'])).'</strong></div>';
            echo '</div>';
        }
    }
    $cursor=max(0,(int)($_GET['before']??0));
    $cursorSql=$cursor?' AND j.id<?':'';
    $assigned=$lead?',(SELECT GROUP_CONCAT(m.name ORDER BY m.name SEPARATOR \' · \') FROM business_assignees a JOIN users m ON m.id=a.member WHERE a.job=j.id AND m.enabled=1) AS owners':'';
    $followup=$bill?",(SELECT JSON_OBJECT('outcome',JSON_UNQUOTE(JSON_EXTRACT(e.metadata,'$.outcome')),'next',JSON_UNQUOTE(JSON_EXTRACT(e.metadata,'$.next_contact_at')),'recorded',e.happened,'author',m.name) FROM business_events e LEFT JOIN users m ON m.id=e.author WHERE e.job=j.id AND e.event IN ('Collection follow-up','Payment promised','Contact remark recorded') ORDER BY e.id DESC LIMIT 1) AS followup,JSON_UNQUOTE(JSON_EXTRACT(j.attributes,'$.tally_outstanding_unconfirmed')) AS reconciliation":'';
    $sort=$filter==='followup_due'?"JSON_UNQUOTE(JSON_EXTRACT(followup,'$.next')) ASC, ":($byDate?"$dateField DESC, ":'');
    [$items,$listing]=queryPage("SELECT j.id,j.title,j.currency,j.balance,j.invoice_date,j.due,j.promised,j.state,j.source,c.name AS party,c.kind AS party_kind,p.name AS product$assigned$followup",$base.$cursorSql,
        ' ORDER BY '.$sort.'j.id DESC',$cursor?[...$args,$cursor]:$args);
    if ($search!=='' || $filter!==$defaultFilter || $assignment!=='' || $cursor || $byDate) {
        $resetUrl='/?'.http_build_query(['p'=>$page,'company'=>$company]);
        echo '<div class="business-list-actions"><a href="'.h($resetUrl).'">Reset view</a></div>';
    }
    webPagination($listing,label:$bill?'Invoices':'Pricing requests');
    if (!$items) { emptyBox('No records match this view.'); echo '</div>'; return; }
    $assignable=$bill && $lead && businessWritable($u) && array_filter($items,fn($item)=>(int)$item['balance']>0 && !in_array($item['state'],['Paid','Balance unknown'],true));
    if ($assignable) {
        echo '<details class="drawer" id="bulk-collections"><summary>Assign selected invoices</summary><p>Select invoices on this page, then choose the teammates who should follow up. Existing assignments stay in place.</p>';
        echo '<form id="bulk-collections-form" method="post"><input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'"><input type="hidden" name="action" value="business_assign_bills"><input type="hidden" name="company_id" value="'.$company.'">';
        businessAssignmentFields($u,$company);
        endform('Assign selected invoices'); echo '</details>';
    }
    echo '<div class="panel table-scroll business-records"><table class="business-table business-list-table" aria-label="'.($bill?'Invoices':'Pricing requests').'"><thead><tr><th scope="col">'.($bill?'Invoice':'Request').'</th><th scope="col">Party</th><th scope="col">'.($bill?'Outstanding':'Product').'</th>'.($bill?'<th scope="col">Invoice date</th><th scope="col">Due date</th><th scope="col">Latest follow-up</th>':'').($lead?'<th scope="col">Assigned to</th>':'').'<th scope="col">Status</th></tr></thead><tbody>';
    foreach ($items as $item) {
        $pageLink=$bill?'bill':'quote';
        $late=$bill && $item['balance'] && $item['due'] && $item['due']<indiaToday();
        echo '<tr><td data-label="'.($bill?'Invoice':'Request').'"><a href="/?p='.$pageLink.'&amp;id='.(int)$item['id'].'">'.h($item['title']).'</a><small>'.h(BUSINESS_SOURCES[$item['source']]).'</small>';
        if ($assignable && (int)$item['balance']>0 && !in_array($item['state'],['Paid','Balance unknown'],true)) {
            echo '<label class="check bill-selection"><input type="checkbox" form="bulk-collections-form" name="bills[]" value="'.(int)$item['id'].'" aria-label="'.h('Select '.$item['title']).'">Select for assignment</label>';
        }
        echo '</td><td data-label="Party">'.h($item['party']??'—').($bill?'<small>'.($item['party_kind']==='vendor'?'Payable':'Receivable').'</small>':'').'</td><td data-label="'.($bill?'Outstanding':'Product').'">'.h($bill?($item['state']==='Balance unknown'?'Not reported':$item['currency'].' '.businessAmount((int)$item['balance'])):$item['product']).'</td>';
        if ($bill) echo '<td data-label="Invoice date">'.h(indiaDate($item['invoice_date'])).'</td><td data-label="Due date">'.h(indiaDate($item['due'])).($late?'<small class="business-warning">Overdue</small>':'').'</td>';
        if ($bill) {
            $follow=json_decode($item['followup']??'{}',true,512,JSON_THROW_ON_ERROR);
            echo '<td data-label="Latest follow-up">';
            if ($follow) {
                echo '<strong>'.h($follow['outcome']??'Recorded').'</strong><small>'.h(($follow['author']??'Former member').' · '.indiaTime($follow['recorded']).' IST').'</small>';
                if (!empty($follow['next']) && $follow['next']!=='null') {
                    $dueNow=$follow['next']<=gmdate('Y-m-d H:i:s') && (int)$item['balance']>0
                        && $item['reconciliation']!=='true' && !in_array($item['state'],['Paid','Balance unknown'],true);
                    echo '<small'.($dueNow?' class="business-warning"':'').'>'.($dueNow?'Follow-up due · ':'Next · ').h(indiaTime($follow['next'])).' IST</small>';
                }
            } else echo '<small>Not recorded</small>';
            echo '</td>';
        }
        if ($lead) echo '<td data-label="Assigned to">'.h($item['owners']??'Unassigned').'</td>';
        echo '<td data-label="Status"><span class="business-status">'.h($item['state']).'</span>';
        if ($bill && $item['reconciliation']==='true') echo '<small class="business-warning">Review Tally balance</small>';
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
    if ($assignable) echo '<p><a href="#bulk-collections">Assign selected invoices</a></p>';
    if ($listing['pages']>1) webPagination($listing,label:$bill?'Invoices':'Pricing requests');
    echo '</div>';
}

function businessBrandForm(array $u,int $company,string $returnPage='quotes'): void {
    $brand=businessCompany((int)$u['org'],$company);
    $ready=companyProfileReady($brand);
    echo '<details id="company-profile" class="drawer"'.(in_array($returnPage,['companies','quote_create'],true)&&!$ready?' open':'').'><summary>Company profile and quotation branding</summary>';
    form('business_brand',['company_id'=>$company,'return_page'=>$returnPage],true);
    echo '<p>New quotations use these company details. Enter the registered address and at least one business contact.</p>';
    input('Legal company name','company','text',true,$brand['name']);
    area('Registered address','address',$brand['address']);
    echo '<div class="pair">'; input('Business email','profile_email','email',false,$brand['profile_email']); input('Business phone','profile_phone','tel',false,$brand['profile_phone']); echo '</div>';
    input('Company website','website','url',false,$brand['website']);
    echo '<div class="pair">'; input('GSTIN or tax registration','tax_id','text',false,$brand['tax_id']); input('CIN or company registration','registration','text',false,$brand['registration']); echo '</div>';
    input('Authorized signatory name','signatory','text',false,$brand['signatory']);
    echo '<label>Company logo (transparent PNG recommended)<input type="file" name="logo" accept="image/png,image/jpeg"></label>';
    if ($brand['logo_mime']) echo '<label class="check"><input type="checkbox" name="clear_logo" value="1">Remove saved logo</label>';
    echo '<label>Company stamp (optional PNG or JPEG)<input type="file" name="stamp" accept="image/png,image/jpeg"></label>';
    if ($brand['stamp_mime']) echo '<label class="check"><input type="checkbox" name="clear_stamp" value="1">Remove saved stamp</label>';
    endform('Save company profile');
    echo '</details>';
}

function businessDetail(array $u,int $id,string $kind): void {
    $revision=businessWorkspaceRevision((int)$u['org']);
    $job=businessJob($u,$id,$kind); $bill=$kind==='bill';
    $company=(int)$job['company'];
    $title=$bill?'Outstanding bills':'Quotations';
    intro($title,$job['title'],BUSINESS_SOURCES[$job['source']].' · '.$job['state']);
    businessNav($u,$bill?'bills':'quotes',$company);
    $party=$job['party']?businessCatalogItem((int)$u['org'],(int)$job['party'],['customer','vendor','contact'],$company):null;
    $members=rows('SELECT u.id,u.name FROM business_assignees a JOIN users u ON u.id=a.member WHERE a.job=? ORDER BY u.name',[$id]);
    $canContact=businessWritable($u) && businessCanWork($u,$job);
    businessRefreshMarker($kind,$id,$revision);
    echo '<div class="business-work-links workflow-actions">';
    if ($bill && $canContact && (int)$job['balance']>0 && !in_array($job['state'],['Paid','Balance unknown'],true)) echo '<a class="business-link-primary" href="#collection-remark">Add collection remark</a>';
    if (!$bill && $canContact) {
        echo '<a class="business-link-primary" href="#vendor-remark">Record supplier price</a>';
        if (businessCanIssue($u,$job)) echo '<a href="#quote-issue">Generate customer quotation</a>';
    }
    if (businessWritable($u) && businessLead($u)) echo '<a href="#business-assign">Assign teammates</a>';
    echo '<a href="#business-history">View remarks and activity</a></div>';
    echo '<div data-refresh-section="record">';
    if ($bill) {
        $invoiceAttributes=json_decode($job['attributes'],true,512,JSON_THROW_ON_ERROR);
        $known=$job['state']!=='Balance unknown';
        // An older backfill could leave an estimate flag on a row already enriched by a full voucher.
        $hasVoucherAmount=$job['source']==='tally' && !empty($invoiceAttributes['voucher_number']) && !empty($invoiceAttributes['voucher_type']);
        $originalKnown=$hasVoucherAmount || empty($invoiceAttributes['tally_amount_estimated']);
        $review=!empty($invoiceAttributes['tally_outstanding_unconfirmed']);
        echo '<section class="panel command-invoice" aria-label="Invoice overview"><div class="command-section-heading"><div><small>'.h(BUSINESS_SOURCES[$job['source']]).' · INVOICE SUMMARY</small><h2>Payment overview</h2></div><span class="command-state">'.h($job['state']).'</span></div><div class="command-invoice-grid">';
        foreach ([
            ['Original amount',$originalKnown?$job['currency'].' '.businessAmount((int)$job['amount']):'Not reported'],
            [$review?'Last reported balance':'Outstanding balance',$known?$job['currency'].' '.businessAmount((int)$job['balance']):'Not reported'],
            ['Payment due',indiaDate($job['due'])]
        ] as [$label,$value]) echo '<div><small>'.h($label).'</small><strong>'.h($value).'</strong></div>';
        echo '</div>';
        if ($known && $originalKnown && (int)$job['amount']>0 && (int)$job['balance']<=(int)$job['amount']) {
            $remaining=(int)round(100*(int)$job['balance']/(int)$job['amount']);
            echo '<div class="command-aging"><span>Share of original amount outstanding</span><strong>'.$remaining.'%</strong></div><progress max="100" value="'.$remaining.'" aria-label="Outstanding share of original invoice">'.$remaining.'%</progress>';
        }
        if (!$known || !$originalKnown) echo '<p class="command-muted">The source has not reported every financial field. Missing amounts are not treated as zero.</p>';
        if ($review) echo '<p class="command-review">Review Tally balance: this reference was missing from the latest accepted outstanding snapshot. The previous balance is retained; absence is not proof of payment.</p>';
        $follow=latestCollectionUpdate($id);
        echo '<div class="command-followup"><h3>Latest collection update</h3>';
        if ($follow) {
            echo '<dl class="command-facts"><div><dt>Outcome</dt><dd>'.h($follow['outcome']).'</dd></div><div><dt>Recorded by</dt><dd>'.h($follow['author']).'</dd></div><div><dt>Contact time</dt><dd>'.h(indiaTime($follow['contact_at'])).' IST</dd></div><div><dt>Next follow-up</dt><dd>'.h($follow['next_contact_at']?indiaTime($follow['next_contact_at']).' IST':'Not scheduled').'</dd></div></dl>';
        } else echo '<p class="command-muted">No collection update recorded yet. Record the response after contacting the customer or vendor.</p>';
        echo '</div>';
        if ($party) {
            $partyAttributes=json_decode($party['attributes'],true,512,JSON_THROW_ON_ERROR);
            $partyFacts=['Name'=>$party['name'],'GSTIN'=>$partyAttributes['gstin']??null,'Phone'=>$party['phone'],'Email'=>$party['email'],'Address'=>$party['details'],'State'=>$partyAttributes['state']??null];
            echo '<h3>Linked '.h(strtolower(CATALOG_TYPES[$party['kind']])).'</h3><dl class="command-facts">';
            foreach ($partyFacts as $label=>$value) {
                if (!is_scalar($value) || !catalogReportedValue((string)$value)) continue;
                echo '<div><dt>'.h($label).'</dt><dd>'.h($value).'</dd></div>';
            }
            echo '</dl>';
            if (businessCanBrowseCatalog($u)) echo '<a href="/?p=catalog_item&amp;id='.(int)$party['id'].'">View full catalog record</a>';
        }
        echo '</section>';
    }
    panel($bill?'Invoice details':'Pricing request details');
    $reference=$bill && $job['source']==='tally' && preg_match('/\A[0-9a-f]{64}\z/',$job['external_id'])?$job['title']:$job['external_id'];
    echo '<dl><dt>Reference</dt><dd>'.h($reference).'</dd>';
    if ($party) {
        echo '<dt>'.h(CATALOG_TYPES[$party['kind']]).'</dt><dd>'.h($party['name']).'</dd>';
    }
    if ($bill) {
        $local=$job['promised']?(new DateTimeImmutable($job['promised']))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d H:i').' IST':'—';
        $balanceText=$known?$job['currency'].' '.businessAmount((int)$job['balance']):'Not reported';
        if ($known && $originalKnown) $balanceText.=' of '.businessAmount((int)$job['amount']);
        echo '<dt>'.($review?'Last reported outstanding':'Outstanding').'</dt><dd>'.h($balanceText).'</dd><dt>Invoice date</dt><dd>'.h($job['invoice_date']?indiaDate($job['invoice_date']):'Not provided').'</dd><dt>Due date</dt><dd>'.h(indiaDate($job['due'])).'</dd><dt>Payment promise</dt><dd>'.h($local).'</dd>';
    } else {
        $product=businessCatalogItem((int)$u['org'],(int)$job['product'],['product'],$company);
        echo '<dt>Product</dt><dd>'.h($product['name']).'</dd>';
    }
    echo '<dt>Assigned to</dt><dd>'.h(implode(', ',array_column($members,'name'))?:'Unassigned').'</dd></dl>';
    $routes=$party?businessContactRoutes($party):[];
    if ($bill && $party && $canContact && $party['kind']==='customer' && $job['balance']>0
        && empty($invoiceAttributes['tally_outstanding_unconfirmed']) && !in_array($job['state'],['Balance unknown','Disputed','Paid'],true)) {
        $routes=billCollectionRoutes($party,$job);
    }
    if ($routes) {
        echo '<div class="business-work-links" aria-label="Company contact">';
        foreach ($routes as $label=>$route) {
            $channel=array_search($label,BUSINESS_CONTACT_CHANNELS,true);
            $tracking=$canContact && $channel?' data-contact-tap="'.$channel.'" data-contact-job="'.$id.'" data-contact-kind="'.$kind.'" data-contact-csrf="'.h($_SESSION['csrf']).'"':'';
            echo '<a href="'.h($route).'"'.$tracking.'>'.h($label).'</a>';
        }
        echo '</div><small class="contact-feedback" role="status" data-contact-feedback></small>';
    }
    if ($job['details']) echo '<p>'.nl2br(h($job['details'])).'</p>';
    if ($bill) {
        $source=json_decode($job['attributes'],true,512,JSON_THROW_ON_ERROR);
        if ($job['invoice_date']) unset($source['invoice_date']);
        $dates=['invoice_date'=>'Bill date','payment_due'=>'Payment due','transaction_effective_date'=>'Effective transaction date',
            'source_reference_date'=>'Buyer reference date','purchase_order_date'=>'Purchase order date',
            'dispatch_date'=>'Dispatch date','e_invoice_ack_date'=>'e-Invoice acknowledgement date','e_way_bill_date'=>'e-Way Bill date',
            'source_created_date'=>'Created in Tally','source_created_time'=>'Tally creation time',
            'source_altered_date'=>'Last modified in Tally','source_altered_time'=>'Tally modification time','tally_received_at'=>'Received by Azenta'];
        $dateValues=['invoice_date'=>$job['invoice_date'],'payment_due'=>$job['due'],
            'tally_received_at'=>$job['tally_received_at']?indiaTime($job['tally_received_at']).' IST':null]+$source;
        foreach ($dates as $key=>$label) {
            if (in_array($key,['source_created_time','source_altered_time','tally_received_at'],true) || empty($dateValues[$key])) continue;
            try {
                $date=importDate($dateValues[$key],$label);
                if ($date) $dateValues[$key]=indiaDate($date);
            } catch (InputError) {}
        }
        renderReportedFacts('Invoice dates', $dates, $dateValues);
        $invoiceGroups=[
            'Voucher and buyer'=>['voucher_number'=>'Voucher number','voucher_type'=>'Voucher direction',
                'voucher_type_name'=>'Source voucher type','source_reference'=>'Buyer reference',
                'purchase_order'=>'Purchase order','party_mailing_name'=>'Buyer name','party_state'=>'Party state',
                'party_country'=>'Party country','buyer_address'=>'Buyer address','voucher_address'=>'Voucher address'],
            'Tax and compliance'=>['party_gstin'=>'Party GSTIN','place_of_supply'=>'Place of supply',
                'party_gst_registration_type'=>'GST registration type','e_invoice_irn'=>'Invoice reference number',
                'e_invoice_ack_number'=>'e-Invoice acknowledgement'],
            'Payment terms'=>['payment_terms'=>'Terms from source','bill_credit_period'=>'Bill credit period'],
            'Dispatch and transport'=>['consignee'=>'Consignee','destination'=>'Destination','carrier'=>'Carrier',
                'dispatch_document'=>'Dispatch document','transport_document'=>'Transport document','vehicle_number'=>'Vehicle number',
                'e_way_bill_number'=>'e-Way Bill number'],
        ];
        foreach ($invoiceGroups as $heading=>$fields) renderReportedFacts($heading,$fields,$source);
        if (isset($source['lines']) && is_array($source['lines']) && $source['lines']) {
            $columns=['name'=>'Item','hsn'=>'HSN/SAC','quantity'=>'Quantity','rate'=>'Rate','amount'=>'Amount'];
            foreach (['actual_quantity'=>'Actual quantity','discount'=>'Discount','order_number'=>'Order number','batch_number'=>'Batch','description'=>'Description'] as $key=>$label) {
                if (array_column($source['lines'],$key)) $columns[$key]=$label;
            }
            foreach (['gst_classification'=>'GST classification','gst_rate'=>'Reported GST rate'] as $key=>$label) {
                if (array_column($source['lines'],$key)) $columns[$key]=$label;
            }
            echo '<details open class="command-lines"><summary>Invoice line items</summary><div class="table-scroll"><table class="business-table record-lines" role="table"><thead><tr>';
            foreach ($columns as $label) echo '<th scope="col">'.h($label).'</th>';
            echo '</tr></thead><tbody>';
            foreach ($source['lines'] as $line) {
                if (!is_array($line)) continue;
                echo '<tr>';
                foreach ($columns as $key=>$label) {
                    $value=$line[$key]??null;
                    $reported=is_scalar($value) && catalogReportedValue((string)$value);
                    echo '<td data-label="'.h($label).'"'.(!$reported?' class="record-line-missing"':'').'>'.($key!=='name'?'<span class="record-line-label" aria-hidden="true">'.h($label).'</span>':'').'<span>'.h($reported?tallyInvoiceDisplayValue($key,(string)$value,$job['currency']):'—').'</span></td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div></details>';
        }
        if (!empty($source['ledger_entries']) && is_array($source['ledger_entries'])) {
            echo '<details class="command-lines" open><summary>Other invoice ledger entries (source amounts)</summary><p class="command-muted">Accounting entries as supplied by Tally; these are not a calculated tax breakdown.</p><div class="table-scroll"><table class="business-table"><thead><tr><th scope="col">Ledger</th><th scope="col">Amount</th></tr></thead><tbody>';
            foreach ($source['ledger_entries'] as $entry) {
                if (!is_array($entry)) continue;
                echo '<tr><td>'.h(is_scalar($entry['name']??null)?$entry['name']:'—').'</td><td>'.h(is_scalar($entry['amount']??null)?tallyInvoiceDisplayValue('amount',(string)$entry['amount'],$job['currency']):'—').'</td></tr>';
            }
            echo '</tbody></table></div></details>';
        }
        if (empty($source['lines'])) echo '<p class="empty">Invoice line items were not provided by the source. Import the voucher history to enrich this invoice.</p>';
        if ($source) echo '<details><summary>Invoice source details</summary><pre class="source-data">'.h(json_encode($source,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)).'</pre></details>';
    }
    echo '</section></div>';
    if ($bill) {
        echo '<section class="panel invoice-documents" id="invoice-documents"><h2>Invoice documents</h2>';
        $files=rows('SELECT f.id,f.filename,f.created,f.author,f.generated_snapshot,f.tally_original,s.token_hash,s.expires FROM invoice_files f
            LEFT JOIN invoice_file_shares s ON s.file=f.id WHERE f.job=?
            ORDER BY CASE WHEN f.generated_snapshot IS NOT NULL THEN 2 WHEN f.author IS NULL OR f.tally_original=1 THEN 0 ELSE 1 END,f.id DESC',[$id]);
        if ($job['source']==='tally') echo '<p class="command-muted">Use the original Tally PDF when available. An Azenta copy uses the synced voucher details.</p>';
        foreach ($files as $file) {
            $fileId=(int)$file['id'];
            echo '<div class="invoice-document" id="invoice-document-'.$fileId.'">';
            $documentSource=match(true) {
                $file['generated_snapshot']!==null=>'Generated from Tally data',
                $file['author']===null=>'Original Tally export',
                (bool)$file['tally_original']=>'Original Tally export · Uploaded',
                default=>'Attached PDF',
            };
            echo '<a class="goalrow" href="/?p=invoice_file&amp;id='.$fileId.'&amp;name='.rawurlencode($file['filename']).'"><strong>'.h($file['filename']).'</strong><small>'.h($documentSource.' · '.indiaTime($file['created']).' IST').'</small></a>';
            echo '<div class="business-work-links"><a href="/?p=invoice_file&amp;id='.$fileId.'&amp;preview=1">Preview PDF</a></div>';
            if (!$canContact) { echo '</div>'; continue; }
            $active=$file['expires'] && $file['expires']>gmdate('Y-m-d H:i:s');
            $token=$_SESSION['invoice_shares'][$fileId]??'';
            if ($active && $token!=='' && hash_equals($file['token_hash'],hash('sha256',$token))) {
                $url='https://azenta.ashki.in/?p=invoice_shared_pdf&key='.$token;
                copyableValue('Invoice PDF link',$url,'Copy invoice link');
                $message=['Hello,','Here is the PDF for invoice '.$job['title'].'.'];
                if ($job['invoice_date']) $message[]='Invoice date: '.indiaDate($job['invoice_date']);
                if (!$source || empty($source['tally_amount_estimated'])) {
                    $message[]='Invoice amount: '.$job['currency'].' '.businessAmount((int)$job['amount']);
                }
                if ($job['due'] && !empty($job['balance']) && empty($source['tally_outstanding_unconfirmed'])) {
                    $message[]='Due date: '.indiaDate($job['due']);
                    $message[]='Outstanding: '.$job['currency'].' '.businessAmount((int)$job['balance']);
                }
                $body=rawurlencode(implode("\n",$message)."\n\n".$url);
                $routes=$party?businessContactRoutes($party):[];
                echo '<div class="business-work-links">';
                if (isset($routes['Email'])) echo '<a href="'.h($routes['Email'].'?subject='.rawurlencode('Invoice '.$job['title']).'&body='.$body).'">Draft invoice email</a>';
                if (isset($routes['WhatsApp'])) echo '<a href="'.h($routes['WhatsApp'].'?text='.$body).'">Draft WhatsApp message</a>';
                echo '</div>';
            }
            if ($active) echo '<p class="command-muted">Anyone with the link can download this PDF until '.h(indiaTime($file['expires'])).' IST.</p>';
            $fields=['invoice_file_id'=>$fileId,'share_revision'=>$file['token_hash']??''];
            form('business_invoice_share',$fields);
            endform($active?'Replace customer link':'Create 24-hour customer link');
            if ($active) { form('business_invoice_revoke',$fields); endform('Revoke customer link'); }
            echo '</div>';
        }
        if (!$files) echo '<p class="empty">No invoice PDF is available yet.</p>';
        $copyReady=tallyInvoiceCopyReady($job,$source);
        if ($copyReady) echo '<div class="business-work-links"><a href="/?p=invoice_preview&amp;id='.$id.'">Preview A4 invoice copy</a></div>';
        if ($canContact && $copyReady) {
            form('business_invoice_generate',['job'=>$id]);
            endform('Generate PDF from Tally data');
        } elseif (!$files && $job['source']==='tally') {
            echo '<p class="command-muted">Azenta prepares a PDF after it receives the full Tally voucher.</p>';
        }
        if (businessWritable($u) && businessLead($u)) {
            if ($files) echo '<details class="drawer invoice-upload"><summary>Attach another invoice PDF</summary>';
            form('business_invoice_file',['job'=>$id],true);
            echo '<label>Invoice PDF<input type="file" required name="invoice_file" accept="application/pdf,.pdf"></label>';
            if ($job['source']==='tally') selectBox('PDF source','tally_original',['0'=>'Invoice attachment','1'=>'Original Tally export'],'0');
            endform('Attach invoice PDF');
            if ($files) echo '</details>';
        }
        echo '</section>';
    }
    if (businessWritable($u) && businessLead($u)) {
        echo '<details class="drawer" id="business-assign"><summary>Manage assignments</summary>';
        form('business_assign',['job'=>$id,'kind'=>$kind,'assignment_revision'=>assignmentRevision(array_column($members,'id'),(bool)$job['assignees_can_issue'])]);
        businessAssignmentFields($u,$company,array_map('intval',array_column($members,'id')));
        if (!$bill) echo '<label class="check"><input type="checkbox" name="can_issue" value="1"'.($job['assignees_can_issue']?' checked':'').'>Allow assigned members to approve supplier offers and issue customer quotations</label>';
        endform('Save assignments'); echo '</details>';
    }
    if ($bill && businessWritable($u) && businessCanWork($u,$job)) {
        drawer('Add an invoice team note');
        form('business_invoice_note',['job'=>$id,'kind'=>'bill','request_id'=>bin2hex(random_bytes(16))]);
        area('Note for your team','details');
        endform('Post team note'); echo '</details>';
        if (!in_array($job['state'],['Paid','Balance unknown'],true)) {
            echo '<details class="drawer" id="collection-remark"><summary>Add collection remark</summary>';
            form('business_followup',['job'=>$id,'kind'=>'bill','timezone'=>'Asia/Kolkata','commitment_revision'=>paymentCommitmentRevision($job),'request_id'=>bin2hex(random_bytes(16))]);
            selectBox('Contact method','method',choices(BUSINESS_REMARK_METHODS));
            selectBox('Outcome','outcome',choices(COLLECTION_OUTCOMES));
            businessRemarkFields();
            input('Promised payment date and time (IST)','promised','datetime-local',false);
            echo '<p class="command-muted">Payment reported records the statement from the customer only. The accounting balance changes only when the source confirms it.</p>';
            area('Response, reason for delay, payment reference or next action','details','',false); endform('Done · Save remark'); echo '</details>';
        }
        if (businessLead($u) && $job['source']==='manual') {
            drawer('Update invoice balance'); form('business_status',['job'=>$id,'kind'=>'bill','previous_balance'=>$job['balance']]);
            input('Outstanding balance','balance'); area('Payment or adjustment reference','details'); endform('Save balance'); echo '</details>';
        }
    }
    if (!$bill) businessQuoteOffers($u,$job);
    echo '<div data-refresh-section="contact-history">';
    businessContactTimeline($id);
    echo '</div>';
    if ($canContact && !$bill) {
        drawer('Record a contact follow-up');
        form('business_contact_log',['job'=>$id,'kind'=>$kind,'request_id'=>bin2hex(random_bytes(16))]);
        businessCatalogPicker($u,$company,'Supplier (optional)','vendor',['vendor'],true,0,$id);
        selectBox('Channel','channel',BUSINESS_CONTACT_CHANNELS);
        selectBox('Outcome','outcome',choices(BUSINESS_CONTACT_OUTCOMES));
        businessRemarkFields();
        area('Follow-up notes','details','',false); endform('Done · Save remark');
        echo '</details>';
    }
    echo '<div id="business-history" data-refresh-section="history">';
    panel('Remarks and activity');
    [$events,$eventsPage]=queryPage('SELECT e.*,u.name',' FROM business_events e LEFT JOIN users u ON u.id=e.author WHERE e.job=?',' ORDER BY e.id DESC',[$id],'events_page');
    if (!$events) emptyBox('No activity recorded.');
    foreach ($events as $event) {
        presentBusinessEvent($event);
    }
    webPagination($eventsPage,'events_page','Activity history'); echo '</section></div>';
}

function presentBusinessEvent(array $event): void {
    $metadata=json_decode($event['metadata']??'{}',true,512,JSON_THROW_ON_ERROR);
    echo '<article class="business-remark"><strong>'.h($event['event']).'</strong><small>'.h(($event['name']??'Accounting sync').' · Recorded '.indiaTime($event['happened']).' IST').'</small>';
    $context=array_filter([$metadata['method']??'', $metadata['outcome']??'', $metadata['company_contact']??'', $metadata['contact_person']??'']);
    if ($context) echo '<div class="remark-context">'.h(implode(' · ',$context)).'</div>';
    if (!empty($metadata['contact_at'])) echo '<small>'.($event['event']==='Quotation delivery recorded'?'Sent ':'Contacted ').h(indiaTime($metadata['contact_at'])).' IST</small>';
    if ($event['details']) echo '<p>'.nl2br(h($event['details'])).'</p>';
    if (!empty($metadata['remark'])) echo '<p>'.nl2br(h($metadata['remark'])).'</p>';
    if ($event['promised']) echo '<p class="remark-next"><strong>Payment promised</strong> '.h(indiaTime($event['promised'])).' IST</p>';
    if (!empty($metadata['next_contact_at'])) echo '<p class="remark-next"><strong>Next follow-up</strong> '.h(indiaTime($metadata['next_contact_at'])).' IST</p>';
    echo '</article>';
}

function businessContactTimeline(int $job): void {
    $counts=array_column(rows('SELECT channel,COUNT(*) AS total FROM business_contact_activity WHERE job=? AND outcome IS NULL GROUP BY channel',[$job]),'total','channel');
    panel('Contact activity');
    echo '<div class="contact-counts">';
    foreach (BUSINESS_CONTACT_CHANNELS as $channel=>$label) {
        echo '<div><strong>'.(int)($counts[$channel]??0).'</strong><span>'.h($label).' taps</span></div>';
    }
    echo '</div><p class="contact-help">Each tap is logged when someone selects Call or WhatsApp. Record the outcome after contacting the company.</p>';
    [$events,$contactPage]=queryPage('SELECT a.channel,a.outcome,a.notes,a.happened,u.name,COALESCE(a.contact_name,c.name) AS contact_name',
        ' FROM business_contact_activity a JOIN users u ON u.id=a.author LEFT JOIN business_catalog c ON c.id=a.contact
        WHERE a.job=?',' ORDER BY a.id DESC',[$job],'contact_page');
    if ($events) {
        echo '<ol class="contact-timeline">';
        foreach ($events as $event) {
            $label=BUSINESS_CONTACT_CHANNELS[$event['channel']].' · '.($event['outcome']??'Link tapped');
            $metadata=array_filter([$event['name'],$event['contact_name'],indiaTime($event['happened']).' IST']);
            echo '<li><strong>'.h($label).'</strong><small>'.h(implode(' · ',$metadata)).'</small>';
            if ($event['notes']!=='') echo '<p>'.nl2br(h($event['notes'])).'</p>';
            echo '</li>';
        }
        echo '</ol>';
    } else emptyBox('Contact activity will appear here.');
    webPagination($contactPage,'contact_page','Contact activity'); echo '</section>';
}

function businessQuoteOffers(array $u,array $job): void {
    $id=(int)$job['id'];
    $company=(int)$job['company'];
    $offers=rows('SELECT o.*,o.unit_amount+o.unit_extra_cost AS total_unit_cost,v.name AS vendor_name,u.name AS actor
        FROM business_offers o JOIN business_catalog v ON v.id=o.vendor JOIN users u ON u.id=o.author
        WHERE o.job=? ORDER BY o.valid_until>=? DESC,total_unit_cost,o.id',[$id,indiaToday()]);
    $active=[]; $best=[]; $vendorPrices=[]; $variants=[];
    foreach ($offers as $offer) {
        if ($offer['valid_until']<indiaToday()) continue;
        $active[$offer['id']]=$offer['vendor_name'].' · '.$job['currency'].' '.businessAmount((int)$offer['total_unit_cost']).' · '.$offer['specs'];
        $best[$offer['spec_hash']]??=(int)$offer['total_unit_cost'];
        $variants[$offer['spec_hash']][]=$offer;
        $vendorPrices[$offer['vendor']][$offer['spec_hash']][$offer['unit_amount'].'/'.$offer['unit_extra_cost']]=true;
    }
    echo '<div data-refresh-section="offers">';
    panel('Vendor offer comparison');
    $offerPage=pagination(count($offers),'offers_page');
    if (!$offers) emptyBox('No vendor offers recorded.');
    else {
        if ($variants) {
            echo '<div class="offer-summary" aria-label="Best current offers by configuration">';
            foreach ($variants as $entries) {
                $winner=$entries[0];
                $winners=[];
                $high=0;
                $conflicts=[];
                foreach ($entries as $entry) {
                    if ((int)$entry['total_unit_cost']===(int)$winner['total_unit_cost']) $winners[$entry['vendor']]=$entry['vendor_name'];
                    $high=max($high,(int)$entry['total_unit_cost']);
                    if (count($vendorPrices[$entry['vendor']][$entry['spec_hash']])>1) $conflicts[$entry['vendor']]=$entry['vendor_name'];
                }
                echo '<article class="offer-summary-item"><h3>'.h($winner['specs']).'</h3><small>Lowest current total cost per unit</small><strong>'.h($job['currency'].' '.businessAmount((int)$winner['total_unit_cost'])).'</strong><p>'.h(implode(', ',$winners)).'</p>';
                if ($high>(int)$winner['total_unit_cost']) echo '<small>'.h($job['currency'].' '.businessAmount($high-(int)$winner['total_unit_cost'])).' per unit below the highest offer</small>';
                if ($conflicts) echo '<small class="business-warning">Conflicting quotes from '.h(implode(', ',$conflicts)).'</small>';
                echo '</article>';
            }
            echo '</div>';
        }
        echo '<div class="table-scroll business-records"><table class="business-table business-list-table"><thead><tr><th scope="col">Vendor</th><th scope="col">Configuration</th><th scope="col">Total cost per unit</th><th scope="col">Availability</th><th scope="col">Recorded by</th></tr></thead><tbody>';
        foreach (pageItems($offers,$offerPage) as $offer) {
            $current=isset($active[$offer['id']]);
            $conflict=$current && count($vendorPrices[$offer['vendor']][$offer['spec_hash']])>1;
            $lowest=$current && (int)$offer['total_unit_cost']===$best[$offer['spec_hash']];
            echo '<tr><td data-label="Vendor"><strong>'.h($offer['vendor_name']).'</strong>'.($conflict?'<small class="business-warning">Price discrepancy</small>':'').'</td>'
                .'<td data-label="Configuration">'.h($offer['specs']).'<small>'.nl2br(h($offer['note'])).'</small></td>'
                .'<td data-label="Total cost per unit"><strong>'.h($job['currency'].' '.businessAmount((int)$offer['total_unit_cost'])).'</strong>'
                .((int)$offer['unit_extra_cost']?'<small>'.h($job['currency'].' '.businessAmount((int)$offer['unit_amount']).' quoted + '.businessAmount((int)$offer['unit_extra_cost']).' extra').'</small>':'')
                .($lowest?'<small class="business-good">Lowest for this configuration</small>':'').'</td>'
                .'<td data-label="Availability">'.h($offer['lead_time']).'<small>'.($current?'Valid through ':'Expired ').h(indiaDate($offer['valid_until'])).'</small></td>'
                .'<td data-label="Recorded by">'.h($offer['actor']).'<small>'.h(indiaTime($offer['created'])).' IST</small></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    webPagination($offerPage,'offers_page','Vendor offers'); echo '</section></div>';
    $outreach=rows("SELECT v.name,a.channel,a.outcome,a.happened,
        EXISTS(SELECT 1 FROM business_offers o WHERE o.job=a.job AND o.vendor=a.contact AND o.valid_until>=?) AS current_offer
        FROM (SELECT id,job,contact,channel,outcome,happened,ROW_NUMBER() OVER(PARTITION BY contact ORDER BY id DESC) AS recency
            FROM business_contact_activity WHERE job=? AND contact IS NOT NULL) a
        JOIN business_catalog v ON v.id=a.contact AND v.org=? AND v.company=? AND v.kind='vendor'
        WHERE a.recency=1 ORDER BY a.id DESC LIMIT 25",[indiaToday(),$id,$job['org'],$company]);
    if ($outreach) {
        echo '<section class="panel"><h2>Supplier outreach</h2><ul class="offer-outreach">';
        foreach ($outreach as $contact) {
            echo '<li><strong>'.h($contact['name']).'</strong><span class="business-status">'.($contact['current_offer']?'Current offer':'Awaiting a current offer').'</span>'
                .'<small>'.h(BUSINESS_CONTACT_CHANNELS[$contact['channel']].' · '.($contact['outcome']??'Link opened')
                    .' · '.indiaTime($contact['happened'])).' IST</small></li>';
        }
        echo '</ul><a href="#business-history">View all contact activity</a></section>';
    }
    if (businessWritable($u) && businessCanWork($u,$job)) {
        echo '<details class="drawer" id="vendor-remark"><summary>Record supplier price and remark</summary>';
        form('business_offer',['job'=>$id,'kind'=>'quote','request_id'=>bin2hex(random_bytes(16))]);
        businessCatalogPicker($u,$company,'vendor','vendor',['vendor'],false,null,$id);
        input('Vendor specifications','specs'); input('Comparison key (optional shared SKU or configuration code)','configuration_key','text',false); input('Unit price ('.$job['currency'].')','unit_amount');
        input('Freight and other costs per unit ('.$job['currency'].')','unit_extra_cost','text',false);
        echo '<small>Enter prices before recoverable GST. Divide order-level costs by the number of units.</small>';
        input('Offer valid through','valid_until','date'); input('Stock and lead time','lead','text',false);
        businessRemarkFields();
        area('Terms, warranty or call notes','details','',false); endform('Done · Save supplier price'); echo '</details>';
        $selected=(int)$job['selected_offer'];
        $revision=$offers?max(array_column($offers,'id')):0;
        if ($active || $selected) {
            panel('Team supplier decision');
            echo '<p>'.h($selected?($active[$selected]??'The selected supplier offer has expired.'):'No supplier offer has been selected.').'</p>';
            if (businessCanIssue($u,$job) && $active) {
                form('business_select_offer',['job'=>$id,'kind'=>'quote','offer_revision'=>$revision,'selected_offer'=>$selected]);
                selectBox('Supplier offer','offer',$active,$selected?:null);
                area('Decision remark','details','',false);
                endform('Confirm supplier offer');
            }
            echo '</section>';
        }
        if (businessCanIssue($u,$job)) {
            $profile=businessCompany((int)$u['org'],$company);
            $issuer=employeeProfile($u);
            echo '<section class="panel" id="quote-issue"><h2>Generate customer quotation</h2>';
            if (quotationSetupReady($u,$profile,$issuer,$id)) {
                if (($selected || $active) && !isset($active[$selected])) echo '<p>Confirm a current supplier offer before generating a quotation for this request.</p>';
                else quotationIssueForm($u,$job,$profile,$issuer,$active,$revision);
            }
            echo '</section>';
        }
    }
    [$documents,$quotePage]=queryPage('SELECT id,created',' FROM business_quotes WHERE job=?',' ORDER BY id DESC',[$id],'quotes_page');
    if ($documents) {
        panel('Issued quotations');
        foreach ($documents as $document) echo '<a class="goalrow" href="/?p=quote_document&amp;id='.(int)$document['id'].'"><strong>AZ-'.h(str_pad((string)$document['id'],6,'0',STR_PAD_LEFT)).'</strong><small>'.h(indiaTime($document['created'])).' IST</small></a>';
        webPagination($quotePage,'quotes_page','Issued quotations'); echo '</section>';
    }
}

function quotationSetupReady(array $u,array $profile,?array $issuer,int $job=0): bool {
    $company=(int)$profile['company'];
    if (!companyProfileReady($profile)) {
        if ($u['role']==='Admin' && !$job) {
            echo '<p>Complete the company billing profile to issue quotations.</p>';
            businessBrandForm($u,$company,'quote_create');
        } elseif ($u['role']==='Admin') {
            echo '<p><a href="/?p=companies&amp;company='.$company.'#company-profile">Complete this company profile</a></p>';
        } else echo '<p>Ask a workspace administrator to complete this company profile.</p>';
    }
    if (!$issuer) {
        $return=$job?'quote='.$job:'quote_company='.$company;
        echo '<p><a href="/?p=employee_profile&amp;'.$return.'">Complete your employee profile</a></p>';
    }
    return companyProfileReady($profile) && $issuer!==null;
}

function directQuotationPage(array $u): void {
    allow(businessLead($u));
    $company=activeBusinessCompany($u);
    $profile=businessCompany((int)$u['org'],$company);
    $issuer=employeeProfile($u);
    intro(workspaceRole($u,(int)$u['owner_id']),'Generate quotation','Prepare an A4 quotation for a customer. For a quotation based on a supplier offer, open its pricing request.');
    businessNav($u,'quote_create',$company);
    if (!businessWritable($u)) { emptyBox('This workspace is read-only.'); return; }
    panel('Customer quotation');
    if (quotationSetupReady($u,$profile,$issuer)) {
        if (!catalogOptions($u,$company,['product']) || !catalogOptions($u,$company,['customer','contact'])) {
            echo '<p>Add at least one product or service and one customer to the <a href="/?p=catalog&amp;company='.$company.'">company catalog</a> before generating a quotation.</p>';
        } else {
            form('business_direct_quote',['company_id'=>$company,'offer'=>0,'issue_request'=>bin2hex(random_bytes(16))]);
            businessCatalogPicker($u,$company,'product or service','product',['product']);
            selectBox('Currency','currency',choices(BUSINESS_CURRENCIES),'INR');
            quotationIssueFields($u,$profile,$issuer);
            drawer('Assign delivery to team members');
            businessAssignmentFields($u,$company);
            echo '</details>';
            endform('Generate A4 quotation');
        }
    }
    echo '</section>';
}

function quotationIssueForm(array $u,array $job,array $profile,array $issuer,array $offers,int $revision): void {
    form('business_issue',['job'=>(int)$job['id'],'kind'=>'quote','offer_revision'=>$revision,'issue_request'=>bin2hex(random_bytes(16))]);
    quotationIssueFields($u,$profile,$issuer,$job,$offers);
    endform('Generate A4 quotation');
}

function quotationIssueFields(array $u,array $profile,array $issuer,?array $job=null,array $offers=[]): void {
    $company=(int)$profile['company'];
    echo '<header class="quote-byline"><div><small>Issuing company</small><strong>'.h($profile['name']).'</strong></div><div><small>Prepared by</small><strong>'.h($issuer['name']).'</strong></div></header>';
    echo '<fieldset class="quote-stage"><legend>Customer and billing</legend>';
    businessCatalogPicker($u,$company,'customer','customer',['customer','contact'],false,$job['party']??null,(int)($job['id']??0));
    echo '<div data-quotation-customer-defaults data-company="'.$company.'" data-job="'.(int)($job['id']??0).'">';
    echo '<p class="command-muted">Customer billing address and GSTIN are filled from available catalog data. Review them and verify the tax treatment before issuing. Blank fields use the catalog value when issued.</p>';
    area('Customer billing address','customer_address','',false);
    echo '<div class="pair">'; input('Customer GSTIN','customer_tax_id','text',false); input('Place of supply','place_of_supply','text',false); echo '</div>';
    echo '<small role="status" data-quotation-customer-status></small></div>';
    input('Buyer enquiry or reference','buyer_reference','text',false);
    echo '</fieldset><fieldset class="quote-stage"><legend>Items and pricing</legend>';
    if ($job) {
        $selected=(int)$job['selected_offer'];
        if ($selected) {
            echo '<p>Selected supplier offer · '.h($offers[$selected]).'</p><input type="hidden" name="offer" value="'.$selected.'">';
        } else echo '<input type="hidden" name="offer" value="0">';
        input('Selling price override ('.$job['currency'].')','selling_price','text',false);
        input('Markup on total vendor cost (%)','markup','text',false);
    } else input('Unit selling price','selling_price');
    input('Tax rate (%)','tax_rate','text',false);
    selectBox('GST treatment','tax_mode',['GST'=>'GST total','CGST_SGST'=>'CGST + SGST','IGST'=>'IGST']);
    echo '<div class="pair">'; input('Quantity','quantity','number',true,'1'); input('Unit of measure','unit_label','text',false,'Nos'); echo '</div>';
    input('HSN or SAC code','hsn','text',false);
    area('Customer-facing specifications','customer_specs','',false);
    echo '<div class="quote-line-picker" data-quote-line-picker><details class="drawer" data-quote-line-fallback><summary>Additional line items</summary><div class="quote-line-list" data-quote-line-list>';
    for ($index=1;$index<QUOTE_MAX_LINES;$index++) {
        echo '<details class="drawer" data-quote-line><summary>Line '.($index+1).'</summary><div class="quote-line-fields">';
        input('Item name','line_name_'.$index,'text',false);
        area('Specifications','line_specs_'.$index,'',false);
        echo '<div class="pair">'; input('Unit selling price','line_price_'.$index,'text',false); input('Quantity','line_qty_'.$index,'number',false); echo '</div>';
        echo '<div class="pair">'; input('HSN or SAC','line_hsn_'.$index,'text',false); input('Unit of measure','line_unit_'.$index,'text',false); echo '</div>';
        echo '</div></details>';
    }
    echo '</div></details><button type="button" data-quote-add-line hidden>Add line</button><span role="status" class="quote-line-status" data-quote-line-status></span></div>';
    echo '</fieldset><fieldset class="quote-stage"><legend>Validity and terms</legend>';
    input('Quote valid through','valid_until','date');
    area('Payment terms','payment_terms','',false);
    area('Delivery terms','delivery_terms','',false);
    area('Warranty and additional terms','terms','',false);
    if ($profile['stamp_mime']) echo '<label class="check"><input type="checkbox" name="include_stamp" value="1">Include company stamp</label>';
    echo '</fieldset>';
}

function businessCatalogPage(array $u,int $id=0): void {
    allow(businessCanBrowseCatalog($u));
    $restricted=($u['staff_company']??null)!==null?(int)$u['staff_company']:null;
    $record=$id?businessCatalogItem((int)$u['org'],$id,array_keys(CATALOG_TYPES),$restricted):null;
    $company=$record?(int)$record['company']:activeBusinessCompany($u);
    if ($record) {
        echo '<div data-refresh-section="catalog-heading">';
        intro(CATALOG_TYPES[$record['kind']],$record['name']);
        echo '</div>';
    }
    else intro('Business workspace','Catalog','Find products, customers, vendors and contacts.');
    businessNav($u,'catalog',$company);
    if ($record) {
        businessRefreshMarker('catalog_item',$id,businessWorkspaceRevision((int)$u['org']));
        echo '<section class="panel catalog-detail" data-refresh-section="catalog-detail"><header><h2>'.($record['kind']==='product'?'Product details':'Contact details').'</h2><span class="catalog-source">'.h(BUSINESS_SOURCES[$record['source']]).'</span></header>';
        $attributes=json_decode($record['attributes'],true,512,JSON_THROW_ON_ERROR);
        if ($record['tally_received_at']) echo '<p class="command-muted">Received from Tally '.h(indiaTime($record['tally_received_at'])).' IST</p>';
        $fields=catalogExtraFields($record['kind']);
        $product=$record['kind']==='product';
        if (!$product) {
            $fields=['phone'=>'Phone','email'=>'Email']+$fields;
            $attributes=['phone'=>$record['phone'],'email'=>$record['email']]+$attributes;
        }
        $groups=$product?[
            'Product identifiers'=>['sku','alias','category','group','unit','additional_units'],
            'Stock and valuation'=>['opening_balance','closing_balance','opening_rate','closing_rate','opening_value','closing_value','costing_method','valuation_method'],
            'Standard pricing'=>['standard_selling_rate','standard_cost_rate'],
            'GST and classification'=>['hsn','gst_applicable','gst_type_of_supply','gst_taxability','gst_supply_classification'],
        ]:[
            'Contact and address'=>['contact_company','contact_person','contact_designation','mailing_name','phone','email','mobile','landline','fax','website','city','state','postal_code','country'],
            'Tax and registration'=>['gstin','pan','gst_registration_type','company_registration'],
            'Ledger and credit'=>['parent','credit_period','credit_limit','bill_wise','opening_balance','closing_balance','ledger_currency'],
        ];
        $hasFacts=false;
        $remaining=$fields;
        foreach ($groups as $heading=>$keys) {
            $group=array_intersect_key($fields,array_flip($keys));
            if (renderReportedFacts($heading,$group,$attributes)) $hasFacts=true;
            $remaining=array_diff_key($remaining,$group);
        }
        if (renderReportedFacts('Other reported fields',$remaining,$attributes)) $hasFacts=true;
        if ($product && !empty($attributes['hsn_history']) && is_array($attributes['hsn_history'])) {
            $hasFacts=true;
            echo '<h3>HSN history from Tally</h3><div class="table-scroll"><table class="business-table"><thead><tr><th scope="col">Effective from</th><th scope="col">HSN</th><th scope="col">Description</th></tr></thead><tbody>';
            foreach ($attributes['hsn_history'] as $entry) {
                if (!is_array($entry) || !is_string($entry['code']??null)) continue;
                $from=is_string($entry['applicable_from']??null)?indiaDate($entry['applicable_from']):'—';
                $description=is_string($entry['description']??null)?$entry['description']:'';
                echo '<tr><td>'.h($from).'</td><td>'.h($entry['code']).'</td><td>'.h($description).'</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($record['kind']==='product' && !empty($attributes['gst_rate_history']) && is_array($attributes['gst_rate_history'])) {
            echo '<h3>GST rate history from Tally</h3><div class="table-scroll"><table class="business-table"><thead><tr><th scope="col">Effective from</th><th scope="col">Component</th><th scope="col">Reported rate</th></tr></thead><tbody>';
            foreach ($attributes['gst_rate_history'] as $entry) {
                if (!is_array($entry)) continue;
                foreach (is_array($entry['rates']??null)?$entry['rates']:[] as $rate) {
                    if (!is_array($rate)) continue;
                    echo '<tr><td>'.h(is_scalar($entry['applicable_from']??null)?$entry['applicable_from']:'—').'</td><td>'.h(is_scalar($rate['component']??null)?$rate['component']:'—').'</td><td>'.h(is_scalar($rate['rate']??null)?$rate['rate']:'—').'</td></tr>';
                }
            }
            echo '</tbody></table></div><p class="command-muted">Source rates only; the applicable tax depends on date, transaction and jurisdiction.</p>';
        }
        if ($record['details']!=='') echo '<p class="catalog-notes">'.nl2br(h($record['details'])).'</p>';
        if (!$hasFacts && empty($attributes['gst_rate_history']) && $record['details']==='') echo '<p class="catalog-notes">This source record has no additional fields.</p>';
        echo '</section>';
        echo '<div class="business-work-links">';
        if (!$product) echo '<a href="/?'.h(http_build_query(['p'=>'bills','company'=>$company,'q'=>$record['name']])).'">Find outstanding invoices</a>';
        if (businessWritable($u) && businessLead($u) && in_array($record['kind'],['product','customer','contact'],true)) {
            $target=$product?'for_product':'for_contact';
            echo '<a class="business-link-primary" href="/?'.h(http_build_query(['p'=>'quotes','company'=>$company,$target=>$id])).'#new-pricing">Start pricing request</a>';
        }
        echo '</div>';
        if (businessWritable($u) && businessLead($u)) {
            drawer($record['kind']==='product'?'Edit product details':'Edit contact details');
            form('business_catalog',['record'=>$id,'company_id'=>$company,'kind'=>$record['kind'],'catalog_revision'=>catalogRevision($record)]);
            if ($record['source']!=='manual') echo '<small>Changes appear in Azenta on every device and stay on this record after a sync.</small>';
            businessCatalogFields($record); endform('Save changes');
            echo '</details>';
        }
        $additional=array_diff_key($attributes,$fields+['tally_name'=>'']);
        echo '<div data-refresh-section="catalog-source">';
        if ($additional && (businessLead($u) || businessCanReview($u))) echo '<details class="drawer"><summary>Additional record data</summary><pre class="source-data">'.h(json_encode($additional,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)).'</pre></details>';
        echo '</div>';
        echo '<a class="catalog-back" href="/?p=catalog&amp;company='.$company.'">Back to catalog</a>';
        return;
    }
    businessRefreshMarker('catalog',0,businessWorkspaceRevision((int)$u['org']));
    $search=businessSearchQuery($_GET['q']??'');
    $options=[''=>'All records']+CATALOG_TYPES;
    $filter=is_string($_GET['filter']??null) && isset($options[$_GET['filter']])?$_GET['filter']:'';
    $source=is_string($_GET['source']??null) && isset(BUSINESS_SOURCES[$_GET['source']])?$_GET['source']:'';
    businessFilter('catalog',$search,$options,$filter,$company,source:$source);
    if (businessWritable($u) && businessLead($u)) {
        if ($u['role']==='Admin') echo '<div class="business-work-links"><a href="/?p=imports&amp;company='.$company.'#accounting-upload">Import contacts or a spreadsheet</a></div>';
        drawer('Add a catalog entry'); form('business_catalog',['record'=>0,'company_id'=>$company]); selectBox('Record type','kind',CATALOG_TYPES);
        businessCatalogFields([]); endform('Add to catalog'); echo '</details>';
    }
    $where=''; $args=[$u['org'],$company];
    if (isset(CATALOG_TYPES[$filter])) { $where.=' AND kind=?'; $args[]=$filter; }
    if ($source!=='') { $where.=' AND source=?'; $args[]=$source; }
    $terms=businessSearchTerms($search);
    $where.=businessSearchMatches($terms,['name','external_id','phone','email','details','attributes']);
    array_push($args,...$terms);
    $cursor=max(0,(int)($_GET['before']??0));
    if ($cursor) { $where.=' AND id<?'; $args[]=$cursor; }
    [$items,$listing]=queryPage("SELECT id,name,kind,source,phone,email,JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.sku')) AS sku,
        JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.category')) AS category,
        JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.unit')) AS unit,
        JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.hsn')) AS hsn,
        JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.gstin')) AS gstin,
        JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.closing_balance')) AS stock"," FROM business_catalog WHERE org=? AND company=?$where",' ORDER BY id DESC',$args);
    echo '<div data-refresh-section="workspace">';
    $query=['p'=>'catalog','company'=>$company,'q'=>$search,'filter'=>$filter]+($cursor?['before'=>$cursor]:[]);
    $filtered=$filter!=='' || $search!=='' || $cursor>0;
    $companyTotal=$filtered?(int)one('SELECT COUNT(*) AS total FROM business_catalog WHERE org=? AND company=?',[$u['org'],$company])['total']:$listing['total'];
    echo '<div class="catalog-result-scope"><strong>'.h($options[$filter]).'</strong>';
    echo '<span>'.number_format($listing['total']).($filtered?' matching records · '.number_format($companyTotal).' company records':' company records').'</span>';
    if ($filtered) echo '<a href="/?p=catalog&amp;company='.$company.'&amp;size='.$listing['size'].'">Clear filters</a>';
    echo '</div>';
    webPagination($listing,label:'Catalog',query:$query,unit:'records');
    if (!$items) { emptyBox($search!=='' || $filter!=='' || $cursor?'No catalog entries match.':'This company has no catalog entries yet.'); echo '</div>'; return; }
    echo '<div class="panel table-scroll catalog-records"><table class="business-table catalog-table"><thead><tr><th scope="col">Name</th><th scope="col">Type and source</th><th scope="col">Product or contact details</th></tr></thead><tbody>';
    foreach ($items as $row) {
        $primary=$row['kind']==='product'?(($row['sku']??'')!==''?'SKU '.$row['sku']:''):$row['phone'];
        $secondary=$row['kind']==='product'
            ?implode(' · ',array_filter([$row['category'],$row['unit'],catalogReportedValue($row['hsn'])?'HSN '.$row['hsn']:null,
                catalogReportedValue($row['stock'])?'Stock '.$row['stock']:null],'catalogReportedValue'))
            :implode(' · ',array_filter([$row['email'],catalogReportedValue($row['gstin'])?'GSTIN '.$row['gstin']:null],'catalogReportedValue'));
        if ($primary==='' && !$secondary) $primary='Details on record';
        echo '<tr><td><a href="/?p=catalog_item&amp;id='.(int)$row['id'].'">'.h($row['name']).'</a></td><td><span class="catalog-type">'.h(CATALOG_TYPES[$row['kind']].' · '.BUSINESS_SOURCES[$row['source']]).'</span></td><td>'.h($primary).($secondary?'<small>'.h($secondary).'</small>':'').'</td></tr>';
    }
    echo '</tbody></table></div>';
    if ($listing['pages']>1) webPagination($listing,label:'Catalog',query:$query,unit:'records');
    echo '</div>';
}

function renderReportedFacts(string $heading,array $fields,array $values): bool {
    $facts=[];
    foreach ($fields as $key=>$label) {
        $value=$values[$key]??null;
        if (is_bool($value)) $value=$value?'Yes':'No';
        if (is_scalar($value) && catalogReportedValue((string)$value)) $facts[$label]=$value;
    }
    if (!$facts) return false;
    echo '<section class="record-fact-group"><h3>'.h($heading).'</h3><dl class="accounting-facts catalog-facts">';
    foreach ($facts as $label=>$value) echo '<div><dt>'.h($label).'</dt><dd>'.nl2br(h($value)).'</dd></div>';
    echo '</dl></section>';
    return true;
}

function catalogReportedValue(?string $value): bool {
    return !in_array(strtolower(trim($value??'')),['','none','not found','not applicable','n/a','null'],true);
}

function businessCatalogFields(array $record): void {
    input('Name','name','text',true,$record['name']??'');
    $kind=$record['kind']??null;
    $attributes=json_decode($record['attributes']??'{}',true,512,JSON_THROW_ON_ERROR);
    if ($kind!=='product') {
        echo '<div class="pair">'; input('Phone','phone','tel',false,$record['phone']??''); input('Email','email','email',false,$record['email']??''); echo '</div>';
    }
    area($kind==='product'?'Specifications or notes':'Address, specifications or notes','details',$record['details']??'',false);
    if ($kind===null) {
        echo '<details class="accounting-export-guide"><summary>Product attributes</summary>';
        catalogAttributeInputs(catalogExtraFields('product'),[]);
        echo '</details><details class="accounting-export-guide"><summary>Contact attributes</summary>';
        catalogAttributeInputs(catalogExtraFields('contact'),[]);
        echo '</details>';
    } else catalogAttributeInputs(catalogExtraFields($kind),$attributes);
}

function catalogAttributeInputs(array $fields,array $attributes): void {
    echo '<div class="pair catalog-attribute-fields">';
    foreach ($fields as $key=>$label) input($label,$key,'text',false,(string)($attributes[$key]??''));
    echo '</div>';
}

function companySettingsPage(array $u): void {
    allow($u['role']==='Admin');
    $company=activeBusinessCompany($u);
    $profile=businessCompany((int)$u['org'],$company);
    intro('Business workspace','Companies','Share workspace members across companies. Each company has its own accounts, invoices and quotation stationery.');
    businessNav($u,'companies',$company);
    if (!businessWritable($u)) return;
    echo '<section class="panel company-command"><div class="command-section-heading"><div><small>QUOTATION IDENTITY</small><h2>'.h($profile['name']).'</h2></div><span class="command-state">'.(companyProfileReady($profile)?'Basic quotation profile ready':'Profile needs completion').'</span></div><dl class="command-facts">';
    foreach (['Registered address'=>'address','GSTIN / Tax ID'=>'tax_id','CIN / Registration'=>'registration','Business email'=>'profile_email','Business phone'=>'profile_phone','Website'=>'website'] as $label=>$key) {
        echo '<div><dt>'.h($label).'</dt><dd>'.h(trim((string)$profile[$key])!==''?$profile[$key]:'Not provided').'</dd></div>';
    }
    echo '<div><dt>Company logo</dt><dd>'.($profile['logo_mime']?'Saved for quotations':'Not uploaded').'</dd></div></dl>';
    echo '<p class="command-muted">Check the legal address, GST registration and company registration before issuing a quotation. Existing saved company details and logo are retained during sync.</p><a href="/?p=quote_create&amp;company='.$company.'">Open quotation composer</a></section>';
    tallySyncCard((int)$u['org'],$company);
    $tallyFacts=json_decode($profile['tally_details']??'{}',true,512,JSON_THROW_ON_ERROR);
    if ($tallyFacts) {
        panel('Company details from Tally');
        if (!empty($profile['tally_received_at'])) echo '<p class="command-muted">Received from Tally '.h(indiaTime($profile['tally_received_at'])).' IST</p>';
        echo '<dl class="accounting-facts catalog-facts">';
        foreach (TALLY_COMPANY_FACTS as $key=>$label) {
            $value=$tallyFacts[$key]??'';
            if ($key==='gst_registrations' && is_array($value)) $value=implode(', ',$value);
            if (is_string($value) && catalogReportedValue($value)) echo '<div><dt>'.h($label).'</dt><dd>'.h($value).'</dd></div>';
        }
        echo '</dl></section>';
    }
    businessBrandForm($u,$company,'companies');
    drawer('Add another company'); form('business_company_create');
    input('Legal company name','company_name');
    endform('Create company'); echo '</details>';
    panel('TallyPrime workstation connection');
    echo '<p>Run the connector on the Windows PC or hosted Windows server where TallyPrime is running. Open the matching company in TallyPrime and enable its local HTTP interface. The connector sends records to Azenta over HTTPS.</p>';
    echo '<dl><dt>Azenta workspace ID</dt><dd>'.(int)$u['org'].'</dd><dt>Azenta company ID</dt><dd>'.$company.'</dd><dt>Company</dt><dd>'.h($profile['name']).'</dd></dl>';
    $setup=$_SESSION['tally_setup']??null;
    if ($setup && (int)$setup['company']===$company) {
        unset($_SESSION['tally_setup']);
        $template="<?php
".'return '.var_export(['workspace'=>(int)$u['org'],'azenta_company'=>$company,'azenta_url'=>'https://azenta.ashki.in',
            'url'=>'http://127.0.0.1:9000','company'=>$profile['name'],'currency'=>'INR','voucher_days'=>90,'connector_key'=>$setup['key']],true).';';
        echo '<p>Copy the configuration into a private PHP file on the Tally computer. Adjust the Tally company name if it differs from the name in Azenta.</p><pre class="source-data">'.h($template).'</pre>';
    }
    if ($profile['tally_key_hash']) {
        echo '<p><strong>Workstation key active</strong></p>';
        form('business_tally_revoke',['company_id'=>$company]); endform('Revoke workstation key');
    } else {
        form('business_tally_key',['company_id'=>$company]); endform('Create workstation key');
    }
    echo '<p><a href="/?p=tally_workstation">Download the Windows workstation connector</a></p>';
    echo '<p>If your Tally invoice uses a logo file, set <code>company_logo_file</code> in this company’s private connector configuration to its PNG or JPEG path. Azenta uses it if the quotation profile has no saved logo.</p>';
    echo '<ol><li>Extract the package on the computer that runs Tally. From the extracted folder, run <code>.\bin\Test-AzentaTally.ps1</code> in PowerShell to check port 9000.</li>';
    echo '<li>With PHP 8.2+ and SimpleXML, DOM and OpenSSL available, run <code>.\bin\Sync-AzentaTally.ps1 -ConfigPath "C:\path\private-tally-config.php"</code> to preview local record counts.</li>';
    echo '<li>When the company and counts are correct, add <code>-Upload</code> to send the records. Then run <code>.\\bin\\Install-AzentaTallyTask.ps1 -ConfigPath "C:\\path\\private-tally-config.php"</code> to schedule syncing while Tally is open.</li></ol>';
    echo '<p><a href="/?p=imports&amp;company='.$company.'">Import a file or view the last sync</a></p></section>';
}

function businessImportsPage(array $u): void {
    allow($u['role']==='Admin');
    intro('Business workspace','Accounting imports','Import invoices, outstanding balances, customers, vendors, contacts and products.');
    $company=activeBusinessCompany($u);
    businessNav($u,'imports',$company);
    businessRefreshMarker('imports',0,businessWorkspaceRevision((int)$u['org']));
    $profile=businessCompany((int)$u['org'],$company);
    accountingCompanySummary((int)$u['org'],$company);
    $pdfCoverage=one("SELECT COUNT(*) AS total,COALESCE(SUM(EXISTS(SELECT 1 FROM invoice_files f WHERE f.job=j.id)),0) AS with_pdf,
        COALESCE(SUM(EXISTS(SELECT 1 FROM invoice_files f WHERE f.job=j.id AND f.generated_snapshot IS NULL
            AND (f.author IS NULL OR f.tally_original=1))),0) AS originals
        FROM business_jobs j WHERE j.org=? AND j.company=? AND j.kind='bill' AND j.source='tally'",[$u['org'],$company]);
    if ((int)$pdfCoverage['total']>0) {
        $total=(int)$pdfCoverage['total'];
        $withPdf=(int)$pdfCoverage['with_pdf'];
        echo '<section class="panel" data-refresh-section="accounting-pdf-coverage"><h2>Tally invoice PDFs</h2><p>'
            .number_format($withPdf).' of '.number_format($total).' invoice records have a PDF ('.number_format(100*$withPdf/$total,1).'%).</p><p>'
            .'Original Tally PDFs are available for '.number_format((int)$pdfCoverage['originals']).' of these records. '
            .number_format($total-$withPdf).' are waiting for a PDF.</p><p>Azenta prepares copies from complete vouchers and keeps original Tally exports when they arrive.</p></section>';
    }
    $catalogCoverage=rows("SELECT kind,COUNT(*) AS total,
        SUM(phone='' AND email='' AND details='' AND COALESCE(JSON_LENGTH(JSON_REMOVE(attributes,'$.tally_name')),0)=0) AS name_only
        FROM business_catalog WHERE org=? AND company=? AND source='tally' GROUP BY kind",[$u['org'],$company]);
    if ($catalogCoverage) {
        echo '<section class="panel"><h2>Tally catalog coverage</h2><div class="table-scroll"><table class="business-table"><thead><tr>';
        foreach (['Record type','Total records','Name only'] as $label) echo '<th scope="col">'.h($label).'</th>';
        echo '</tr></thead><tbody>';
        foreach ($catalogCoverage as $type) {
            echo '<tr><th scope="row">'.h(CATALOG_TYPES[$type['kind']]).'</th><td>'.number_format((int)$type['total']).'</td><td>'.number_format((int)$type['name_only']).'</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
    echo '<div class="accounting-paths"><section class="panel"><h2>Upload an export</h2>';
    echo '<p>Import Excel (.xlsx), CSV, or Tally XML. Azenta previews the file before saving it to '.h($profile['name']).'.</p><a href="#accounting-upload">Choose an export file</a></section>';
    echo '<section class="panel"><h2>Connect TallyPrime</h2><p>Set up the connector on the computer where Tally runs to transfer catalogs and bills over HTTPS.</p>';
    echo '<a href="/?p=companies&amp;company='.$company.'">'.($profile['tally_key_hash']?'Manage Tally connection':'Set up Tally connection').'</a></section></div>';
    echo '<section class="panel accounting-upload" id="accounting-upload"><h2>Upload accounting data</h2>';
    echo '<details class="accounting-export-guide"><summary>Import business contacts from another source</summary><p>Upload a Google Contacts CSV, a vCard (.vcf) from your phone, or a business spreadsheet. Choose the source and mark the file as Contacts, Customers or Vendors. Include only the contacts you want to share with this workspace.</p></details>';
    echo '<details class="accounting-export-guide"><summary>How to export from TallyPrime</summary><ol><li>Open the company you want to sync.</li><li>Open Stock Items, Ledgers, Bills Receivable, or Bills Payable.</li><li>Use <strong>Alt+E → Current</strong> and choose Excel (.xlsx) or XML.</li><li>Upload ledgers and stock items first. Upload receivables and payables separately and choose the matching bill direction.</li></ol></details>';
    echo '<details class="accounting-export-guide"><summary>Export from Odoo or Zoho Books</summary><p>Export contacts and products from their respective lists. Export customer invoices and vendor bills with the record ID, party, currency, invoice total, outstanding balance, and due date.</p></details>';
    if (businessWritable($u)) {
        form('business_import',['company_id'=>$company],true);
        echo '<label class="accounting-file">Export file <small>Excel, CSV, TSV, vCard or Tally XML · Up to 8 MB</small><input type="file" name="import" required></label>';
        selectBox('Source of this file','source',BUSINESS_SOURCES);
        selectBox('Report in this file','kind',['auto'=>'Detect from the file','combined'=>'Combined export (kind column)']+CATALOG_TYPES+['bill'=>'Invoices and outstanding bills']);
        selectBox('Bill direction','bill_direction',['auto'=>'Auto or use mapped party type','customer'=>'Receivables from customers','vendor'=>'Payables to vendors']);
        echo '<details class="accounting-export-guide"><summary>Currency and Excel worksheet</summary><div class="pair">';
        selectBox('Default currency','currency',choices(BUSINESS_CURRENCIES),'INR');
        input('Excel worksheet number','sheet','number',true,'1');
        echo '</div></details>';
        endform('Preview import');
        echo '<p><a href="/?p=import_template" download>Download the Excel-ready CSV template</a></p>';
    } else {
        emptyBox('Imports are unavailable while the workspace is read-only.');
    }
    echo '</section>';
    if (businessWritable($u) && ($preview=accountingPreview()) && (int)($preview['company']??0)===$company) renderAccountingPreview($preview);
    echo '<div data-refresh-section="workspace">';
    tallySyncCard((int)$u['org'],$company);
    panel('Scheduled connections');
    $configPath=dirname(__DIR__).'/config.php';
    $config=is_readable($configPath)?require $configPath:[];
    $connections=accountingConnections($config,(int)$u['org'],$company);
    foreach (['tally'=>'Tally XML over HTTP','odoo'=>'Odoo API','zoho'=>'Zoho Books API'] as $source=>$label) {
        $last=one('SELECT created,row_count FROM business_imports WHERE org=? AND company=? AND source=? AND author IS NULL ORDER BY id DESC LIMIT 1',[$u['org'],$company,$source]);
        echo '<article><strong>'.h($label).'</strong><small>'.h((isset($connections[$source]) || ($source==='tally' && $profile['tally_key_hash']))?($last?'Last sync '.indiaTime($last['created']).' IST · '.$last['row_count'].' records':'Configured · first sync pending'):'Operator setup required').'</small></article>';
    }
    echo '</section>'; panel('Import history');
    [$history,$historyPage]=queryPage('SELECT i.*,u.name',' FROM business_imports i LEFT JOIN users u ON u.id=i.author WHERE i.org=? AND i.company=?',' ORDER BY i.id DESC',[$u['org'],$company]);
    if (!$history) emptyBox('No imports yet.');
    foreach ($history as $item) {
        $mode=match($item['tally_mode']??null) {
            'history'=>'Historical invoice backfill',
            'outstanding'=>'Confirmed outstanding snapshot',
            default=>$item['name']!==null?'Manual import':'Scheduled sync',
        };
        echo '<article class="accounting-receipt"><strong>'.h(BUSINESS_SOURCES[$item['source']]).' · '.(int)$item['row_count'].' records</strong>';
        echo '<small>'.h($mode.($item['name']!==null?' · '.$item['name']:'').' · '.indiaTime($item['created']).' IST').'</small></article>';
    }
    webPagination($historyPage,label:'Import history'); echo '</section></div>';
}

function accountingCompanySummary(int $org,int $company): void {
    $catalog=array_column(rows('SELECT kind,COUNT(*) AS records FROM business_catalog WHERE org=? AND company=? GROUP BY kind',[$org,$company]),'records','kind');
    $bills=rows("SELECT j.currency,c.kind,SUM(j.balance) AS balance,COUNT(*) AS records
        FROM business_jobs j LEFT JOIN business_catalog c ON c.id=j.party
        WHERE j.org=? AND j.company=? AND j.kind='bill' AND j.balance>0 GROUP BY j.currency,c.kind ORDER BY j.currency,c.kind",[$org,$company]);
    $last=one('SELECT source,created,row_count FROM business_imports WHERE org=? AND company=? ORDER BY id DESC LIMIT 1',[$org,$company]);
    $count=array_sum(array_column($bills,'records'));
    echo '<section class="accounting-overview" data-refresh-section="accounting-summary"><div class="accounting-overview-heading"><h2>Company records</h2><p>';
    echo $last?h(BUSINESS_SOURCES[$last['source']].' · '.number_format((int)$last['row_count']).' rows processed · '.indiaTime($last['created']).' IST'):'Ready for the first import';
    echo '</p></div><div class="accounting-stats">';
    foreach (['product'=>'Products','customer'=>'Customers','vendor'=>'Vendors','bill'=>'Outstanding bills'] as $key=>$label) {
        $query=$key==='bill'?['p'=>'bills','filter'=>'outstanding']:['p'=>'catalog','filter'=>$key];
        echo '<a href="/?'.h(http_build_query($query+['company'=>$company])).'"><span>'.h($label).'</span><strong>'.number_format($key==='bill'?$count:(int)($catalog[$key]??0)).'</strong></a>';
    }
    echo '</div>';
    if ($bills) {
        $totals=[];
        foreach ($bills as $bill) {
            $label=match($bill['kind']) {'vendor'=>'Payable','customer'=>'Receivable',default=>'Unclassified'};
            $totals[$label][$bill['currency']]=($totals[$label][$bill['currency']]??0)+(int)$bill['balance'];
        }
        echo '<dl class="accounting-facts accounting-balances">';
        foreach ($totals as $label=>$currencies) foreach ($currencies as $currency=>$amount) {
            echo '<div><dt>'.h($label).'</dt><dd>'.h($currency.' '.businessAmount($amount)).'</dd></div>';
        }
        echo '</dl>';
    }
    echo '</section>';
}

function downloadImportTemplate(array $u): never {
    allow($u['role']==='Admin');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="azenta-accounting-template.csv"');
    echo implode(',',IMPORT_COLUMNS)."\r\n";
    echo "customer,C-001,Example Customer,+919000000000,billing@example.com,,,,"."\r\n";
    echo "product,P-001,Example Workstation,,,32 GB RAM,,,,,,\r\n";
    echo "bill,INV-001,Invoice INV-001,,,,C-001,customer,INR,25000.00,20000.00,2027-01-31,2027-01-01\r\n";
    exit;
}

function renderAccountingPreview(array $preview): void {
    $kind=$preview['kind'];
    if ($preview['xml']) {
        if ($kind==='auto') $kind='combined';
        $records=readBusinessExport($preview['path'],$kind,$preview['source'],$preview['currency'],$preview['direction']??null);
        $header=[]; $samples=[]; $mapping=[];
    } else {
        [$kind,$header,$samples,$mapping]=inspectAccountingSheet($preview['path'],$preview['sheet'],$kind);
    }
    panel('Review import');
    echo '<p>'.h(BUSINESS_SOURCES[$preview['source']]).' · '.h(CATALOG_TYPES[$kind]??($kind==='bill'?'Invoices':'Combined export')).'</p>';
    form('business_import_commit',['preview'=>$preview['token'],'company_id'=>$preview['company']??0]);
    selectBox('Record type','kind',['combined'=>'Combined export']+CATALOG_TYPES+['bill'=>'Invoices and outstanding bills'],$kind);
    if ($preview['xml']) {
        echo '<p>'.count($records).' records recognized in the XML. Catalog and invoice IDs match existing records from this source.</p>';
        $counts=array_count_values(array_column($records,'kind'));
        if ($counts) {
            echo '<dl class="accounting-facts">';
            foreach ($counts as $type=>$count) echo '<div><dt>'.h(CATALOG_TYPES[$type]??'Invoice').'</dt><dd>'.number_format($count).'</dd></div>';
            echo '</dl>';
        }
    } else {
        $labels=[''=>'Keep as additional source detail','kind'=>'Record type','external_id'=>'External ID / SKU / invoice reference',
            'name'=>'Display name / invoice number','phone'=>'Phone','email'=>'Email','details'=>'Details',
            'party_id'=>'Invoice party ID','party_name'=>'Invoice party name','party_kind'=>'Invoice party type',
            'currency'=>'Currency','amount'=>'Original invoice amount','balance'=>'Outstanding balance','due'=>'Due date','invoice_date'=>'Invoice date',
            'first_name'=>'First name','last_name'=>'Last name','contact_company'=>'Company','contact_designation'=>'Designation',
            'city'=>'City','state'=>'State','postal_code'=>'Postal code','country'=>'Country','website'=>'Website','gstin'=>'GSTIN','pan'=>'PAN'];
        echo '<p>Check the suggested mappings against your export. Additional columns stay on the source record.</p><div class="table-scroll"><table class="business-table"><thead><tr><th scope="col">Source column</th><th scope="col">Example</th><th scope="col">Azenta field</th></tr></thead><tbody>';
        foreach ($header as $index=>$label) {
            $sample=implode(' · ',array_unique(array_filter(array_map(fn($row)=>trim((string)($row[$index]??'')),$samples))));
            echo '<tr><th scope="row">'.h($label).'</th><td>'.h(substr($sample,0,240)).'</td><td>';
            selectBox('Map '.(string)$label,'mapping['.$index.']',$labels,$mapping[$index]);
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    endform('Commit accounting import');
    form('business_import_cancel',['company_id'=>$preview['company']??0]); endform('Discard preview'); echo '</section>';
}
