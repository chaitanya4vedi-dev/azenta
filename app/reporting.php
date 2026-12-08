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
function rsvp(array $u): never {
    $id=number('meeting'); allow((bool)one('SELECT id FROM meetings WHERE id=? AND org=?',[$id,$u['org']]));
    $response=choice('response',['Going','Tentative','Declined']);
    query('INSERT INTO attendance(meeting,member_id,response) VALUES(?,?,?) ON DUPLICATE KEY UPDATE response=VALUES(response)',[$id,$u['id'],$response]);
    notice('Meeting response saved.');
    header('Location: /?p=meetings&id='.$id.'#meeting-'.$id,true,303); exit;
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
    $meeting=one('SELECT title,starts,duration_minutes,agenda,url FROM meetings WHERE id=? AND org=?',[$id,$u['org']]);
    if (!$meeting) { http_response_code(404); exit; }
    $start=new DateTimeImmutable($meeting['starts'],new DateTimeZone('UTC'));
    $stamp='Ymd\THis\Z';
    $escape=static fn(string $value): string=>str_replace(
        ["\\","\r\n","\r","\n",",",";"],["\\\\","\\n","\\n","\\n","\\,","\\;"],$value);
    $lines=[
        'BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Azenta//Workspace meetings//EN','BEGIN:VEVENT',
        'UID:meeting-'.$id.'@azenta.ashki.in','DTSTAMP:'.gmdate($stamp),'DTSTART:'.$start->format($stamp),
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
        if(isset($_POST['owner'])){ $owner=number('owner'); allow($lead && manages($u,$owner)); }
        $state=choice('status',STATES);
        if ($state===$task['status'] && $owner===(int)$task['owner']) return;
        query('UPDATE tasks SET status=?,owner=? WHERE id=?',[$state,$owner,$task['id']]);
        query('INSERT INTO task_history(task,author,old_status,new_status,assignee,created) VALUES(?,?,?,?,?,?)',[$task['id'],$u['id'],$task['status'],$state,$owner,gmdate('Y-m-d H:i:s')]);
        if ($owner!==(int)$task['owner']) query('INSERT INTO alerts(user_id,kind,destination,created) VALUES(?,?,?,?)',[$owner,'Task assigned','/?p=objective&id='.$objective,gmdate('Y-m-d H:i:s')]);
    });
}
function taskHistory(int $objective): void {
    $log=rows('SELECT h.*,t.title,u.name AS author_name,a.name AS assignee_name FROM task_history h JOIN tasks t ON t.id=h.task JOIN users u ON u.id=h.author JOIN users a ON a.id=h.assignee WHERE t.objective=? ORDER BY h.id DESC',[$objective]);
    if(!$log)return;
    drawer('Task activity · '.count($log));
    foreach($log as $row)echo '<article class="explain"><strong>'.h($row['title']).'</strong><p>'.h($row['old_status']).' → '.h($row['new_status']).' · Assigned to '.h($row['assignee_name']).'</p><small>'.h($row['author_name']).' · '.h(indiaTime($row['created'])).' IST</small></article>';
    echo '</details>';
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
    $comments=rows('SELECT c.id,c.body,c.created,u.name AS author_name FROM task_comments c JOIN users u ON u.id=c.author WHERE c.task=? ORDER BY c.id DESC LIMIT 100',[$id]);
    return ['task'=>$task,'comments'=>array_reverse($comments)];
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
    if ($u['expires']>=indiaToday()) {
        form('task_comment',['task'=>$id]);
        area('Add a comment','body');
        endform('Post comment');
    }
    echo '</section>';
}

