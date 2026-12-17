<?php
declare(strict_types=1);

final class Users
{
    public const NAME_RE = '/^[a-z_][a-z0-9_-]{0,31}$/';

    /** Local accounts in the normal-user UID range, with Samba status. */
    public static function list(): array
    {
        $samba = [];
        foreach (Shell::sudo(['pdbedit', '-L'])->lines() as $l) $samba[explode(':', $l)[0]] = true;

        $out = [];
        foreach (Shell::run(['getent', 'passwd'])->lines() as $l) {
            $f = explode(':', $l);
            $uid = (int)($f[2] ?? -1);
            if ($uid < 1000 || $uid >= 60000) continue;
            $groups = trim(Shell::run(['id', '-Gn', $f[0]])->out);
            $out[] = ['name' => $f[0], 'uid' => $uid, 'home' => $f[5] ?? '', 'shell' => $f[6] ?? '',
                      'groups' => $groups, 'samba' => isset($samba[$f[0]])];
        }
        return $out;
    }

    public static function create(string $name, string $pass, array $config): ShellResult
    {
        if (!preg_match(self::NAME_RE, $name)) return new ShellResult(false, 1, '', 'invalid username', '');
        if (strlen($pass) < 4) return new ShellResult(false, 1, '', 'password too short', '');
        $exists = Shell::run(['id', '-u', $name])->ok;
        if (!$exists) {
            $argv = ['useradd', '-m', '-s', $config['users']['shell'] ?? '/usr/sbin/nologin'];
            if (!empty($config['users']['primary_group'])) array_push($argv, '-g', $config['users']['primary_group']);
            if (!empty($config['users']['groups'])) array_push($argv, '-G', implode(',', $config['users']['groups']));
            $argv[] = $name;
            $r = Shell::sudo($argv);
            if (!$r->ok) return $r;
        }
        return self::setPassword($name, $pass);
    }

    /** Password is fed on stdin — never on a command line. */
    public static function setPassword(string $name, string $pass): ShellResult
    {
        if (!preg_match(self::NAME_RE, $name)) return new ShellResult(false, 1, '', 'invalid username', '');
        return Shell::sudo(['smbpasswd', '-s', '-a', $name], "$pass\n$pass\n");
    }

    public static function delete(string $name): ShellResult
    {
        if (!preg_match(self::NAME_RE, $name)) return new ShellResult(false, 1, '', 'invalid username', '');
        Shell::sudo(['smbpasswd', '-x', $name]);
        return Shell::sudo(['userdel', '-r', $name]);
    }
}
