<?php
declare(strict_types=1);

const ALERT_CATEGORIES = [
    'chat'=>'Chat', 'work'=>'Tasks & objectives', 'meetings'=>'Meetings',
    'collections'=>'Outstanding bills', 'quotations'=>'Quotations', 'privacy'=>'Privacy & grievances',
    'operations'=>'Platform operations', 'updates'=>'Android releases',
];

function addAlerts(array $ids,string $category,string $kind,string $destination,string $detail=''): void {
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

function platformRecipients(): array {
    return array_column(rows('SELECT id FROM users WHERE platform=1 AND enabled=1 ORDER BY id'),'id');
}

function operationalIncident(string $component,string $identity): void {
    $fingerprint=hash('sha256',$component.'|'.$identity);
    txn(function() use($fingerprint,$component) {
        query('INSERT INTO operational_incidents(fingerprint,component,first_seen,last_seen) VALUES(?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_seen=VALUES(last_seen),occurrences=occurrences+1,resolved=NULL',[$fingerprint,$component]);
        $changed=query('UPDATE operational_incidents SET last_notified=UTC_TIMESTAMP() WHERE fingerprint=? AND (last_notified IS NULL OR last_notified<UTC_TIMESTAMP()-INTERVAL 1 HOUR)',[$fingerprint])->rowCount();
        if ($changed) addAlerts(platformRecipients(),'operations','Service needs attention','/?p=operations',$component);
    });
}
