<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','notifications','business','companies','push'] as $module) require dirname(__DIR__).'/app/'.$module.'.php';
if (!in_array('--release-only',$argv,true)) {
    query('DELETE FROM accounting_ingress WHERE received<UTC_TIMESTAMP()-INTERVAL 1 DAY');
    foreach (glob(folder().'/import-*')?:[] as $path) {
        if (preg_match('/^import-[a-f0-9]{48}$/D',basename($path)) && filemtime($path)<time()-7200) @unlink($path);
    }
    $bills=rows("SELECT j.id,j.org FROM business_jobs j WHERE j.kind='bill' AND j.balance>0 AND
        ((j.promised<=UTC_TIMESTAMP() AND NOT EXISTS(SELECT 1 FROM business_reminders r WHERE r.job=j.id AND r.reminder='Promise due' AND r.target=j.promised))
        OR (j.due<DATE(UTC_TIMESTAMP()+INTERVAL 330 MINUTE) AND NOT EXISTS(SELECT 1 FROM business_reminders r WHERE r.job=j.id AND r.reminder='Invoice overdue' AND r.target=CONCAT(j.due,' 23:59:59'))))
        ORDER BY j.id LIMIT 500");
    foreach ($bills as $candidate) {
        txn(function() use($candidate) {
            one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$candidate['org']]);
            $job=one('SELECT * FROM business_jobs WHERE id=? FOR UPDATE',[$candidate['id']]);
            if (!$job || !$job['balance']) return;
            $targets=['Promise due'=>$job['promised'],'Invoice overdue'=>$job['due']?$job['due'].' 23:59:59':null];
            foreach ($targets as $event=>$target) {
                if (!$target || ($event==='Invoice overdue'?$job['due']>=indiaToday():$target>gmdate('Y-m-d H:i:s'))) continue;
                $added=query('INSERT IGNORE INTO business_reminders(job,reminder,target) VALUES(?,?,?)',[$job['id'],$event,$target])->rowCount();
                if ($added) businessEvent($job,null,$event,'Scheduled reminder',$event==='Promise due'?$target:null);
            }
        });
    }
}

$manifest=dirname(__DIR__).'/public/android/release.json';
if (is_readable($manifest)) {
    $release=json_decode(file_get_contents($manifest),true);
    $version=$release['versionCode']??null;
    $delivery=$release['delivery']??'';
    if (is_int($version) && $version>0 && in_array($delivery,['direct','review'],true) && is_readable(dirname(__DIR__).'/public/android/azenta-'.$version.'.apk')) {
        txn(function() use($version,$delivery) {
            if (!query('INSERT IGNORE INTO android_release_announcements(version,published) VALUES(?,UTC_TIMESTAMP())',[$version])->rowCount()) return;
            $users=array_column(rows('SELECT id FROM users WHERE enabled=1 ORDER BY id'),'id');
            $detail='Version 1.'.$version.($delivery==='direct'?' is ready to install.':' is available from the Azenta website.');
            addAlerts($users,'updates','Azenta update available','/?p=app_update&id='.$version,$detail);
        });
    }
}
dispatchPendingPush();
