<?php
declare(strict_types=1);
$public = dirname(__DIR__).'/azenta/current/public';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$types = [
    '/mark.svg' => 'image/svg+xml',
    '/workspace.css' => 'text/css; charset=utf-8',
    '/live.js' => 'text/javascript; charset=utf-8',
    '/fonts/Manrope.ttf' => 'font/ttf',
    '/android/release.json' => 'application/json',
];
if (is_string($path) && preg_match('~^/android/azenta-[1-9][0-9]*\.apk$~D', $path)) {
    $types[$path] = 'application/vnd.android.package-archive';
}
if (isset($types[$path])) {
    $file = fopen($public.$path, 'rb');
    if (!$file) { http_response_code(404); exit; }
    header('Content-Type: '.$types[$path]);
    header('Content-Length: '.fstat($file)['size']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: '.($path === '/android/release.json' ? 'no-store' : 'no-cache'));
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') fpassthru($file);
    fclose($file);
    exit;
}
if ($path !== '/' && $path !== '/index.php') { http_response_code(404); exit; }
require $public.'/index.php';
