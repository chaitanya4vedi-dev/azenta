<?php
declare(strict_types=1);

const PRIVACY_VERSION='2026-12-09';
const GRIEVANCE_OFFICER='Chaitanya Chaturvedi';
const GRIEVANCE_EMAIL='chaitanya4vedi.dev@gmail.com';
const PRIVACY_CATEGORIES=['Grievance','Access or export','Correction','Erasure','Restriction or objection','Security concern','Other'];
const PRIVACY_STATUSES=['Received','In review','Awaiting information','Resolved'];

function privacyPage(?array $u): void {
    if (!$u) {
        $embedded=androidBusinessView();
        echo '<main class="legal-page'.($embedded?' embedded':'').'">';
        if (!$embedded) brand();
    }
    intro('Azenta','Privacy notice','Version '.PRIVACY_VERSION);
    panel('Who handles your information');
    echo '<p>Azenta is operated by Maverick Studios in India. If your organization invites you, it controls how its workspace uses your information. Azenta stores and processes workspace information to provide the service. Azenta handles its own account administration, service security, and grievance records.</p></section>';
    panel('Information we process and why');
    echo '<p>Azenta processes account and organization details, access roles, messages, documents, activity and device identifiers to provide, secure, and support the workspace. Accounting imports may contain customer and vendor contact details, invoice balances, product details and payment follow-ups. Business contact activity includes the team member, contact, channel and time of a Call or WhatsApp tap, along with any outcome or notes the team member enters. Your organization is responsible for its lawful basis for adding these records and for informing the people whose data it adds.</p><p>Azenta relies on performance of the service, legitimate interests in security and support, and applicable legal duties where those grounds apply. Acknowledging this notice records that you have read it.</p></section>';
    panel('Hosting, providers and retention');
    echo '<p>Azenta uses a MySQL service reported by the operator to be in India. Written confirmation of database and backup locations is pending. Android push uses Firebase Cloud Messaging. Where configured, chat signaling uses Pusher and conferencing uses LiveKit. Providers may process identifiers and service data in other jurisdictions depending on their configuration. Azenta uses the workspace and service records for as long as needed for their purpose, subject to applicable legal, contractual, security and backup requirements.</p></section>';
    panel('Your choices and rights');
    echo '<p>Depending on the law that applies, you may request access, portability, correction, erasure, restriction or object to certain processing. You may also complain to the relevant authority. Azenta or your workspace administrator may need to verify your identity before handling a request.</p><p>For privacy and grievances, contact '.h(GRIEVANCE_OFFICER).', Azenta’s designated grievance officer, at <a href="mailto:'.h(GRIEVANCE_EMAIL).'">'.h(GRIEVANCE_EMAIL).'</a>. Signed-in users can submit and track a private case.</p>';
    if ($u) {
        echo '<p><a href="/?p=privacy_cases">Open the grievance and privacy center</a></p>';
        if (!one('SELECT user_id FROM privacy_acknowledgements WHERE user_id=? AND version=?',[$u['id'],PRIVACY_VERSION])) {
            form('privacy_ack',['privacy_version'=>PRIVACY_VERSION]); endform('Acknowledge privacy notice');
        } else echo '<p>Current notice acknowledged.</p>';
    } else echo '<p><a href="/">Sign in to Azenta</a></p>';
    echo '</section>';
    if (!$u) echo '</main>';
}

function recordPrivacyAcknowledgement(int $id): void {
    query('INSERT IGNORE INTO privacy_acknowledgements(user_id,version,acknowledgement) VALUES(?,?,UTC_TIMESTAMP())',[$id,PRIVACY_VERSION]);
}

function privacyCase(array $u,int $id): array {
    $case=one('SELECT c.*,u.name,u.email,u.org FROM privacy_cases c JOIN users u ON u.id=c.requester WHERE c.id=?',[$id]);
    if (!$case || ((int)$case['requester']!==(int)$u['id'] && !$u['platform'])) fail('Case unavailable.');
    return $case;
}

function privacyAction(array $u,string $op): never {
    $uid=(int)$u['id'];
    if ($op==='privacy_ack') {
        if (field('privacy_version',20)!==PRIVACY_VERSION) fail('Please review the current notice.');
        recordPrivacyAcknowledgement($uid);
        notice('Privacy notice acknowledged.'); jump('privacy');
    }
    throttle($op);
    $id=txn(function() use($u,$uid,$op) {
        if ($op==='privacy_open') {
            query('INSERT INTO privacy_cases(requester,category,subject,created) VALUES(?,?,?,UTC_TIMESTAMP())',[$uid,choice('category',PRIVACY_CATEGORIES),field('subject')]);
            $id=(int)db()->lastInsertId();
            $recipient=platformRecipients();
        } else {
            $id=number('case');
            $case=privacyCase($u,$id);
            one('SELECT id FROM privacy_cases WHERE id=? FOR UPDATE',[$id]);
            if ($u['platform']) {
                $status=choice('status',PRIVACY_STATUSES);
                query('UPDATE privacy_cases SET status=?,phone_shared=? WHERE id=?',[$status,(int)(field('share_phone',1,true)==='1'),$id]);
                $recipient=[(int)$case['requester']];
            } else {
                query("UPDATE privacy_cases SET status='In review' WHERE id=? AND status IN ('Awaiting information','Resolved')",[$id]);
                $recipient=platformRecipients();
            }
        }
        query('INSERT INTO privacy_replies(case_id,author,body,created) VALUES(?,?,?,UTC_TIMESTAMP())',[$id,$uid,field('body',8000)]);
        addAlerts($recipient,'privacy',$op==='privacy_open'?'New privacy request':'Privacy case updated','/?p=privacy_case&id='.$id);
        return $id;
    });
    register_shutdown_function('dispatchAfterResponse',0);
    notice('Your case has been updated.'); jump('privacy_case',$id);
}

function privacyCasesPage(array $u,bool $queue=false): void {
    if ($queue) allow((bool)$u['platform']);
    intro('Privacy and support',$queue?'Grievance case queue':'Grievances and privacy requests','Contact the designated grievance officer and track the conversation.');
    if (!$queue) {
        echo '<p><a href="/?p=privacy">Read the privacy notice</a> · <a href="mailto:'.h(GRIEVANCE_EMAIL).'">Email the grievance officer</a></p>';
        drawer('Open a private case'); form('privacy_open');
        selectBox('Request type','category',choices(PRIVACY_CATEGORIES)); input('Subject','subject');
        area('What would you like help with?','body'); endform('Submit case'); echo '</details>';
    }
    [$cases,$page]=$queue?queryPage('SELECT *',' FROM privacy_cases'," ORDER BY status='Resolved',id DESC",[])
        :queryPage('SELECT *',' FROM privacy_cases WHERE requester=?',' ORDER BY id DESC',[$u['id']]);
    panel($queue?'Cases across workspaces':'Your cases');
    if (!$cases) emptyBox('There are no cases to display.');
    foreach ($cases as $case) echo '<a class="goalrow" href="/?p=privacy_case&amp;id='.(int)$case['id'].'"><strong>'.h($case['subject']).'</strong><small>#'.(int)$case['id'].' · '.h($case['category'].' · '.$case['status']).'</small></a>';
    webPagination($page,label:'Cases'); echo '</section>';
}

function grievancePhone(): string {
    $configPath=dirname(__DIR__).'/config.php';
    $config=is_readable($configPath)?require $configPath:[];
    $phone=$config['grievance_phone']??'';
    return is_string($phone) && preg_match('/^\+91[6-9]\d{9}$/D',$phone)?$phone:'';
}

function privacyCasePage(array $u,int $id): void {
    $case=privacyCase($u,$id);
    intro('Private case #'.$id,$case['subject'],$case['category'].' · '.$case['status']);
    echo '<p><a href="/?p='.($u['platform']?'privacy_queue':'privacy_cases').'">Back to cases</a></p>';
    if ($u['platform']) echo '<p>Requester '.h($case['name'].' · '.$case['email']).'</p>';
    $phone=grievancePhone();
    if ($phone && $case['phone_shared']) echo '<p>Grievance officer direct line <a href="tel:'.h($phone).'">'.h($phone).'</a></p>';
    panel('Conversation');
    [$replies,$page]=queryPage('SELECT r.*,u.name,u.email,u.platform',' FROM privacy_replies r JOIN users u ON u.id=r.author WHERE r.case_id=?',' ORDER BY r.id DESC',[$id]);
    foreach (array_reverse($replies) as $reply) echo '<article><strong>'.h(isPlatformAdmin($reply)?'Grievance officer':$reply['name']).'</strong><small>'.h(indiaTime($reply['created'])).' IST</small><p>'.nl2br(h($reply['body'])).'</p></article>';
    webPagination($page,label:'Case replies');
    form('privacy_reply',['case'=>$id]);
    if ($u['platform']) {
        selectBox('Case status','status',choices(PRIVACY_STATUSES),$case['status']);
        if ($phone) echo '<label class="check"><input type="checkbox" name="share_phone" value="1"'.($case['phone_shared']?' checked':'').'>Share the grievance officer’s number in this case</label>';
    }
    area('Reply','body'); endform('Send reply'); echo '</section>';
}

function operationsPage(array $u): void {
    allow((bool)$u['platform']);
    intro('Platform administration','Operations','Monitor scheduled accounting connections, notification delivery and pricing discrepancies.');
    echo '<p><a href="/?p=privacy_queue">Grievance case queue</a> · <a href="/?p=platform">Workspace licenses</a></p>';
    panel('Incidents');
    [$incidents,$page]=queryPage('SELECT *',' FROM operational_incidents',' ORDER BY resolved IS NOT NULL,last_seen DESC,fingerprint',[]);
    if (!$incidents) emptyBox('No incidents recorded.');
    foreach ($incidents as $incident) {
        echo '<article><strong>'.h($incident['component']).'</strong><small>'.h(($incident['resolved']?'Resolved':'Open').' · '.indiaTime($incident['last_seen']).' IST · '.$incident['occurrences'].' occurrences').'</small>';
        if (!$incident['resolved']) { form('resolve_incident',['fingerprint'=>$incident['fingerprint']]); endform('Resolve'); }
        echo '</article>';
    }
    webPagination($page,label:'Incidents'); echo '</section>';
}
