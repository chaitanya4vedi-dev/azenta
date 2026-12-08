<?php
declare(strict_types=1);

function announceAndroidRelease(): ?int {
    $public=dirname(__DIR__).'/public/android';
    $manifest=$public.'/release.json';
    if (!is_readable($manifest)) return null;
    $release=json_decode(file_get_contents($manifest),true);
    $version=$release['versionCode']??null;
    $delivery=$release['delivery']??'';
    if (!is_int($version) || $version<1 || !in_array($delivery,['direct','review'],true)
        || !is_readable($public.'/azenta-'.$version.'.apk')) return null;
    txn(function() use($version,$delivery) {
        if (!query('INSERT IGNORE INTO android_release_announcements(version,published) VALUES(?,UTC_TIMESTAMP())',[$version])->rowCount()) return;
        $users=array_column(rows('SELECT id FROM users WHERE enabled=1 ORDER BY id'),'id');
        $detail='Version 1.'.$version.($delivery==='direct'?' is ready to install.':' is available from the Azenta website.');
        addAlerts($users,'updates','Azenta update available','/?p=app_update&id='.$version,$detail);
    });
    return $version;
}

function androidReleaseDispatch(): never {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD']!=='POST') {
        http_response_code(405);
        header('Allow: POST');
        echo '{"error":"Use POST."}';
        exit;
    }
    $key=$_SERVER['HTTP_X_AZENTA_RELEASE_KEY']??'';
    $path=dirname(__DIR__).'/azenta-release-dispatch.hash';
    if (!preg_match('/^[0-9a-f]{64}$/D',$key) || !is_readable($path)
        || !hash_equals(trim(file_get_contents($path)),hash('sha256',$key))) {
        http_response_code(401);
        echo '{"error":"Invalid release authentication."}';
        exit;
    }
    session_write_close();
    $version=announceAndroidRelease();
    remindUpcomingMeetings();
    register_shutdown_function('dispatchAfterResponse',0);
    echo json_encode(['version'=>$version],JSON_THROW_ON_ERROR);
    exit;
}
