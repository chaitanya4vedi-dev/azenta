<?php
declare(strict_types=1);

function workspacePage(array $u,string $p): void {
    switch($p) {
        case 'chat':
            chatPage($u); break;
        case 'meetings':
            meetingsPage($u);
            break;
        case 'team':
            intro('Organization','People','Your reporting line and workspace roles.');
            if ($u['role']==='Admin') { drawer('Invite a colleague'); form('invite'); input('Work email','email','email'); selectBox('Role','role',choices(ROLES)); selectBox('Reports to','manager',ownerOptions($u),$u['id']); endform('Create invitation'); echo '</details>'; }
            panel('Reporting directory'); $all=people($u); $names=array_column($all,'name','id');
            foreach($all as $person) { echo '<article><strong>'.h($person['name']).'</strong><small>'.h($person['role']).' · '.h($person['email']).'</small>'.(isset($names[$person['manager']])?'<p>Reports to '.h($names[$person['manager']]).'</p>':''); editMember($u,$person); echo '</article>'; } echo '</section>'; break;
        case 'account':
            echo '<nav class="business-nav"><a href="/?p=notifications">Notification settings</a><a href="/?p=privacy">Privacy notice</a><a href="/?p=privacy_cases">Grievances</a></nav>';
            drawer('Change password'); form('password'); input('Current password','current_password','password'); input('New password (12–72 bytes)','password','password'); endform('Change password'); echo '</details>';
            intro('Workspace','Account & license'); panel($u['name']); echo '<p>'.h($u['email']).'</p><small>'.h($u['role']).' · '.h($u['workspace']).'</small></section>'; panel('Workspace license');
            $used=one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$u['org']])['n'];
            echo '<dl><dt>Plan</dt><dd>'.h($u['plan']).'</dd><dt>Valid through</dt><dd>'.h($u['expires']).'</dd><dt>Seats used</dt><dd>'.h($used).' / '.h($u['seats']).'</dd></dl><p>Contact your license administrator to change the seat limit or renew access.</p></section>'; form('logout'); endform('Sign out'); break;
        case 'activity':
            $unread=(int)one('SELECT COUNT(*) AS n FROM alerts WHERE user_id=? AND read_at IS NULL',[$u['id']])['n'];
            [$unreadOnly,$category,$filter]=activityScope();
            intro('Workspace','Activity',$unread.' unread');
            panel('Recent activity');
            echo '<nav class="activity-filters" aria-label="Activity filters"><a href="/?p=activity"'.(!$unreadOnly?' aria-current="page"':'').'>All</a> <a href="/?p=activity&amp;unread=1"'.($unreadOnly?' aria-current="page"':'').'>Unread</a></nav>';
            echo '<form class="business-filter" method="get"><input type="hidden" name="p" value="activity">';
            if ($unreadOnly) echo '<input type="hidden" name="unread" value="1">';
            selectBox('Category','category',[''=>'All categories']+ALERT_CATEGORIES,$category); endform('Filter');
            $args=$category!==''?[$u['id'],$category]:[$u['id']];
            $alerts=rows("SELECT id,kind,category,detail,destination,created,read_at FROM alerts WHERE user_id=?$filter ORDER BY id DESC LIMIT 50",$args);
            if (!$alerts) emptyBox($unreadOnly?'You’re caught up.':'New workspace activity will appear here.');
            if ($unread) { form('read_all_alerts'); endform('Mark all as read'); }
            foreach($alerts as $alert) {
                echo '<a class="goalrow'.($alert['read_at']?'':' unread').'" href="'.h($alert['destination']).'"><strong>'.h($alert['kind']).'</strong>'.($alert['detail']?'<span>'.h($alert['detail']).'</span>':'').'<small>'.h(ALERT_CATEGORIES[$alert['category']]??'Workspace').' · '.h(indiaTime($alert['created'])).' IST · '.($alert['read_at']?'Read':'Unread').'</small></a>';
                if (!$alert['read_at']) { echo '<form method="post"><input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'"><input type="hidden" name="action" value="read_alert"><input type="hidden" name="alert" value="'.(int)$alert['id'].'"><button>Mark read</button></form>'; }
            }
            echo '</section>'; break;
        case 'platform':
            allow((bool)$u['platform']); intro('Platform administration','Workspace licenses');
            echo '<nav class="business-nav"><a href="/?p=operations">Operations</a><a href="/?p=privacy_queue">Grievance case queue</a></nav>';
            foreach(rows('SELECT o.*,(SELECT COUNT(*) FROM users WHERE org=o.id) AS members FROM organizations o ORDER BY o.id') as $o) {
                panel($o['name']); echo '<small>'.(int)$o['members'].' registered members</small>'; form('license',['org'=>$o['id']]); selectBox('Plan','plan',choices(['Trial','Licensed']),$o['plan']); input('Seat limit','seats','number',true,(string)$o['seats']); input('Valid through','expires','date',true,$o['expires']); endform('Save license'); echo '</section>';
            } break;
        default: fail('Page unavailable.');
    }
}

function meetingsPage(array $u): void {
    $writable=$u['expires']>=indiaToday();
    $calling=$writable && conferenceConfig()!==null && is_readable(dirname(__DIR__).'/public/conference-sdk.js');
    intro('Team calendar','Meetings','Plan the agenda, respond to invitations and join calls. Times are shown in IST.');
    if ($writable) {
        drawer('Schedule meeting');
        form('meeting',['timezone'=>'Asia/Kolkata']);
        input('Meeting title','title');
        echo '<div class="meeting-schedule-fields">';
        input('Start time (IST)','starts','datetime-local');
        selectBox('Duration','duration',[15=>'15 minutes',30=>'30 minutes',45=>'45 minutes',60=>'1 hour',90=>'1 hour 30 minutes',120=>'2 hours'],60);
        echo '</div>';
        area('Agenda (optional)','agenda','',false);
        input('External meeting link (optional)','url','url',false);
        endform('Schedule meeting');
        echo '</details>';
    }
    $rows=rows('SELECT m.*,u.name,(TIMESTAMPADD(MINUTE,m.duration_minutes,m.starts)<=UTC_TIMESTAMP()) AS past
        FROM meetings m JOIN users u ON u.id=m.host WHERE m.org=? ORDER BY m.starts,m.id',[$u['org']]);
    $past=[]; $upcoming=[];
    foreach ($rows as $meeting) {
        if ($meeting['past']) $past[]=$meeting;
        else $upcoming[]=$meeting;
    }
    echo '<section class="meeting-group"><h2>Upcoming</h2>';
    if (!$upcoming) emptyBox('No upcoming meetings.');
    foreach ($upcoming as $meeting) meetingCard($u,$meeting,$writable,$calling);
    echo '</section>';
    if ($past) {
        $focus=(int)($_GET['id']??0);
        $showPast=in_array($focus,array_map('intval',array_column($past,'id')),true);
        echo '<details class="drawer meeting-history"'.($showPast?' open':'').'><summary>Past meetings · '.count($past).'</summary><div>';
        foreach (array_reverse($past) as $meeting) meetingCard($u,$meeting,$writable,$calling);
        echo '</div></details>';
    }
}

function meetingCard(array $u,array $meeting,bool $writable,bool $calling): void {
    $id=(int)$meeting['id'];
    $past=(bool)$meeting['past'];
    echo '<section class="panel meeting-card" id="meeting-'.$id.'"><h3>'.h($meeting['title']).'</h3><p class="meeting-meta">'.
        h(indiaTime($meeting['starts'])).' IST · '.(int)$meeting['duration_minutes'].' min · '.h($meeting['name']).'</p>';
    if ($meeting['agenda']!=='') echo '<p>'.nl2br(h($meeting['agenda'])).'</p>';
    echo '<div class="meeting-actions">';
    if (!$past && $calling) echo '<a class="meeting-link primary" href="/?p=conference&amp;id='.$id.'">Join Azenta call</a>';
    if (!$past && $meeting['url']!=='') echo '<a class="meeting-link" href="'.h($meeting['url']).'" target="_blank" rel="noopener noreferrer">Open meeting link</a>';
    echo '<a class="meeting-link" href="/?p=meeting_calendar&amp;id='.$id.'" download>Add to calendar</a></div>';
    attendees($u,$id,$writable && !$past);
    if ($meeting['minutes']!=='') echo '<h4>Minutes</h4><p>'.nl2br(h($meeting['minutes'])).'</p>';
    if ($writable && manages($u,(int)$meeting['host'])) {
        drawer('Edit minutes');
        form('minutes',['meeting'=>$id]);
        area('Meeting minutes','minutes',$meeting['minutes']);
        endform('Save minutes');
        echo '</details>';
    }
    echo '</section>';
}

