<?php
// One-off: convert the old colon-separated *.conf files into data/*.json.
//   php bin/migrate-legacy.php /var/www/html /var/www/sysmgr/data
declare(strict_types=1);

[$_, $src, $dst] = array_pad($argv, 3, null);
if (!$src || !$dst) { fwrite(STDERR, "usage: migrate-legacy.php <old webroot> <data dir>\n"); exit(2); }
@mkdir($dst, 0750, true);

$lines = fn(string $f) => is_file("$src/$f") ? array_filter(array_map('trim', file("$src/$f")), fn($l) => $l !== '') : [];
$blank = fn(string $v) => $v === 'blank' ? '' : $v;
$write = function (string $name, array $rows) use ($dst) {
    if (file_exists("$dst/$name.json")) { echo "skip $name.json (exists)\n"; return; }
    file_put_contents("$dst/$name.json", json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "wrote $name.json (" . count($rows) . " rows)\n";
};

// name:comment:forceuser:validusers:path:guest:readonly:shadow
$shares = [];
foreach ($lines('shareconfig.conf') as $l) {
    $f = array_pad(explode(':', $l), 8, '');
    $shares[] = ['name' => $f[0], 'comment' => $f[1], 'path' => $f[4], 'force_user' => $blank($f[2]),
                 'valid_users' => $blank($f[3]), 'guest' => $f[5] === 'yes', 'readonly' => $f[6] === 'yes', 'shadow' => $f[7] === 'yes'];
}
if ($shares) $write('shares', $shares);

// enabled:min:hour:dom:mon:dow:user:cmd   (cmd may itself contain colons)
$jobs = [];
foreach ($lines('cronconfig.conf') as $l) {
    $f = array_pad(explode(':', $l, 8), 8, '');
    $jobs[] = ['enabled' => $f[0] === 'on', 'min' => $f[1], 'hour' => $f[2], 'dom' => $f[3], 'mon' => $f[4],
               'dow' => $f[5], 'user' => $f[6] ?: 'root', 'cmd' => $f[7]];
}
if ($jobs) $write('cron', $jobs);

// iface:dhcp|static:optional|notopt:ip:prefix:gw:dns
$nics = [];
foreach ($lines('nicconfig.conf') as $l) {
    $f = array_pad(explode(':', $l), 7, '');
    $nics[] = ['iface' => $f[0], 'dhcp' => $f[1] === 'dhcp', 'optional' => $f[2] === 'optional',
               'address' => $f[3], 'prefix' => $f[4], 'gateway' => $f[5], 'dns' => $f[6]];
}
if ($nics) $write('nics', $nics);

// param:value:comment:enabled
$params = [];
foreach ($lines('zfsconfig.conf') as $l) {
    $f = array_pad(explode(':', $l), 4, '');
    $params[] = ['param' => $f[0], 'value' => $blank($f[1]), 'comment' => $blank($f[2]), 'enabled' => $f[3] === 'yes'];
}
if ($params) $write('zfs-params', $params);
