<?php
declare(strict_types=1);

/** Health checks + the few settings that live in config.php. Nothing here touches/chowns files by hand. */
final class Setup
{
    public const PACKAGES = ['zfsutils-linux', 'zfs-auto-snapshot', 'samba', 'smartmontools', 'netplan.io', 'apache2', 'php', 'php-xml', 'cron'];

    public static function installedPackages(): array
    {
        $out = [];
        foreach (Shell::run(['dpkg-query', '-W', '-f', '${Package} ${db:Status-Status}\n'])->lines() as $l) {
            [$p, $s] = array_pad(explode(' ', $l), 2, '');
            if ($s === 'installed') $out[$p] = true;
        }
        return $out;
    }

    /** [label, ok(bool|null), detail] */
    public static function checks(array $config): array
    {
        $c = [];
        $helper = Helper::installed();
        $c[] = ['Root helper', $helper, Helper::bin()];
        $relay = Shell::relayAvailable();
        $c[] = ['Command relay', $relay ? true : null, $relay ? Shell::relaySocket() . ' (sysmgrd.service)'
            : 'not reachable at ' . Shell::relaySocket() . ' — required on Ubuntu 26.04+, where Apache is sandboxed. Run install.sh, then: systemctl status sysmgrd'];
        $try = $helper ? Shell::sudo([Helper::bin(), 'paths']) : null;
        $sudo = $try && $try->ok;
        $c[] = ['sudo access for www-data', $sudo, $sudo ? 'sudoers rule present'
            : ($relay ? 'sudo refused the helper — run install.sh' : 'sudo refused the helper — the web server is probably sandboxed and the command relay is not running; run install.sh')
              . ($try && $try->err !== '' ? " ({$try->err})" : '')];
        $c[] = ['Data directory writable', is_writable(SYSMGR_DATA), SYSMGR_DATA];
        $c[] = ['config.php writable', is_writable(SYSMGR_ROOT . '/config.php'), 'needed to change login settings from the UI'];

        foreach (Helper::paths() as $key => $path) {
            if (str_ends_with($key, '-root')) { $c[] = ["Folder: $key", is_dir($path) ? true : null, $path . (is_dir($path) ? '' : ' (missing)')]; continue; }
            $c[] = ["Managed file: $key", file_exists($path) ? true : null, $path . (file_exists($path) ? '' : ' (not written yet — save the relevant page)')];
        }

        $smb = Shell::file('/etc/samba/smb.conf') ?? '';
        $shares = Helper::paths()['samba-shares'] ?? '/etc/samba/shares.conf';
        $c[] = ['smb.conf includes shares file', (bool)preg_match('/^\s*include\s*=\s*' . preg_quote($shares, '/') . '\s*$/m', $smb), "include = $shares"];

        $grp = Shell::run(['getent', 'group', 'zfs']);
        $c[] = ['zfs group exists', $grp->ok, $grp->ok ? trim($grp->out) : 'groupadd zfs'];

        return $c;
    }

    public static function timezone(): string
    {
        $r = Shell::run(['timedatectl', 'show', '-p', 'Timezone', '--value']);
        return trim($r->out) ?: date_default_timezone_get();
    }

    public static function setTimezone(string $tz): ShellResult
    {
        if (!in_array($tz, timezone_identifiers_list(), true)) return new ShellResult(false, 1, '', 'unknown timezone', '');
        return Shell::sudo(['timedatectl', 'set-timezone', $tz]);
    }

    /** Merge values into config.php (kept as a plain PHP array file). */
    public static function updateConfig(array $patch): bool
    {
        global $config;
        $merged = array_replace_recursive($config, $patch);
        $src = "<?php\n// sysmgr configuration — edited by the Setup page; keep it outside the web root.\nreturn " . var_export($merged, true) . ";\n";
        $p = SYSMGR_ROOT . '/config.php';
        $ok = file_put_contents($p . '.tmp', $src, LOCK_EX) !== false && rename($p . '.tmp', $p);
        if ($ok) $config = $merged;
        return $ok;
    }
}
