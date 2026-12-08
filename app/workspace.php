<?php
declare(strict_types=1);

function workspacePage(array $u,string $p): void {
    switch($p) {
        case 'chat':
            chatPage($u); break;
        case 'meetings':
            intro('Communication','Meetings','Workspace-wide agenda, meeting links and minutes. All times are in India Standard Time.');
            if ($u['expires']>=indiaToday()) {
                drawer('Schedule meeting'); form('meeting',['timezone'=>'Asia/Kolkata']); input('Meeting title','title'); input('Start time (IST)','starts','datetime-local'); input('Meeting link','url','url',false); area('Agenda (optional)','agenda','',false); endform('Schedule meeting'); echo '</details>';
            }
            $meetings=rows('SELECT m.*,u.name FROM meetings m JOIN users u ON u.id=m.host WHERE m.org=? ORDER BY starts DESC',[$u['org']]);
            $nativeCalling=$u['expires']>=indiaToday()&&conferenceConfig()!==null&&is_readable(dirname(__DIR__).'/public/conference-sdk.js');
            if (!$meetings) emptyBox('No meetings scheduled.');
            foreach($meetings as $m) { echo '<section class="panel" id="meeting-'.(int)$m['id'].'"><h2>'.h($m['title']).'</h2><small>'.h(indiaTime($m['starts'])).' IST · '.h($m['name']).'</small><h3>Agenda</h3><p>'.nl2br(h($m['agenda'])).'</p>';
                if ($nativeCalling) echo '<p><a href="/?p=conference&amp;id='.(int)$m['id'].'">Join Azenta call</a></p>';
                if ($m['url']) echo '<a href="'.h($m['url']).'" target="_blank" rel="noopener noreferrer">Open meeting link</a>';
                attendees($u,(int)$m['id']);
                if ($m['minutes']) echo '<h3>Minutes</h3><p>'.nl2br(h($m['minutes'])).'</p>';
                if (manages($u,(int)$m['host'])) { drawer('Edit minutes'); form('minutes',['meeting'=>$m['id']]); area('Meeting minutes','minutes',$m['minutes']); endform('Save minutes'); echo '</details>'; }
                echo '</section>'; } break;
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

