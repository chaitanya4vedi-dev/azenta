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
    // Optional private number, shared only in cases explicitly enabled by the grievance officer.
    'grievance_phone' => '',
    // Private provider settings keyed by Azenta workspace ID. See README for setup.
    // The primary company has ID 0. Additional company IDs are shown under Business > Companies.
    'accounting_companies' => [
        // WORKSPACE_ID => [COMPANY_ID => ['odoo'=>[...], 'zoho'=>[...]]],
    ],
    'accounting' => [
        // 1 => [
        //     'tally' => ['ingress_key'=>getenv('AZENTA_TALLY_INGRESS_KEY')],
        //     'odoo' => ['url'=>'https://odoo.example.org', 'database'=>'your-db', 'company_id'=>1, 'api_key'=>getenv('AZENTA_ODOO_KEY')],
        //     'zoho' => ['url'=>'https://www.zohoapis.in', 'accounts_url'=>'https://accounts.zoho.in', 'organization_id'=>'',
        //         'client_id'=>getenv('AZENTA_ZOHO_CLIENT'), 'client_secret'=>getenv('AZENTA_ZOHO_SECRET'),
        //         'refresh_token'=>getenv('AZENTA_ZOHO_REFRESH'), 'currency'=>'INR', 'contact_people'=>true],
        // ],
    ],
];

