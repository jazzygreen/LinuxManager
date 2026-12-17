<?php
declare(strict_types=1);

/** JSON documents in the private data/ dir (replaces the colon-separated *.conf files). */
final class Store
{
    private static function path(string $name): string
    {
        if (!preg_match('/^[a-z0-9_-]+$/', $name)) throw new InvalidArgumentException("bad store name $name");
        return SYSMGR_DATA . "/$name.json";
    }

    public static function get(string $name, array $default = []): array
    {
        $p = self::path($name);
        if (!is_file($p)) return $default;
        $d = json_decode((string)file_get_contents($p), true);
        return is_array($d) ? $d : $default;
    }

    public static function put(string $name, array $data): void
    {
        $p = self::path($name);
        if (!is_dir(SYSMGR_DATA)) mkdir(SYSMGR_DATA, 0750, true);
        $tmp = $p . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
        rename($tmp, $p);
    }

    /** Read rows posted as parallel arrays (name="field[]") into a list of assoc rows. */
    public static function rows(array $fields, string $keyField): array
    {
        $out = [];
        foreach (array_keys((array)($_POST[$keyField] ?? [])) as $i) {
            $row = [];
            foreach ($fields as $f => $type) {
                $v = $_POST[$f][$i] ?? null;
                $row[$f] = match ($type) {
                    'bool'  => $v !== null && $v !== '' && $v !== '0',
                    'int'   => (int)$v,
                    default => trim((string)$v),
                };
            }
            if ($row[$keyField] !== '') $out[] = $row;
        }
        return $out;
    }
}
