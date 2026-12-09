<?php
declare(strict_types=1);
function workload(array $u,array $goals): void {
    if (!$goals) return;
    $ids=implode(',',array_map('intval',array_column($goals,'id')));
    $tasks=rows("SELECT t.*,u.name,o.title AS goal FROM tasks t JOIN users u ON u.id=t.owner JOIN objectives o ON o.id=t.objective WHERE objective IN ($ids) AND o.org=? ORDER BY t.due,t.id",[$u['org']]);
    $work=[]; $blocked=[];
    foreach($tasks as $task){
        $owner=$task['owner'];
        $work[$owner]??=['name'=>$task['name'],'active'=>0,'blocked'=>0,'done'=>0];
        if($task['status']==='Done'){ $work[$owner]['done']++; continue; }
        $work[$owner]['active']++;
        if($task['status']==='Blocked'){ $work[$owner]['blocked']++; $blocked[]=$task; }
    }
    if ($blocked) {
        panel('Needs attention');
        foreach($blocked as $t) echo '<a class="goalrow" href="/?p=objective&amp;id='.(int)$t['objective'].'"><div><strong>'.h($t['title']).'</strong><small>'.h($t['name']).' · '.h($t['goal']).'</small></div><span class="tag">Blocked</span></a>';
        echo '</section>';
    }
    if($work){
        panel('Team workload'); echo '<small>Tasks on objectives visible to you</small><div class="tablewrap"><table><thead><tr><th scope="col">Assignee</th><th scope="col">Open</th><th scope="col">Blocked</th><th scope="col">Done</th></tr></thead><tbody>';
        foreach($work as $row) echo '<tr><th scope="row">'.h($row['name']).'</th><td>'.$row['active'].'</td><td>'.$row['blocked'].'</td><td>'.$row['done'].'</td></tr>';
        echo '</tbody></table></div></section>';
    }
}
function meetingDestination(int $id): string {
    return '/?p=meetings&id='.$id.'#meeting-'.$id;
}

function remindUpcomingMeetings(): void {
    $window='m.cancelled_at IS NULL AND m.starts>UTC_TIMESTAMP() AND m.starts<=UTC_TIMESTAMP()+INTERVAL 15 MINUTE AND NOT (m.reminded_for<=>m.starts)';
    $meetings=rows("SELECT m.id FROM meetings m JOIN organizations o ON o.id=m.org WHERE $window AND o.expires>=? ORDER BY m.starts LIMIT 100",[indiaToday()]);
    foreach ($meetings as $candidate) txn(function() use($candidate,$window) {
        $meeting=one("SELECT m.id,m.org,m.title,m.starts FROM meetings m WHERE m.id=? AND $window FOR UPDATE",[$candidate['id']]);
        if (!$meeting) return;
        $recipients=rows("SELECT u.id FROM users u LEFT JOIN attendance a ON a.member_id=u.id AND a.meeting=?
            WHERE u.org=? AND u.enabled=1 AND (a.response IS NULL OR a.response<>'Declined')",[$meeting['id'],$meeting['org']]);
        addAlerts(array_column($recipients,'id'),'meetings','Meeting starts soon',meetingDestination((int)$meeting['id']),
            $meeting['title'].' · '.indiaTime($meeting['starts']).' IST');
        query('UPDATE meetings SET reminded_for=starts WHERE id=?',[$meeting['id']]);
    });
}

function changeMeeting(array $u,string $op): never {
    $create=$op==='meeting';
    $cancel=$op==='meeting_cancel';
    $values=[];
    if (!$cancel) {
        $url=field('url',500,true);
        if ($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https')) fail('Use an HTTPS meeting link.');
        $timezone=isset($_POST['timezone'])?choice('timezone',['Asia/Kolkata','UTC']):'UTC';
        $starts=localInputTime(field('starts',16),$timezone);
        if ($starts<=gmdate('Y-m-d H:i:s')) fail('Choose a future meeting start time.');
        $duration=isset($_POST['duration'])?number('duration',5):60;
        if ($duration>480) fail('Meeting duration must be between 5 and 480 minutes.');
        $values=[field('title'),$starts,$duration,$url,field('agenda',4000,true)];
    }
    if ($create) {
        query("INSERT INTO meetings(org,title,starts,duration_minutes,url,agenda,minutes,host) VALUES(?,?,?,?,?,?,'',?)",
            [$u['org'],...$values,$u['id']]);
        $id=(int)db()->lastInsertId();
        $message='Meeting scheduled.';
    } else {
        $id=number('meeting');
        $revision=number('revision');
        txn(function() use($u,$id,$revision,$cancel,$values) {
            $meeting=one('SELECT host,title,starts,duration_minutes,url,agenda,revision,cancelled_at FROM meetings WHERE id=? AND org=? FOR UPDATE',[$id,$u['org']]);
            allow($meeting && manages($u,(int)$meeting['host']));
            if ($meeting['cancelled_at']!==null) fail('This meeting has already been cancelled.');
            if ($meeting['starts']<=gmdate('Y-m-d H:i:s')) fail('Only meetings that have yet to start can be changed.');
            if ((int)$meeting['revision']!==$revision) fail('This meeting changed. Reload it before saving.');
            if ($cancel) {
                query('UPDATE meetings SET cancelled_at=UTC_TIMESTAMP(),revision=revision+1 WHERE id=?',[$id]);
                $kind='Meeting cancelled';
                $detail=$meeting['title'];
            } else {
                [$title,$starts,$duration,$url,$agenda]=$values;
                if ($values===[$meeting['title'],$meeting['starts'],(int)$meeting['duration_minutes'],$meeting['url'],$meeting['agenda']]) return;
                query('UPDATE meetings SET title=?,starts=?,duration_minutes=?,url=?,agenda=?,revision=revision+1 WHERE id=?',[...$values,$id]);
                $kind=$meeting['starts']===$starts && (int)$meeting['duration_minutes']===$duration?'Meeting updated':'Meeting rescheduled';
                $detail=$title.' · '.indiaTime($starts).' IST';
            }
            $members=rows('SELECT id FROM users WHERE org=? AND enabled=1 AND id<>?',[$u['org'],$u['id']]);
            addAlerts(array_column($members,'id'),'meetings',$kind,meetingDestination($id),$detail);
        });
        $message=$cancel?'Meeting cancelled.':'Meeting saved.';
    }
    register_shutdown_function('dispatchAfterResponse',(int)$u['org']);
    if (($_SERVER['HTTP_ACCEPT']??'')==='application/json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['id'=>$id,'message'=>$message],JSON_THROW_ON_ERROR); exit;
    }
    notice($message);
    header('Location: '.meetingDestination($id),true,303); exit;
}

function rsvp(array $u): never {
    $id=number('meeting');
    $response=choice('response',['Going','Tentative','Declined']);
    txn(function() use($u,$id,$response) {
        $meeting=one('SELECT id,cancelled_at FROM meetings WHERE id=? AND org=? FOR UPDATE',[$id,$u['org']]);
        allow((bool)$meeting);
        if ($meeting['cancelled_at']!==null) fail('This meeting has been cancelled.');
        query('INSERT INTO attendance(meeting,member_id,response) VALUES(?,?,?) ON DUPLICATE KEY UPDATE response=VALUES(response)',[$id,$u['id'],$response]);
    });
    notice('Meeting response saved.');
    header('Location: '.meetingDestination($id),true,303); exit;
}

function saveMeetingMinutes(array $u): never {
    $id=number('meeting');
    $minutes=field('minutes',8000,true);
    $revision=field('minutes_revision',64,true);
    txn(function() use($u,$id,$minutes,$revision) {
        $meeting=one('SELECT host,cancelled_at,minutes FROM meetings WHERE org=? AND id=? FOR UPDATE',[$u['org'],$id]);
        allow($meeting && $meeting['cancelled_at']===null && manages($u,(int)$meeting['host']));
        if ($revision!=='' && !hash_equals(hash('sha256',$meeting['minutes']),$revision)) fail('The minutes changed. Reload the meeting before saving.');
        query('UPDATE meetings SET minutes=? WHERE id=?',[$minutes,$id]);
    });
    notice('Meeting minutes saved.');
    header('Location: '.meetingDestination($id),true,303); exit;
}
function attendees(array $u,int $id,bool $canRespond=true): void {
    $people=rows('SELECT a.member_id,a.response,u.name FROM attendance a JOIN users u ON u.id=a.member_id WHERE meeting=? AND u.org=? ORDER BY u.name',[$id,$u['org']]);
    $byId=array_column($people,'response','member_id');
    drawer('Attendance'.($people?' · '.count($people).' responses':''));
    foreach($people as $p) echo '<p class="explain">'.h($p['name']).' · '.h($p['response']).'</p>';
    if ($canRespond) {
        form('rsvp',['meeting'=>$id]);
        selectBox('Your response','response',[''=>'Choose a response']+choices(['Going','Tentative','Declined']),$byId[$u['id']]??'');
        endform('Save response');
    }
    echo '</details>';
}

function meetingCalendar(array $u,int $id): never {
    $meeting=one('SELECT title,starts,duration_minutes,agenda,url,revision FROM meetings WHERE id=? AND org=? AND cancelled_at IS NULL',[$id,$u['org']]);
    if (!$meeting) { http_response_code(404); exit; }
    $start=new DateTimeImmutable($meeting['starts'],new DateTimeZone('UTC'));
    $stamp='Ymd\THis\Z';
    $escape=static fn(string $value): string=>str_replace(
        ["\\","\r\n","\r","\n",",",";"],["\\\\","\\n","\\n","\\n","\\,","\\;"],$value);
    $lines=[
        'BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Azenta//Workspace meetings//EN','BEGIN:VEVENT',
        'UID:meeting-'.$id.'@azenta.ashki.in','DTSTAMP:'.gmdate($stamp),'DTSTART:'.$start->format($stamp),
        'SEQUENCE:'.((int)$meeting['revision']-1),
        'DTEND:'.$start->modify('+'.(int)$meeting['duration_minutes'].' minutes')->format($stamp),
        'SUMMARY:'.$escape($meeting['title']),
        'DESCRIPTION:'.$escape(trim($meeting['agenda']."\n".$meeting['url'])),
        'END:VEVENT','END:VCALENDAR',
    ];
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="azenta-meeting-'.$id.'.ics"');
    foreach ($lines as $line) {
        // A line can be folded at any code point as clients remove the continuation space.
        preg_match_all('/.{1,18}/us',$line,$segments);
        echo implode("\r\n ",$segments[0])."\r\n";
    }
    exit;
}
function updateTask(array $u,int $objective,bool $lead): void {
    txn(function()use($u,$objective,$lead){
        $task=one('SELECT * FROM tasks WHERE id=? AND objective=? FOR UPDATE',[number('task'),$objective]);
        allow($task && ($lead || manages($u,(int)$task['owner'])));
        $owner=(int)$task['owner'];
        if(isset($_POST['owner'])){ $owner=number('owner'); allow($lead && ($owner===(int)$task['owner'] || canAssignTask($u,$owner))); }
        $state=choice('status',STATES);
        if ($state===$task['status'] && $owner===(int)$task['owner']) return;
        query('UPDATE tasks SET status=?,owner=? WHERE id=?',[$state,$owner,$task['id']]);
        query('INSERT INTO task_history(task,author,old_status,new_status,assignee,created) VALUES(?,?,?,?,?,?)',[$task['id'],$u['id'],$task['status'],$state,$owner,gmdate('Y-m-d H:i:s')]);
        if ($owner!==(int)$task['owner']) query('INSERT INTO alerts(user_id,kind,destination,created) VALUES(?,?,?,?)',[$owner,'Task assigned','/?p=objective&id='.$objective,gmdate('Y-m-d H:i:s')]);
    });
}
function taskHistory(int $objective): void {
    [$log,$page]=queryPage('SELECT h.*,t.title,u.name AS author_name,a.name AS assignee_name',' FROM task_history h JOIN tasks t ON t.id=h.task JOIN users u ON u.id=h.author JOIN users a ON a.id=h.assignee WHERE t.objective=?',' ORDER BY h.id DESC',[$objective],'task_history');
    if(!$log)return;
    echo '<details class="drawer"'.(isset($_GET['task_history'])||isset($_GET['task_history_size'])?' open':'').'><summary>Task activity · '.$page['total'].'</summary>';
    foreach($log as $row)echo '<article class="explain"><strong>'.h($row['title']).'</strong><p>'.h($row['old_status']).' → '.h($row['new_status']).' · Assigned to '.h($row['assignee_name']).'</p><small>'.h($row['author_name']).' · '.h(indiaTime($row['created'])).' IST</small></article>';
    webPagination($page,'task_history','Task activity'); echo '</details>';
}

const TASK_PRIORITIES=['Low','Normal','High','Urgent'];

function discussionTask(array $u,int $id): array {
    $task=one('SELECT id,objective,title,due,priority,instructions FROM tasks WHERE id=?',[$id]);
    if (!$task) fail('Task unavailable.');
    goal($u,(int)$task['objective']);
    return $task;
}

function taskDiscussion(array $u,int $id): array {
    $task=discussionTask($u,$id);
    [$comments,$page]=queryPage('SELECT c.id,c.body,c.created,u.name AS author_name',' FROM task_comments c JOIN users u ON u.id=c.author WHERE c.task=?',' ORDER BY c.id DESC',[$id]);
    return ['task'=>$task,'comments'=>array_reverse($comments),'pagination'=>$page];
}

function taskDiscussionPage(array $u,int $id): void {
    $discussion=taskDiscussion($u,$id);
    $task=$discussion['task'];
    echo '<a href="/?p=objective&amp;id='.(int)$task['objective'].'">Back to objective</a>';
    intro('Task discussion',$task['title']);
    echo '<p>'.h($task['priority']).' priority · Due '.h($task['due']).'</p>';
    if ($task['instructions']) echo '<p>'.nl2br(h($task['instructions'])).'</p>';
    panel('Comments');
    foreach($discussion['comments'] as $comment) {
        echo '<article><strong>'.h($comment['author_name']).'</strong><p>'.nl2br(h($comment['body'])).'</p><small>'.h(indiaTime($comment['created'])).' IST</small></article>';
    }
    if (!$discussion['comments']) emptyBox('No comments yet.');
    webPagination($discussion['pagination'],label:'Comments');
    if ($u['expires']>=indiaToday()) {
        form('task_comment',['task'=>$id]);
        area('Add a comment','body');
        endform('Post comment');
    }
    echo '</section>';
}

function taskListPage(array $u,array $people): array {
    $visible=visibleObjectiveScope($people);
    $today=indiaToday();
    $args=[$u['org']];
    $filter=match($_GET['filter']??'All') {
        'Open'=>" AND t.status<>'Done' AND t.owner=".(int)$u['id'],
        'Today'=>" AND t.due=?",
        'Overdue'=>" AND t.status<>'Done' AND t.due<?",
        'Urgent'=>" AND t.status<>'Done' AND t.priority='Urgent'",
        'Blocked'=>" AND t.status='Blocked'",
        'Done'=>" AND t.status='Done'",
        default=>'',
    };
    if (in_array($_GET['filter']??'', ['Today','Overdue'],true)) $args[]=$today;
    $terms=businessSearchTerms(businessSearchQuery($_GET['q']??''));
    $filter.=businessSearchMatches($terms,['t.title','o.title','u.name','t.instructions']);
    [$tasks,$page]=queryPage('SELECT t.id,t.objective,t.owner,t.title,t.due,t.status,t.priority,t.instructions,o.title AS objective_title,u.name AS owner_name',
        " FROM tasks t JOIN objectives o ON o.id=t.objective JOIN users u ON u.id=t.owner WHERE o.org=? AND $visible$filter",
        ' ORDER BY t.due,t.id',[...$args,...$terms]);
    return [$tasks,$page];
}

function workspaceTasksPage(array $u): void {
    intro('My work','Tasks','Find work across your reporting line.');
    echo '<form class="panel business-filter" method="get"><input type="hidden" name="p" value="tasks">';
    pageSizeField();
    input('Search tasks','q','search',false,businessSearchQuery($_GET['q']??''));
    selectBox('Filter','filter',choices(['All','Open','Today','Overdue','Urgent','Blocked','Done']),$_GET['filter']??'All');
    endform('Apply filters');
    [$tasks,$page]=taskListPage($u,people($u));
    panel('Task list');
    webPagination($page,label:'Tasks');
    if (!$tasks) emptyBox('No tasks match these filters.');
    foreach ($tasks as $task) {
        echo '<a class="goalrow" href="/?p=task_discussion&amp;id='.(int)$task['id'].'"><div><strong>'.h($task['title']).'</strong><small>'
            .h($task['objective_title'].' · '.$task['owner_name'].' · '.indiaDate($task['due'])).'</small></div><span class="tag">'.h($task['status']).'</span></a>';
    }
    if ($page['pages']>1) webPagination($page,label:'Tasks');
    echo '</section>';
}
