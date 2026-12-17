<?php
declare(strict_types=1);

if (is_post()) {
    $action = post('action');
    $pool = post('pool');
    if ($action === 'create') {
        $disks = array_values(array_filter((array)($_POST['disks'] ?? []), 'is_string'));
        $r = Zfs::create(post('name'), post('layout'), $disks, [
            'ashift' => post('ashift'), 'compression' => post('compression'), 'mountpoint' => post('mountpoint'), 'force' => post_bool('force'),
        ]);
        report_result($r, 'Pool ' . post('name') . ' created');
    } else {
        $labels = ['scrub' => "Scrub started on $pool", 'scrub-stop' => "Scrub stopped on $pool", 'clear' => "Errors cleared on $pool",
                   'import' => "Imported $pool", 'export' => "Exported $pool", 'mount' => 'All datasets mounted'];
        if (isset($labels[$action])) report_result(Zfs::action($action, $pool), $labels[$action]);
    }
    redirect('zfs');
}

$pools = Zfs::pools();
$importable = Zfs::importable();
$arc = Zfs::arc();
$datasets = Zfs::datasets();
$freeDisks = Zfs::freeDisks();
$hitrate = ($arc['hits'] + $arc['misses']) ? round(100 * $arc['hits'] / ($arc['hits'] + $arc['misses']), 1) : null;
$busy = Zfs::busy();
$totalSize = array_sum(array_column($pools, 'size'));
$totalAlloc = array_sum(array_column($pools, 'alloc'));
$healths = array_column($pools, 'health');
$worst = in_array('ONLINE', $healths) && count(array_unique($healths)) === 1 ? 'ok' : ($healths ? (in_array('DEGRADED', $healths) ? 'warn' : 'bad') : 'muted');

Html::head('Pools', true, $busy ? 10 : 0);
?>
<div class="stats">
  <?= Html::stat('Pools', count($pools) . ($busy ? ' <small>scrub running</small>' : ''), $pools ? e(implode(', ', $healths)) : 'none imported', null, $worst) ?>
  <?= Html::stat('Capacity', Html::bytes($totalAlloc) . ' <small>of ' . Html::bytes($totalSize) . '</small>', '', $totalSize ? 100 * $totalAlloc / $totalSize : null, 'accent') ?>
  <?= Html::stat('ARC', Html::bytes($arc['size']) . ' <small>of ' . Html::bytes($arc['max']) . '</small>', 'target ' . Html::bytes($arc['target']), $arc['max'] ? 100 * ($arc['size'] ?? 0) / $arc['max'] : null) ?>
  <?= Html::stat('ARC hit rate', $hitrate === null ? '—' : "$hitrate<small>%</small>", number_format($arc['hits'] + $arc['misses']) . ' lookups', null, $hitrate === null ? '' : ($hitrate > 90 ? 'ok' : 'warn')) ?>
</div>

<section class="card flush">
<h2>Imported pools</h2>
<table class="list">
  <thead><tr><th>Pool</th><th>Health</th><th>Size</th><th>Used</th><th>Free</th><th style="width:14rem">Capacity</th><th class="num">Frag</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($pools as $p): $h = ['pool' => $p['name']]; $cap = $p['cap']; ?>
  <tr>
    <td><b><?= e($p['name']) ?></b></td>
    <td><?= Html::badge($p['health'], $p['health'] === 'ONLINE' ? 'ok' : ($p['health'] === 'DEGRADED' ? 'warn' : 'bad')) ?></td>
    <td><?= Html::bytes($p['size']) ?></td><td><?= Html::bytes($p['alloc']) ?></td><td><?= Html::bytes($p['free']) ?></td>
    <td><div class="bar <?= $cap >= 90 ? 'bad' : ($cap >= 80 ? 'warn' : '') ?>"><span style="width:<?= $cap ?>%"></span></div><span class="muted"><?= $cap ?>% used</span></td>
    <td class="num"><?= $p['frag'] ?>%</td>
    <td class="actions">
      <?= Html::action('scrub', 'Scrub', $h) ?>
      <?= Html::action('scrub-stop', 'Stop', $h) ?>
      <?= Html::action('clear', 'Clear errors', $h) ?>
      <?= Html::action('mount', 'Mount all', $h) ?>
    </td>
  </tr>
  <tr><td colspan="8" style="padding-top:0;border-top:0">
    <details class="inline"><summary>zpool status <?= e($p['name']) ?></summary><pre><?= e(Zfs::status($p['name'])) ?></pre></details>
  </td></tr>
  <?php endforeach ?>
  <?php if (!$pools): ?><tr><td colspan="8" class="empty">No pools imported — see Pool operations below.</td></tr><?php endif ?>
  </tbody>
</table>
</section>

<section class="card flush">
<h2>Datasets <span class="count"><?= count($datasets) ?></span></h2>
<table class="list">
  <thead><tr><th>Name</th><th>Used</th><th>Available</th><th class="num">Ratio</th><th>Mounted</th><th>Mountpoint</th></tr></thead>
  <tbody>
  <?php foreach ($datasets as $d): ?>
  <tr><td><code><?= e($d['name']) ?></code></td><td><?= Html::bytes($d['used']) ?></td><td><?= Html::bytes($d['avail']) ?></td>
      <td class="num"><?= e($d['ratio']) ?></td><td><?= Html::yesno($d['mounted']) ?></td><td class="muted"><?= e($d['mountpoint']) ?></td></tr>
  <?php endforeach ?>
  <?php if (!$datasets): ?><tr><td colspan="6" class="empty">No datasets.</td></tr><?php endif ?>
  </tbody>
</table>
</section>

<details class="card" id="poolops" <?= !$pools || isset($_GET['ops']) ? 'open' : '' ?>>
<summary>Pool operations — import, export, create</summary>

<div class="grid">
<section>
  <h3>Import</h3>
  <?php if ($importable): ?>
  <table class="list">
    <thead><tr><th>Pool</th><th>ID</th><th>State</th><th></th></tr></thead>
    <tbody><?php foreach ($importable as $ip): ?>
    <tr><td><b><?= e($ip['name']) ?></b></td><td><code><?= e($ip['id']) ?></code></td><td><?= Html::badge($ip['state'], $ip['state'] === 'ONLINE' ? 'ok' : 'warn') ?></td>
        <td class="actions"><?= Html::action('import', 'Import', ['pool' => $ip['name']], 'primary') ?></td></tr>
    <?php endforeach ?></tbody>
  </table>
  <?php else: ?><p class="muted">No exported or foreign pools found on attached disks.</p><?php endif ?>
  <form method="post" class="inline-form"><?= Html::csrf() ?>
    <label><span>By name / ID</span><input name="pool" placeholder="tank or 1234567890" pattern="[A-Za-z0-9][A-Za-z0-9_.:-]*"><button name="action" value="import">Import (-f)</button></label>
  </form>

  <h3>Export</h3>
  <?php if ($pools): ?>
  <form method="post" class="inline-form"><?= Html::csrf() ?>
    <label><span>Pool</span><select name="pool"><?php foreach ($pools as $p) echo '<option>' . e($p['name']) . '</option>'; ?></select>
      <button name="action" value="export" class="danger" data-confirm="Export the pool? Everything on it (shares, datasets) becomes unavailable until it is imported again.">Export</button></label>
  </form>
  <?php else: ?><p class="muted">Nothing to export.</p><?php endif ?>
</section>

<section>
  <h3>Create pool</h3>
  <form method="post" id="createpool"><?= Html::csrf() ?>
    <div class="fields">
      <label class="field"><span>Name</span><input name="name" required pattern="[A-Za-z][A-Za-z0-9_.:-]*" placeholder="tank"></label>
      <label class="field"><span>Layout</span><select name="layout">
        <option value="">Stripe (no redundancy)</option><option value="mirror" selected>Mirror</option>
        <option value="raidz">RAID-Z1</option><option value="raidz2">RAID-Z2</option><option value="raidz3">RAID-Z3</option></select></label>
      <label class="field"><span>ashift</span><select name="ashift"><option value="12" selected>12 (4K sectors)</option><option value="13">13 (8K)</option><option value="9">9 (512B)</option></select></label>
      <label class="field"><span>Compression</span><select name="compression"><option value="lz4" selected>lz4</option><option value="zstd">zstd</option><option value="off">off</option></select></label>
      <label class="field"><span>Mountpoint</span><input name="mountpoint" placeholder="/tank (default)"></label>
    </div>
    <fieldset style="margin-top:1rem"><legend>Disks (by-id paths are used so device letters can change)</legend>
      <?php if (!$freeDisks): ?><p class="muted">No disks found.</p><?php endif ?>
      <div class="disklist">
      <?php foreach ($freeDisks as $d): ?>
        <label title="<?= e($d['id']) ?>"><input type="checkbox" name="disks[]" value="<?= e($d['id']) ?>" <?= $d['busy'] ? 'data-busy="1"' : '' ?>>
          <span><b><?= e(basename($d['path'])) ?></b> <?= e($d['size']) ?> <span class="muted"><?= e($d['model']) ?><?= $d['busy'] ? ' · in use' . ($d['fstype'] ? ' (' . e($d['fstype']) . ')' : '') : '' ?></span></span></label>
      <?php endforeach ?>
      </div>
    </fieldset>
    <label><input type="checkbox" name="force" value="1"> Force (<code>-f</code>) — allow disks that already carry a filesystem or partitions. <b>Destroys what's on them.</b></label>
    <p class="actions"><button name="action" value="create" class="primary" data-confirm="Create this pool? Selected disks will be wiped.">Create pool</button>
      <span class="muted">Sets atime=off, xattr=sa, acltype=posixacl, autotrim=on.</span></p>
  </form>
</section>
</div>
</details>
<?php Html::foot();
