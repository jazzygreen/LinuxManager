<?php
declare(strict_types=1);

final class Zfs
{
    public const NAME_RE = '/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/';

    public static function validName(string $n): bool { return (bool)preg_match(self::NAME_RE, $n); }

    /** zpool list — parseable, bytes. */
    public static function pools(): array
    {
        $r = Shell::sudo(['zpool', 'list', '-Hp', '-o', 'name,size,alloc,free,cap,frag,health']);
        $out = [];
        foreach ($r->lines() as $l) {
            [$name, $size, $alloc, $free, $cap, $frag, $health] = array_pad(explode("\t", $l), 7, '');
            $out[] = compact('name', 'health') + ['size' => (int)$size, 'alloc' => (int)$alloc, 'free' => (int)$free, 'cap' => (int)$cap, 'frag' => (int)$frag];
        }
        return $out;
    }

    public static function status(?string $pool = null): string
    {
        $argv = ['zpool', 'status', '-v'];
        if ($pool) $argv[] = $pool;
        $r = Shell::sudo($argv);
        return $r->ok ? $r->out : ($r->err ?: $r->out);
    }

    /** Is a scrub/resilver in progress (for auto-refresh)? */
    public static function busy(): bool
    {
        return (bool)preg_match('/(scrub|resilver) in progress/i', self::status());
    }

    /** Pools visible to `zpool import` but not imported: [name, id, state]. */
    public static function importable(): array
    {
        $r = Shell::sudo(['zpool', 'import']);
        $out = [];
        foreach (preg_split('/\n(?=\s*pool:)/', $r->out) as $block) {
            if (!preg_match('/pool:\s*(\S+)/', $block, $m)) continue;
            preg_match('/\bid:\s*(\d+)/', $block, $id);
            preg_match('/state:\s*(\S+)/', $block, $st);
            $out[] = ['name' => $m[1], 'id' => $id[1] ?? '', 'state' => $st[1] ?? ''];
        }
        return $out;
    }

    /** Whole disks with no filesystem/partitions/holders — candidates for a new pool. */
    public static function freeDisks(): array
    {
        $r = Shell::run(['lsblk', '-J', '-o', 'NAME,PATH,TYPE,SIZE,MODEL,SERIAL,FSTYPE,MOUNTPOINT,TRAN']);
        $byId = [];
        foreach (glob('/dev/disk/by-id/*') ?: [] as $link) {
            $base = basename($link);
            if (str_starts_with($base, 'wwn-') || str_contains($base, '-part') || str_starts_with($base, 'nvme-eui.')) continue;
            $target = realpath($link);
            if ($target && !isset($byId[$target])) $byId[$target] = $link;
        }
        $out = [];
        foreach ($r->json()['blockdevices'] ?? [] as $d) {
            if (($d['type'] ?? '') !== 'disk' || preg_match('/^(loop|fd|zd|sr|zram|ram)/', $d['name'])) continue;
            $busy = !empty($d['fstype']) || !empty($d['mountpoint']) || !empty($d['children']);
            $out[] = ['path' => $d['path'], 'id' => $byId[$d['path']] ?? $d['path'], 'size' => $d['size'] ?? '',
                      'model' => trim((string)($d['model'] ?? '')), 'serial' => trim((string)($d['serial'] ?? '')),
                      'tran' => $d['tran'] ?? '', 'busy' => $busy, 'fstype' => $d['fstype'] ?? ''];
        }
        return $out;
    }


    /** Datasets (top-level only unless $all). */
    public static function datasets(bool $all = false): array
    {
        $argv = ['zfs', 'list', '-Hp', '-o', 'name,used,avail,refer,compressratio,mounted,mountpoint', '-t', 'filesystem'];
        if (!$all) array_push($argv, '-d', '1');
        $r = Shell::sudo($argv);
        $out = [];
        foreach ($r->lines() as $l) {
            $f = array_pad(explode("\t", $l), 7, '');
            $out[] = ['name' => $f[0], 'used' => (int)$f[1], 'avail' => (int)$f[2], 'refer' => (int)$f[3],
                      'ratio' => $f[4], 'mounted' => $f[5] === 'yes', 'mountpoint' => $f[6]];
        }
        return $out;
    }

    /** ARC sizes from kstat, bytes. */
    public static function arc(): array
    {
        $k = [];
        foreach (explode("\n", Shell::file('/proc/spl/kstat/zfs/arcstats') ?? '') as $l) {
            if (preg_match('/^(\w+)\s+\d+\s+(\d+)/', $l, $m)) $k[$m[1]] = (int)$m[2];
        }
        return ['target' => $k['c'] ?? null, 'max' => $k['c_max'] ?? null, 'size' => $k['size'] ?? null,
                'hits' => $k['hits'] ?? 0, 'misses' => $k['misses'] ?? 0];
    }

    public static function action(string $action, string $pool): ShellResult
    {
        if (!self::validName($pool)) return new ShellResult(false, 1, '', 'invalid pool name', '');
        return match ($action) {
            'scrub'      => Shell::sudo(['zpool', 'scrub', $pool]),
            'scrub-stop' => Shell::sudo(['zpool', 'scrub', '-s', $pool]),
            'clear'      => Shell::sudo(['zpool', 'clear', $pool]),
            'import'     => Shell::sudo(['zpool', 'import', '-d', '/dev/disk/by-id', '-f', $pool]),
            'export'     => Shell::sudo(['zpool', 'export', '-f', $pool]),
            'mount'      => Shell::sudo(['zfs', 'mount', '-a']),
            default      => new ShellResult(false, 1, '', "unknown action $action", ''),
        };
    }

    /** zpool create with sane defaults. $disks are /dev/disk/by-id paths from freeDisks(). */
    public static function create(string $name, string $layout, array $disks, array $opts): ShellResult
    {
        $fail = fn(string $m) => new ShellResult(false, 1, '', $m, '');
        if (!self::validName($name) || preg_match('/^c\d/', $name) || in_array($name, ['mirror', 'raidz', 'raidz1', 'raidz2', 'raidz3', 'log', 'spare', 'cache', 'special', 'dedup'], true)) return $fail('invalid pool name');
        if (!in_array($layout, ['', 'mirror', 'raidz', 'raidz2', 'raidz3'], true)) return $fail('unknown layout');
        $min = ['' => 1, 'mirror' => 2, 'raidz' => 3, 'raidz2' => 4, 'raidz3' => 5][$layout];
        if (count($disks) < $min) return $fail("$layout needs at least $min disks");
        $free = array_column(array_filter(self::freeDisks(), fn($d) => !$d['busy'] || !empty($opts['force'])), 'id');
        foreach ($disks as $d) if (!in_array($d, $free, true)) return $fail("$d is not an available disk");

        $argv = ['zpool', 'create'];
        if (!empty($opts['force'])) $argv[] = '-f';
        array_push($argv, '-o', 'ashift=' . (int)($opts['ashift'] ?: 12), '-o', 'autotrim=on');
        array_push($argv, '-O', 'compression=' . ($opts['compression'] ?: 'lz4'), '-O', 'atime=off', '-O', 'xattr=sa', '-O', 'acltype=posixacl', '-O', 'normalization=formD');
        if (!empty($opts['mountpoint'])) {
            if (!preg_match('#^/[A-Za-z0-9._/-]*$#', $opts['mountpoint'])) return $fail('bad mountpoint');
            array_push($argv, '-m', rtrim($opts['mountpoint'], '/') ?: '/');
        }
        $argv[] = $name;
        if ($layout !== '') $argv[] = $layout;
        return Shell::sudo(array_merge($argv, $disks), null, 120);
    }

    // ---- module parameter tuning (zfscfg page) --------------------------------

    public static function params(): array { return Store::get('zfs-params'); }

    public static function currentParam(string $name): ?string
    {
        $v = Shell::file("/sys/module/zfs/parameters/$name");
        return $v === null ? null : trim($v);
    }

    /** Persist to data store + /etc/modprobe.d/zfs.conf; optionally push to /sys now. */
    public static function saveParams(array $rows, bool $apply): array
    {
        $errors = [];
        foreach ($rows as $r) {
            if (!preg_match('/^[a-z0-9_]+$/', $r['param'])) $errors[] = "bad parameter name '{$r['param']}'";
            if (!preg_match('/^-?[0-9]+$/', $r['value'])) $errors[] = "value for {$r['param']} must be an integer";
        }
        if ($errors) return $errors;

        Store::put('zfs-params', $rows);
        $conf = "# managed by sysmgr — edit via the web UI\n";
        foreach ($rows as $r) {
            if (!$r['enabled']) continue;
            if ($r['comment'] !== '') $conf .= "# {$r['comment']}\n";
            $conf .= "options zfs {$r['param']}={$r['value']}\n";
        }
        $w = Helper::write('zfs-modprobe', $conf);
        if (!$w->ok) $errors[] = 'write modprobe conf: ' . $w->err;

        if ($apply) {
            foreach ($rows as $r) {
                if (!$r['enabled']) continue;
                $a = Helper::zfsParam($r['param'], $r['value']);
                if (!$a->ok) $errors[] = "{$r['param']}: " . ($a->err ?: 'not applied');
            }
        }
        return $errors;
    }
}
