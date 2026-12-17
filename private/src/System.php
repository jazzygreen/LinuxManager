<?php
declare(strict_types=1);

/** Host vitals. Everything readable without root comes from /proc or /etc; only dmidecode needs sudo. */
final class System
{
    public static function vitals(): array
    {
        $cpuinfo = Shell::file(getenv('SYSMGR_CPUINFO') ?: '/proc/cpuinfo') ?? '';
        preg_match_all('/^model name\s*:\s*(.+)$/m', $cpuinfo, $m);
        $models = $m[1];
        preg_match_all('/^cpu MHz\s*:\s*([\d.]+)$/m', $cpuinfo, $mhz);

        $os = parse_ini_string(Shell::file('/etc/os-release') ?? '', false, INI_SCANNER_RAW) ?: [];
        $load = explode(' ', trim(Shell::file('/proc/loadavg') ?? ''));

        return [
            'hostname'  => trim(Shell::file('/etc/hostname') ?? php_uname('n')),
            'machine'   => self::dmi(),
            'cpu'       => count($models) . ' × ' . trim($models[0] ?? 'unknown'),
            'cpu_mhz'   => array_map(fn($v) => (int)round((float)$v), $mhz[1]),
            'cpu_pct'   => self::cpuSample()['total'],
            'memory'    => self::meminfo(),
            'uptime'    => self::uptime(),
            'distro'    => trim(($os['PRETTY_NAME'] ?? 'unknown') . (isset($os['VERSION_CODENAME']) ? " ({$os['VERSION_CODENAME']})" : '')),
            'kernel'    => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
            'load'      => array_slice($load, 0, 3),
        ];
    }

    private static function dmi(): string
    {
        $out = [];
        foreach (['system-manufacturer', 'system-product-name', 'system-serial-number'] as $k) {
            $r = Shell::sudo(['dmidecode', '-s', $k]);
            if ($r->ok && trim($r->out) !== '') $out[] = trim($r->out);
        }
        $bios = [];
        foreach (['bios-version', 'bios-release-date'] as $k) {
            $r = Shell::sudo(['dmidecode', '-s', $k]);
            if ($r->ok && trim($r->out) !== '') $bios[] = trim($r->out);
        }
        $s = implode(' · ', $out) ?: 'unknown';
        return $bios ? "$s — BIOS " . implode(' ', $bios) : $s;
    }

    /** From /proc/meminfo, bytes. */
    public static function meminfo(): array
    {
        $mi = [];
        foreach (explode("\n", Shell::file('/proc/meminfo') ?? '') as $l) {
            if (preg_match('/^(\w+):\s+(\d+)/', $l, $m)) $mi[$m[1]] = (int)$m[2] * 1024;
        }
        return [
            'total' => $mi['MemTotal'] ?? 0,
            'avail' => $mi['MemAvailable'] ?? 0,
            'used'  => ($mi['MemTotal'] ?? 0) - ($mi['MemAvailable'] ?? 0),
            'swap_total' => $mi['SwapTotal'] ?? 0,
            'swap_used'  => ($mi['SwapTotal'] ?? 0) - ($mi['SwapFree'] ?? 0),
        ];
    }

    private static function uptime(): string
    {
        $s = (int)explode(' ', Shell::file('/proc/uptime') ?? '0')[0];
        $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60);
        $p = [];
        if ($d) $p[] = "$d d";
        if ($h) $p[] = "$h h";
        $p[] = "$m m";
        return implode(' ', $p);
    }

    /**
     * Sample /proc/stat twice (no sysstat dependency). Cached per request.
     * ['total' => %, 'cpus' => [logical cpu => %]]
     */
    public static function cpuSample(int $sampleMs = 250): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $read = function (): array {
            $out = [];
            foreach (explode("\n", Shell::file('/proc/stat') ?? '') as $l) {
                if (!preg_match('/^cpu(\d*)\s+(.+)$/', $l, $m)) continue;
                $v = array_map('intval', preg_split('/\s+/', trim($m[2])));
                $out[$m[1] === '' ? 'all' : (int)$m[1]] = [($v[3] ?? 0) + ($v[4] ?? 0), array_sum($v)];
            }
            return $out;
        };
        $a = $read();
        usleep($sampleMs * 1000);
        $b = $read();
        $pct = function ($k) use ($a, $b): float {
            if (!isset($a[$k], $b[$k])) return 0.0;
            $dt = $b[$k][1] - $a[$k][1];
            return $dt > 0 ? max(0.0, round(100 * (1 - ($b[$k][0] - $a[$k][0]) / $dt), 1)) : 0.0;
        };
        $cpus = [];
        foreach ($b as $k => $_) if ($k !== 'all') $cpus[$k] = $pct($k);
        return $cache = ['total' => $pct('all'), 'cpus' => $cpus];
    }

    public static function cpuPercent(): float { return self::cpuSample()['total']; }

    /**
     * Temperatures from hwmon (world-readable, no lm-sensors needed).
     * Intel coretemp gives one reading per physical core plus a package reading;
     * AMD k10temp only gives a package reading.
     * ['packages' => [socket => ['temp','high','crit']], 'cores' => [socket => [core id => same]]]
     */
    public static function cpuTemps(): array
    {
        $root = getenv('SYSMGR_HWMON') ?: '/sys/class/hwmon';
        $out = ['packages' => [], 'cores' => []];
        $amd = 0;
        $dirs = glob("$root/hwmon*") ?: [];
        natsort($dirs);
        foreach ($dirs as $dir) {
            $name = trim((string)@file_get_contents("$dir/name"));
            if (!in_array($name, ['coretemp', 'k10temp', 'zenpower'], true)) continue;
            $read = function (string $f) use ($dir): ?float {
                $v = @file_get_contents("$dir/$f");
                return $v === false || trim($v) === '' ? null : round((int)$v / 1000, 1);
            };
            $entries = [];
            foreach (glob("$dir/temp*_input") ?: [] as $f) {
                $n = (int)substr(basename($f), 4);
                $entries[] = ['label' => trim((string)@file_get_contents("$dir/temp{$n}_label")),
                              'temp' => $read("temp{$n}_input"), 'high' => $read("temp{$n}_max"), 'crit' => $read("temp{$n}_crit")];
            }
            if ($name === 'coretemp') {
                $socket = 0;
                foreach ($entries as $e) if (preg_match('/^Package id (\d+)/', $e['label'], $m)) { $socket = (int)$m[1]; $out['packages'][$socket] = $e; }
                foreach ($entries as $e) if (preg_match('/^Core (\d+)/', $e['label'], $m)) $out['cores'][$socket][(int)$m[1]] = $e;
            } else {
                foreach ($entries as $e) if (in_array($e['label'], ['Tctl', 'Tdie', ''], true)) { $out['packages'][$amd] = $e; }
                $amd++;
            }
        }
        ksort($out['packages']);
        return $out;
    }

    /** ok / warn / bad for a temperature reading, using the sensor's own thresholds when it has them. */
    public static function tempState(?array $t): string
    {
        if (!$t || $t['temp'] === null) return 'muted';
        $high = $t['high'] ?: 85.0;
        return $t['temp'] >= $high ? 'bad' : ($t['temp'] >= $high - 15 ? 'warn' : 'ok');
    }

    /**
     * CPU topology with live clock, usage and temperature:
     * [socket => ['model', 'temp' => pkg reading|null, 'cores' => [core id => ['temp' => reading|null, 'threads' => [cpu => ['mhz','pct']]]]]]
     */
    public static function cpuTopology(): array
    {
        $cpuinfo = Shell::file(getenv('SYSMGR_CPUINFO') ?: '/proc/cpuinfo') ?? '';
        $usage = self::cpuSample()['cpus'];
        $temps = self::cpuTemps();
        $out = [];
        foreach (preg_split('/\n\s*\n/', trim($cpuinfo)) as $block) {
            if (!preg_match('/^processor\s*:\s*(\d+)/m', $block, $m)) continue;
            $cpu = (int)$m[1];
            $socket = preg_match('/^physical id\s*:\s*(\d+)/m', $block, $m) ? (int)$m[1] : 0;
            $core = preg_match('/^core id\s*:\s*(\d+)/m', $block, $m) ? (int)$m[1] : $cpu;
            $mhz = preg_match('/^cpu MHz\s*:\s*([\d.]+)/m', $block, $m) ? (int)round((float)$m[1]) : null;
            $model = preg_match('/^model name\s*:\s*(.+)$/m', $block, $m) ? trim($m[1]) : '';
            $out[$socket] ??= ['model' => $model, 'temp' => $temps['packages'][$socket] ?? null, 'cores' => []];
            $out[$socket]['cores'][$core] ??= ['temp' => $temps['cores'][$socket][$core] ?? null, 'threads' => []];
            $out[$socket]['cores'][$core]['threads'][$cpu] = ['mhz' => $mhz, 'pct' => $usage[$cpu] ?? null];
        }
        ksort($out);
        foreach ($out as &$s) ksort($s['cores']);
        return $out;
    }

    public static function top(): string
    {
        $r = Shell::run(['top', '-b', '-n', '1', '-w', '160', '-o', '%CPU']);
        return $r->ok ? implode("\n", array_slice($r->lines(), 0, 40)) : $r->err;
    }

    public static function free(): string
    {
        return Shell::run(['free', '-h'])->out;
    }

    /** Dell OpenManage summary (only if omreport is installed). */
    public static function dell(string $omreport): ?array
    {
        if (!is_executable($omreport)) return null;
        $sections = [];
        foreach (['pwrmonitoring' => 'Power', 'fans' => 'Fans', 'temps' => 'Temperatures', 'pwrsupplies' => 'Power supplies'] as $arg => $label) {
            $r = Shell::sudo([$omreport, 'chassis', $arg]);
            $rows = [];
            $name = null;
            foreach ($r->lines() as $l) {
                if (!str_contains($l, ':')) continue;
                [$k, $v] = array_map('trim', explode(':', $l, 2));
                if (in_array($k, ['Probe Name', 'Name', 'Location'])) { $name = $v; continue; }
                if ($name !== null && in_array($k, ['Reading', 'Status'])) { $rows[] = [$name, $k, $v]; }
            }
            $sections[$label] = $rows;
        }
        return $sections;
    }
}
