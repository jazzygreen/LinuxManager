<?php
declare(strict_types=1);

if (isset($_GET['logs'])) {
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    $n = (string)$_GET['logs'];
    $st = preg_match(Procs::NAME_RE, $n) ? Procs::status($n) : ['active' => 'unknown'];
    echo json_encode(['running' => true, 'log' => Procs::logs($n, (int)($_GET['n'] ?? 200)), 'active' => $st['active']]);
    exit;
}

if (is_post()) {
    $a = post('action'); $name = post('name');
    switch ($a) {
        case 'save':
            [$p, $errors] = Procs::normalise($_POST);
            if ($errors) {
                foreach ($errors as $e) flash('err', $e);
                $_SESSION['procform'] = ['env_raw' => (string)($_POST['env'] ?? '')] + $p;   // keep what was typed
                redirect('procs', ['edit' => post('orig') ?: 'new']);
            }
            if ($err = Procs::save($p, post('orig') ?: null)) flash('err', $err); else flash('ok', "Saved {$p['name']}");
            if (!$err && post_bool('start_now')) report_result(Procs::control('restart', $p['name']), "Started {$p['name']}");
            redirect('procs', ['c' => $p['name']]);
        case 'delete':
            if ($err = Procs::remove($name)) flash('err', $err); else flash('ok', "Removed $name");
            redirect('procs');
        case 'start': case 'stop': case 'restart': case 'enable': case 'disable':
            report_result(Procs::control($a, $name), ucfirst($a) . " $name");
            redirect('procs', ['c' => $name]);
    }
    redirect('procs');
}

$procs = Procs::all();
foreach ($procs as &$p) $p['st'] = Procs::status($p['name']);
unset($p);
$sel = preg_match(Procs::NAME_RE, $_GET['c'] ?? '') ? $_GET['c'] : null;
$editName = $_GET['edit'] ?? null;
$edit = $editName === 'new' ? ['name' => '', 'description' => '', 'command' => '', 'workdir' => '', 'user' => 'root', 'env' => [], 'restart' => 'on-failure', 'enabled' => true]
      : ($editName ? Procs::get($editName) : null);
$envText = $edit ? implode("\n", array_map(fn($kv) => "{$kv[0]}={$kv[1]}", $edit['env'])) : '';
if ($edit !== null && isset($_SESSION['procform'])) {      // re-show a rejected submission
    $envText = $_SESSION['procform']['env_raw'];
    $edit = array_diff_key($_SESSION['procform'], ['env_raw' => 1]) + $edit;
    unset($_SESSION['procform']);
}
$tail = (int)($_GET['n'] ?? 200);
$running = count(array_filter($procs, fn($p) => $p['st']['active'] === 'active'));
$failed = array_filter($procs, fn($p) => $p['st']['active'] === 'failed');
$users = array_unique(array_merge(['root', 'www-data', 'nobody'], array_column(Users::list(), 'name')));
$helperOk = Helper::installed();

Html::head('Processes');
?>
<div class="stats">
  <?= Html::stat('Defined', (string)count($procs), $procs ? "$running running" : 'none yet', null, 'accent') ?>
  <?= Html::stat('Running', (string)$running, '', null, $procs && $running === count($procs) ? 'ok' : ($running ? 'warn' : 'muted')) ?>
  <?= Html::stat('Failed', (string)count($failed), $failed ? e(implode(', ', array_column($failed, 'name'))) : 'none', null, $failed ? 'bad' : 'ok') ?>
  <?= Html::stat('Restarts', (string)array_sum(array_map(fn($p) => $p['st']['restarts'], $procs)), 'since last start, all processes', null, '') ?>
</div>

<section class="card flush">
  <div class="cardhead"><h2>Background processes <span class="count"><?= count($procs) ?></span></h2>
    <a href="index.php?p=procs&amp;edit=new"><button type="button" class="sm">+ New process</button></a></div>
  <table class="list stack">
    <thead><tr><th>Name</th><th>State</th><th>Command</th><th>User</th><th class="num">PID</th><th>Memory</th><th>Since</th><th class="num">Restarts</th><th>Boot</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($procs as $p): $st = $p['st']; $h = ['name' => $p['name']]; $up = $st['active'] === 'active'; ?>
    <tr class="<?= $sel === $p['name'] ? 'selected' : '' ?>">
      <td data-label="Name"><a href="index.php?p=procs&amp;c=<?= urlencode($p['name']) ?>#detail"><b><?= e($p['name']) ?></b></a><?= $p['description'] !== '' ? '<div class="muted">' . e($p['description']) . '</div>' : '' ?></td>
      <td data-label="State"><?= Html::badge($st['active'] . ($st['sub'] && $st['sub'] !== $st['active'] ? " ({$st['sub']})" : ''), $st['state']) ?>
          <?= !$st['loaded'] ? '<div class="muted">unit not installed</div>' : ($st['active'] === 'failed' && $st['result'] ? '<div class="muted">' . e($st['result']) . '</div>' : '') ?></td>
      <td data-label="Command"><code title="<?= e($p['command']) ?>"><?= e(Html::trunc($p['command'])) ?></code><?= $p['workdir'] ? '<div class="muted">in ' . e($p['workdir']) . '</div>' : '' ?></td>
      <td class="muted" data-label="User"><?= e($p['user']) ?></td>
      <td class="num" data-label="PID"><?= $st['pid'] ?: '—' ?></td>
      <td data-label="Memory"><?= $st['memory'] !== null && $up ? Html::bytes($st['memory']) : '—' ?></td>
      <td class="muted" data-label="Since"><?= $up && $st['since'] ? date('j M H:i', strtotime($st['since']) ?: 0) : '' ?></td>
      <td class="num" data-label="Restarts"><?= $st['restarts'] ?></td>
      <td data-label="Boot"><?= Html::badge($st['enabled'] ? 'enabled' : 'manual', $st['enabled'] ? 'ok' : 'muted') ?></td>
      <td class="actions">
        <?= $up ? Html::action('stop', 'Stop', $h) . Html::action('restart', 'Restart', $h) : Html::action('start', 'Start', $h, 'primary') ?>
        <?= Html::action($st['enabled'] ? 'disable' : 'enable', $st['enabled'] ? 'Disable' : 'Enable', $h) ?>
        <a href="index.php?p=procs&amp;edit=<?= urlencode($p['name']) ?>"><button type="button">Edit</button></a>
        <?= Html::action('delete', 'Remove', $h, 'danger', "Stop and remove {$p['name']}? The unit file is deleted; nothing else is touched.") ?>
      </td>
    </tr>
    <?php endforeach ?>
    <?php if (!$procs): ?><tr><td colspan="10" class="empty">No processes defined. Each one becomes a <code>systemd</code> unit (<code>sysmgr-&lt;name&gt;.service</code>) with its own log in the journal.</td></tr><?php endif ?>
    </tbody>
  </table>
</section>

<?php if ($edit !== null): $isNew = $editName === 'new'; ?>
<form method="post" class="card" id="procform"><?= Html::csrf() ?>
  <h2><?= $isNew ? 'New process' : 'Edit ' . e($edit['name']) ?><a class="muted" style="margin-left:auto;font-weight:400" href="index.php?p=procs">close</a></h2>
  <?php if (!$helperOk): ?><p class="flash err">Root helper not installed — run install.sh before saving.</p><?php endif ?>
  <input type="hidden" name="orig" value="<?= e($isNew ? '' : $edit['name']) ?>">
  <div class="fields">
    <label class="field"><span>Name</span><input name="name" required pattern="[a-z0-9][a-z0-9-]{0,40}" value="<?= e($edit['name']) ?>" placeholder="my-worker"></label>
    <label class="field" style="grid-column: span 2"><span>Description</span><input name="description" value="<?= e($edit['description']) ?>" placeholder="What it does (shown in the list)"></label>
    <label class="field"><span>Run as user</span><select name="user"><?php foreach ($users as $u) echo '<option' . ($u === $edit['user'] ? ' selected' : '') . '>' . e($u) . '</option>'; ?></select></label>
  </div>
  <div class="fields" style="margin-top:.8rem">
    <label class="field" style="grid-column: span 3"><span>Command with arguments</span><input name="command" required value="<?= e($edit['command']) ?>" placeholder="/usr/bin/python3 /opt/app/bot.py --verbose --port 8081" class="code"></label>
    <label class="field"><span>Working directory</span><input name="workdir" value="<?= e($edit['workdir']) ?>" placeholder="/opt/app (optional)"></label>
  </div>
  <div class="fields" style="margin-top:.8rem">
    <label class="field" style="grid-column: span 2"><span>Environment variables (one KEY=value per line)</span>
      <textarea name="env" class="code" rows="6" spellcheck="false" placeholder="PORT=8081&#10;LOG_LEVEL=info&#10;API_KEY=…"><?= e($envText) ?></textarea></label>
    <div class="field"><span>Behaviour</span>
      <label><span style="display:inline-block;width:7rem" class="muted">Restart</span><select name="restart"><?php foreach (Procs::RESTART as $k => $l) echo '<option value="' . $k . '"' . ($k === $edit['restart'] ? ' selected' : '') . '>' . $l . '</option>'; ?></select></label>
      <label style="margin-top:.5rem"><input type="checkbox" name="enabled" value="1" <?= $edit['enabled'] ? 'checked' : '' ?>> Start at boot</label>
      <label style="margin-top:.3rem"><input type="checkbox" name="start_now" value="1" checked> (Re)start after saving</label>
    </div>
  </div>
  <p class="actions"><button name="action" value="save" class="primary" <?= $helperOk ? '' : 'disabled' ?>>Save</button>
    <span class="muted">A bare command name is resolved via <code>PATH</code> to an absolute path. Quote arguments with spaces. Output goes to the journal and shows in the log panel.</span></p>
  <?php if (!$isNew): ?><details class="inline" style="margin-top:.5rem"><summary>generated unit file</summary><pre><?= e(Procs::renderUnit($edit)) ?></pre></details><?php endif ?>
</form>
<?php endif ?>

<?php if ($sel && ($d = Procs::get($sel))): $dst = Procs::status($sel); $dh = ['name' => $sel]; $dup = $dst['active'] === 'active'; ?>
<section class="card" id="detail">
  <h2><?= e($sel) ?> <?= Html::badge($dst['active'] . ($dst['sub'] && $dst['sub'] !== $dst['active'] ? " ({$dst['sub']})" : ''), $dst['state']) ?>
    <a class="muted" style="margin-left:auto;font-weight:400" href="index.php?p=procs">close</a></h2>
  <p class="actions" style="margin:0 0 1rem">
    <?= $dup ? Html::action('stop', 'Stop', $dh) . Html::action('restart', 'Restart', $dh) : Html::action('start', 'Start', $dh, 'primary') ?>
    <?= Html::action($dst['enabled'] ? 'disable' : 'enable', $dst['enabled'] ? 'Disable at boot' : 'Enable at boot', $dh) ?>
    <a href="index.php?p=procs&amp;edit=<?= urlencode($sel) ?>"><button type="button">Edit</button></a>
    <?= Html::action('delete', 'Remove', $dh, 'danger', "Stop and remove $sel? The unit file is deleted; nothing else is touched.") ?>
  </p>
  <div class="grid">
    <table class="kv">
      <tr><th>Command</th><td><code><?= e($d['command']) ?></code></td></tr>
      <tr><th>Working dir</th><td><?= $d['workdir'] ? '<code>' . e($d['workdir']) . '</code>' : '<span class="muted">not set</span>' ?></td></tr>
      <tr><th>User</th><td><?= e($d['user']) ?></td></tr>
      <tr><th>Restart</th><td><?= e(Procs::RESTART[$d['restart']] ?? $d['restart']) ?> · <?= $dst['restarts'] ?> restart<?= $dst['restarts'] === 1 ? '' : 's' ?> so far</td></tr>
      <tr><th>PID / memory</th><td><?= $dst['pid'] ?: '—' ?> · <?= $dst['memory'] !== null && $dup ? Html::bytes($dst['memory']) : '—' ?></td></tr>
      <tr><th>Started</th><td><?= $dup && $dst['since'] ? e($dst['since']) : '<span class="muted">not running</span>' ?></td></tr>
      <tr><th>Environment</th><td><?php if (!$d['env']) echo '<span class="muted">none</span>'; foreach ($d['env'] as [$k, $v]) echo '<div><code>' . e($k) . '=' . e(Html::trunc($v, 40)) . '</code></div>'; ?></td></tr>
      <tr><th>Unit</th><td><code><?= e(Procs::unit($sel)) ?></code></td></tr>
    </table>
    <div><h3 style="margin-top:0">systemctl status</h3><pre><?= e(Procs::statusText($sel)) ?: '(no status)' ?></pre></div>
  </div>
</section>

<section class="card flush">
  <div class="cardhead"><h2>Log <span id="plog-state" class="badge ok">live</span></h2>
    <form method="get" class="actions" style="margin:0"><input type="hidden" name="p" value="procs"><input type="hidden" name="c" value="<?= e($sel) ?>">
      <label class="muted">lines <select name="n" onchange="this.form.submit()"><?php foreach ([100, 200, 500, 2000] as $n) echo "<option value=\"$n\"" . ($n === $tail ? ' selected' : '') . ">$n</option>"; ?></select></label></form></div>
  <pre id="plog" class="console" data-poll="index.php?p=procs&amp;logs=<?= urlencode($sel) ?>&amp;n=<?= $tail ?>" data-state="plog-state" data-running="1" data-interval="2000"><?= e(Procs::logs($sel, $tail)) ?: '(no output)' ?></pre>
</section>
<?php endif ?>
<?php Html::foot();
