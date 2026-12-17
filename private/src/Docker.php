<?php
declare(strict_types=1);

/** Basic Docker container/image management over the docker CLI (sudo, allowlisted in sudoers). */
final class Docker
{
    public const NAME_RE = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/';
    public const IMAGE_RE = '#^[a-z0-9][a-z0-9._/:@-]{0,255}$#';

    public static function installed(): bool { return is_executable('/usr/bin/docker'); }

    /** null = not installed, false = daemon not reachable, array = version info */
    public static function info(): null|false|array
    {
        if (!self::installed()) return null;
        $r = Shell::sudo(['docker', 'version', '--format', '{{json .}}'], null, 10);
        $j = $r->json();
        if (!$r->ok || !isset($j['Server'])) return false;
        return ['server' => $j['Server']['Version'] ?? '?', 'client' => $j['Client']['Version'] ?? '?'];
    }

    /** One JSON object per line → list of arrays. */
    private static function jsonl(ShellResult $r): array
    {
        $out = [];
        foreach ($r->lines() as $l) { $d = json_decode($l, true); if (is_array($d)) $out[] = $d; }
        return $out;
    }

    public static function containers(): array
    {
        $stats = [];
        foreach (self::jsonl(Shell::sudo(['docker', 'stats', '--no-stream', '--format', '{{json .}}'], null, 20)) as $s) {
            $stats[$s['Name'] ?? ''] = ['cpu' => $s['CPUPerc'] ?? '', 'mem' => $s['MemUsage'] ?? '', 'mem_pct' => $s['MemPerc'] ?? '', 'net' => $s['NetIO'] ?? ''];
        }
        $out = [];
        foreach (self::jsonl(Shell::sudo(['docker', 'ps', '-a', '--format', '{{json .}}'])) as $c) {
            $labels = [];
            foreach (explode(',', $c['Labels'] ?? '') as $kv) { if (str_contains($kv, '=')) { [$k, $v] = explode('=', $kv, 2); $labels[$k] = $v; } }
            $out[] = [
                'id' => $c['ID'] ?? '', 'name' => $c['Names'] ?? '', 'image' => $c['Image'] ?? '',
                'state' => $c['State'] ?? '', 'status' => $c['Status'] ?? '',
                'ports' => self::ports($c['Ports'] ?? ''), 'created' => $c['RunningFor'] ?? '',
                'project' => $labels['com.docker.compose.project'] ?? '',
                'stats' => $stats[$c['Names'] ?? ''] ?? null,
            ];
        }
        usort($out, fn($a, $b) => [$a['state'] !== 'running', $a['name']] <=> [$b['state'] !== 'running', $b['name']]);
        return $out;
    }

    /** "0.0.0.0:8080->80/tcp, :::8080->80/tcp" → ["8080→80/tcp"] (dedup v4/v6). */
    private static function ports(string $s): array
    {
        $out = [];
        foreach (explode(',', $s) as $p) {
            $p = trim($p);
            if ($p === '') continue;
            if (preg_match('/^(?:\[?[0-9a-f:.]*\]?):(\d+)->(\d+\/\w+)$/', $p, $m)) $out["{$m[1]}→{$m[2]}"] = true;
            else $out[$p] = true;
        }
        return array_keys($out);
    }

    public static function images(): array
    {
        $out = [];
        foreach (self::jsonl(Shell::sudo(['docker', 'images', '--format', '{{json .}}'])) as $i) {
            $out[] = ['id' => $i['ID'] ?? '', 'repo' => $i['Repository'] ?? '', 'tag' => $i['Tag'] ?? '', 'size' => $i['Size'] ?? '', 'created' => $i['CreatedSince'] ?? ''];
        }
        return $out;
    }

    public static function diskUsage(): array
    {
        $out = [];
        foreach (self::jsonl(Shell::sudo(['docker', 'system', 'df', '--format', '{{json .}}'])) as $d) {
            $out[] = ['type' => $d['Type'] ?? '', 'total' => $d['TotalCount'] ?? '', 'active' => $d['Active'] ?? '', 'size' => $d['Size'] ?? '', 'reclaimable' => $d['Reclaimable'] ?? ''];
        }
        return $out;
    }

    public static function logs(string $name, int $tail = 200): string
    {
        if (!preg_match(self::NAME_RE, $name)) return 'invalid container name';
        $r = Shell::sudo(['docker', 'logs', '--tail', (string)max(10, min(5000, $tail)), '--timestamps', $name], null, 20);
        return $r->out . ($r->err ? "\n" . $r->err : '');   // docker logs sends the container's stderr to our stderr
    }

    public static function inspect(string $name): string
    {
        if (!preg_match(self::NAME_RE, $name)) return '';
        $r = Shell::sudo(['docker', 'inspect', $name]);
        $j = json_decode($r->out, true)[0] ?? null;
        if (!$j) return $r->err;
        $keep = ['Id' => $j['Id'] ?? '', 'Created' => $j['Created'] ?? '', 'Path' => $j['Path'] ?? '', 'Args' => $j['Args'] ?? [],
                 'State' => $j['State'] ?? [], 'Image' => $j['Config']['Image'] ?? '', 'RestartPolicy' => $j['HostConfig']['RestartPolicy'] ?? [],
                 'Env' => $j['Config']['Env'] ?? [], 'Mounts' => array_map(fn($m) => ($m['Source'] ?? $m['Name'] ?? '?') . ' → ' . ($m['Destination'] ?? '') . (($m['RW'] ?? true) ? '' : ' (ro)'), $j['Mounts'] ?? []),
                 'Ports' => $j['HostConfig']['PortBindings'] ?? [], 'Networks' => array_keys($j['NetworkSettings']['Networks'] ?? [])];
        return json_encode($keep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public static function action(string $action, string $name): ShellResult
    {
        if (!preg_match(self::NAME_RE, $name)) return new ShellResult(false, 1, '', 'invalid container name', '');
        return match ($action) {
            'start'   => Shell::sudo(['docker', 'start', $name]),
            'stop'    => Shell::sudo(['docker', 'stop', $name], null, 60),
            'restart' => Shell::sudo(['docker', 'restart', $name], null, 60),
            'remove'  => Shell::sudo(['docker', 'rm', '-f', $name]),
            default   => new ShellResult(false, 1, '', "unknown action $action", ''),
        };
    }

    public static function removeImage(string $id): ShellResult
    {
        if (!preg_match('/^[a-f0-9]{8,64}$/', $id)) return new ShellResult(false, 1, '', 'invalid image id', '');
        return Shell::sudo(['docker', 'rmi', $id]);
    }

    public static function prune(): ShellResult { return Shell::sudo(['docker', 'system', 'prune', '-f'], null, 120); }

    // ---- per-container CPU / memory limits ---------------------------------------
    // Applied live with `docker update`. The wanted values are also kept in data/docker-limits.json,
    // because a container that gets recreated (compose up after a pull or edit) comes back without them.

    /** What the host has to give: ['cpus' => logical CPU count, 'mem' => bytes]. */
    public static function hostCapacity(): array
    {
        static $c = null;
        return $c ??= ['cpus' => max(1, preg_match_all('/^processor\s*:/m', Shell::file('/proc/cpuinfo') ?? '')), 'mem' => System::meminfo()['total']];
    }

    /** "2g", "512m", "1.5 GiB", "2048" (bytes) → bytes; null if not understood. */
    public static function parseMem(string $s): ?int
    {
        if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s*([kmgt]?)i?b?\s*$/i', $s, $m)) return null;
        $mult = ['' => 1, 'k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3, 't' => 1024 ** 4][strtolower($m[2])];
        return (int)round((float)$m[1] * $mult);
    }

    /**
     * Limits currently in force, from docker inspect: [name => ['cpus' => ?float, 'mem' => ?int bytes]].
     * null means unlimited (which includes "set to everything the host has").
     */
    public static function limits(array $names): array
    {
        $names = array_values(array_filter($names, fn($n) => preg_match(self::NAME_RE, $n)));
        if (!$names) return [];
        $fmt = '{{.Name}}|{{.HostConfig.NanoCpus}}|{{.HostConfig.CpuQuota}}|{{.HostConfig.CpuPeriod}}|{{.HostConfig.Memory}}';
        $r = Shell::sudo(array_merge(['docker', 'inspect', '--format', $fmt], $names), null, 20);
        $cap = self::hostCapacity();
        $out = [];
        foreach ($r->lines() as $l) {
            $f = explode('|', $l);
            if (count($f) < 5) continue;
            $cpus = (int)$f[1] > 0 ? (int)$f[1] / 1e9 : ((int)$f[2] > 0 ? (int)$f[2] / ((int)$f[3] ?: 100000) : 0.0);
            $mem = (int)$f[4];
            $out[ltrim($f[0], '/')] = ['cpus' => $cpus > 0 && $cpus < $cap['cpus'] ? round($cpus, 2) : null,
                                       'mem'  => $mem > 0 && $mem < $cap['mem'] ? $mem : null];
        }
        return $out;
    }

    /** Wanted limits as saved from the form: [name => ['cpus' => ?float, 'mem' => ?int]]. */
    public static function wantedLimits(): array { return Store::get('docker-limits'); }

    public static function sameLimits(?array $a, ?array $b): bool
    {
        $a ??= ['cpus' => null, 'mem' => null]; $b ??= ['cpus' => null, 'mem' => null];
        return abs((float)$a['cpus'] - (float)$b['cpus']) < 0.005 && (int)$a['mem'] === (int)$b['mem'];
    }

    /**
     * Set (or clear, with empty strings) the limits on a container and remember them.
     * Docker cannot remove a limit from an existing container, so "no limit" is applied as
     * "everything the host has" — the same thing in practice.
     */
    public static function setLimits(string $name, string $cpus, string $mem): ?string
    {
        if (!preg_match(self::NAME_RE, $name)) return 'invalid container name';
        $cap = self::hostCapacity();
        $cpus = trim($cpus); $mem = trim($mem);
        $wantCpus = null; $wantMem = null;
        if ($cpus !== '') {
            if (!is_numeric($cpus) || (float)$cpus < 0.01) return 'CPUs must be a number of at least 0.01';
            if ((float)$cpus > $cap['cpus']) return "CPUs cannot exceed the host's {$cap['cpus']}";
            $wantCpus = round((float)$cpus, 2);
        }
        if ($mem !== '') {
            $wantMem = self::parseMem($mem);
            if ($wantMem === null) return 'Memory must look like 512m, 2g or 1.5g';
            if ($wantMem < 6 * 1024 ** 2) return 'Memory limit must be at least 6m';
        }
        $argv = ['docker', 'update', '--cpus', (string)($wantCpus ?? $cap['cpus']),
                 '--memory', (string)($wantMem ?? $cap['mem']), '--memory-swap', $wantMem === null ? '-1' : (string)$wantMem, $name];
        $r = Shell::sudo($argv, null, 30);
        if (!$r->ok) return trim($r->err ?: $r->out) ?: 'docker update failed';

        $all = self::wantedLimits();
        if ($wantCpus === null && $wantMem === null) unset($all[$name]); else $all[$name] = ['cpus' => $wantCpus, 'mem' => $wantMem];
        ksort($all);
        Store::put('docker-limits', $all);
        return null;
    }

    /** Put the remembered limits back on a container that was recreated. */
    public static function reapplyLimits(string $name): ?string
    {
        $w = self::wantedLimits()[$name] ?? null;
        if (!$w) return 'no saved limits for this container';
        return self::setLimits($name, $w['cpus'] === null ? '' : (string)$w['cpus'], $w['mem'] === null ? '' : (string)$w['mem']);
    }

    /** Bytes → the shortest exact form the memory box accepts back (4g, 512m, or plain bytes). */
    public static function memInput(?int $bytes): string
    {
        if (!$bytes) return '';
        if ($bytes % (1024 ** 3) === 0) return intdiv($bytes, 1024 ** 3) . 'g';
        if ($bytes % (1024 ** 2) === 0) return intdiv($bytes, 1024 ** 2) . 'm';
        return (string)$bytes;
    }

    public static function limitText(?array $l): string
    {
        if (!$l || ($l['cpus'] === null && $l['mem'] === null)) return '';
        $p = [];
        if ($l['cpus'] !== null) $p[] = rtrim(rtrim(number_format((float)$l['cpus'], 2), '0'), '.') . ' CPU';
        if ($l['mem'] !== null) $p[] = Html::bytes((int)$l['mem']);
        return implode(' · ', $p);
    }

    // ---- long-running pull, streamed via data/docker.log (same pattern as apt) ----
    public static function log(): string { return SYSMGR_DATA . '/docker.log'; }

    public static function pulling(): bool
    {
        $log = self::log();
        if (!is_file($log) || (time() - filemtime($log)) > 900) return false;
        preg_match_all('/^### .*$/m', (string)file_get_contents($log), $m);
        $last = end($m[0]);
        return $last !== false && !str_starts_with($last, '### done');
    }

    public static function pull(string $image): ?string
    {
        if (!preg_match(self::IMAGE_RE, $image)) return 'invalid image reference';
        if (self::pulling()) return 'a pull is already running';
        @unlink(self::log());
        file_put_contents(self::log(), "### " . date('Y-m-d H:i:s') . " docker pull $image\n");
        $err = Shell::job([['sudo', '-n', 'docker', 'pull', $image]], self::log());
        return $err === null ? null : "could not start pull: $err";
    }

    // ---- compose stacks ---------------------------------------------------------
    public const STACK_RE = '/^[a-z0-9][a-z0-9_-]{0,63}$/';
    private const COMPOSE_FILES = ['compose.yaml', 'compose.yml', 'docker-compose.yaml', 'docker-compose.yml'];

    public static function composeRoot(): string { return Helper::paths()['compose-root'] ?? '/opt/stacks'; }

    /** Stacks = sub-dirs of the compose root with a compose file, merged with whatever `docker compose ls` reports. */
    public static function stacks(): array
    {
        $root = self::composeRoot();
        $byName = [];
        foreach (glob("$root/*", GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if (!preg_match(self::STACK_RE, $name)) continue;
            $file = null;
            foreach (self::COMPOSE_FILES as $f) if (file_exists("$dir/$f")) { $file = "$dir/$f"; break; }
            if (!$file) continue;
            $byName[$name] = ['name' => $name, 'dir' => $dir, 'file' => $file, 'managed' => true, 'status' => 'not created', 'running' => 0, 'total' => 0,
                              'link' => is_link($dir) ? readlink($dir) : null];
        }
        // `compose ls --format json` prints one array, not JSONL. Match on the config file's real path,
        // not the project name: a `name:` key or COMPOSE_PROJECT_NAME can differ from the folder name.
        $byFile = [];
        foreach ($byName as $k => $row) { $rp = realpath($row['file']); if ($rp) $byFile[$rp] = $k; }
        $ls = Shell::sudo(['docker', 'compose', 'ls', '-a', '--format', 'json'], null, 20)->json() ?? [];
        foreach ($ls as $p) {
            $project = $p['Name'] ?? '';
            $file = explode(',', $p['ConfigFiles'] ?? '')[0];
            $rp = realpath($file) ?: $file;
            $key = $byFile[$rp] ?? null;
            if ($key === null && isset($byName[$project]) && $byName[$project]['managed'] && !isset($byName[$project]['project'])) $key = $project;
            $row = $key !== null ? $byName[$key] : ['name' => $project, 'dir' => dirname($file), 'file' => $file, 'managed' => false, 'link' => null];
            $row['project'] = $project;
            $row['status'] = $p['Status'] ?? '';
            $row['running'] = preg_match('/running\((\d+)\)/', $row['status'], $m) ? (int)$m[1] : 0;
            if (preg_match('/exited\((\d+)\)/', $row['status'], $m)) $row['exited'] = (int)$m[1];
            $byName[$key ?? $project] = $row;
        }
        ksort($byName);
        return array_values($byName);
    }

    public static function stackDir(string $name): ?string
    {
        if (!preg_match(self::STACK_RE, $name)) return null;
        $dir = self::composeRoot() . "/$name";
        return is_dir($dir) ? $dir : null;
    }

    /** Compose file contents, or null if unreadable (www-data needs read access to the stack dir). */
    public static function stackFile(string $name): ?array
    {
        $dir = self::stackDir($name);
        if (!$dir) return null;
        foreach (self::COMPOSE_FILES as $f) {
            if (file_exists("$dir/$f")) { $c = @file_get_contents("$dir/$f"); return ['path' => "$dir/$f", 'content' => $c === false ? null : $c]; }
        }
        return ['path' => "$dir/compose.yaml", 'content' => ''];
    }

    public static function saveStack(string $name, string $yaml): ?string
    {
        if (!preg_match(self::STACK_RE, $name)) return 'bad stack name (lowercase letters, digits, - _)';
        if (trim($yaml) === '' || !preg_match('/^\s*services\s*:/m', $yaml)) return 'compose file needs a top-level "services:" key';
        $w = Shell::sudo([Helper::bin(), 'compose-write', $name], str_replace("\r\n", "\n", $yaml));
        if (!$w->ok) return 'write failed: ' . $w->err;
        $dir = self::composeRoot() . "/$name";
        $v = Shell::sudo(['docker', 'compose', '--project-directory', $dir, 'config', '-q'], null, 30);
        return $v->ok ? null : 'saved, but compose rejected it: ' . trim($v->err);
    }

    /** Bring an existing stack folder (compose file + its data folders) under the compose root. */
    public static function adoptStack(string $name, string $path, string $mode): ?string
    {
        if (!preg_match(self::STACK_RE, $name)) return 'bad stack name (lowercase letters, digits, - _)';
        if (!str_starts_with($path, '/') || preg_match('/[\r\n]/', $path)) return 'path must be absolute';
        if (!in_array($mode, ['link', 'move'], true)) return 'bad mode';
        $r = Shell::sudo([Helper::bin(), "compose-$mode", $name, rtrim($path, '/')]);
        return $r->ok ? null : ($r->err ?: 'adopt failed');
    }

    /** Relative bind-mount sources in a compose file ("- ./config:/etc/app", "source: ./data"). */
    public static function relativeBindDirs(string $yaml): array
    {
        preg_match_all('#(?:^\s*-\s*|source:\s*)["\']?\./([A-Za-z0-9._][A-Za-z0-9._/-]*?)["\']?(?=:|\s*$)#m', $yaml, $m);
        $dirs = [];
        foreach ($m[1] as $d) if (!str_contains($d, '..') && !preg_match('/\.(ya?ml|env|conf|json|toml|ini|txt|pem|key|crt|db|sqlite3?)$/', $d)) $dirs[rtrim($d, '/')] = true;
        return array_keys($dirs);
    }

    public static function ensureBindDirs(string $name, string $yaml): array
    {
        $made = [];
        foreach (self::relativeBindDirs($yaml) as $rel) {
            $dir = self::stackDir($name);
            if ($dir && is_dir("$dir/$rel")) continue;
            if (Shell::sudo([Helper::bin(), 'compose-mkdir', $name, $rel])->ok) $made[] = $rel;
        }
        return $made;
    }

    public const STACK_ACTIONS = ['up' => 'Up', 'down' => 'Down', 'restart' => 'Restart', 'stop' => 'Stop', 'pull' => 'Pull', 'update' => 'Pull & up'];

    /** Runs detached, output to the shared docker log. */
    public static function composeAction(string $name, string $action): ?string
    {
        $dir = self::stackDir($name);
        if (!$dir) return 'unknown stack';
        if (!isset(self::STACK_ACTIONS[$action])) return 'unknown action';
        if (self::pulling()) return 'another docker job is still running';
        $compose = fn(string ...$args) => array_merge(['sudo', '-n', 'docker', 'compose', '--project-directory', $dir], $args);
        $steps = match ($action) {
            'up'      => [$compose('up', '-d', '--remove-orphans')],
            'down'    => [$compose('down')],
            'restart' => [$compose('restart')],
            'stop'    => [$compose('stop')],
            'pull'    => [$compose('pull')],
            'update'  => [$compose('pull'), $compose('up', '-d', '--remove-orphans')],
        };
        @unlink(self::log());
        file_put_contents(self::log(), "### " . date('Y-m-d H:i:s') . " compose $action $name\n");
        $err = Shell::job($steps, self::log());
        return $err === null ? null : "could not start job: $err";
    }
}
