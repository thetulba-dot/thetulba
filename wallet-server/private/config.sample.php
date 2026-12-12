<?php
/**
 * Copy this file to config.php and edit it. NEVER put config.php, certs/ or storage/ inside the web root.
 * Relative paths are relative to this `private` folder.
 */
return [
    // Where the `public` folder is reachable from the internet (no trailing slash). Must be https for Apple/Google.
    'public_url'  => 'https://www.sdentalcenter.com/wallet',

    'clinic_name'  => 'S Dental Center',
    'clinic_phone' => '01201212190',
    'timezone'     => 'Africa/Cairo',

    // Long random strings (32+ chars). admin_key = the password for the admin page.
    // app_secret derives the Apple per-pass tokens; changing it later stops installed passes from updating.
    'admin_key'  => 'CHANGE-ME-admin-key-32-random-characters-or-more',
    'app_secret' => 'CHANGE-ME-app-secret-32-random-characters-or-more',

    'db' => [
        'driver' => 'sqlite',            // or 'mysql'
        'path'   => 'storage/wallet.sqlite',
        // for mysql: 'dsn' => 'mysql:host=localhost;dbname=...;charset=utf8mb4', 'user' => '...', 'pass' => '...',
    ],

    'install' => [
        'ttl_days'      => 14,           // install link lifetime
        'max_downloads' => 10,           // and it also closes after the first device registers
    ],

    // Default loyalty program (editable later from the admin page)
    'program' => [
        'stampsPerVisit' => 1,
        'rewardAt'       => 10,
        'rewardText'     => 'خصم على زيارتك القادمة',
        'cooldownHours'  => 12,
        // one-time gift that staff grant when a patient finishes treatment (separate from stamps)
        'completionRewardText' => 'جلسة تنظيف مجانية',
    ],

    'apple' => [
        'enabled'       => false,
        'team_id'       => '',                          // Apple Developer Team ID
        'pass_type_id'  => 'pass.com.example.clinic',   // Pass Type ID you created
        // Made from the admin page (Settings -> Apple certificate), no Mac needed. Keep these three paths as they are.
        'cert_pem_path' => 'certs/pass-cert.pem',
        'key_pem_path'  => 'certs/pass-key.pem',
        'wwdr_path'     => 'certs/wwdr.pem',
        // alternative (if you already have a .p12 from a Mac): remove cert_pem_path above and set
        // 'p12_path' => 'certs/pass.p12', 'p12_password' => '...',
        'apns_host'     => 'api.push.apple.com',
    ],

    'google' => [
        'enabled'              => false,
        'issuer_id'            => '',                              // from Google Pay & Wallet Console
        'service_account_json' => 'certs/google-service-account.json',
        'class_suffix'         => 'patient_card_v1',
        'verify_callbacks'     => true,
    ],
];
