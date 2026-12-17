<?php
declare(strict_types=1);
/*
 * Self-contained status report (vitals, pools, disks) for printing or mailing.
 * Reachable when logged in, or with ?token=<report_token> from cron, e.g.:
 *   curl -s 'http://localhost/sysmgr/report.php?token=XXX' | sendemail -o message-content-type=html ...
 */
require (getenv('SYSMGR_PRIVATE') ?: dirname(__DIR__, 2) . '/sysmgr') . '/src/bootstrap.php';

$token = $config['report_token'] ?? '';
if (!(isset($_GET['token']) && $token !== '' && hash_equals($token, (string)$_GET['token']))) auth_required($config);

$v = System::vitals();
$m = $v['memory'];
$pools = Zfs::pools();
$disks = Disks::all();
$css = file_get_contents(__DIR__ . '/assets/app.css');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Status report · <?= e($v['hostname']) ?></title>
<style><?= $css ?> body{background:#fff} main{max-width:1100px}</style></head>
<body><main>
<h1><?= e($v['hostname']) ?> <small><?= date('D j M Y H:i') ?></small></h1>

<section class="card"><table class="kv">
  <tr><th>Machine</th><td><?= e($v['machine']) ?></td></tr>
  <tr><th>CPU</th><td><?= e($v['cpu']) ?> — <?= $v['cpu_pct'] ?> % busy, load <?= e(implode(' / ', $v['load'])) ?></td></tr>
  <tr><th>Memory</th><td><?= Html::bytes($m['used']) ?> / <?= Html::bytes($m['total']) ?> used</td></tr>
  <tr><th>Uptime</th><td><?= e($v['uptime']) ?></td></tr>
  <tr><th>OS</th><td><?= e($v['distro']) ?> · <?= e($v['kernel']) ?></td></tr>
</table></section>

<section class="card"><h2>Pools</h2>
<?php foreach ($pools as $p): ?>
  <p><b><?= e($p['name']) ?></b> <?= Html::badge($p['health'], $p['health'] === 'ONLINE' ? 'ok' : 'bad') ?>
     <?= Html::bytes($p['alloc']) ?> / <?= Html::bytes($p['size']) ?> (<?= $p['cap'] ?>%)</p>
  <pre><?= e(Zfs::status($p['name'])) ?></pre>
<?php endforeach ?>
</section>

<section class="card"><h2>Disks</h2>
<table class="list">
  <tr><th>Device</th><th>Model</th><th>Size</th><th>Serial</th><th>SMART</th><th>Realloc</th><th>Pending</th><th>Offl unc</th><th>CRC</th><th>Temp</th></tr>
  <?php foreach ($disks as $d): $s = $d['smart']; ?>
  <tr><td><?= e($d['path']) ?></td><td><?= e($s['model'] ?: $d['model']) ?></td><td><?= $s['capacity'] ? Html::bytes($s['capacity'], 2) : e($d['size']) ?></td>
      <td><?= e($s['serial'] ?: $d['serial']) ?></td>
      <td><?= $s['passed'] === null ? '—' : Html::badge($s['passed'] ? 'PASSED' : 'FAILED', $s['passed'] ? 'ok' : 'bad') ?></td>
      <td><?= Html::count($s['realloc']) ?></td><td><?= Html::count($s['pending']) ?></td><td><?= Html::count($s['offline_uncorr']) ?></td>
      <td><?= Html::count($s['crc']) ?></td><td><?= $s['temp'] === null ? '—' : Html::badge($s['temp'] . ' °C', Disks::tempState($s['temp'])) ?></td></tr>
  <?php endforeach ?>
</table></section>
</main></body></html>
