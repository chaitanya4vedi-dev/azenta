<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','notifications','business','companies','imports','connectors','push'] as $module) require dirname(__DIR__).'/app/'.$module.'.php';
$configPath=dirname(__DIR__).'/config.php';
$config=is_readable($configPath)?require $configPath:[];
$failed=false;
$workspaces=$config['accounting_companies']??[];
foreach ($config['accounting']??[] as $org=>$connections) $workspaces[$org][0]??=$connections;
foreach ($workspaces as $org=>$companies) {
    foreach ($companies as $company=>$connections) syncCompanyAccounting((int)$org,(int)$company,$connections,$failed);
}
dispatchPendingPush();
exit($failed?1:0);

function syncCompanyAccounting(int $org,int $company,array $connections,bool &$failed): void {
    if (!one('SELECT id FROM organizations WHERE id=? AND expires>=DATE(UTC_TIMESTAMP() + INTERVAL 330 MINUTE)',[$org])) return;
    foreach ($connections as $source=>$settings) {
        if ($source==='tally' && empty($settings['url'])) continue;
        $key=hash('sha256','accounting:'.$org.':'.$company.':'.$source);
        if ((int)query('SELECT GET_LOCK(?,0)',[$key])->fetchColumn()!==1) continue;
        try {
            $count=runBusinessConnector($org,$source,$settings,$company);
            query('UPDATE operational_incidents SET resolved=UTC_TIMESTAMP() WHERE fingerprint=? AND resolved IS NULL',[hash('sha256','Accounting sync · '.$source.'|'.$org.':'.$company)]);
            echo 'Workspace '.$org.' company '.$company.' '.$source.' synchronized '.$count." records\n";
        } catch (Throwable $error) {
            $failed=true;
            operationalIncident('Accounting sync · '.$source,$org.':'.$company);
            error_log('Azenta '.$source.' sync failed for workspace '.(int)$org.' ('.get_class($error).').');
        } finally { query('SELECT RELEASE_LOCK(?)',[$key]); }
    }
}
