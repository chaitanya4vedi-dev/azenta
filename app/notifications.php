<?php
declare(strict_types=1);

const ALERT_CATEGORIES = [
    'chat'=>'Chat', 'work'=>'Tasks & objectives', 'meetings'=>'Meetings',
    'collections'=>'Outstanding bills', 'quotations'=>'Quotations', 'privacy'=>'Privacy & grievances',
    'operations'=>'Platform operations', 'updates'=>'Android releases', 'licenses'=>'Workspace licenses',
    'team'=>'Team membership', 'accounting'=>'Accounting imports',
];

function workspaceAlertRecipients(int $org): array {
    return array_column(rows('SELECT id FROM users WHERE org=? AND enabled=1',[$org]),'id');
}

function notifyAccountingBatch(int $org,int $company,string $companyName,array $changes): void {
    $labels=['company'=>'company profile','customer'=>'customer','vendor'=>'supplier','contact'=>'contact','product'=>'product','bill'=>'invoice'];
    $parts=[];
    foreach ($labels as $kind=>$label) {
        if (!empty($changes[$kind])) $parts[]=$changes[$kind].' '.$label.($changes[$kind]===1?'':'s');
    }
    if (!$parts) return;
    $visible=array_column(rows('SELECT id FROM users WHERE org=? AND enabled=1 AND (staff_company IS NULL OR staff_company=?)',[$org,$company]),'id');
    addAlerts($visible,'accounting','Accounting data updated','/?p=catalog&company='.$company,$companyName.' · '.implode(', ',$parts));
    addAlerts(array_diff(workspaceAlertRecipients($org),$visible),'accounting','Accounting data updated','/?p=activity','An accounting batch finished in your workspace.');
}

function tallySyncSummary(int $org,int $company): array {
    $last=one("SELECT created,row_count,TIMESTAMPDIFF(MINUTE,created,UTC_TIMESTAMP()) AS age_minutes FROM business_imports
        WHERE org=? AND company=? AND source='tally' AND author IS NULL AND (tally_mode IS NULL OR tally_mode='outstanding') ORDER BY id DESC LIMIT 1",[$org,$company]);
    $count=(int)one("SELECT COUNT(*) AS total FROM business_imports WHERE org=? AND company=? AND source='tally' AND author IS NULL
        AND (tally_mode IS NULL OR tally_mode='outstanding') AND created>=UTC_TIMESTAMP()-INTERVAL 1 DAY",[$org,$company])['total'];
    $snapshot=one("SELECT created FROM business_imports WHERE org=? AND company=? AND source='tally'
        AND tally_mode='outstanding' ORDER BY id DESC LIMIT 1",[$org,$company]);
    $label=!$last?'No Tally connector batch recorded':((int)$last['age_minutes']>60?'No accepted batch in the past hour':'Recent Tally batch accepted');
    return ['label'=>$label,'detail'=>$last?'Last accepted: '.indiaTime($last['created']).' IST · '.number_format((int)$last['row_count']).' rows processed.':'No accepted regular Tally batch is available in the import history.',
        'batches'=>$count,'outstanding_at'=>$snapshot['created']??null];
}

function remindTallySync(): void {
    // One status notification per company/admin per 24 hours, only for managed workstation connections.
    $companies=rows("SELECT c.org,c.company,c.name FROM business_companies c JOIN organizations o ON o.id=c.org
        WHERE c.tally_key_hash IS NOT NULL AND o.expires>=DATE(UTC_TIMESTAMP()+INTERVAL 330 MINUTE)");
    foreach ($companies as $company) txn(function() use($company) {
        $org=(int)$company['org']; $id=(int)$company['company'];
        one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$org]);
        $active=one('SELECT tally_key_hash FROM business_companies WHERE org=? AND company=?',[$org,$id]);
        if (empty($active['tally_key_hash'])) return;
        $destination='/?p=imports&company='.$id;
        $admins=array_column(rows("SELECT u.id FROM users u WHERE u.org=? AND u.enabled=1 AND u.role='Admin' AND (u.staff_company IS NULL OR u.staff_company=?)
            AND NOT EXISTS(SELECT 1 FROM alerts a WHERE a.user_id=u.id AND a.category='accounting' AND a.kind='Tally sync status'
                AND a.destination=? AND a.created>=UTC_TIMESTAMP()-INTERVAL 1 DAY)",[$org,$id,$destination]),'id');
        if (!$admins) return;
        $status=tallySyncSummary($org,$id);
        addAlerts($admins,'accounting','Tally sync status',$destination,$company['name'].' · '.$status['label'].' · '.$status['batches'].' batches in 24h.');
    });
}

function licenseDaysRemaining(string $expires): int {
    return (int)(new DateTimeImmutable(indiaToday()))->diff(new DateTimeImmutable($expires))->format('%r%a');
}

function licenseStatus(int $days): string {
    return match (true) {
        $days<0=>'Expired',
        $days===0=>'Expires today',
        $days===1=>'1 day remaining',
        default=>$days.' days remaining',
    };
}

function remindWorkspaceLicenses(): void {
    $today=indiaToday();
    $checkpoints=[30,14,7,3,1,0,-1];
    $dates=array_map(fn($days)=>(new DateTimeImmutable($today))->modify(sprintf('%+d days',$days))->format('Y-m-d'),$checkpoints);
    $marks=implode(',',array_fill(0,count($dates),'?'));
    $candidates=rows("SELECT o.id FROM organizations o WHERE o.owner_id IS NOT NULL AND o.expires IN ($marks)
        AND NOT EXISTS(SELECT 1 FROM workspace_license_reminders r WHERE r.org=o.id AND r.expires=o.expires
            AND r.days_remaining=DATEDIFF(o.expires,?)) ORDER BY o.expires,o.id",[...$dates,$today]);
    $platform=platformRecipients();
    foreach ($candidates as $candidate) txn(function() use($candidate,$today,$checkpoints,$platform) {
        $workspace=one('SELECT id,name,plan,expires FROM organizations WHERE id=? FOR UPDATE',[$candidate['id']]);
        if (!$workspace) return;
        $days=(int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($workspace['expires']))->format('%r%a');
        if (!in_array($days,$checkpoints,true)) return;
        $reserved=query('INSERT IGNORE INTO workspace_license_reminders(org,expires,days_remaining) VALUES(?,?,?)',
            [$workspace['id'],$workspace['expires'],$days])->rowCount();
        if (!$reserved) return;
        $admins=array_column(rows("SELECT id FROM users WHERE org=? AND role='Admin' AND enabled=1",[$workspace['id']]),'id');
        $detail=$workspace['name'].' · '.$workspace['plan'].' · '.licenseStatus($days).' · Valid through '.indiaDate($workspace['expires']);
        $title=$days<0?'Workspace license expired':'Workspace license reminder';
        addAlerts(array_diff($admins,$platform),'licenses',$title,'/?p=account',$detail);
        addAlerts($platform,'licenses',$title,'/?p=platform&id='.$workspace['id'].'#license-'.$workspace['id'],$detail);
    });
}

function addAlerts(array $ids,string $category,string $kind,string $destination,string $detail=''): void {
    $detail=preg_match('/^.{0,200}/us',$detail,$match)?$match[0]:'';
    foreach (array_chunk(array_unique($ids),200) as $batch) {
        $params=[];
        foreach ($batch as $id) array_push($params,$id,$kind,$category,$destination,$detail);
        $values=implode(',',array_fill(0,count($batch),'(?,?,?,?,?,UTC_TIMESTAMP())'));
        query("INSERT INTO alerts(user_id,kind,category,destination,detail,created) VALUES $values",$params);
    }
}

function activityScope(): array {
    $unread=($_GET['unread']??'')==='1';
    $category=(string)($_GET['category']??'');
    $category=array_key_exists($category,ALERT_CATEGORIES)?$category:'';
    return [$unread,$category,($unread?' AND read_at IS NULL':'').($category!==''?' AND category=?':'')];
}

function notificationPage(array $u): void {
    intro('Account','Notification settings','Choose which categories can send Android notifications. Your in-app Activity keeps a record of each update.');
    $settings=array_column(rows('SELECT category,device_enabled FROM notification_preferences WHERE user_id=?',[$u['id']]),'device_enabled','category');
    panel('Android notifications'); form('notification_settings');
    foreach (ALERT_CATEGORIES as $key=>$label) {
        echo '<label class="check"><input type="checkbox" name="categories[]" value="'.h($key).'"'.(($settings[$key]??true)?' checked':'').'>'.h($label).'</label>';
    }
    endform('Save notification settings'); echo '</section>';
    panel('Test phone delivery');
    $devices=rows('SELECT last_push_at,last_push_code,app_version,seen_at,release_channel,last_release_post_at FROM devices WHERE user_id=? ORDER BY last_push_at DESC',[$u['id']]);
    if (!$devices) emptyBox('No Android device is registered for this account. Open the Android app and allow its notifications.');
    else echo '<p>'.count($devices).' registered Android '.(count($devices)===1?'device':'devices').'.</p>';
    $configured=pushCredential()!==null;
    if (!$configured) emptyBox('The server push relay is unavailable. Contact your Azenta administrator.');
    if ($devices && $configured) {
        if ($devices[0]['last_push_at']) echo '<p>Last accepted by Firebase '.h(indiaTime($devices[0]['last_push_at'])).' IST. Check the Android notification tray to confirm receipt.</p>';
        $retry=count(array_filter($devices,fn($device)=>$device['last_push_code']!==null && (int)$device['last_push_code']!==200));
        if ($retry) echo '<p class="business-warning">Push delivery is awaiting retry for '.($retry===1?'1 device':$retry.' devices').'.</p>';
        echo '<div class="delivery-actions">';
        foreach (['updates'=>'Send Android release test','chat'=>'Send chat channel test','meetings'=>'Send meeting channel test','accounting'=>'Send Tally accounting channel test'] as $category=>$label) {
            if (!(bool)($settings[$category]??true)) {
                echo '<p>Enable '.h(ALERT_CATEGORIES[$category]).' notifications and save your settings to test this channel.</p>';
                continue;
            }
            form('notification_test',['category'=>$category]); endform($label);
        }
        echo '</div>';
    }
    if ($devices) {
        echo '<h3>Device check-ins</h3><ul class="delivery-devices">';
        foreach ($devices as $device) {
            $channel=$device['release_channel']===null?'Awaiting device report':((int)$device['release_channel']?'Enabled':'Blocked on device');
            echo '<li><dl><div><dt>Android build</dt><dd>'.h($device['app_version']?(string)$device['app_version']:'Unknown').'</dd></div>'.
                '<div><dt>Release channel</dt><dd>'.h($channel).'</dd></div>'.
                '<div><dt>Last check-in (IST)</dt><dd>'.h($device['seen_at']?indiaTime($device['seen_at']):'—').'</dd></div>'.
                '<div><dt>Release alert posted (IST)</dt><dd>'.h($device['last_release_post_at']?indiaTime($device['last_release_post_at']):'—').'</dd></div></dl></li>';
        }
        echo '</ul>';
    }
    echo '<p>Workspace chat alerts go to other members. Direct chat alerts go to the recipient.</p></section>';
}

function saveNotificationSettings(array $u): never {
    $categories=$_POST['categories']??[];
    if (!is_array($categories) || array_diff($categories,array_keys(ALERT_CATEGORIES))) fail('Invalid notification category.');
    txn(function() use($u,$categories) {
        foreach (ALERT_CATEGORIES as $key=>$label) {
            query('INSERT INTO notification_preferences(user_id,category,device_enabled) VALUES(?,?,?) ON DUPLICATE KEY UPDATE device_enabled=VALUES(device_enabled)',[$u['id'],$key,(int)in_array($key,$categories,true)]);
        }
    });
    notice('Notification settings saved.'); jump('notifications');
}

function sendTestNotification(array $u): never {
    throttle('notification-test-'.$u['id']);
    if (!pushCredential()) fail('The server push relay is unavailable. Contact your Azenta administrator.');
    $user=(int)$u['id'];
    $category=isset($_POST['category'])?choice('category',['chat','updates','meetings','accounting']):'chat';
    txn(function() use($user,$category) {
        one('SELECT id FROM users WHERE id=? FOR UPDATE',[$user]);
        $last=one("SELECT id FROM alerts WHERE user_id=? AND kind='Push delivery test' AND category=? AND created>=UTC_TIMESTAMP()-INTERVAL 1 MINUTE LIMIT 1",[$user,$category]);
        if ($last) fail('Wait a minute before sending another test.');
        if (!one('SELECT token_hash FROM devices WHERE user_id=? LIMIT 1',[$user])) fail('Open your signed-in Android app and enable notifications before sending a test.');
        $allowed=one('SELECT device_enabled FROM notification_preferences WHERE user_id=? AND category=?',[$user,$category]);
        if ($allowed && !(int)$allowed['device_enabled']) fail('Enable '.ALERT_CATEGORIES[$category].' notifications before sending the test.');
        $detail=match($category) {
            'updates'=>'This is a test of the Android releases channel.',
            'meetings'=>'This is a test of the meeting notification channel.',
            'accounting'=>'This is a test of the accounting notification channel, not a Tally data import.',
            default=>'This is a test of the chat notification channel.',
        };
        addAlerts([$user],$category,'Push delivery test','/?p=notifications',$detail);
    });
    register_shutdown_function('dispatchAfterResponse',(int)$u['org'],(int)$u['id']);
    notice('Test queued. Check your Android notification tray.');
    jump('notifications');
}

function businessNotificationPanel(array $u,string $page,int $company): void {
    $category=$page==='quotes'?'quotations':'collections';
    $from=" FROM alerts a JOIN business_jobs j
        ON j.id=CAST(SUBSTRING_INDEX(a.destination,'&id=',-1) AS UNSIGNED)
        AND a.destination=CONCAT('/?p=',j.kind,'&id=',j.id)
        WHERE a.user_id=? AND a.category=? AND j.org=? AND j.company=?";
    $scope=[$u['id'],$category,$u['org'],$company];
    $alerts=rows('SELECT a.kind,a.detail,a.destination,a.created,a.read_at'.$from.' ORDER BY a.id DESC LIMIT 5',$scope);
    $unread=(int)one('SELECT COUNT(*) AS total'.$from.' AND a.read_at IS NULL',$scope)['total'];
    echo '<details class="business-inbox" data-refresh-section="business-inbox"><summary><strong>Notifications</strong> <span class="inbox-indicator">'.($unread?$unread.' unread':'Up to date').'</span></summary>';
    echo '<div class="business-inbox-content">';
    if (!$alerts) echo '<p>No '.h(strtolower(ALERT_CATEGORIES[$category])).' notifications yet.</p>';
    foreach ($alerts as $alert) {
        echo '<a class="business-inbox-row" href="'.h($alert['destination']).'"><strong>'.h($alert['kind']).'</strong><small>'.h(($alert['detail']?$alert['detail'].' · ':'').indiaTime($alert['created']).' IST').'</small></a>';
    }
    echo '<a href="/?p=activity&amp;category='.h($category).'">All workspace notifications</a><a href="/?p=notifications">Notification settings</a></div></details>';
}

function notifyObjectiveActivity(array $u,int $objective,string $kind,int $task=0): void {
    $ids=array_column(rows('SELECT owner FROM objectives WHERE id=? UNION SELECT owner FROM tasks WHERE objective=?',[$objective,$objective]),'owner');
    $members=array_column(rows('SELECT id FROM users WHERE org=? AND enabled=1',[$u['org']]),'id');
    $ids=array_diff(array_intersect($ids,$members),[$u['id']]);
    addAlerts($ids,'work',$kind,$task?'/?p=task_discussion&id='.$task:'/?p=objective&id='.$objective);
    register_shutdown_function('dispatchAfterResponse',(int)$u['org']);
}

function platformRecipients(): array {
    return array_column(rows('SELECT id FROM users WHERE platform=1 AND enabled=1 AND BINARY email=?',[PLATFORM_ADMIN_EMAIL]),'id');
}

function operationalIncident(string $component,string $identity): void {
    $fingerprint=hash('sha256',$component.'|'.$identity);
    txn(function() use($fingerprint,$component) {
        query('INSERT INTO operational_incidents(fingerprint,component,first_seen,last_seen) VALUES(?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_seen=VALUES(last_seen),occurrences=occurrences+1,resolved=NULL',[$fingerprint,$component]);
        $changed=query('UPDATE operational_incidents SET last_notified=UTC_TIMESTAMP() WHERE fingerprint=? AND (last_notified IS NULL OR last_notified<UTC_TIMESTAMP()-INTERVAL 1 HOUR)',[$fingerprint])->rowCount();
        if ($changed) addAlerts(platformRecipients(),'operations','Service needs attention','/?p=operations',$component);
    });
}
