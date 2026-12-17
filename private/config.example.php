<?php
// sysmgr configuration — lives at /var/www/sysmgr/config.php (outside the web root).
// The Setup page rewrites this file when you change login settings, so keep it a plain array.
return [
    'debug' => false,

    // Login. Password is a bcrypt hash — set it from the Setup page (or: php -r 'echo password_hash("x", PASSWORD_DEFAULT);').
    'auth' => [
        'enabled'       => false,
        'user'          => 'admin',
        'password_hash' => '',
    ],

    // Lets cron fetch report.php?token=... without a session. install.sh generates one.
    'report_token' => 'CHANGE-ME-REPORT-TOKEN',

    // Extra links in the nav bar.
    'links' => [
        // 'Backup' => 'http://10.10.10.10:8200',
    ],

    'paths' => [
        'omreport' => '/opt/dell/srvadmin/bin/omreport',   // Dell OpenManage, shown on Info if present
    ],

    // Accounts created from the Users page.
    'users' => [
        'shell'         => '/usr/sbin/nologin',
        'primary_group' => 'users',
        'groups'        => ['zfs', 'sambashare'],
    ],

    'samba' => [
        'snapshot_format' => 'zfs-auto-snap_daily-%Y-%m-%d-%H%M',  // shadow_copy2 format for "Previous Versions"
        'global_extra'    => [],                                   // extra lines appended to [global]
    ],

    'mount_root' => '/mnt',   // Mounts page may only mount under here
    'helper'     => '/usr/local/sbin/sysmgr-helper',
];
