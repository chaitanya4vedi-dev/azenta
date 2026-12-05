<?php
// Copy outside the public document root as shared/config.php.
return [
    'dsn' => 'mysql:host=localhost;dbname=YOUR_DATABASE;charset=utf8mb4',
    'user' => 'YOUR_DATABASE_USER',
    'password' => 'YOUR_DATABASE_PASSWORD',
    'storage' => __DIR__.'/documents',
    // Optional Pusher Channels settings. The shared host only makes outgoing HTTPS requests.
    'realtime' => ['app_id'=>'', 'key'=>'', 'secret'=>'', 'cluster'=>''],
    // Private service account with Firebase Cloud Messaging send permission.
    'firebase_service_account' => __DIR__.'/firebase-service-account.json',
    'conference' => ['url'=>'', 'key'=>'', 'secret'=>''],
];

