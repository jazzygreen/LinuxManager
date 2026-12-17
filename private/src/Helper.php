<?php
declare(strict_types=1);

/**
 * Talks to /usr/local/sbin/sysmgr-helper — the only thing that writes root-owned
 * config files. It knows its own target paths, so nothing here chowns or touches files.
 */
final class Helper
{
    private static ?array $paths = null;

    public static function bin(): string
    {
        global $config;
        return $config['helper'] ?? '/usr/local/sbin/sysmgr-helper';
    }

    public static function installed(): bool { return is_executable(self::bin()); }

    /** key => absolute path, as reported by the helper itself */
    public static function paths(): array
    {
        if (self::$paths !== null) return self::$paths;
        self::$paths = [];
        if (self::installed()) {
            foreach (Shell::run([self::bin(), 'paths'])->lines() as $l) {
                [$k, $v] = array_pad(explode('=', $l, 2), 2, '');
                self::$paths[$k] = $v;
            }
        }
        return self::$paths;
    }

    /** Mirrors the helper's table, for display before it is installed. */
    private const DEFAULTS = ['samba-shares' => '/etc/samba/shares.conf', 'cron' => '/etc/cron.d/sysmgr',
                              'netplan' => '/etc/netplan/99-sysmgr.yaml', 'zfs-modprobe' => '/etc/modprobe.d/zfs.conf'];

    public static function path(string $key): string { return self::paths()[$key] ?? self::DEFAULTS[$key] ?? "(unknown: $key)"; }

    /** Directory check that also works where www-data can't look (e.g. 0750 home directories). */
    public static function isDir(string $path): bool
    {
        if (!str_starts_with($path, '/') || preg_match('/[\r\n\0]/', $path)) return false;
        if (@is_dir($path)) return true;
        return self::installed() && Shell::sudo([self::bin(), 'isdir', $path])->ok;
    }

    public static function write(string $key, string $content): ShellResult
    {
        return Shell::sudo([self::bin(), 'write', $key], $content);
    }

    public static function zfsParam(string $name, string $value): ShellResult
    {
        return Shell::sudo([self::bin(), 'zfs-param', $name, $value]);
    }
}
