<?php
declare(strict_types=1);
function input(string $label,string $name,string $type='text',bool $required=true,string $value=''): void {
    echo '<label>'.h($label).'<input name="'.h($name).'" type="'.h($type).'" value="'.h($value).'"'.($required?' required':'').($type==='password'?' maxlength="72"':'').($type==='number'?' min="0" step="1"':'').'></label>';
}
function area(string $label,string $name,string $value='',bool $required=true): void { echo '<label>'.h($label).'<textarea name="'.h($name).'"'.($required?' required':'').' rows="3">'.h($value).'</textarea></label>'; }
function selectBox(string $label,string $name,array $options,mixed $current=null): void {
    echo '<label>'.h($label).'<select name="'.h($name).'">'; foreach($options as $k=>$v) echo '<option value="'.h($k).'"'.((string)$k===(string)$current?' selected':'').'>'.h($v).'</option>'; echo '</select></label>';
}
function form(string $op,array $hidden=[],bool $upload=false): void {
    echo '<form method="post"'.($upload?' enctype="multipart/form-data"':'').'>';
    foreach (['action'=>$op,'csrf'=>$_SESSION['csrf']]+$hidden as $k=>$v) echo '<input type="hidden" name="'.h($k).'" value="'.h($v).'">';
}
function endform(string $label): void { echo '<button type="submit">'.h($label).'</button></form>'; }
function webPagination(array $page,string $key='page',string $label='Results',?array $query=null,string $anchor='',string $unit=''): void {
    $sizeKey=$key==='page'?'size':$key.'_size';
    $query=array_filter($query??$_GET,'is_scalar');
    unset($query[$key],$query[$sizeKey]);
    $current=$page['page']; $last=$page['pages']; $size=$page['size'];
    $url=fn(int $number): string=>'/?'.http_build_query($query+[$key=>$number,$sizeKey=>$size]).$anchor;
    $link=function(string $caption,int $number,string $attributes='') use($url): void {
        echo '<a href="'.h($url($number)).'"'.$attributes.'>'.h($caption).'</a>';
    };
    echo '<nav class="pagination" aria-label="'.h($label.' pagination').'"><div class="pagination-summary">';
    echo '<strong>Page '.$current.' of '.$last.'</strong><small>';
    echo $page['total']?number_format($page['offset']+1).'–'.number_format(min($page['total'],$page['offset']+$size)).' of '.number_format($page['total']).($unit?' '.h($unit):''):'0 results';
    echo '</small></div><div class="pagination-links">';
    if ($current>1) $link('Previous',$current-1,' rel="prev"'); else echo '<span aria-disabled="true">Previous</span>';
    if ($last>1) {
        $numbers=array_unique([1,...range(max(1,$current-1),min($last,$current+1)),$last]);
        $lastShown=0;
        foreach ($numbers as $number) {
            if ($lastShown && $number>$lastShown+1) echo '<span aria-hidden="true">…</span>';
            if ($number===$current) echo '<span aria-current="page" aria-label="Page '.$number.'">'.$number.'</span>';
            else $link((string)$number,$number,' aria-label="Page '.$number.'"');
            $lastShown=$number;
        }
    }
    if ($current<$last) $link('Next',$current+1,' rel="next"'); else echo '<span aria-disabled="true">Next</span>';
    echo '</div><form method="get" action="/'.h($anchor).'">';
    foreach ($query as $name=>$value) echo '<input type="hidden" name="'.h($name).'" value="'.h($value).'">';
    selectBox('Per page',$sizeKey,array_combine(PAGE_SIZES,PAGE_SIZES),$size); endform('Apply');
    echo '</nav>';
}
function pageSizeField(string $key='size'): void {
    $size=filter_var($_GET[$key]??null,FILTER_VALIDATE_INT);
    if (in_array($size,PAGE_SIZES,true)) echo '<input type="hidden" name="'.h($key).'" value="'.$size.'">';
}
function copyableValue(string $label,string $value,string $button): void {
    echo '<div class="copy-value" data-copy-value><label>'.h($label).'<input type="text" readonly value="'.h($value).'"></label><button type="button" hidden>'.h($button).'</button><small role="status"></small></div>';
}
function brand(): void { echo '<a class="brand" href="/"><img width="39" height="39" src="/mark.svg" alt="">Azenta</a>'; }
function intro(string $category,string $title,string $description=''): void { echo '<header class="intro"><small>'.h($category).'</small><h1>'.h($title).'</h1>'.($description?'<p>'.h($description).'</p>':'').'</header>'; }
function emptyBox(string $text): void { echo '<p class="empty">'.h($text).'</p>'; }
function panel(string $title): void { echo '<section class="panel"><h2>'.h($title).'</h2>'; }
function drawer(string $title): void { echo '<details class="drawer"><summary>'.h($title).'</summary>'; }
function choices(array $values): array { return array_combine($values,$values); }
function ownerOptions(array $u): array { return array_column(array_filter(people($u),fn($p)=>$p['enabled']),'name','id'); }
function androidDownload(bool $force=false): void {
    if (!$force && str_contains($_SERVER['HTTP_USER_AGENT']??'','AzentaBusiness/1')) return;
    $manifest=dirname(__DIR__).'/public/android/release.json';
    $release=is_readable($manifest)?json_decode(file_get_contents($manifest),true):null;
    if (!is_array($release) || ($release['delivery']??null)==='paused') {
        if ($force) echo '<p>Android downloads are temporarily unavailable. You can keep using Azenta in your browser.</p>';
        return;
    }
    $version=$release['versionCode']??null;
    if (!is_int($version) || $version<1) return;
    $path='/android/azenta-'.$version.'.apk';
    if (!is_readable(dirname(__DIR__).'/public'.$path)) return;
    $review=($release['delivery']??null)==='review';
    echo '<div class="app-download"><a href="/?p=android_download&amp;v='.(int)$version.'" download>Download Azenta for Android</a>';
    echo '<small>Signed Android release '.h($release['versionName']??$version).'.</small>';
    if ($review) echo '<small>If Google Play Protect blocks this download at install time, use Azenta in your browser. Automatic updates are paused.</small>';
    echo '</div>';
}
function authPage(string $page): void {
    $titles=['login'=>'Sign in','register'=>'Create a workspace','join'=>'Accept invitation','recover'=>'Recover account'];
    $page=isset($titles[$page])?$page:'login';
    echo '<main class="auth"><section class="cover">'; brand();
    echo '<div class="covertext"><small>WORK MANAGEMENT</small><h1>One workspace for your team.</h1><p>Set targets, assign work and review progress together.</p></div><div class="tiles" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></div><footer>Maverick Studios</footer></section><section class="entry">';
    $token=$page==='join' && is_string($_GET['token']??null)?$_GET['token']:'';
    $staff=preg_match('/^[a-f0-9]{48}$/D',$token)?one('SELECT name FROM staff_onboarding WHERE token_hash=? AND expires>UTC_TIMESTAMP()',[hash('sha256',$token)]):null;
    intro('Azenta workspace',$titles[$page],['login'=>'Enter your workspace credentials.','register'=>'Start a 14-day trial for up to 15 people.','join'=>$staff?'Choose your own work email and password.':'Use your invitation and choose a password.','recover'=>'Use the recovery code saved when you joined.'][$page]);
    form($page);
    if ($page==='register') input('Organization name','workspace');
    if (in_array($page,['join','register'],true)) input('Your name','name','text',true,$staff['name']??'');
    if ($page==='join') input('Invitation token','token','text',true,$token);
    input('Email address','email','email');
    if ($page==='recover') input('Recovery code','code');
    input($page==='login'?'Password':'Password (12–72 bytes)','password','password');
    if (in_array($page,['join','register'],true)) {
        echo '<input type="hidden" name="privacy_version" value="'.h(PRIVACY_VERSION).'"><label class="check"><input type="checkbox" name="privacy_ack" value="1" required> I have read the <a href="/?p=privacy" target="_blank" rel="noopener">privacy notice</a>.</label>';
    }
    endform($titles[$page]); echo '<nav class="authlinks">';
    foreach($titles as $key=>$label) if ($key!==$page) echo '<a href="/?p='.$key.'">'.$label.'</a>';
    echo '<a href="/?p=privacy">Privacy and grievances</a></nav>'; androidDownload(); echo '</section></main>';
}
function androidBusinessView(): bool {
    return str_contains($_SERVER['HTTP_USER_AGENT']??'','AzentaBusiness/1');
}
function navShell(array $u,string $p): void {
    if (androidBusinessView()) {
        echo '<div><main class="content embedded">';
        return;
    }
    echo '<div class="shell"><aside>';
    brand();
    echo '<p class="workspace">'.h($u['workspace']).'</p>';
    $items=['home'=>['Overview','▦'],'objectives'=>['Objectives','◎'],'tasks'=>['Tasks','▤'],'meetings'=>['Meetings','▤'],'chat'=>['Workspace chat','◫'],'team'=>['People','♧'],'activity'=>['Activity','◉'],'business'=>['Business work','▧'],'bills'=>['Outstanding bills','▧'],'quotes'=>['Quotations','▥'],'privacy_cases'=>['Privacy & grievances','◇'],'account'=>['Account & license','◇']];
    $items=['business_search'=>['Search','⌕']]+$items;
    if ($u['platform']) $items['platform']=['Platform admin','⚙'];
    $quick=['home'=>'Overview','objectives'=>'Targets','chat'=>'Chat','meetings'=>'Agenda','business'=>'Business','activity'=>'Activity'];
    $active=match($p) {
        'objective','task_discussion'=>'objectives',
        'bill'=>'bills',
        'quote'=>'quotes',
        'privacy','privacy_case'=>'privacy_cases',
        'notifications'=>'account',
        default=>$p,
    };
    $mobileActive=in_array($p,['bills','bill','quotes','quote','catalog','catalog_item','imports','companies','business_search'],true)?'business':$active;
    $links='';
    foreach ($items as $key=>[$label,$symbol]) {
        $links.='<a '.($key===$active?'aria-current="page" ':'').'href="/?p='.$key.'"><span aria-hidden="true">'.$symbol.'</span>'.$label.($key==='activity'?' <small class="activity-count" hidden></small>':'').'</a>';
    }
    echo '<nav class="desktop-workspace-nav" aria-label="Workspace navigation">'.$links.'</nav>';
    echo '<details class="mobile-workspace-menu"><summary>Menu</summary><div class="mobile-menu-body"><nav aria-label="Workspace menu">'.$links.'</nav>';
    form('logout'); endform('Sign out');
    echo '</div></details><div class="identity"><strong>'.h($u['name']).'</strong><small>'.h(workspaceRole($u,(int)$u['owner_id'])).'</small>';
    form('logout'); endform('Sign out');
    echo '</div></aside><nav class="thumbnav" aria-label="Quick navigation">';
    foreach ($quick as $key=>$label) {
        echo '<a '.($mobileActive===$key?'aria-current="page" ':'').'href="/?p='.$key.'"><span aria-hidden="true">'.$items[$key][1].'</span>'.$label.($key==='activity'?' <small class="activity-count" hidden></small>':'').'</a>';
    }
    echo '</nav><main class="content">';
    if ($p==='account') androidDownload();
}
function goalList(array $goals): void {
    if (!$goals) { emptyBox('No objectives yet. Create one to set an owner, deadline and measurable target.'); return; }
    foreach($goals as $g) {
        $percent=min(100,(int)round(100*$g['achieved']/$g['target']));
        echo '<a class="goalrow" href="/?p=objective&amp;id='.(int)$g['id'].'"><div><strong>'.h($g['title']).'</strong><small>'.h($g['owner_name']).' · Due '.h($g['due']).'</small></div><div class="measure"><span>'.h($g['achieved']).' / '.h($g['target']).' '.h($g['unit']).'</span><progress value="'.$percent.'" max="100">'.$percent.'%</progress></div></a>';
    }
}
function goalForm(array $u): void { drawer('Create objective'); form('objective'); input('Objective title','title'); selectBox('Accountable owner','owner',ownerOptions($u),$u['id']); echo '<div class="pair">'; input('Target quantity','target','number'); input('Unit (e.g. signed contracts)','unit'); echo '</div>'; input('Deadline','due','date'); endform('Create objective'); echo '</details>'; }
function overview(array $u,bool $home): void {
    $goals=goals($u);
    intro($u['workspace'],$home?'Work overview':'Objectives',$home?indiaToday('l, j F Y').' · IST':'Targets and deadlines across your reporting line.');
    if ($home) {
        $done=count(array_filter($goals,fn($g)=>$g['achieved']>=$g['target']));
        $late=count(array_filter($goals,fn($g)=>$g['due']<indiaToday() && $g['achieved']<$g['target']));
        echo '<div class="metrics">'; foreach(['Active objectives'=>count($goals)-$done,'Past deadline'=>$late,'Target reached'=>$done] as $key=>$n) echo '<div><span>'.h($key).'</span><b>'.$n.'</b></div>'; echo '</div>';
    }
    if ($home) {
        echo '<section class="panel command-launch"><div class="command-section-heading"><div><small>CONNECTED WORKSPACE</small><h2>What do you need to do?</h2></div><a href="/?p=business_search">Find a record</a></div><div class="command-shortcuts">';
        foreach ([
            ['bills','01','Collect payments','View invoices and follow-ups'],
            ['quotes','02','Manage quotations','Pricing requests and customer offers'],
            ['tasks','03','My tasks','Priorities and assigned work'],
            ['meetings','04','Meetings','Agenda and team calls'],
            ['chat','05','Workspace chat','Keep conversations connected'],
            ['business','06','Business work','Company work queue and setup']
        ] as [$page,$number,$title,$description]) {
            echo '<a href="/?p='.$page.'"><span class="command-number" aria-hidden="true">'.$number.'</span><strong>'.h($title).'</strong><small>'.h($description).'</small><span class="command-arrow" aria-hidden="true">↗</span></a>';
        }
        echo '</div></section>';
    }
    goalForm($u);
    if (!$home) {
        $term=is_string($_GET['q']??null)?substr(trim($_GET['q']),0,100):'';
        $states=['all'=>'All objectives','open'=>'Open','late'=>'Past deadline','complete'=>'Target reached'];
        $state=is_string($_GET['state']??null)&&isset($states[$_GET['state']])?$_GET['state']:'all';
        echo '<form method="get" class="panel"><input type="hidden" name="p" value="objectives">';
        pageSizeField();
        input('Search title or owner','q','search',false,$term);
        selectBox('Status','state',$states,$state); endform('Filter objectives');
        $goals=array_values(array_filter($goals,function(array $goal)use($term,$state):bool{
            if ($term!=='' && stripos($goal['title'].' '.$goal['owner_name'],$term)===false) return false;
            $complete=$goal['achieved'] >= $goal['target'];
            return match($state) {
                'open'=>!$complete,
                'late'=>!$complete && $goal['due']<indiaToday(),
                'complete'=>$complete,
                default=>true,
            };
        }));
    }
    panel($home?'Upcoming deadlines':'Objectives');
    if (!$goals && !$home && ($term!==''||$state!=='all')) emptyBox('No objectives match these filters.');
    else goalList($home?array_slice($goals,0,6):pageItems($goals,pagination(count($goals))));
    if (!$home) webPagination(pagination(count($goals)),label:'Objectives');
    echo '</section>';
    if ($home) {
        workload($u,$goals);
        panel('My open tasks');
        echo '<p><a href="/?p=tasks&amp;filter=Open">View all open tasks</a></p>';
        $tasks=rows("SELECT t.*,o.title AS objective_title FROM tasks t JOIN objectives o ON o.id=t.objective WHERE o.org=? AND t.owner=? AND t.status<>'Done' ORDER BY t.due",[$u['org'],$u['id']]);
        if (!$tasks) emptyBox('Your assigned tasks will appear here.');
        $taskPage=pagination(count($tasks),'tasks_page');
        foreach(pageItems($tasks,$taskPage) as $t) echo '<a class="goalrow" href="/?p=objective&amp;id='.(int)$t['objective'].'"><div><strong>'.h($t['title']).'</strong><small>'.h($t['objective_title']).' · Due '.h($t['due']).'</small></div><span class="tag">'.h($t['status']).'</span></a>';
        webPagination($taskPage,'tasks_page','My open tasks'); echo '</section>';
    }
}
function objectivePage(array $u,int $id): void {
    $g=goal($u,$id); $lead=manages($u,(int)$g['owner']); $ctx=['objective'=>$id];
    intro('Objective',$g['title'],$g['owner_name'].' · Due '.$g['due']);
    echo '<div class="progresshero"><small>Current result</small><h2>'.h($g['achieved']).' <span>/ '.h($g['target']).' '.h($g['unit']).'</span></h2><progress max="'.(int)$g['target'].'" value="'.(int)$g['achieved'].'"></progress></div>';
    if ($lead) { drawer('Edit objective'); form('edit_goal',$ctx); input('Title','title','text',true,$g['title']); selectBox('Accountable owner','owner',ownerOptions($u),$g['owner']); input('Deadline','due','date',true,$g['due']); input('Target quantity','target','number',true,(string)$g['target']); input('Unit','unit','text',true,$g['unit']); endform('Save objective'); echo '</details>'; drawer('Record progress'); form('update',$ctx); input('Current total achieved','amount','number',true,(string)$g['achieved']); area('Progress note','note'); endform('Save progress'); echo '</details>'; }
    drawer('Who can see this objective?');
    echo '<p class="explain">The owner, task assignees, their reporting managers and workspace admins can see this objective, its tasks, progress notes and document versions.</p><p class="explain">'.($lead?'You can assign tasks, record results and review submissions.':'You can update tasks assigned to your reporting line and submit documents.').'</p></details>';
    $taskOwners=$lead?array_column(taskAssignees($u),'name','id'):[];
    panel('Tasks'); if ($lead) { drawer('Assign a task'); form('task',$ctx); input('Task title','title'); area('Instructions','instructions','',false); selectBox('Priority','priority',choices(TASK_PRIORITIES),'Normal'); selectBox('Assigned to','owner',$taskOwners,$g['owner']); input('Due date','due','date',true,$g['due']); endform('Assign task'); echo '</details>'; }
    [$tasks,$taskPage]=queryPage('SELECT t.*,u.name',' FROM tasks t JOIN users u ON u.id=t.owner WHERE objective=?',' ORDER BY t.due,t.id',[$id],'tasks_page');
    if (!$tasks) emptyBox('No tasks assigned.');
    foreach($tasks as $t){ echo '<article><h3>'.h($t['title']).'</h3><small>'.h($t['name']).' · Due '.h($t['due']).' · '.h($t['status']).'</small>';
        echo '<p class="tag">'.h($t['priority']).' priority</p>';
        if ($t['instructions']) echo '<p>'.nl2br(h($t['instructions'])).'</p>';
        if ($lead && $u['expires']>=indiaToday()) {
            drawer('Edit task details');
            form('edit_task',$ctx+['task'=>$t['id']]);
            input('Task title','title','text',true,$t['title']);
            input('Due date','due','date',true,$t['due']);
            selectBox('Priority','priority',choices(TASK_PRIORITIES),$t['priority']);
            area('Instructions','instructions',(string)$t['instructions'],false);
            endform('Save task');
            echo '</details>';
        }
        echo '<p><a href="/?p=task_discussion&amp;id='.(int)$t['id'].'">Open task discussion</a></p>';
        if ($lead||manages($u,(int)$t['owner'])) { form('status',$ctx+['task'=>$t['id']]); if ($lead) selectBox('Assigned to','owner',$taskOwners+[$t['owner']=>$t['name']],$t['owner']); selectBox('Task status','status',choices(STATES),$t['status']); endform('Update status'); } echo '</article>'; }
    webPagination($taskPage,'tasks_page','Tasks');
    taskHistory($id); echo '</section>'; panel('Documents & reviews');
    [$docs,$documentPage]=queryPage('SELECT *',' FROM documents WHERE objective=?',' ORDER BY id DESC',[$id],'docs_page');
    foreach($docs as $d) {
        echo '<article><h3>'.h($d['title']).'</h3>';
        $versions=rows('SELECT v.*,u.name FROM versions v JOIN users u ON u.id=v.author WHERE document=? ORDER BY v.id DESC',[$d['id']]);
        foreach($versions as $idx=>$v){
            echo '<p><a href="/?p=file&amp;id='.(int)$v['id'].'">'.h($v['filename']).'</a> · v'.(count($versions)-$idx).'</p><small>'.h($v['name']).' · '.h(indiaTime($v['created'])).' IST · '.h($v['review']).'</small>';
            if ($v['feedback']!=='') echo '<p>'.nl2br(h($v['feedback'])).'</p>';
            if ($lead && $idx===0) { drawer('Review version'); form('review',$ctx+['version'=>$v['id']]); selectBox('Decision','review',choices(['Approved','Changes requested'])); area('Feedback','feedback'); endform('Save decision'); echo '</details>'; }
        } drawer('Upload revision'); form('upload',$ctx+['document'=>$d['id']],true); input('File (up to 8 MB)','file','file'); endform('Upload revision'); echo '</details></article>';
    }
    webPagination($documentPage,'docs_page','Documents');
    drawer('Add document'); form('upload',$ctx+['document'=>0],true); input('Document title','title'); input('File (up to 8 MB)','file','file'); endform('Upload document'); echo '</details></section>';
    panel('Progress history'); [$log,$progressPage]=queryPage('SELECT a.*,u.name',' FROM updates a JOIN users u ON u.id=a.author WHERE objective=?',' ORDER BY a.id DESC',[$id],'progress_page');
    if (!$log) emptyBox('Progress notes will appear here.');
    foreach($log as $a) echo '<article><strong>'.h($a['amount']).' '.h($g['unit']).'</strong><p>'.nl2br(h($a['note'])).'</p><small>'.h($a['name']).' · '.h(indiaTime($a['created'])).' IST</small></article>';
    webPagination($progressPage,'progress_page','Progress history'); echo '</section>';
}

