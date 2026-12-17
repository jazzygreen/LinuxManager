<?php
declare(strict_types=1);

/**
 * User-defined background processes, run as systemd units named sysmgr-<name>.service.
 * Definitions live in data/procs.json; the helper writes the unit file and reloads systemd.
 * systemd gives us supervision, restart policy, boot start and journald logs for free.
 */
final class Procs
{
    public const NAME_RE = '/^[a-z0-9][a-z0-9-]{0,40}$/';
    public const RESTART = ['always' => 'Always', 'on-failure' => 'On failure', 'no' => 'Never'];
    public const PREFIX = 'sysmgr-';

    public static function all(): array { return Store::get('procs'); }

    public static function get(string $name): ?array
    {
        foreach (self::all() as $p) if ($p['name'] === $name) return $p;
        return null;
    }

    public static function unit(string $name): string { return self::PREFIX . $name . '.service'; }

    /** Normalise + validate a definition from the form. Returns [proc, errors]. */
    public static function normalise(array $in): array
    {
        $errors = [];
        $p = [
            'name'        => strtolower(trim($in['name'] ?? '')),
            'description' => trim($in['description'] ?? ''),
            'command'     => trim($in['command'] ?? ''),
            'workdir'     => rtrim(trim($in['workdir'] ?? ''), '/') ?: '',
            'user'        => trim($in['user'] ?? 'root') ?: 'root',
            'env'         => [],
            'restart'     => $in['restart'] ?? 'on-failure',
            'enabled'     => !empty($in['enabled']),
        ];
        if (!preg_match(self::NAME_RE, $p['name'])) $errors[] = 'Name: lowercase letters, digits and dashes only';
        if ($p['command'] === '' || preg_match('/[\r\n]/', $p['command'])) $errors[] = 'Command is required (single line)';
        if (preg_match('/[\r\n]/', $p['description'])) $errors[] = 'Description must be a single line';
        if ($p['workdir'] !== '' && !Helper::isDir($p['workdir'])) $errors[] = "Working directory '{$p['workdir']}' does not exist";
        if (!preg_match(Users::NAME_RE, $p['user']) || !Shell::run(['getent', 'passwd', $p['user']])->ok) $errors[] = "User '{$p['user']}' does not exist";
        if (!isset(self::RESTART[$p['restart']])) $errors[] = 'Bad restart policy';

        foreach (preg_split('/\r?\n/', (string)($in['env'] ?? '')) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=(.*)$/', $line, $m)) { $errors[] = "Environment line '$line' is not KEY=value"; continue; }
            $v = $m[2];
            if (preg_match('/^(["\']).*\1$/', $v)) $v = substr($v, 1, -1);   // allow quoted values
            $p['env'][] = [$m[1], $v];
        }

        // systemd needs an absolute executable path as the first word of ExecStart.
        if (!$errors && !str_starts_with($p['command'], '/')) {
            $first = preg_split('/\s+/', $p['command'])[0];
            $w = Shell::run(['which', $first]);
            if ($w->ok && trim($w->out) !== '') $p['command'] = trim($w->out) . substr($p['command'], strlen($first));
            else $errors[] = "'$first' not found in PATH — use the full path to the executable";
        }
        return [$p, $errors];
    }

    public static function renderUnit(array $p): string
    {
        $q = fn(string $s) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
        $u = "# managed by sysmgr — edit via the web UI (Processes page)\n[Unit]\n";
        $u .= 'Description=' . ($p['description'] !== '' ? $p['description'] : $p['name']) . "\n";
        $u .= "After=network-online.target\nWants=network-online.target\n\n[Service]\nType=simple\n";
        $u .= "User={$p['user']}\n";
        if ($p['workdir'] !== '') $u .= "WorkingDirectory={$p['workdir']}\n";
        foreach ($p['env'] as [$k, $v]) $u .= 'Environment=' . $q("$k=$v") . "\n";
        $u .= "ExecStart={$p['command']}\n";
        $u .= "Restart={$p['restart']}\nRestartSec=5\n";
        $u .= "StandardOutput=journal\nStandardError=journal\nSyslogIdentifier=" . self::PREFIX . $p['name'] . "\n";
        $u .= "NoNewPrivileges=yes\n\n[Install]\nWantedBy=multi-user.target\n";
        return $u;
    }

    /** Save definition, write unit, apply enable/disable. Returns error string or null. */
    public static function save(array $p, ?string $oldName = null): ?string
    {
        $w = Shell::sudo([Helper::bin(), 'unit-write', $p['name']], self::renderUnit($p));
        if (!$w->ok) return 'unit write failed: ' . ($w->err ?: $w->out);
        if ($oldName !== null && $oldName !== $p['name']) self::remove($oldName);   // renamed: drop the old unit
        $all = array_values(array_filter(self::all(), fn($x) => $x['name'] !== $p['name'] && $x['name'] !== $oldName));
        $all[] = $p;
        usort($all, fn($a, $b) => strcmp($a['name'], $b['name']));
        Store::put('procs', $all);
        $e = Shell::sudo([Helper::bin(), 'unit', $p['enabled'] ? 'enable' : 'disable', $p['name']]);
        return $e->ok ? null : 'systemctl enable/disable: ' . $e->err;
    }

    public static function remove(string $name): ?string
    {
        if (!preg_match(self::NAME_RE, $name)) return 'bad name';
        $r = Shell::sudo([Helper::bin(), 'unit-remove', $name], null, 60);   // stops and disables it first
        Store::put('procs', array_values(array_filter(self::all(), fn($x) => $x['name'] !== $name)));
        return $r->ok ? null : ($r->err ?: 'unit remove failed');
    }

    public static function control(string $action, string $name): ShellResult
    {
        if (!preg_match(self::NAME_RE, $name)) return new ShellResult(false, 1, '', 'bad name', '');
        if (!in_array($action, ['start', 'stop', 'restart', 'enable', 'disable'], true)) return new ShellResult(false, 1, '', 'bad action', '');
        $r = Shell::sudo([Helper::bin(), 'unit', $action, $name], null, 60);
        if (in_array($action, ['enable', 'disable'], true) && $r->ok) {
            $all = self::all();
            foreach ($all as &$x) if ($x['name'] === $name) $x['enabled'] = $action === 'enable';
            Store::put('procs', $all);
        }
        return $r;
    }

    /** Live state from systemctl show (no root needed). */
    public static function status(string $name): array
    {
        $r = Shell::run(['systemctl', 'show', self::unit($name), '-p', 'ActiveState,SubState,MainPID,ExecMainStartTimestamp,NRestarts,MemoryCurrent,UnitFileState,Result,LoadState']);
        $kv = [];
        foreach ($r->lines() as $l) { [$k, $v] = array_pad(explode('=', $l, 2), 2, ''); $kv[$k] = $v; }
        $active = $kv['ActiveState'] ?? 'unknown';
        return [
            'active'   => $active, 'sub' => $kv['SubState'] ?? '',
            'state'    => $active === 'active' ? 'ok' : ($active === 'failed' ? 'bad' : ($active === 'activating' ? 'warn' : 'muted')),
            'pid'      => (int)($kv['MainPID'] ?? 0),
            'since'    => $kv['ExecMainStartTimestamp'] ?? '',
            'restarts' => (int)($kv['NRestarts'] ?? 0),
            'memory'   => preg_match('/^\d+$/', $kv['MemoryCurrent'] ?? '') ? (int)$kv['MemoryCurrent'] : null,
            'enabled'  => ($kv['UnitFileState'] ?? '') === 'enabled',
            'loaded'   => ($kv['LoadState'] ?? '') === 'loaded',
            'result'   => $kv['Result'] ?? '',
        ];
    }

    /** `systemctl status` text (cgroup tree, last exit code) — readable without root. */
    public static function statusText(string $name): string
    {
        if (!preg_match(self::NAME_RE, $name)) return '';
        $r = Shell::run(['systemctl', 'status', self::unit($name), '--no-pager', '--full', '-n', '0']);
        return trim($r->out ?: $r->err);   // exit code is non-zero for stopped units; the text is still what we want
    }

    public static function logs(string $name, int $lines = 200): string
    {
        if (!preg_match(self::NAME_RE, $name)) return '';
        $r = Shell::sudo([Helper::bin(), 'unit-logs', $name, (string)max(20, min(5000, $lines))], null, 20);
        return $r->ok ? $r->out : ($r->err ?: $r->out);
    }
}
