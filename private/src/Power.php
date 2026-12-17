<?php
declare(strict_types=1);

final class Power
{
    /** ['type' => 'reboot'|'poweroff'|null, 'at' => unix ts|null] */
    public static function pending(): array
    {
        $r = Shell::run(['busctl', 'get-property', 'org.freedesktop.login1', '/org/freedesktop/login1',
                         'org.freedesktop.login1.Manager', 'ScheduledShutdown']);
        // (st) "reboot" 1700000000000000   (microseconds)
        if (preg_match('/"([a-z-]*)"\s+(\d+)/', $r->out, $m) && $m[1] !== '') {
            return ['type' => $m[1], 'at' => intdiv((int)$m[2], 1000000)];
        }
        return ['type' => null, 'at' => null];
    }

    public static function schedule(string $what, int $minutes): ShellResult
    {
        $minutes = max(0, min(1440, $minutes));
        return match ($what) {
            'reboot'   => Shell::sudo(['shutdown', '-r', "+$minutes"]),
            'poweroff' => Shell::sudo(['shutdown', '-P', "+$minutes"]),
            'cancel'   => Shell::sudo(['shutdown', '-c']),
            default    => new ShellResult(false, 1, '', 'unknown power action', ''),
        };
    }
}
