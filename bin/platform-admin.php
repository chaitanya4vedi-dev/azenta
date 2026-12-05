<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || count($argv)!==2 || !ctype_digit($argv[1])) exit("Usage: php bin/platform-admin.php VERIFIED_USER_ID\n");
require dirname(__DIR__).'/app/core.php';
$u=one('SELECT id FROM users WHERE id=? AND enabled=1',[$argv[1]]);
if (!$u) exit("No active user with that ID.\n");
query('UPDATE users SET platform=1 WHERE id=?',[$u['id']]); echo "Platform administrator enabled.\n";

