<?php
declare(strict_types=1);

/** Jobs live in data/cron.json and are rendered to /etc/cron.d/sysmgr by the helper. */
final class Cron
{
    public const FIELDS = ['enabled' => 'bool', 'min' => 'str', 'hour' => 'str', 'dom' => 'str',
                           'mon' => 'str', 'dow' => 'str', 'user' => 'str', 'cmd' => 'str'];

    public static function jobs(): array { return Store::get('cron'); }

    public static function validate(array $rows): array
    {
        $errors = [];
        foreach ($rows as $i => $r) {
            $n = $i + 1;
            foreach (['min', 'hour', 'dom', 'mon', 'dow'] as $f) {
                if ($r[$f] !== '' && !preg_match('#^[0-9*,/-]+$#', $r[$f])) $errors[] = "job $n: bad $f field '{$r[$f]}'";
            }
            if (!preg_match(Users::NAME_RE, $r['user'])) $errors[] = "job $n: bad user '{$r['user']}'";
            if (preg_match('/[\r\n%]/', $r['cmd'])) $errors[] = "job $n: command may not contain newlines or %";
        }
        return $errors;
    }

    public static function render(array $rows): string
    {
        $c = "# managed by sysmgr — edit via the web UI, not here\nSHELL=/bin/sh\nPATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n\n";
        foreach ($rows as $r) {
            $f = fn($k) => $r[$k] === '' ? '*' : $r[$k];
            $line = implode(' ', [$f('min'), $f('hour'), $f('dom'), $f('mon'), $f('dow'), $r['user'], $r['cmd']]);
            $c .= ($r['enabled'] ? '' : '# disabled: ') . $line . "\n";
        }
        return $c;
    }

    public static function save(array $rows): array
    {
        $errors = self::validate($rows);
        if ($errors) return $errors;
        Store::put('cron', $rows);
        $w = Helper::write('cron', self::render($rows));
        return $w->ok ? [] : ['write cron file: ' . $w->err];
    }
}
