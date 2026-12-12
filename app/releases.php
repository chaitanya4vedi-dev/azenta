<?php
declare(strict_types=1);

function androidDownloadResponse(): never {
    $version=filter_var($_GET['v']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $directory=dirname(__DIR__).'/public/android';
    $path=$directory.'/azenta-'.$version.'.apk';
    $release=is_readable($directory.'/release.json')?json_decode(file_get_contents($directory.'/release.json'),true):null;
    $stream=$version && in_array($release['delivery']??null,['direct','review'],true)
        && $version===($release['versionCode']??null) && is_readable($path)?fopen($path,'rb'):false;
    if (!$stream) { http_response_code(404); exit; }
    session_write_close();
    ob_end_clean();
    ini_set('zlib.output_compression','0');
    $size=fstat($stream)['size'];
    $start=0; $end=$size-1;
    $etag='"'.($release['sha256']??('azenta-'.$version)).'"';
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="azenta-'.$version.'.apk"');
    header('Cache-Control: no-store, no-transform');
    header('Accept-Ranges: bytes');
    header('ETag: '.$etag);
    $range=$_SERVER['HTTP_RANGE']??'';
    if ($range!=='' && ($_SERVER['HTTP_IF_RANGE']??$etag)===$etag) {
        if (!preg_match('/^bytes=(\d{1,12})-(\d{0,12})$/D',$range,$matches)
            || (int)$matches[1]>=$size || ($matches[2]!=='' && (int)$matches[2]<(int)$matches[1])) {
            header('Content-Range: bytes */'.$size);
            http_response_code(416);
            fclose($stream);
            exit;
        }
        $start=(int)$matches[1];
        if ($matches[2]!=='') $end=min($end,(int)$matches[2]);
        http_response_code(206);
        header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);
    }
    $length=$end-$start+1;
    header('Content-Length: '.$length);
    if ($_SERVER['REQUEST_METHOD']!=='HEAD') {
        fseek($stream,$start);
        stream_copy_to_stream($stream,fopen('php://output','wb'),$length);
    }
    fclose($stream);
    exit;
}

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
        query("UPDATE alerts SET read_at=UTC_TIMESTAMP() WHERE category='updates' AND kind='Azenta update available'
            AND read_at IS NULL AND destination LIKE '/?p=app_update&id=%'
            AND CAST(SUBSTRING_INDEX(destination,'=',-1) AS UNSIGNED)<?",[$version]);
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
    remindWorkspaceLicenses();
    foreach (['remindTallySync','remindCollectionFollowups'] as $reminder) {
        try { $reminder(); } catch (Throwable $error) { error_log('Azenta scheduled '.$reminder.' failed ('.get_class($error).').'); }
    }
    register_shutdown_function('dispatchAfterResponse',0);
    register_shutdown_function(static function(): void {
        try { backfillTallyInvoiceCopies(); }
        catch (Throwable $error) { error_log('Azenta scheduled invoice PDFs failed ('.get_class($error).').'); }
    });
    echo json_encode(['version'=>$version],JSON_THROW_ON_ERROR);
    exit;
}
