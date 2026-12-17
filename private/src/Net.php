<?php
declare(strict_types=1);

/**
 * Interface config lives in data/nics.json and is rendered to a netplan file by the helper.
 * Live state comes from `ip -j` (ifconfig/net-tools no longer needed).
 */
final class Net
{
    public const FIELDS = ['iface' => 'str', 'dhcp' => 'bool', 'optional' => 'bool', 'address' => 'str',
                           'prefix' => 'str', 'gateway' => 'str', 'dns' => 'str'];

    /** Physical/virtual interfaces with live addresses. */
    public static function interfaces(): array
    {
        $out = [];
        foreach (Shell::run(['ip', '-j', 'addr'])->json() ?? [] as $i) {
            if (($i['ifname'] ?? 'lo') === 'lo') continue;
            $v4 = $v6 = [];
            foreach ($i['addr_info'] ?? [] as $a) {
                $s = ($a['local'] ?? '') . '/' . ($a['prefixlen'] ?? '');
                if (($a['family'] ?? '') === 'inet') $v4[] = $s; elseif (($a['scope'] ?? '') === 'global') $v6[] = $s;
            }
            $out[] = ['name' => $i['ifname'], 'state' => $i['operstate'] ?? '', 'mac' => $i['address'] ?? '',
                      'mtu' => $i['mtu'] ?? '', 'v4' => $v4, 'v6' => $v6];
        }
        return $out;
    }

    public static function routes(): string { return Shell::run(['ip', 'route'])->out; }

    public static function configured(): array
    {
        $byName = [];
        foreach (Store::get('nics') as $r) $byName[$r['iface']] = $r;
        return $byName;
    }

    public static function validate(array $rows): array
    {
        $errors = [];
        foreach ($rows as $r) {
            $n = $r['iface'];
            if (!preg_match('/^[a-z0-9.@_-]+$/i', $n)) { $errors[] = "bad interface name '$n'"; continue; }
            if ($r['dhcp']) continue;
            if (!filter_var($r['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $errors[] = "$n: bad IPv4 address";
            if (!preg_match('/^\d+$/', $r['prefix']) || (int)$r['prefix'] < 1 || (int)$r['prefix'] > 32) $errors[] = "$n: prefix must be 1–32";
            if ($r['gateway'] !== '' && !filter_var($r['gateway'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $errors[] = "$n: bad gateway";
            foreach (preg_split('/[\s,]+/', $r['dns'], -1, PREG_SPLIT_NO_EMPTY) as $d) {
                if (!filter_var($d, FILTER_VALIDATE_IP)) $errors[] = "$n: bad DNS server '$d'";
            }
        }
        return $errors;
    }

    public static function render(array $rows): string
    {
        $y = "# managed by sysmgr — edit via the web UI, not here\nnetwork:\n  version: 2\n  ethernets:\n";
        foreach ($rows as $r) {
            $y .= "    {$r['iface']}:\n";
            $y .= '      dhcp4: ' . ($r['dhcp'] ? 'true' : 'false') . "\n      dhcp6: false\n";
            if ($r['optional']) $y .= "      optional: true\n";
            if ($r['dhcp']) continue;
            $y .= "      addresses:\n        - {$r['address']}/{$r['prefix']}\n";
            if ($r['gateway'] !== '') $y .= "      routes:\n        - to: default\n          via: {$r['gateway']}\n";
            $dns = preg_split('/[\s,]+/', $r['dns'], -1, PREG_SPLIT_NO_EMPTY);
            if ($dns) {
                $y .= "      nameservers:\n        addresses:\n";
                foreach ($dns as $d) $y .= "          - $d\n";
            }
        }
        return $y;
    }

    public static function save(array $rows): array
    {
        $errors = self::validate($rows);
        if ($errors) return $errors;
        Store::put('nics', $rows);
        $w = Helper::write('netplan', self::render($rows));
        if (!$w->ok) return ['write netplan: ' . $w->err];
        $g = Shell::sudo(['netplan', 'generate']);
        return $g->ok ? [] : ['netplan rejected the config: ' . $g->err];
    }

    public static function apply(): ShellResult { return Shell::sudo(['netplan', 'apply'], null, 30); }
}
