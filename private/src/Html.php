<?php
declare(strict_types=1);

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

final class Html
{
    /** key => [label, group, subtitle, icon] */
    public const PAGES = [
        'info'   => ['Overview',     'Overview', 'Host vitals and hardware',                     'M3 13h4v8H3zM10 3h4v18h-4zM17 8h4v13h-4z'],
        'zfs'    => ['Pools',        'Storage',  'ZFS pools, datasets and ARC',                  'M4 6a8 2 0 1 0 16 0a8 2 0 1 0-16 0M4 6v6c0 1.1 3.6 2 8 2s8-.9 8-2V6M4 12v6c0 1.1 3.6 2 8 2s8-.9 8-2v-6'],
        'zfscfg' => ['ZFS tuning',   'Storage',  'Kernel module parameters',                     'M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M5 19l2-2M17 7l2-2M12 8a4 4 0 1 0 0 8a4 4 0 1 0 0-8'],
        'disks'  => ['Disks',        'Storage',  'Physical drives and SMART health',             'M3 7h18v10H3zM7 12h.01M11 12h6'],
        'mounts' => ['Mounts',       'Storage',  'Partitions and mountpoints',                   'M4 4h16v6H4zM4 14h16v6H4zM8 7h.01M8 17h.01'],
        'samba'  => ['Samba',        'Services', 'Shares and active sessions',                   'M3 7h6l2 2h10v10H3zM3 7V5h6'],
        'docker' => ['Docker',       'Services', 'Containers and images',                        'M3 10h18v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM6 7h3v3H6zM10 7h3v3h-3zM14 7h3v3h-3zM10 4h3v3h-3z'],
        'procs'  => ['Processes',    'Services', 'Background processes as systemd units',         'M4 5h16v10H4zM8 19h8M12 15v4M7 9l2 2-2 2M11 13h3'],
        'users'  => ['Users',        'Services', 'Local and Samba accounts',                     'M12 4a4 4 0 1 0 0 8a4 4 0 1 0 0-8M4 21a8 8 0 0 1 16 0'],
        'cron'   => ['Cron',         'Services', 'Scheduled jobs',                               'M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18M12 7v5l3 3'],
        'nic'    => ['Network',      'System',   'Interfaces and netplan',                       'M9 3h6v5H9zM3 16h6v5H3zM15 16h6v5h-6zM12 8v4M6 16v-4h12v4'],
        'ctrl'   => ['Power',        'System',   'Reboot and shutdown',                          'M12 3v9M6.3 6.3a8 8 0 1 0 11.4 0'],
        'updates'=> ['Updates',      'System',   'apt package updates',                          'M12 3v12M7 10l5 5 5-5M4 19h16'],
        'setup'  => ['Setup',        'System',   'Health checks, login, timezone',               'M4 6h16M4 12h16M4 18h16M8 6v0M16 12v0M10 18v0'],
    ];

    private static function icon(string $d): string
    {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';
    }

    /** Name shown top-left and in the tab title: this machine's short hostname. */
    public static function brand(): string
    {
        $h = trim((string)@file_get_contents('/etc/hostname')) ?: php_uname('n');
        return explode('.', $h)[0] ?: 'sysmgr';
    }

    /** mtime of a file in the web root's assets/, so browsers refetch CSS/JS after an update. */
    public static function assetVersion(string $file): int
    {
        return (int)(@filemtime(dirname($_SERVER['SCRIPT_FILENAME'] ?? '') . "/assets/$file") ?: 1);
    }

    public static function head(string $title, bool $nav = true, int $refresh = 0, ?string $subtitle = null): void
    {
        global $config;
        $current = $_GET['p'] ?? 'info';
        $brand = self::brand();
        $version = self::assetVersion('app.css');
        echo "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\">\n";
        echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<meta name="color-scheme" content="light dark">';
        if ($refresh) echo "<meta http-equiv=\"refresh\" content=\"$refresh\">";
        echo '<title>' . e($title) . ' · ' . e($brand) . "</title>\n";
        echo "<link rel=\"stylesheet\" href=\"assets/app.css?v=$version\">\n";
        echo '</head><body class="' . ($nav ? 'app' : 'bare') . "\">\n";
        if ($nav) {
            echo '<aside class="sidebar"><a class="brand" href="index.php"><span class="dot"></span>' . e($brand) . '</a>';
            echo '<input type="checkbox" id="navtoggle" hidden><label for="navtoggle" class="navtoggle" aria-label="Menu">' . self::icon('M4 7h16M4 12h16M4 17h16') . '</label><nav>';
            $group = null;
            foreach (self::PAGES as $k => [$label, $grp, , $icon]) {
                if ($grp !== $group) { echo ($group !== null ? '' : '') . '<div class="navgroup">' . e($grp) . '</div>'; $group = $grp; }
                $cls = $k === $current ? ' class="active"' : '';
                echo "<a$cls href=\"index.php?p=$k\">" . self::icon($icon) . e($label) . '</a>';
            }
            echo '<div class="navgroup">Links</div>';
            echo '<a href="report.php" target="_blank">' . self::icon('M4 4h16v16H4zM8 8h8M8 12h8M8 16h5') . 'Report</a>';
            foreach ($config['links'] ?? [] as $label => $url) echo '<a href="' . e($url) . '" target="_blank">' . self::icon('M10 14L20 4M14 4h6v6M18 13v7H4V6h7') . e($label) . '</a>';
            echo '</nav>';
            if (!empty($_SESSION['user'])) echo '<div class="sidefoot">' . e($_SESSION['user']) . ' · <a href="index.php?logout=1">logout</a></div>';
            echo '</aside>';
        }
        echo '<main>';
        if (!$nav) { foreach (take_flash() as [$type, $msg]) echo '<div class="flash ' . e($type) . '">' . e($msg) . '</div>'; return; }
        $sub = $subtitle ?? (self::PAGES[$current][2] ?? '');
        echo '<div class="pagehead"><div><h1>' . e($title) . '</h1>' . ($sub ? '<p class="sub">' . e($sub) . '</p>' : '') . '</div>';
        echo '<div class="stamp">' . date('D j M · H:i:s') . ($refresh ? ' · auto-refresh' : '') . '</div></div>';
        foreach (take_flash() as [$type, $msg]) echo '<div class="flash ' . e($type) . '">' . e($msg) . '</div>';
    }

    public static function foot(): void
    {
        echo "</main>\n<script src=\"assets/app.js?v=" . self::assetVersion('app.js') . "\"></script>\n</body></html>\n";
    }

    public static function csrf(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }

    /** A button that submits a one-field POST form. */
    public static function action(string $name, string $label, array $hidden = [], string $cls = '', ?string $confirm = null): string
    {
        $h = '<form method="post" class="inline">' . self::csrf();
        foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
        $c = $confirm !== null ? ' data-confirm="' . e($confirm) . '"' : '';
        return $h . '<button name="action" value="' . e($name) . '" class="' . e($cls) . "\"$c>" . e($label) . '</button></form>';
    }

    /** Inputs for editable row tables: name="field[i]" so rows can be removed client-side without breaking alignment. */
    public static function input(string $field, int|string $i, ?string $value, array $attrs = []): string
    {
        $a = '';
        foreach ($attrs as $k => $v) $a .= ' ' . e($k) . '="' . e((string)$v) . '"';
        return '<input name="' . e($field) . '[' . e((string)$i) . ']" value="' . e($value) . '"' . $a . '>';
    }

    public static function check(string $field, int|string $i, bool $on, string $title = ''): string
    {
        $n = e($field) . '[' . e((string)$i) . ']';
        return "<input type=\"hidden\" name=\"$n\" value=\"0\"><input type=\"checkbox\" name=\"$n\" value=\"1\"" . ($on ? ' checked' : '') . ($title ? ' title="' . e($title) . '"' : '') . '>';
    }

    /** KPI tile: label, big value, optional footnote and progress 0-100. */
    public static function stat(string $label, string $value, string $note = '', ?float $pct = null, string $state = ''): string
    {
        $h = '<div class="stat ' . e($state) . '"><div class="stat-label">' . e($label) . '</div><div class="stat-value">' . $value . '</div>';
        if ($pct !== null) $h .= '<div class="bar"><span style="width:' . max(0, min(100, round($pct))) . '%"></span></div>';
        if ($note !== '') $h .= '<div class="stat-note">' . $note . '</div>';
        return $h . '</div>';
    }

    /** Shorten text for a table cell without needing the mbstring extension. */
    public static function trunc(string $s, int $max = 60): string
    {
        if (preg_match('/^.{0,' . $max . '}/su', $s, $m) && strlen($m[0]) < strlen($s)) return $m[0] . '…';
        return $s;
    }

    public static function badge(string $text, string $state): string
    {
        return '<span class="badge ' . e($state) . '">' . e($text) . '</span>';
    }

    public static function yesno(bool $v): string { return self::badge($v ? 'Yes' : 'No', $v ? 'ok' : 'bad'); }

    /** Colour by thresholds: 0 => ok, 1..$warn => warn, above => bad. */
    public static function count(?int $n, int $warn = 5): string
    {
        if ($n === null) return '<span class="muted">n/a</span>';
        $state = $n < 1 ? 'ok' : ($n <= $warn ? 'warn' : 'bad');
        return self::badge((string)$n, $state);
    }

    public static function bytes(?int $b, int $dp = 1): string
    {
        if ($b === null) return 'n/a';
        $u = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
        $i = 0; $v = (float)$b;
        while ($v >= 1024 && $i < 5) { $v /= 1024; $i++; }
        return round($v, $i ? $dp : 0) . ' ' . $u[$i];
    }

    public static function loginPage(?string $error): void
    {
        global $config;
        self::head('Login', false);
        echo '<form method="post" class="login"><div class="brand" style="padding:0 0 1rem;color:var(--text)"><span class="dot"></span>' . e(self::brand()) . '</div>' . self::csrf();
        if ($error) echo '<div class="flash err">' . e($error) . '</div>';
        echo '<label>Username <input name="user" autofocus autocomplete="username"></label>';
        echo '<label>Password <input name="pass" type="password" autocomplete="current-password"></label>';
        echo '<button name="login" value="1">Log in</button></form>';
        self::foot();
    }
}
