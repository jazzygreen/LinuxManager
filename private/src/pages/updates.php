<?php
declare(strict_types=1);

// Polling endpoint for the live log.
if (isset($_GET['tail'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['running' => Updates::running(), 'log' => Updates::tail()]);
    exit;
}

if (is_post()) {
    $a = post('action');
    if ($a === 'clear') { if ($err = Updates::clear()) flash('err', $err); else flash('ok', 'Log cleared'); }
    elseif ($err = Updates::start($a)) flash('err', $err);
    redirect('updates');
}

$running = Updates::running();
$pkgs = Updates::upgradable();
$age = Updates::listsAge();
$reboot = Updates::rebootRequired();
Html::head('Updates');
?>
<div class="stats">
  <?= Html::stat('Upgradable', (string)count($pkgs), $pkgs ? 'packages pending' : 'system is up to date', null, $pkgs ? 'warn' : 'ok') ?>
  <?= Html::stat('Package lists', Updates::ago($age), 'last apt update', null, $age !== null && $age > 7 * 86400 ? 'warn' : 'accent') ?>
  <?= Html::stat('Reboot', $reboot ? 'required' : 'not needed', $reboot ? 'a kernel or core library changed' : '', null, $reboot ? 'warn' : 'ok') ?>
  <?= Html::stat('apt job', $running ? 'running' : 'idle', '', null, $running ? 'accent' : '') ?>
</div>

<section class="card">
  <form method="post" class="actions" style="margin:0"><?= Html::csrf() ?>
    <?php foreach (Updates::ACTIONS as $k => $label): ?>
      <button name="action" value="<?= e($k) ?>" class="<?= $k === 'upgrade' ? 'primary' : '' ?>" <?= $running ? 'disabled' : '' ?>
        <?= $k === 'full-upgrade' ? 'data-confirm="full-upgrade may remove packages to resolve dependencies. Continue?"' : '' ?>><?= e($label) ?></button>
    <?php endforeach ?>
    <span class="muted">Runs <code>apt-get</code> non-interactively (<code>-y</code>, keeps existing config files).</span>
    <button name="action" value="clear" class="link" style="margin-left:auto" <?= $running ? 'disabled' : '' ?>>Clear log</button>
  </form>
</section>

<section class="card flush">
  <div class="cardhead"><h2>Output <span id="apt-state" class="badge <?= $running ? 'warn' : 'muted' ?>"><?= $running ? 'running' : 'idle' ?></span></h2></div>
  <pre id="apt-log" class="console" data-poll="index.php?p=updates&amp;tail=1" data-state="apt-state" data-running="<?= $running ? 1 : 0 ?>" data-reload="index.php?p=updates"><?= e(Updates::tail()) ?: '(no output yet)' ?></pre>
</section>

<?php if ($pkgs): ?>
<section class="card flush">
  <h2>Pending upgrades <span class="count"><?= count($pkgs) ?></span></h2>
  <table class="list">
    <thead><tr><th>Package</th><th>Installed</th><th>Available</th></tr></thead>
    <tbody><?php foreach ($pkgs as [$n, $new, $old]): ?>
    <tr><td><code><?= e($n) ?></code></td><td class="muted"><?= e($old) ?></td><td><?= e($new) ?></td></tr>
    <?php endforeach ?></tbody>
  </table>
</section>
<?php endif ?>
<?php Html::foot();
