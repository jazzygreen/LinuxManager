<?php
declare(strict_types=1);

/**
 * Shares live in data/shares.json; the helper renders them to /etc/samba/shares.conf,
 * which smb.conf must `include =` (install.sh adds the line).
 */
final class Samba
{
    public const FIELDS = ['name' => 'str', 'comment' => 'str', 'path' => 'str', 'force_user' => 'str',
                           'valid_users' => 'str', 'guest' => 'bool', 'readonly' => 'bool', 'shadow' => 'bool'];

    public static function shares(): array { return Store::get('shares'); }

    public static function validate(array $rows): array
    {
        $errors = [];
        $seen = [];
        foreach ($rows as $r) {
            if (!preg_match('/^[A-Za-z0-9 _.$-]{1,80}$/', $r['name'])) $errors[] = "share name '{$r['name']}' is invalid";
            if (isset($seen[strtolower($r['name'])])) $errors[] = "duplicate share '{$r['name']}'";
            $seen[strtolower($r['name'])] = true;
            if (!str_starts_with($r['path'], '/') || preg_match('/[\r\n]/', $r['path'])) $errors[] = "path for '{$r['name']}' must be absolute";
            if (!Helper::isDir($r['path'])) $errors[] = "path '{$r['path']}' does not exist";
            foreach (['force_user', 'valid_users', 'comment'] as $f) {
                if (preg_match('/[\r\n\[\]]/', $r[$f])) $errors[] = "'$f' for '{$r['name']}' contains invalid characters";
            }
        }
        return $errors;
    }

    public static function render(array $rows, array $config): string
    {
        $c = "# managed by sysmgr — edit via the web UI, not here\n\n";
        foreach ($rows as $r) {
            $c .= "[{$r['name']}]\n";
            if ($r['comment'] !== '') $c .= "  comment = {$r['comment']}\n";
            $c .= "  path = {$r['path']}\n";
            $c .= '  guest ok = ' . ($r['guest'] ? 'yes' : 'no') . "\n";
            $c .= '  read only = ' . ($r['readonly'] ? 'yes' : 'no') . "\n";
            if ($r['force_user'] !== '') $c .= "  force user = {$r['force_user']}\n";
            if ($r['valid_users'] !== '') $c .= "  valid users = {$r['valid_users']}\n";
            $c .= "  printable = no\n  hide dot files = yes\n  inherit permissions = yes\n  inherit acls = yes\n";
            if ($r['shadow']) {
                $c .= "  vfs objects = shadow_copy2 acl_xattr\n  shadow:snapdir = .zfs/snapshot\n  shadow:sort = desc\n";
                $c .= '  shadow:format = ' . ($config['samba']['snapshot_format'] ?? 'zfs-auto-snap_daily-%Y-%m-%d-%H%M') . "\n";
            } else {
                $c .= "  vfs objects = acl_xattr\n";
            }
            $c .= "\n";
        }
        $c .= "[global]\n  map acl inherit = yes\n";
        foreach ($config['samba']['global_extra'] ?? [] as $line) $c .= "  $line\n";
        return $c;
    }

    public static function save(array $rows, array $config): array
    {
        $errors = self::validate($rows);
        if ($errors) return $errors;
        Store::put('shares', $rows);
        $w = Helper::write('samba-shares', self::render($rows, $config));
        if (!$w->ok) return ['write shares.conf: ' . $w->err];
        $t = Shell::run(['testparm', '-s', '--suppress-prompt']);
        if (!$t->ok) return ['testparm rejected the config: ' . $t->err];
        $rl = Shell::sudo(['systemctl', 'reload', 'smbd']);
        return $rl->ok ? [] : ['smbd reload: ' . $rl->err];
    }

    public static function restart(): ShellResult { return Shell::sudo(['systemctl', 'restart', 'smbd']); }

    /**
     * Who's connected right now: ['sessions' => [...], 'shares' => [...], 'error' => ?string].
     * Uses smbstatus JSON (Samba ≥ 4.17); falls back to parsing `smbstatus -b` / `-S` text.
     */
    public static function status(): array
    {
        $out = ['sessions' => [], 'shares' => [], 'error' => null];
        $r = Shell::sudo(['smbstatus', '-j'], null, 15);
        // JSON may be preceded by warnings on stdout — find the first brace.
        $pos = strpos($r->out, '{');
        $j = $pos !== false ? json_decode(substr($r->out, $pos), true) : null;
        if (is_array($j) && (isset($j['sessions']) || isset($j['tcons']))) {
            foreach ($j['sessions'] ?? [] as $s) {
                $out['sessions'][] = ['user' => $s['username'] ?? '', 'group' => $s['groupname'] ?? '',
                    'host' => $s['hostname'] ?? '', 'ip' => preg_replace('/^ipv[46]:|:\d+$/', '', $s['remote_machine'] ?? ''),
                    'proto' => $s['session_dialect'] ?? '', 'enc' => $s['encryption']['cipher'] ?? '', 'signing' => $s['signing']['cipher'] ?? ''];
            }
            foreach ($j['tcons'] ?? [] as $t) {
                $out['shares'][] = ['share' => $t['service'] ?? '', 'host' => $t['machine'] ?? '', 'since' => $t['connected_at'] ?? '', 'enc' => $t['encryption']['cipher'] ?? ''];
            }
            return $out;
        }
        // Fallback: brief text output.  "PID  Username  Group  Machine  Protocol  Encryption  Signing"
        $b = Shell::sudo(['smbstatus', '-b'], null, 15);
        if (!$b->ok && !$r->ok) { $out['error'] = trim($r->err ?: $b->err ?: 'smbstatus failed'); return $out; }
        $inTable = false;
        foreach ($b->lines() as $l) {
            if (preg_match('/^-{5,}/', $l)) { $inTable = true; continue; }
            if (!$inTable || !preg_match('/^\d+\s+(\S+)\s+(\S+)\s+(\S+)\s+\(([^)]+)\)\s+(\S+)/', $l, $m)) continue;
            $out['sessions'][] = ['user' => $m[1], 'group' => $m[2], 'host' => $m[3], 'ip' => preg_replace('/^ipv[46]:|:\d+$/', '', $m[4]), 'proto' => $m[5], 'enc' => '', 'signing' => ''];
        }
        $sh = Shell::sudo(['smbstatus', '-S'], null, 15);
        $inTable = false;
        foreach ($sh->lines() as $l) {
            if (preg_match('/^-{5,}/', $l)) { $inTable = true; continue; }
            if (!$inTable || !preg_match('/^(\S+)\s+\d+\s+(\S+)\s+(\w{3}\s+\w{3}\s+\d+\s+[\d:]+\s+\d{4}\s+\S+)/', $l, $m)) continue;
            if ($m[1] === 'IPC$') continue;
            $out['shares'][] = ['share' => $m[1], 'host' => $m[2], 'since' => $m[3], 'enc' => ''];
        }
        return $out;
    }

    /** @deprecated kept for report.php callers */
    public static function sessions(): array { return self::status()['sessions']; }
}
