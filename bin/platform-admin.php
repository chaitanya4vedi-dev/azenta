<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/app/core.php';
if (count($argv)===2 && $argv[1]==='--status') {
    $active=one('SELECT id FROM users WHERE BINARY email=? AND enabled=1 AND platform=1',[PLATFORM_ADMIN_EMAIL]);
    echo $active?"Designated platform super admin is active.\n":"Designated platform super admin is pending activation.\n";
    exit;
}
if (count($argv)!==2 || !ctype_digit($argv[1])) {
    fwrite(STDERR,"Usage: php bin/platform-admin.php VERIFIED_USER_ID\n"); exit(1);
}
txn(function() use($argv) {
    $u=one('SELECT id FROM users WHERE id=? AND BINARY email=? AND enabled=1 FOR UPDATE',[$argv[1],PLATFORM_ADMIN_EMAIL]);
    if (!$u) throw new RuntimeException('The ID must belong to the active, verified platform account.');
    query('UPDATE users SET platform=(id=?) WHERE platform<>0 OR id=?',[$u['id'],$u['id']]);
});
echo "Platform super admin enabled.\n";

