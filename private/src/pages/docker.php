<?php
declare(strict_types=1);

if (isset($_GET['tail'])) {
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo json_encode(['running' => Docker::pulling(), 'log' => (string)@file_get_contents(Docker::log())]);
    exit;
}
if (isset($_GET['logs'])) {   // live log tail for one container
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo json_encode(['running' => true, 'log' => Docker::logs((string)$_GET['logs'], (int)($_GET['n'] ?? 200))]);
    exit;
}

if (is_post()) {
    $a = post('action'); $name = post('name');
    switch ($a) {
        case 'start': case 'stop': case 'restart': case 'remove':
            report_result(Docker::action($a, $name), ucfirst($a) . " $name"); break;
        case 'limits':
            if ($err = Docker::setLimits($name, post('cpus'), post('memory'))) flash('err', "Limits for $name: $err"); else flash('ok', "Limits updated for $name");
            break;
        case 'limits-reapply':
            if ($err = Docker::reapplyLimits($name)) flash('err', "Limits for $name: $err"); else flash('ok', "Limits reapplied to $name");
            redirect('docker');
        case 'limits-reapply-all':
            $done = [];
            foreach (array_keys(Docker::wantedLimits()) as $n) {
                if (!in_array($n, (array)($_POST['names'] ?? []), true)) continue;
                if ($err = Docker::reapplyLimits($n)) flash('err', "Limits for $n: $err"); else $done[] = $n;
            }
            if ($done) flash('ok', 'Limits reapplied to ' . implode(', ', $done));
            redirect('docker');
        case 'rmi':   report_result(Docker::removeImage(post('id')), 'Image removed'); break;
        case 'prune': report_result(Docker::prune(), 'Pruned stopped containers, unused networks and dangling images'); break;
        case 'pull':  if ($err = Docker::pull(post('image'))) flash('err', $err); else flash('ok', 'Pull started'); break;
        case 'stack-save':
            $stack = post('stack');
            if ($err = Docker::saveStack($stack, (string)($_POST['yaml'] ?? ''))) flash('err', $err); else flash('ok', "Saved $stack");
            if (!$err && post_bool('mkdirs') && ($made = Docker::ensureBindDirs($stack, (string)$_POST['yaml']))) flash('ok', 'Created folders: ' . implode(', ', $made));
            if (!$err && post_bool('then_up') && !($err = Docker::composeAction($stack, 'up'))) flash('ok', 'compose up started');
            redirect('docker', ['s' => $stack]);
        case 'stack-adopt':
            $stack = post('stack');
            if ($err = Docker::adoptStack($stack, post('path'), post('mode', 'link'))) { flash('err', $err); redirect('docker', ['adopt' => 1, 'path' => post('path'), 'stack' => $stack]); }
            flash('ok', (post('mode') === 'move' ? 'Moved' : 'Linked') . " $stack into " . Docker::composeRoot());
            redirect('docker', ['s' => $stack]);
        default:
            if (str_starts_with($a, 'stack-')) {
                $stack = post('stack');
                if ($err = Docker::composeAction($stack, substr($a, 6))) flash('err', $err); else flash('ok', "compose " . substr($a, 6) . " started for $stack");
                redirect('docker', ['s' => $stack]);
            }
    }
    redirect('docker', $name !== '' && $a !== 'remove' ? ['c' => $name] : []);
}

$info = Docker::info();
Html::head('Docker');

if ($info === null) {
    echo '<section class="card"><p class="empty">Docker is not installed. <code>apt install docker.io docker-compose-v2</code> (or Docker\'s own repo), then reload.</p></section>';
    Html::foot(); exit;
}
if ($info === false) {
    echo '<section class="card"><p class="empty">Docker is installed but the daemon is not reachable — check <code>systemctl status docker</code> and that sudoers allows <code>docker</code> (re-run install.sh).</p></section>';
    Html::foot(); exit;
}

$containers = Docker::containers();
$images = Docker::images();
$df = Docker::diskUsage();
$pulling = Docker::pulling();
$running = array_filter($containers, fn($c) => $c['state'] === 'running');
$limits = Docker::limits(array_column($containers, 'name'));
$wanted = Docker::wantedLimits();
$cap = Docker::hostCapacity();
$drifted = [];   // containers whose saved limits are no longer in force (recreated since)
foreach ($containers as $c) if (isset($wanted[$c['name']]) && !Docker::sameLimits($wanted[$c['name']], $limits[$c['name']] ?? null)) $drifted[] = $c['name'];
$sel = preg_match(Docker::NAME_RE, $_GET['c'] ?? '') ? $_GET['c'] : null;
$selC = $sel ? current(array_filter($containers, fn($c) => $c['name'] === $sel)) : null;
$tail = (int)($_GET['n'] ?? 200);
$stacks = Docker::stacks();
$selS = preg_match(Docker::STACK_RE, $_GET['s'] ?? '') ? $_GET['s'] : null;
$stackFile = $selS ? Docker::stackFile($selS) : null;
$newStack = isset($_GET['new']);
$adopt = isset($_GET['adopt']);
$here = 'index.php?p=docker' . ($selS ? '&s=' . urlencode($selS) : ($sel ? '&c=' . urlencode($sel) : ''));
$jobCard = '<section class="card flush"><div class="cardhead"><h2>Job output <span class="muted" style="font-weight:400">pull / compose</span></h2>'
    . '<span id="job-state" class="badge ' . ($pulling ? 'warn' : 'muted') . '">' . ($pulling ? 'running' : 'idle') . '</span></div>'
    . '<pre id="job-log" class="console" style="max-height:320px" data-poll="index.php?p=docker&amp;tail=1" data-state="job-state" data-running="' . ($pulling ? 1 : 0) . '" data-reload="' . e($here) . '">'
    . (e((string)@file_get_contents(Docker::log())) ?: '(no output yet)') . '</pre></section>';
$totalSize = '';
foreach ($df as $d) if ($d['type'] === 'Images') $totalSize = $d['size'];
?>
<div class="stats">
  <?= Html::stat('Containers', count($running) . '<small>/ ' . count($containers) . ' running</small>', count($containers) - count($running) . ' stopped', null, count($containers) && count($running) === count($containers) ? 'ok' : (count($running) ? 'warn' : 'muted')) ?>
  <?= Html::stat('Images', (string)count($images), e($totalSize), null, 'accent') ?>
  <?= Html::stat('Engine', e($info['server']), 'client ' . e($info['client'])) ?>
  <?php $imgDf = current(array_filter($df, fn($d) => $d['type'] === 'Images')) ?: ['reclaimable' => '—']; ?>
  <?= Html::stat('Reclaimable', e(preg_replace('/\s*\(.*\)/', '', $imgDf['reclaimable']) ?: '0B'), 'unused image layers · Prune to free', null, '') ?>
</div>

<?php if ($pulling) echo $jobCard; ?>
<section class="card flush">
  <div class="cardhead"><h2>Compose stacks <span class="count"><?= count($stacks) ?></span></h2>
    <span class="actions" style="margin:0"><a href="index.php?p=docker&amp;adopt=1"><button type="button" class="sm">Add existing</button></a>
    <a href="index.php?p=docker&amp;new=1"><button type="button" class="sm">+ New stack</button></a></span></div>
  <table class="list">
    <thead><tr><th>Stack</th><th>Status</th><th>Location</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($stacks as $st): $h = ['stack' => $st['name']]; $state = $st['running'] ? (($st['exited'] ?? 0) ? 'warn' : 'ok') : 'muted'; ?>
    <tr class="<?= $selS === $st['name'] ? 'selected' : '' ?>">
      <td><?php if ($st['managed']): ?><a href="index.php?p=docker&amp;s=<?= urlencode($st['name']) ?>"><b><?= e($st['name']) ?></b></a><?php else: ?><b><?= e($st['name']) ?></b><?php endif ?>
          <?= !empty($st['project']) && $st['project'] !== $st['name'] ? '<div class="muted">project: ' . e($st['project']) . '</div>' : '' ?></td>
      <td><?= Html::badge($st['status'] ?: 'not created', $state) ?></td>
      <td class="muted"><code><?= e($st['file']) ?></code><?= !empty($st['link']) ? '<div>→ ' . e($st['link']) . ' (linked)</div>' : '' ?><?= $st['managed'] ? '' : '<div>outside ' . e(Docker::composeRoot()) . ' — view only</div>' ?></td>
      <td class="actions"><?php if (!$st['managed']): ?>
        <a href="index.php?p=docker&amp;adopt=1&amp;path=<?= urlencode($st['dir']) ?>&amp;stack=<?= urlencode(preg_replace('/[^a-z0-9_-]/', '-', strtolower($st['name']))) ?>"><button type="button" class="sm">Adopt</button></a>
      <?php else: ?>
        <?= Html::action('stack-up', 'Up', $h, 'primary') ?><?= Html::action('stack-update', 'Pull & up', $h) ?>
        <?= Html::action('stack-restart', 'Restart', $h) ?><?= Html::action('stack-stop', 'Stop', $h) ?>
        <?= Html::action('stack-down', 'Down', $h, 'danger', "compose down {$st['name']}? Containers and networks are removed (volumes kept).") ?>
      <?php endif ?></td>
    </tr>
    <?php endforeach ?>
    <?php if (!$stacks): ?><tr><td colspan="4" class="empty">No stacks. Put each stack in its own folder under <code><?= e(Docker::composeRoot()) ?></code> (set in <code>/etc/sysmgr.conf</code>), or create one here.</td></tr><?php endif ?>
    </tbody>
  </table>
</section>

<?php if ($adopt): ?>
<form method="post" class="card inline-form"><?= Html::csrf() ?>
  <h2>Add an existing stack <a class="muted" style="margin-left:auto;font-weight:400" href="index.php?p=docker">close</a></h2>
  <p class="muted" style="margin-top:0">Point at a folder that already holds a <code>compose.yaml</code> (or <code>docker-compose.yml</code>) and its data folders. It is registered under <code><?= e(Docker::composeRoot()) ?></code> so it shows up here with the normal actions and editor.</p>
  <label><span>Folder</span><input name="path" required placeholder="/mnt/tank/apps/jellyfin" value="<?= e($_GET['path'] ?? '') ?>" style="max-width:34rem"></label>
  <label><span>Stack name</span><input name="stack" required pattern="[a-z0-9][a-z0-9_-]*" placeholder="jellyfin" value="<?= e($_GET['stack'] ?? '') ?>"></label>
  <label><span>How</span>
    <label style="margin:0"><input type="radio" name="mode" value="link" checked> Link — leave everything where it is (symlink)</label>
    <label style="margin:0 0 0 1rem"><input type="radio" name="mode" value="move"> Move the folder under the compose root</label></label>
  <p class="actions"><button name="action" value="stack-adopt" class="primary">Add stack</button>
    <span class="muted">Relative bind mounts (<code>./config</code>) keep working either way. If the stack is running, bring it up again from here afterwards so compose knows the new project directory.</span></p>
</form>
<?php endif ?>

<?php if ($newStack || $stackFile): $isNew = $newStack && !$stackFile; ?>
<form method="post" class="card"><?= Html::csrf() ?>
  <h2><?= $isNew ? 'New stack' : e($selS) . ' — ' . e(basename($stackFile['path'])) ?>
    <?php if (!$isNew): ?><a class="muted" style="margin-left:auto;font-weight:400" href="index.php?p=docker">close</a><?php endif ?></h2>
  <?php if ($isNew): ?>
    <label class="field" style="max-width:20rem;margin-bottom:.75rem"><span>Stack name (becomes the folder under <?= e(Docker::composeRoot()) ?>)</span><input name="stack" required pattern="[a-z0-9][a-z0-9_-]*" placeholder="nextcloud"></label>
  <?php else: ?><input type="hidden" name="stack" value="<?= e($selS) ?>"><?php endif ?>
  <?php if (!$isNew && $stackFile['content'] === null): ?>
    <p class="flash err">Cannot read <code><?= e($stackFile['path']) ?></code> — give www-data read access (e.g. <code>chmod o+rx</code> on the stack folder, <code>o+r</code> on the file). Actions still work.</p>
  <?php else: ?>
    <p class="actions" style="margin:0 0 .5rem"><label class="muted">Load from file <input type="file" accept=".yml,.yaml,text/yaml" data-fill="yaml-editor" style="max-width:20rem"></label></p>
    <textarea id="yaml-editor" name="yaml" class="code" rows="18" spellcheck="false" placeholder="services:&#10;  app:&#10;    image: ghcr.io/org/app:latest&#10;    restart: unless-stopped&#10;    ports:&#10;      - 8080:80"><?= e($isNew ? '' : $stackFile['content']) ?></textarea>
    <p class="actions">
      <button name="action" value="stack-save" class="primary">Save</button>
      <label><input type="checkbox" name="mkdirs" value="1" checked> create <code>./folder</code> bind-mount dirs</label>
      <label><input type="checkbox" name="then_up" value="1"> then <code>compose up -d</code></label>
      <span class="muted">Validated with <code>docker compose config</code> after saving; previous version kept as <code>.bak</code>.</span>
    </p>
  <?php endif ?>
</form>
<?php endif ?>

<section class="card flush">
  <div class="cardhead"><h2>Containers <span class="count"><?= count($containers) ?></span></h2>
    <span class="actions" style="margin:0">
    <?php if ($drifted): ?><form method="post" class="inline"><?= Html::csrf() ?><?php foreach ($drifted as $n) echo '<input type="hidden" name="names[]" value="' . e($n) . '">'; ?>
      <button name="action" value="limits-reapply-all" class="sm primary">Reapply limits (<?= count($drifted) ?>)</button></form><?php endif ?>
    <?= Html::action('prune', 'Prune unused', [], 'sm', 'Remove all stopped containers, unused networks and dangling images?') ?></span></div>
  <table class="list">
    <thead><tr><th>Name</th><th>State</th><th>Image</th><th>Ports</th><th class="num">CPU</th><th>Memory</th><th>Limits</th><th>Up</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($containers as $c): $h = ['name' => $c['name']]; $run = $c['state'] === 'running'; ?>
    <tr class="<?= $sel === $c['name'] ? 'selected' : '' ?>">
      <td><a href="index.php?p=docker&amp;c=<?= urlencode($c['name']) ?>"><b><?= e($c['name']) ?></b></a><?= $c['project'] ? '<div class="muted">compose: ' . e($c['project']) . '</div>' : '' ?></td>
      <td><?= Html::badge($c['state'], $run ? 'ok' : ($c['state'] === 'exited' ? 'muted' : 'warn')) ?><div class="muted"><?= e($c['status']) ?></div></td>
      <td><code><?= e($c['image']) ?></code></td>
      <td class="muted"><?= e(implode(', ', $c['ports'])) ?></td>
      <td class="num"><?= $c['stats'] ? e($c['stats']['cpu']) : '—' ?></td>
      <td><?= $c['stats'] ? e($c['stats']['mem']) . ' <span class="muted">' . e($c['stats']['mem_pct']) . '</span>' : '—' ?></td>
      <td><?php $lt = Docker::limitText($limits[$c['name']] ?? null); ?>
          <a href="index.php?p=docker&amp;c=<?= urlencode($c['name']) ?>#limits" title="Change limits"><?= $lt !== '' ? e($lt) : '<span class="muted">none</span>' ?></a>
          <?= in_array($c['name'], $drifted, true) ? '<div>' . Html::badge('saved: ' . Docker::limitText($wanted[$c['name']]) . ' — not applied', 'warn') . '</div>' : '' ?></td>
      <td class="muted"><?= $run ? e($c['created']) : '' ?></td>
      <td class="actions">
        <?= in_array($c['name'], $drifted, true) ? Html::action('limits-reapply', 'Reapply limits', $h, 'primary') : '' ?>
        <?= $run ? Html::action('stop', 'Stop', $h) . Html::action('restart', 'Restart', $h) : Html::action('start', 'Start', $h, 'primary') ?>
        <?= Html::action('remove', 'Remove', $h, 'danger', "Remove container {$c['name']}? (volumes are kept)") ?>
      </td>
    </tr>
    <?php endforeach ?>
    <?php if (!$containers): ?><tr><td colspan="9" class="empty">No containers.</td></tr><?php endif ?>
    </tbody>
  </table>
</section>

<?php if ($selC): $cur = $limits[$sel] ?? ['cpus' => null, 'mem' => null]; $memG = Docker::memInput($cur['mem']); ?>
<form method="post" class="card" id="limits"><?= Html::csrf() ?>
  <h2><?= e($sel) ?> — resource limits <a class="muted" style="margin-left:auto;font-weight:400" href="index.php?p=docker">close</a></h2>
  <input type="hidden" name="name" value="<?= e($sel) ?>">
  <div class="fields" style="max-width:44rem">
    <label class="field"><span>CPUs (of <?= $cap['cpus'] ?>)</span><input name="cpus" type="number" min="0.01" max="<?= $cap['cpus'] ?>" step="0.01" value="<?= $cur['cpus'] !== null ? e((string)$cur['cpus']) : '' ?>" placeholder="no limit"></label>
    <label class="field"><span>Max memory (of <?= Html::bytes($cap['mem'], 0) ?>)</span><input name="memory" value="<?= e($memG) ?>" placeholder="no limit — e.g. 512m, 4g" pattern="\s*\d+(\.\d+)?\s*[kKmMgGtT]?[iI]?[bB]?\s*"></label>
    <div class="field"><span>&nbsp;</span><button name="action" value="limits" class="primary">Apply</button></div>
  </div>
  <p class="hint">Applied straight away with <code>docker update</code>, no restart. CPUs can be fractional (1.5 = one and a half cores). Memory is a hard cap with no extra swap. Leave a box empty for no limit.
    <?php if ($selC['project']): ?><br>This container belongs to the compose project <b><?= e($selC['project']) ?></b>. Compose recreates it on <i>Pull &amp; up</i> or after an edit, which drops these limits — the page then flags it and offers <i>Reapply limits</i>. To make them permanent, put <code>cpus: <?= $cur['cpus'] !== null ? e((string)$cur['cpus']) : '2' ?></code> and <code>mem_limit: <?= $memG !== '' ? e($memG) : '4g' ?></code> under the service in the compose file.<?php endif ?></p>
</form>

<section class="card flush">
  <div class="cardhead"><h2><?= e($sel) ?> — logs <span id="clog-state" class="badge ok">live</span></h2>
    <form method="get" class="actions" style="margin:0"><input type="hidden" name="p" value="docker"><input type="hidden" name="c" value="<?= e($sel) ?>">
      <label class="muted">tail <select name="n" onchange="this.form.submit()"><?php foreach ([100, 200, 500, 2000] as $n) echo "<option value=\"$n\"" . ($n === $tail ? ' selected' : '') . ">$n</option>"; ?></select></label>
      <a href="index.php?p=docker" class="muted">close</a></form></div>
  <pre id="clog" class="console" data-poll="index.php?p=docker&amp;logs=<?= urlencode($sel) ?>&amp;n=<?= $tail ?>" data-state="clog-state" data-running="1" data-interval="3000"><?= e(Docker::logs($sel, $tail)) ?: '(no output)' ?></pre>
  <details class="inline" style="padding:1rem 1.25rem"><summary>inspect</summary><pre><?= e(Docker::inspect($sel)) ?></pre></details>
</section>
<?php endif ?>

<div class="grid">
<section class="card flush">
  <h2>Images <span class="count"><?= count($images) ?></span></h2>
  <table class="list">
    <thead><tr><th>Repository</th><th>Tag</th><th>Size</th><th>Created</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($images as $i): ?>
    <tr><td><code><?= e($i['repo']) ?></code></td><td><?= e($i['tag']) ?></td><td><?= e($i['size']) ?></td><td class="muted"><?= e($i['created']) ?></td>
        <td class="actions"><?= Html::action('rmi', 'Remove', ['id' => $i['id']], 'danger', "Remove image {$i['repo']}:{$i['tag']}?") ?></td></tr>
    <?php endforeach ?>
    <?php if (!$images): ?><tr><td colspan="5" class="empty">No images.</td></tr><?php endif ?>
    </tbody>
  </table>
</section>

<section>
  <form method="post" class="card inline-form"><?= Html::csrf() ?>
    <h2>Pull image </h2>
    <label><span>Image</span><input name="image" placeholder="ghcr.io/org/app:latest" required pattern="[a-z0-9][a-z0-9._/:@-]*"></label>
    <p class="actions"><button name="action" value="pull" class="primary" <?= $pulling ? 'disabled' : '' ?>>Pull</button>
      <span class="muted">Pulls the image only; restart the container afterwards to use it.</span></p>
  </form>
  <?php if (!$pulling) echo $jobCard; ?>
</section>
</div>
<?php Html::foot();
