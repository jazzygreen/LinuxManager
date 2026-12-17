<?php
declare(strict_types=1);

/**
 * The one place commands get run. Arguments are passed as an argv array
 * (no shell, no quoting problems); sudo is explicit; results are structured.
 */
final class ShellResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly int $code,
        public readonly string $out,
        public readonly string $err,
        public readonly string $cmd,
    ) {}

    /** stdout split into non-empty lines */
    public function lines(): array
    {
        return array_values(array_filter(array_map('rtrim', explode("\n", $this->out)), fn($l) => $l !== ''));
    }

    /** stdout decoded as JSON (or null) */
    public function json(): ?array
    {
        $d = json_decode($this->out, true);
        return is_array($d) ? $d : null;
    }
}

final class Shell
{
    private const PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
    private static ?bool $relayUp = null;

    public static function relaySocket(): string { return getenv('SYSMGR_RELAY') ?: '/run/sysmgr/relay.sock'; }

    /** Is the command relay (sysmgrd.service) reachable from this web server process? */
    public static function relayAvailable(): bool
    {
        if (self::$relayUp === null) self::relay(['op' => 'ping'], 5);
        return (bool)self::$relayUp;
    }

    /**
     * Send one request to the relay. Returns null when the relay is not there (caller falls back to
     * running the command itself), otherwise the decoded answer (which may be ['error' => ...]).
     *
     * The relay matters from Ubuntu 26.04: Apache is sandboxed there, so commands started from PHP
     * cannot read sudoers, see /proc or disks, or make mounts the rest of the system can see.
     */
    private static function relay(array $req, int $timeout): ?array
    {
        if (self::$relayUp === false) return null;
        $fp = @stream_socket_client('unix://' . self::relaySocket(), $errno, $errstr, 3);
        if (!$fp) { self::$relayUp = false; return null; }
        self::$relayUp = true;
        $data = json_encode($req, JSON_INVALID_UTF8_SUBSTITUTE);
        for ($off = 0, $len = strlen($data); $off < $len; $off += $n) {
            $n = @fwrite($fp, substr($data, $off, 65536));
            if ($n === false || $n === 0) { fclose($fp); return ['error' => 'lost connection to the relay']; }
        }
        stream_socket_shutdown($fp, STREAM_SHUT_WR);
        stream_set_timeout($fp, $timeout + 15);
        $raw = stream_get_contents($fp);
        fclose($fp);
        $res = json_decode((string)$raw, true);
        return is_array($res) ? $res : ['error' => 'no answer from the relay'];
    }

    /** Commands that are run with sudo must be listed in etc/sudoers.d/sysmgr (see install.sh). */
    public static function run(array $argv, ?string $stdin = null, bool $sudo = false, int $timeout = 60): ShellResult
    {
        if ($sudo) array_unshift($argv, 'sudo', '-n');
        $argv = array_map('strval', $argv);
        $cmd = implode(' ', array_map('escapeshellarg', $argv));

        $res = self::relay(['op' => 'run', 'argv' => $argv, 'stdin' => $stdin, 'timeout' => $timeout], $timeout);
        if ($res !== null) {
            if (isset($res['error'])) return new ShellResult(false, 126, '', 'relay: ' . $res['error'], $cmd);
            $code = (int)($res['code'] ?? 1);
            return new ShellResult($code === 0, $code, (string)($res['out'] ?? ''), trim((string)($res['err'] ?? '')), $cmd);
        }

        // No relay: run it from this process (fine where the web server is not sandboxed).
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($argv, $spec, $pipes, null, ['LC_ALL' => 'C', 'PATH' => self::PATH]);
        if (!is_resource($proc)) return new ShellResult(false, 127, '', "could not start: $cmd", $cmd);

        if ($stdin !== null) fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = $err = '';
        $deadline = microtime(true) + $timeout;
        while (true) {
            $out .= stream_get_contents($pipes[1]);
            $err .= stream_get_contents($pipes[2]);
            $st = proc_get_status($proc);
            if (!$st['running']) break;
            if (microtime(true) > $deadline) { proc_terminate($proc, 9); $err .= "\n(timed out after {$timeout}s)"; break; }
            usleep(20000);
        }
        $out .= stream_get_contents($pipes[1]);
        $err .= stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
        if (isset($st) && !$st['running'] && $st['exitcode'] !== -1) $code = $st['exitcode'];

        return new ShellResult($code === 0, $code, $out, trim($err), $cmd);
    }

    public static function sudo(array $argv, ?string $stdin = null, int $timeout = 60): ShellResult
    {
        return self::run($argv, $stdin, true, $timeout);
    }

    /**
     * Start a long-running job detached from this request: the steps (each an argv list) run in order,
     * stopping at the first failure, with all output appended to $logfile followed by a
     * "### done (exit N)" line. Returns null on success, or the reason it could not be started.
     */
    public static function job(array $steps, string $logfile): ?string
    {
        $dir = dirname($logfile);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return "cannot create $dir";
        if (!is_writable($dir) || (file_exists($logfile) && !is_writable($logfile))) {
            return "the web server cannot write to $logfile — re-run install.sh to fix ownership of the data directory";
        }
        $steps = array_map(fn($argv) => array_map('strval', $argv), array_values($steps));

        $res = self::relay(['op' => 'job', 'steps' => $steps, 'log' => $logfile], 10);
        if ($res !== null) return isset($res['error']) ? 'relay: ' . $res['error'] : null;

        // No relay: setsid -f forks so we return immediately; the child keeps running after the response ends.
        $chain = implode(' && ', array_map(fn($argv) => implode(' ', array_map('escapeshellarg', $argv)), $steps));
        $argv = ['setsid', '-f', 'sh', '-c', "( $chain ) 2>&1; echo \"### done (exit \$?)\""];
        $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logfile, 'a'], 2 => ['file', $logfile, 'a']];
        $proc = @proc_open($argv, $spec, $pipes, null, ['PATH' => self::PATH]);
        if (!is_resource($proc)) return 'could not start process (' . (error_get_last()['message'] ?? 'proc_open failed') . ')';
        $code = proc_close($proc);
        // -1 just means the launcher was already reaped (common under Apache); the job itself is running.
        return in_array($code, [0, -1], true) ? null : "launcher exited with code $code";
    }

    /**
     * Read a world-readable file (procfs, /etc) without spawning anything. Files under /proc that a
     * sandboxed web server cannot see are fetched through the relay instead.
     */
    public static function file(string $path): ?string
    {
        $s = @file_get_contents($path);
        if ($s !== false) return $s;
        if (str_starts_with($path, '/proc/')) {
            $res = self::relay(['op' => 'read', 'path' => $path], 5);
            if (isset($res['data'])) return (string)$res['data'];
        }
        return null;
    }
}
