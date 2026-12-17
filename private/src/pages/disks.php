<?php
declare(strict_types=1);

$disks = Disks::all();
$failed = array_filter($disks, fn($d) => $d['smart']['passed'] === false);
$warn = array_filter($disks, fn($d) => ($d['smart']['realloc'] ?? 0) > 0 || ($d['smart']['pending'] ?? 0) > 0 || ($d['smart']['offline_uncorr'] ?? 0) > 0);
$temps = array_filter(array_column(array_column($disks, 'smart'), 'temp'), fn($t) => $t !== null);
$hot = $temps ? max($temps) : null;
Html::head('Disks');
?>
<div class="stats">
  <?= Html::stat('Drives', (string)count($disks), count(array_filter($disks, fn($d) => $d['smart']['rpm'] === 0)) . ' SSD/NVMe', null, 'accent') ?>
  <?= Html::stat('SMART failed', (string)count($failed), $failed ? e(implode(', ', array_map(fn($d) => basename($d['path']), $failed))) : 'all passing', null, $failed ? 'bad' : 'ok') ?>
  <?= Html::stat('With bad sectors', (string)count($warn), $warn ? e(implode(', ', array_map(fn($d) => basename($d['path']), $warn))) : 'none reallocated/pending', null, $warn ? 'warn' : 'ok') ?>
  <?= Html::stat('Hottest', $hot === null ? '—' : "$hot<small>°C</small>", 'warn ≥ 40, bad ≥ 49', null, Disks::tempState($hot)) ?>
</div>
<section class="card flush">
<table class="list">
  <thead><tr><th>Device</th><th>Model</th><th>Size</th><th>Serial</th><th>Bus</th><th>Hours</th><th>SMART</th>
      <th title="Reallocated sectors (5)">Realloc</th><th title="Current pending (197)">Pending</th>
      <th title="Offline uncorrectable (198)">Offl&nbsp;unc</th><th title="Reported uncorrectable (187)">Rep&nbsp;unc</th>
      <th title="Command timeout (188)">Cmd&nbsp;t/o</th><th title="UDMA CRC errors (199) — usually cabling">CRC</th><th>Temp</th></tr></thead>
  <tbody>
  <?php foreach ($disks as $d): $s = $d['smart']; ?>
  <tr>
    <td><code><?= e($d['path']) ?></code></td>
    <td><?= e($s['model'] ?: $d['model']) ?><?= $s['family'] ? '<div class="muted">' . e($s['family']) . '</div>' : '' ?></td>
    <td><?= $s['capacity'] ? Html::bytes($s['capacity'], 2) : e($d['size']) ?></td>
    <td><code><?= e($s['serial'] ?: $d['serial']) ?></code></td>
    <td><?= e($d['tran']) ?><?= $s['rpm'] === 0 ? ' · SSD' : ($s['rpm'] ? ' · ' . $s['rpm'] . ' rpm' : '') ?><?= isset($s['wear']) && $s['wear'] !== null ? '<div class="muted">' . $s['wear'] . '% worn</div>' : '' ?></td>
    <td><?= $s['hours'] !== null ? number_format($s['hours']) : '—' ?></td>
    <td><?php if ($s['passed'] === null) echo Html::badge('n/a', 'muted'); else echo Html::badge($s['passed'] ? 'PASSED' : 'FAILED', $s['passed'] ? 'ok' : 'bad'); ?></td>
    <td><?= Html::count($s['realloc']) ?></td>
    <td><?= Html::count($s['pending']) ?></td>
    <td><?= Html::count($s['offline_uncorr']) ?></td>
    <td><?= Html::count($s['reported_uncorr']) ?></td>
    <td><?= Html::count($s['cmd_timeout']) ?></td>
    <td><?= Html::count($s['crc']) ?></td>
    <td><?= $s['temp'] === null ? '—' : Html::badge($s['temp'] . ' °C', Disks::tempState($s['temp'])) ?></td>
  </tr>
  <?php if ($s['error']): ?><tr><td colspan="14" class="muted">⚠ <?= e($s['error']) ?></td></tr><?php endif ?>
  <?php endforeach ?>
  <?php if (!$disks): ?><tr><td colspan="14" class="empty">No disks found.</td></tr><?php endif ?>
  </tbody>
</table>
</section>
<?php Html::foot();
