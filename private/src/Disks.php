<?php
declare(strict_types=1);

/** Physical disks via lsblk -J and smartctl -j (no more counting whitespace-split columns). */
final class Disks
{
    public static function list(): array
    {
        $r = Shell::run(['lsblk', '-J', '-d', '-o', 'NAME,PATH,MODEL,SERIAL,SIZE,TYPE,ROTA,TRAN']);
        $out = [];
        foreach ($r->json()['blockdevices'] ?? [] as $d) {
            if (($d['type'] ?? '') !== 'disk' || str_starts_with($d['name'], 'fd') || str_starts_with($d['name'], 'loop') || str_starts_with($d['name'], 'zd')) continue;
            $out[] = [
                'path'   => $d['path'],
                'model'  => trim((string)($d['model'] ?? '')),
                'serial' => trim((string)($d['serial'] ?? '')),
                'size'   => $d['size'] ?? '',
                'tran'   => $d['tran'] ?? '',
                'rota'   => (bool)($d['rota'] ?? true),
            ];
        }
        return $out;
    }

    /** SMART health + the handful of attributes that actually predict failure. */
    public static function smart(string $dev): array
    {
        $r = Shell::sudo([Helper::bin(), 'smart', $dev]);
        $j = $r->json() ?? [];
        $attr = [];
        foreach ($j['ata_smart_attributes']['table'] ?? [] as $a) {
            $attr[(int)$a['id']] = (int)($a['raw']['value'] ?? 0);
        }
        // SAS/SCSI and NVMe expose different structures; map what we can.
        $scsi = $j['scsi_grown_defect_list'] ?? null;
        $nvme = $j['nvme_smart_health_information_log'] ?? null;
        $scsiUnc = isset($j['scsi_error_counter_log']) ? (int)($j['scsi_error_counter_log']['read']['total_uncorrected_errors'] ?? 0) + (int)($j['scsi_error_counter_log']['write']['total_uncorrected_errors'] ?? 0) : null;

        $temp = $j['temperature']['current'] ?? null;
        $passed = $j['smart_status']['passed'] ?? null;
        $family = $j['model_family'] ?? ($j['scsi_vendor'] ?? '');

        return [
            'available' => isset($j['smart_status']) || isset($j['model_name']),
            'family'    => $family,
            'model'     => $j['model_name'] ?? ($j['scsi_model_name'] ?? ''),
            'serial'    => $j['serial_number'] ?? '',
            'capacity'  => isset($j['user_capacity']['bytes']) ? (int)$j['user_capacity']['bytes'] : null,
            'passed'    => $passed,
            'temp'      => $temp !== null ? (int)$temp : null,
            'realloc'   => $attr[5]   ?? $scsi,
            'reported_uncorr' => $attr[187] ?? ($nvme ? (int)($nvme['media_errors'] ?? 0) : $scsiUnc),
            'cmd_timeout'     => $attr[188] ?? null,
            'pending'   => $attr[197] ?? null,
            'offline_uncorr'  => $attr[198] ?? null,
            'crc'       => $attr[199] ?? ($nvme ? (int)($nvme['num_err_log_entries'] ?? 0) : null),
            'wear'      => $nvme ? (int)($nvme['percentage_used'] ?? 0) : null,
            'hours'     => $j['power_on_time']['hours'] ?? null,
            'rpm'       => $nvme ? 0 : ($j['rotation_rate'] ?? null),
            'error'     => $j['smartctl']['messages'][0]['string'] ?? (($r->code & 0x07) ? ($r->err ?: "smartctl exit {$r->code}") : null),
        ];
    }

    public static function all(): array
    {
        $out = [];
        foreach (self::list() as $d) $out[] = $d + ['smart' => self::smart($d['path'])];
        return $out;
    }

    public static function tempState(?int $t): string
    {
        if ($t === null) return 'muted';
        return $t < 40 ? 'ok' : ($t <= 48 ? 'warn' : 'bad');
    }
}
