<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','notifications','business','imports','connectors','push'] as $module) require dirname(__DIR__).'/app/'.$module.'.php';
$configPath=dirname(__DIR__).'/config.php';
$config=is_readable($configPath)?require $configPath:[];
$failed=false;
foreach ($config['accounting']??[] as $org=>$connections) {
    if (!one('SELECT id FROM organizations WHERE id=? AND expires>=UTC_DATE()',[(int)$org])) continue;
    foreach ($connections as $source=>$settings) {
        if ($source==='tally' && empty($settings['url'])) continue;
        $key=hash('sha256','accounting:'.$org.':'.$source);
        if ((int)query('SELECT GET_LOCK(?,0)',[$key])->fetchColumn()!==1) continue;
        try {
            $count=runBusinessConnector((int)$org,$source,$settings);
            query('UPDATE operational_incidents SET resolved=UTC_TIMESTAMP() WHERE fingerprint=? AND resolved IS NULL',[hash('sha256','Accounting sync · '.$source.'|'.$org)]);
            echo 'Workspace '.(int)$org.' '.$source.' synchronized '.$count." records\n";
        } catch (Throwable $error) {
            $failed=true;
            operationalIncident('Accounting sync · '.$source,(string)$org);
            error_log('Azenta '.$source.' sync failed for workspace '.(int)$org.' ('.get_class($error).').');
        } finally { query('SELECT RELEASE_LOCK(?)',[$key]); }
    }
}
dispatchPendingPush();
exit($failed?1:0);
