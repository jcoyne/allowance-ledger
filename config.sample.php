<?php
// Copy this file to config.php and fill it in. config.php is ignored by git.
return [
    // Paydays and "today" use this time zone.
    'timezone' => 'America/Los_Angeles',

    // Who can sign in. Usernames are lowercase; make each hash with: php make-password.php
    'users' => [
        'jcoyne'   => 'PASTE_HASH_HERE',
        'mjlennon' => 'PASTE_HASH_HERE',
    ],

    // SQLite needs no setup: the file is created on first use and blocked from the web.
    'db' => [
        'driver' => 'sqlite',
        'path'   => __DIR__ . '/data/ledger.sqlite',
    ],

    // Or use a DreamHost MySQL database (Panel → MySQL Databases):
    // 'db' => [
    //     'driver' => 'mysql',
    //     'host'   => 'mysql.example.com',
    //     'name'   => 'allowance',
    //     'user'   => 'allowance_user',
    //     'pass'   => 'secret',
    // ],
];
