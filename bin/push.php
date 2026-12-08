<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/app/core.php';
require dirname(__DIR__).'/app/notifications.php';
require dirname(__DIR__).'/app/push.php';
dispatchPendingPush();
