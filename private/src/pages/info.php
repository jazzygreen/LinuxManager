<?php
declare(strict_types=1);

$v = System::vitals();
$m = $v['memory'];
$dell = System::dell($config['paths']['omreport'] ?? '/opt/dell/srvadmin/bin/omreport');
$pools = Zfs::pools();
$memPct = $m['total'] ? 100 * $m['used'] / $m['total'] : 0;
$cpuState = $v['cpu_pct'] < 70 ? 'ok' : ($v['cpu_pct'] < 90 ? 'warn' : 'bad');
$poolBad = array_filter($pools, fn($p) => $p['health'] !== 'ONLINE');
$topo = System::cpuTopology();
$nCores = array_sum(array_map(fn($sk) => count($sk['cores']), $topo));
$nThreads = array_sum(array_map(fn($sk) => array_sum(array_map(fn($c) => count($c['threads']), $sk['cores'])), $topo));
$pkgTemps = array_filter(array_map(fn($sk) => $sk['temp'], $topo), fn($t) => $t && $t['temp'] !== null);
$coreTemps = [];
foreach ($topo as $sk) foreach ($sk['cores'] as $c) if ($c['temp'] && $c['temp']['temp'] !== null) $coreTemps[] = $c['temp'];
$allTemps = array_merge(array_values($pkgTemps), $coreTemps);
$hottest = $allTemps ? array_reduce($allTemps, fn($a, $b) => $a === null || $b['temp'] > $a['temp'] ? $b : $a) : null;
$deg = fn(?array $t) => $t && $t['temp'] !== null ? round($t['temp']) . ' °C' : null;

Html::head('Overview');
?>
<div class="stats">
  <?= Html::stat('CPU', number_format($v['cpu_pct'], 1) . '<small>%</small>', 'load ' . e(implode(' · ', $v['load'])), $v['cpu_pct'], $cpuState) ?>
  <?= Html::stat('Memory', Html::bytes($m['used']) . '<small>/ ' . Html::bytes($m['total']) . '</small>', Html::bytes($m['avail']) . ' available · swap ' . Html::bytes($m['swap_used']), $memPct, $memPct < 85 ? 'ok' : 'warn') ?>
  <?php if ($hottest): ?><?= Html::stat('CPU temp', round($hottest['temp']) . '<small>°C</small>',
        $pkgTemps ? e(implode(' · ', array_map(fn($k, $t) => "socket $k: " . round($t['temp']) . '°', array_keys($pkgTemps), $pkgTemps))) : 'hottest core', null, System::tempState($hottest)) ?><?php endif ?>
  <?= Html::stat('Uptime', e($v['uptime']), e($v['kernel']), null, 'accent') ?>
  <?= Html::stat('Storage', count($pools) . '<small>pool' . (count($pools) === 1 ? '' : 's') . '</small>',
        $pools ? ($poolBad ? e(implode(', ', array_map(fn($p) => "{$p['name']} {$p['health']}", $poolBad))) : 'all ONLINE') : 'no pools', null, $pools ? ($poolBad ? 'bad' : 'ok') : 'muted') ?>
</div>

<div class="grid">
<section class="card">
  <h2>Host</h2>
  <table class="kv">
    <tr><th>Hostname</th><td><b><?= e($v['hostname']) ?></b></td></tr>
    <tr><th>Machine</th><td><?= e($v['machine']) ?></td></tr>
    <tr><th>Processor</th><td><?= e($v['cpu']) ?><div class="muted"><?= count($topo) ?> socket<?= count($topo) === 1 ? '' : 's' ?> · <?= $nCores ?> cores · <?= $nThreads ?> threads</div></td></tr>
    <tr><th>Distro</th><td><?= e($v['distro']) ?></td></tr>
    <tr><th>Kernel</th><td><?= e($v['kernel']) ?></td></tr>
    <tr><th>Timezone</th><td><?= e(date_default_timezone_get()) ?> · <?= date('H:i T') ?></td></tr>
  </table>
</section>

<?php if ($dell): ?>
<section class="card">
  <h2>Dell hardware</h2>
  <?php foreach ($dell as $label => $rows): if (!$rows) continue; ?>
  <h3><?= e($label) ?></h3>
  <table class="list">
    <?php foreach ($rows as [$name, $k, $val]): ?>
    <tr><td><?= e($name) ?></td><td class="muted"><?= e($k) ?></td><td><?= e($val) ?></td></tr>
    <?php endforeach ?>
  </table>
  <?php endforeach ?>
</section>
<?php endif ?>
</div>

<details class="card">
<summary>CPU cores <span class="muted" style="font-weight:400"><?= $nCores ?> cores · <?= $nThreads ?> threads<?= $v['cpu_mhz'] ? ' · ' . number_format(min($v['cpu_mhz'])) . '–' . number_format(max($v['cpu_mhz'])) . ' MHz' : '' ?><?= $hottest ? ' · hottest ' . $deg($hottest) : '' ?></span></summary>
<?php $maxMhz = $v['cpu_mhz'] ? max(max($v['cpu_mhz']), 1) : 1; foreach ($topo as $sid => $sk): ?>
  <div class="socket">
    <h3>Socket <?= $sid ?> <span><?= e($sk['model']) ?></span>
      <?= $sk['temp'] && $sk['temp']['temp'] !== null ? Html::badge('package ' . $deg($sk['temp']), System::tempState($sk['temp'])) : '' ?></h3>
    <div class="cores">
    <?php foreach ($sk['cores'] as $cid => $c): $ts = System::tempState($c['temp']); ?>
      <div class="core <?= $ts ?>">
        <div class="core-head"><b>Core <?= $cid ?></b><?= $deg($c['temp']) !== null ? '<span class="temp ' . $ts . '">' . $deg($c['temp']) . '</span>' : '' ?></div>
        <?php foreach ($c['threads'] as $cpu => $t): $pct = $t['pct'] ?? 0; ?>
        <div class="thread" title="cpu<?= $cpu ?>: <?= $t['pct'] === null ? 'n/a' : $t['pct'] . '%' ?> busy, <?= $t['mhz'] ?? '?' ?> MHz">
          <span class="id"><?= $cpu ?></span>
          <span class="bar <?= $pct >= 90 ? 'bad' : ($pct >= 60 ? 'warn' : '') ?>"><span style="width:<?= round($pct) ?>%"></span></span>
          <span class="pct"><?= $t['pct'] === null ? '—' : round($pct) . '%' ?></span>
          <span class="mhz"><?= $t['mhz'] !== null ? number_format($t['mhz']) : '—' ?></span>
        </div>
        <?php endforeach ?>
      </div>
    <?php endforeach ?>
    </div>
  </div>
<?php endforeach ?>
<p class="hint">Each tile is a physical core; rows are its threads (logical CPU number, usage over a ¼-second sample, current clock in MHz).<?= $coreTemps ? '' : ($pkgTemps ? ' This CPU only reports a package temperature.' : ' No CPU temperature sensor found (<code>coretemp</code>/<code>k10temp</code> module not loaded, or a VM).') ?></p>
</details>

<details class="card"><summary>Processes</summary><pre><?= e(System::top()) ?></pre></details>
<details class="card"><summary>Memory</summary><pre><?= e(System::free()) ?></pre></details>
<?php Html::foot();
