<?php
declare(strict_types=1);

final class Mounts
{
    /** Partitions (and whole disks with a filesystem) from lsblk -J. */
    public static function list(): array
    {
        $r = Shell::run(['lsblk', '-J', '-o', 'NAME,PATH,TYPE,SIZE,RO,RM,FSTYPE,LABEL,MOUNTPOINT']);
        $out = [];
        $walk = function (array $devs) use (&$walk, &$out) {
            foreach ($devs as $d) {
                $name = $d['name'] ?? '';
                if (str_starts_with($name, 'loop') || str_starts_with($name, 'fd')) continue;
                if (($d['type'] ?? '') === 'part' || !empty($d['fstype'])) {
                    $out[] = [
                        'path' => $d['path'], 'size' => $d['size'] ?? '', 'ro' => (bool)($d['ro'] ?? false),
                        'rm' => (bool)($d['rm'] ?? false), 'fstype' => $d['fstype'] ?? '', 'label' => $d['label'] ?? '',
                        'mountpoint' => $d['mountpoint'] ?? null,
                    ];
                }
                if (!empty($d['children'])) $walk($d['children']);
            }
        };
        $walk($r->json()['blockdevices'] ?? []);
        return $out;
    }

    public static function validDevice(string $dev): bool
    {
        return preg_match('#^/dev/[A-Za-z0-9/_-]+$#', $dev) && is_file($dev) === false && file_exists($dev);
    }

    public static function mount(string $dev, string $target, string $fstype, string $root): ShellResult
    {
        if (!self::validDevice($dev)) return new ShellResult(false, 1, '', "not a block device: $dev", '');
        $target = rtrim($target, '/');
        if (!preg_match('#^' . preg_quote($root, '#') . '/[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $target)) {
            return new ShellResult(false, 1, '', "mountpoint must be under $root", '');
        }
        if ($fstype !== '' && !preg_match('/^[a-z0-9]+$/', $fstype)) return new ShellResult(false, 1, '', 'bad fstype', '');
        $argv = [Helper::bin(), 'mount', $dev, $target];   // the helper creates the directory and re-checks all of this
        if ($fstype !== '') $argv[] = $fstype;
        return Shell::sudo($argv);
    }

    public static function umount(string $dev): ShellResult
    {
        if (!self::validDevice($dev)) return new ShellResult(false, 1, '', "not a block device: $dev", '');
        return Shell::sudo([Helper::bin(), 'umount', $dev]);
    }
}
