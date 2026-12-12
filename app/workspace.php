<?php
declare(strict_types=1);

function workspacePage(array $u,string $p): void {
    switch($p) {
        case 'chat':
            chatPage($u); break;
        case 'chat_files':
            chatPage($u,true); break;
        case 'meetings':
            meetingsPage($u);
            break;
        case 'team':
            intro('Organization','People',workspaceRole($u,(int)$u['owner_id']).' · '.$u['workspace']);
            if ($u['role']==='Admin' && businessWritable($u)) {
                if (isset($_SESSION['invitation'])) {
                    $invite=$_SESSION['invitation']; unset($_SESSION['invitation']);
                    panel('Invitation ready');
                    echo '<p>Share this seven-day invitation privately with '.h($invite['name']??$invite['email']).'.</p>';
                    copyableValue('Invitation link','https://azenta.ashki.in/?p=join&token='.$invite['token'],'Copy invitation link');
                    copyableValue('Android invitation token',$invite['token'],'Copy Android token');
                    echo '</section>';
                }
                drawer('Invite a colleague'); form('invite'); input('Work email','email','email'); selectBox('Role','role',choices(memberRoles($u))); selectBox('Reports to','manager',ownerOptions($u),$u['id']); endform('Create invitation'); echo '</details>';
                drawer('Invite staff without an email address'); form('staff_invite',['reissue'=>0]);
                selectBox('Company','company_id',array_column(permittedCompanyProfiles($u),'name','company'));
                input('Staff name','name'); input('Designation','designation');
                selectBox('Role','role',choices(array_values(array_diff(memberRoles($u),['Admin']))));
                selectBox('Reports to','manager',ownerOptions($u),$u['id']);
                input('Usual responsibilities','responsibilities','text',false);
                endform('Create staff signup link'); echo '</details>';
                staffOnboardingPanel($u);
            }
            panel('Reporting directory'); $all=people($u); $names=array_column($all,'name','id'); $directoryPage=pagination(count($all));
            foreach(pageItems($all,$directoryPage) as $person) { echo '<article><strong>'.h($person['name']).'</strong><small>'.h($person['roleLabel']).' · '.h($person['email']).'</small>'.(isset($names[$person['manager']])?'<p>Reports to '.h($names[$person['manager']]).'</p>':'');
                if ($person['responsibilities']) echo '<small>'.h($person['responsibilities']).'</small>';
                editMember($u,$person); echo '</article>'; }
            webPagination($directoryPage,label:'Reporting directory'); echo '</section>'; break;
        case 'account':
            echo '<nav class="business-nav"><a href="/?p=employee_profile">Employee profile</a><a href="/?p=notifications">Notification settings</a><a href="/?p=privacy">Privacy notice</a><a href="/?p=privacy_cases">Grievances</a></nav>';
            drawer('Change password'); form('password'); input('Current password','current_password','password'); input('New password (12–72 bytes)','password','password'); endform('Change password'); echo '</details>';
            intro('Workspace','Account & license'); panel($u['name']); echo '<p>'.h($u['email']).'</p><small>'.h(workspaceRole($u,(int)$u['owner_id'])).' · '.h($u['workspace']).'</small>'.($u['platform']?'<p>Platform super admin</p>':'').'</section>'; panel('Workspace license');
            $used=one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$u['org']])['n'];
            echo '<dl><dt>Plan</dt><dd>'.h($u['plan']).'</dd><dt>Valid through</dt><dd>'.h(indiaDate($u['expires'])).'</dd><dt>Status</dt><dd>'.h(licenseStatus(licenseDaysRemaining($u['expires']))).'</dd><dt>Seats used</dt><dd>'.h($used).' / '.h($u['seats']).'</dd></dl>';
            if ($u['platform']) echo '<a href="/?p=platform&amp;id='.(int)$u['org'].'#license-'.(int)$u['org'].'">Manage this workspace license</a>';
            else echo '<p>Contact your license administrator to change the seat limit or renew access.</p>';
            echo '</section>';
            if ($u['role']==='Admin' && businessWritable($u)) {
                $ready=companyProfileReady(businessCompany((int)$u['org'],0));
                panel('Workspace setup');
                echo '<p><a href="/?p=companies">'.($ready?'Manage company profiles':'Complete your company profile').'</a></p><p><a href="/?p=team">Invite employees and manage roles</a></p></section>';
            }
            form('logout'); endform('Sign out'); break;
        case 'activity':
            $unread=(int)one('SELECT COUNT(*) AS n FROM alerts WHERE user_id=? AND read_at IS NULL',[$u['id']])['n'];
            [$unreadOnly,$category,$filter]=activityScope();
            intro('Workspace','Activity',$unread.' unread');
            panel('Recent activity');
            echo '<nav class="activity-filters" aria-label="Activity filters"><a href="/?p=activity"'.(!$unreadOnly?' aria-current="page"':'').'>All</a> <a href="/?p=activity&amp;unread=1"'.($unreadOnly?' aria-current="page"':'').'>Unread</a></nav>';
            echo '<form class="business-filter" method="get"><input type="hidden" name="p" value="activity">';
            pageSizeField();
            if ($unreadOnly) echo '<input type="hidden" name="unread" value="1">';
            selectBox('Category','category',[''=>'All categories']+ALERT_CATEGORIES,$category); endform('Filter');
            $args=$category!==''?[$u['id'],$category]:[$u['id']];
            [$alerts,$activityPage]=queryPage('SELECT id,kind,category,detail,destination,created,read_at'," FROM alerts WHERE user_id=?$filter",' ORDER BY id DESC',$args);
            webPagination($activityPage,label:'Activity');
            if (!$alerts) emptyBox($unreadOnly?'You’re caught up.':'New workspace activity will appear here.');
            if ($unread) { form('read_all_alerts'); endform('Mark all as read'); }
            foreach($alerts as $alert) {
                echo '<a class="goalrow'.($alert['read_at']?'':' unread').'" href="'.h($alert['destination']).'"><strong>'.h($alert['kind']).'</strong>'.($alert['detail']?'<span>'.h($alert['detail']).'</span>':'').'<small>'.h(ALERT_CATEGORIES[$alert['category']]??'Workspace').' · '.h(indiaTime($alert['created'])).' IST · '.($alert['read_at']?'Read':'Unread').'</small></a>';
                if (!$alert['read_at']) { echo '<form method="post"><input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'"><input type="hidden" name="action" value="read_alert"><input type="hidden" name="alert" value="'.(int)$alert['id'].'"><button>Mark read</button></form>'; }
            }
            if ($activityPage['pages']>1) webPagination($activityPage,label:'Activity');
            echo '</section>'; break;
        case 'platform':
            allow((bool)$u['platform']); intro('Platform administration','Workspace licenses');
            echo '<nav class="business-nav"><a href="/?p=operations">Operations</a><a href="/?p=privacy_queue">Grievance case queue</a></nav>';
            echo '<p>Administrators receive reminders 30, 14, 7, 3 and 1 days before expiry, on the final day, and after expiry.</p>';
            $licenses=rows('SELECT o.*,(SELECT COUNT(*) FROM users WHERE org=o.id AND enabled=1) AS members FROM organizations o ORDER BY o.expires,o.id');
            $focus=filter_var($_GET['id']??null,FILTER_VALIDATE_INT);
            $index=array_search($focus,array_map('intval',array_column($licenses,'id')),true);
            $licensePage=pagination(count($licenses),focusOffset:$index===false?null:$index);
            foreach(pageItems($licenses,$licensePage) as $o) {
                echo '<section class="panel license-panel" id="license-'.(int)$o['id'].'"><h2>'.h($o['name']).'</h2>';
                echo '<p><strong>'.h(licenseStatus(licenseDaysRemaining($o['expires']))).'</strong> · '.(int)$o['members'].' / '.(int)$o['seats'].' seats in use</p>';
                form('license',['org'=>$o['id']]); selectBox('Plan','plan',choices(['Trial','Licensed']),$o['plan']); input('Seat limit','seats','number',true,(string)$o['seats']); input('Valid through','expires','date',true,$o['expires']); endform('Save license'); echo '</section>';
            }
            webPagination($licensePage,label:'Workspace licenses'); break;
        default: fail('Page unavailable.');
    }
}

function meetingsPage(array $u): void {
    $writable=$u['expires']>=indiaToday();
    $calling=$writable && conferenceConfig()!==null && is_readable(dirname(__DIR__).'/public/conference-sdk.js');
    intro('Team calendar','Meetings','Schedule time with the team, review the agenda, and join calls.');
    echo '<div class="meeting-page">';
    if ($writable) {
        meetingScheduler();
    }
    $rows=rows('SELECT m.*,u.name,(TIMESTAMPADD(MINUTE,m.duration_minutes,m.starts)<=UTC_TIMESTAMP()) AS past
        FROM meetings m JOIN users u ON u.id=m.host WHERE m.org=? ORDER BY m.starts,m.id',[$u['org']]);
    $past=[]; $upcoming=[];
    foreach ($rows as $meeting) {
        if ($meeting['past'] || !empty($meeting['cancelled_at'])) $past[]=$meeting;
        else $upcoming[]=$meeting;
    }
    $focus=(int)($_GET['id']??0);
    echo '<section class="meeting-group"><div class="meeting-group-header"><h2>Upcoming</h2><span class="meeting-zone">India Standard Time</span></div>';
    $upcomingPage=pagination(count($upcoming),'upcoming_page');
    $upcoming=meetingFocusFirst($upcoming,$focus);
    if (!$upcoming) emptyBox('No upcoming meetings.');
    else {
        $next=$upcoming[0];
        foreach ($upcoming as $candidate) {
            if ($candidate['starts']<$next['starts']) $next=$candidate;
        }
        $live=$next['starts']<=gmdate('Y-m-d H:i:s');
        echo '<aside class="meeting-brief"><div><small>'.($live?'In progress':'Next meeting').'</small><strong>'.h($next['title']).'</strong><span>'.h(indiaTime($next['starts'])).' IST · '.(int)$next['duration_minutes'].' min</span></div>';
        if ($live && $calling) echo '<a class="meeting-link primary" href="/?p=conference&amp;id='.(int)$next['id'].'">Join Azenta call</a>';
        echo '</aside>';
    }
    $day=null;
    foreach (pageItems($upcoming,$upcomingPage) as $meeting) {
        $date=indiaTime($meeting['starts'],'Y-m-d');
        if ($date!==$day) {
            if ($day!==null) echo '</div>';
            $day=$date;
            $label=$date===indiaToday()?'Today · '.indiaTime($meeting['starts'],'j M'):indiaTime($meeting['starts'],'l, j M Y');
            echo '<div class="meeting-day"><h3>'.h($label).'</h3>';
        }
        meetingCard($u,$meeting,$writable,$calling);
    }
    if ($day!==null) echo '</div>';
    webPagination($upcomingPage,'upcoming_page','Upcoming meetings');
    echo '</section>';
    if ($past) {
        $showPast=isset($_GET['history_page']) || isset($_GET['history_page_size']) || in_array($focus,array_map('intval',array_column($past,'id')),true);
        $historyPage=pagination(count($past),'history_page');
        echo '<details class="drawer meeting-history"'.($showPast?' open':'').'><summary>Meeting history · '.count($past).'</summary><div>';
        foreach (pageItems(meetingFocusFirst(array_reverse($past),$focus),$historyPage) as $meeting) meetingCard($u,$meeting,$writable,$calling);
        webPagination($historyPage,'history_page','Meeting history');
        echo '</div></details>';
    }
    echo '</div>';
}

function meetingFocusFirst(array $meetings,int $focus): array {
    if (!$focus) return $meetings;
    $index=array_search($focus,array_map('intval',array_column($meetings,'id')),true);
    if ($index!==false && $index>0) array_unshift($meetings,...array_splice($meetings,$index,1));
    return $meetings;
}

function meetingScheduler(?array $meeting=null): void {
    $editing=$meeting!==null;
    $heading=$editing?'Reschedule meeting':'Schedule meeting';
    $start=$editing?indiaTime($meeting['starts'],'Y-m-d\TH:i'):'';
    $duration=(int)($meeting['duration_minutes']??60);
    $durations=[15=>'15 minutes',30=>'30 minutes',45=>'45 minutes',60=>'1 hour',90=>'1 hour 30 minutes',120=>'2 hours'];
    $durations+=[$duration=>$duration.' minutes'];
    ksort($durations);
    $hidden=['timezone'=>'Asia/Kolkata'];
    if ($editing) $hidden+=['meeting'=>(int)$meeting['id'],'revision'=>(int)$meeting['revision']];

    echo '<details class="drawer meeting-scheduler" data-meeting-scheduler><summary>'.h($heading).'</summary>';
    form($editing?'meeting_reschedule':'meeting',$hidden);
    input('Meeting title','title','text',true,(string)($meeting['title']??''));
    echo '<div class="meeting-schedule-fields"><div data-meeting-start-fallback>';
    input('Start date and time (IST)','starts','datetime-local',true,$start);
    echo '</div><div class="meeting-exact-start" data-meeting-exact-start hidden>'.
        '<label>Date<input type="date" min="'.h(indiaToday()).'" data-meeting-date></label>'.
        '<div class="meeting-time-control"><span>Start time (IST)</span><button type="button" class="meeting-secondary" data-meeting-open-time aria-haspopup="dialog">Set time</button></div></div>';
    selectBox('Duration','duration',$durations,$duration);
    echo '</div><p class="meeting-review" data-meeting-review role="status" hidden></p>';
    area('Agenda (optional)','agenda',(string)($meeting['agenda']??''),false);
    input('External meeting link (optional)','url','url',false,(string)($meeting['url']??''));
    endform($editing?'Save new schedule':$heading);
    echo '<dialog class="meeting-time-dialog" data-meeting-time-dialog aria-label="Set meeting time">'.
        '<form method="dialog"><h3>Set time</h3><p>Enter the exact start time in IST.</p><div class="meeting-time-entry">'.
        '<label>Hour<input type="text" inputmode="numeric" pattern="[0-9]{1,2}" maxlength="2" placeholder="1–12" required autofocus data-meeting-hour></label>'.
        '<label>Minute<input type="text" inputmode="numeric" pattern="[0-9]{1,2}" maxlength="2" placeholder="00–59" required data-meeting-minute></label>'.
        '<label>AM or PM<select required data-meeting-period><option value="">Choose</option><option>AM</option><option>PM</option></select></label>'.
        '</div><div class="meeting-dialog-actions"><button type="button" class="meeting-secondary" data-meeting-cancel-time>Cancel</button>'.
        '<button type="submit">Set time</button></div></form></dialog></details>';
}

function meetingCard(array $u,array $meeting,bool $writable,bool $calling): void {
    $id=(int)$meeting['id'];
    $past=(bool)$meeting['past'];
    $cancelled=!empty($meeting['cancelled_at']);
    $active=!$past && !$cancelled;
    $manage=$writable && manages($u,(int)$meeting['host']);
    $inProgress=$active && $meeting['starts']<=gmdate('Y-m-d H:i:s');
    echo '<section class="panel meeting-card" id="meeting-'.$id.'"><header class="meeting-card-header">'.
        '<div><h4>'.h($meeting['title']).'</h4><p class="meeting-meta">'.h(indiaTime($meeting['starts'])).
        ' IST · '.(int)$meeting['duration_minutes'].' min<br>Hosted by '.h($meeting['name']).'</p></div>';
    if ($cancelled) echo '<span class="meeting-state cancelled">Cancelled</span>';
    elseif ($inProgress) echo '<span class="meeting-state">In progress</span>';
    echo '</header>';
    if ($meeting['agenda']!=='') echo '<p>'.nl2br(h($meeting['agenda'])).'</p>';
    if (!$cancelled) {
        echo '<div class="meeting-actions">';
        if ($active && $calling) echo '<a class="meeting-link primary" href="/?p=conference&amp;id='.$id.'">Join Azenta call</a>';
        if ($active && $meeting['url']!=='') echo '<a class="meeting-link" href="'.h($meeting['url']).'" target="_blank" rel="noopener noreferrer">Open meeting link</a>';
        echo '<a class="meeting-link" href="/?p=meeting_calendar&amp;id='.$id.'" download>Add to calendar</a></div>';
        attendees($u,$id,$writable && $active);
    }
    if ($meeting['minutes']!=='') echo '<h5>Minutes</h5><p>'.nl2br(h($meeting['minutes'])).'</p>';
    if ($manage && !$cancelled) {
        drawer('Edit minutes');
        form('minutes',['meeting'=>$id,'minutes_revision'=>hash('sha256',$meeting['minutes'])]);
        area('Meeting minutes','minutes',$meeting['minutes'],false);
        endform('Save minutes');
        echo '</details>';
    }
    if ($manage && $active && !$inProgress) {
        meetingScheduler($meeting);
        echo '<details class="drawer meeting-cancel"><summary>Cancel meeting</summary>';
        form('meeting_cancel',['meeting'=>$id,'revision'=>(int)$meeting['revision']]);
        echo '<p>Cancel this meeting for everyone in the workspace?</p>';
        endform('Confirm cancellation');
        echo '</details>';
    }
    echo '</section>';
}

