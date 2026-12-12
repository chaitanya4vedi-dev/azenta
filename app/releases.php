<?php
declare(strict_types=1);

function androidReleaseManifest(): array {
    $manifest=dirname(__DIR__).'/public/android/release.json';
    $release=is_readable($manifest)?json_decode(file_get_contents($manifest),true):null;
    return is_array($release)?$release:[];
}

function announceAndroidRelease(): ?int {
    $release=androidReleaseManifest();
    $version=$release['versionCode']??null;
    if (($release['delivery']??null)!=='play' || !is_int($version) || $version<1) return null;
    txn(function() use($version) {
        if (!query('INSERT IGNORE INTO android_release_announcements(version,published) VALUES(?,UTC_TIMESTAMP())',[$version])->rowCount()) return;
        query("UPDATE alerts SET read_at=UTC_TIMESTAMP() WHERE category='updates' AND kind='Azenta update available'
            AND read_at IS NULL AND destination LIKE '/?p=app_update&id=%'
            AND CAST(SUBSTRING_INDEX(destination,'=',-1) AS UNSIGNED)<?",[$version]);
        $users=array_column(rows('SELECT id FROM users WHERE enabled=1 ORDER BY id'),'id');
        $detail='Version 1.'.$version.' is available on Google Play.';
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
    remindWorkspaceLicenses();
    foreach (['remindTallySync','remindCollectionFollowups'] as $reminder) {
        try { $reminder(); } catch (Throwable $error) { error_log('Azenta scheduled '.$reminder.' failed ('.get_class($error).').'); }
    }
    register_shutdown_function('dispatchAfterResponse',0);
    echo json_encode(['version'=>$version],JSON_THROW_ON_ERROR);
    exit;
}
