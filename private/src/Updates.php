<?php
declare(strict_types=1);

/** apt update/upgrade run by the root helper as a transient systemd unit; output streamed from its log file. */
final class Updates
{
    public const ACTIONS = ['update' => 'Refresh package lists', 'upgrade' => 'Upgrade', 'full-upgrade' => 'Full upgrade', 'autoremove' => 'Autoremove'];

    public const UNIT = 'sysmgrjob-apt.service';

    /** Written by the helper (root-owned, world-readable) — the job runs outside the web server. */
    public static function log(): string { return '/var/log/sysmgr/apt.log'; }

    /** The job is a transient systemd unit, so systemd knows whether it is still running. */
    public static function running(): bool
    {
        return Shell::run(['systemctl', 'is-active', '--quiet', self::UNIT])->ok;
    }

    public static function tail(int $bytes = 200000): string
    {
        $log = self::log();
        if (!is_file($log)) return '';
        $size = filesize($log);
        $fh = fopen($log, 'r');
        if ($size > $bytes) fseek($fh, $size - $bytes);
        $s = stream_get_contents($fh);
        fclose($fh);
        return $s;
    }

    public static function start(string $action): ?string
    {
        if (!isset(self::ACTIONS[$action])) return 'unknown action';
        if (!Helper::installed()) return 'root helper is not installed — run install.sh';
        $r = Shell::sudo([Helper::bin(), 'apt', $action], null, 30);
        return $r->ok ? null : self::explain($r);
    }

    public static function clear(): ?string
    {
        $r = Shell::sudo([Helper::bin(), 'apt', 'clear']);
        return $r->ok ? null : self::explain($r);
    }

    /** Turn the common setup failures into something actionable. */
    private static function explain(ShellResult $r): string
    {
        $e = trim($r->err ?: $r->out);
        if (preg_match('/password is required|not allowed|may not run sudo|not in the sudoers|can.t do that|interactive authentication/i', $e)) {
            return "sudo is not allowed to run the helper's apt command on this machine — re-run install.sh to refresh /etc/sudoers.d/sysmgr. ($e)";
        }
        if (str_contains($e, 'usage:')) return 'the installed sysmgr-helper is out of date — re-run install.sh.';
        return 'could not start apt job: ' . ($e !== '' ? $e : "exit {$r->code}");
    }

    /** [name, newVersion, oldVersion] from `apt list --upgradable` (no root needed). */
    public static function upgradable(): array
    {
        $out = [];
        foreach (Shell::run(['apt', 'list', '--upgradable'])->lines() as $l) {
            if (preg_match('#^([^/\s]+)/\S+\s+(\S+)\s+\S+\s+\[upgradable from:\s*([^\]]+)\]#', $l, $m)) $out[] = [$m[1], $m[2], $m[3]];
        }
        return $out;
    }

    public static function listsAge(): ?int
    {
        $t = @filemtime('/var/lib/apt/lists/partial') ?: @filemtime('/var/lib/apt/lists');
        return $t ? time() - $t : null;
    }

    public static function rebootRequired(): bool { return file_exists('/var/run/reboot-required'); }

    public static function ago(?int $s): string
    {
        if ($s === null) return 'unknown';
        if ($s < 3600) return intdiv($s, 60) . ' min ago';
        if ($s < 86400) return intdiv($s, 3600) . ' h ago';
        return intdiv($s, 86400) . ' d ago';
    }
}
