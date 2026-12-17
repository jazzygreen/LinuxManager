<?php
declare(strict_types=1);

if (is_post()) {
    switch (post('action')) {
        case 'login':
            $patch = ['auth' => ['enabled' => post_bool('enabled'), 'user' => post('user')]];
            $pw = (string)($_POST['password'] ?? '');
            if ($pw !== '') $patch['auth']['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
            if (!preg_match('/^[A-Za-z0-9._-]{1,32}$/', $patch['auth']['user'])) flash('err', 'Bad username');
            elseif ($patch['auth']['enabled'] && $pw === '' && empty($config['auth']['password_hash'])) flash('err', 'Set a password before enabling login');
            elseif (Setup::updateConfig($patch)) { flash('ok', 'Login settings saved'); if (!$patch['auth']['enabled']) unset($_SESSION['user']); }
            else flash('err', 'Could not write config.php');
            break;
        case 'timezone':
            if (report_result(Setup::setTimezone(post('tz')), 'Timezone set to ' . post('tz'))) Shell::sudo(['systemctl', 'reload', 'apache2']);
            break;
        case 'zfsgroup':
            report_result(Shell::sudo(['groupadd', 'zfs']), 'Group zfs created');
            break;
    }
    redirect('setup');
}

$checks = Setup::checks($config);
$pkgs = Setup::installedPackages();
$tz = Setup::timezone();
$zfsGroup = Shell::run(['getent', 'group', 'zfs'])->ok;
$allOk = !array_filter($checks, fn($c) => $c[1] === false);
Html::head('Setup');
?>
<div class="grid">
<section>
  <section class="card">
    <h2>Health <?= Html::badge($allOk ? 'all good' : 'attention', $allOk ? 'ok' : 'bad') ?></h2>
    <div class="checks">
      <?php foreach ($checks as [$label, $ok, $detail]): ?>
      <div><?= $ok === null ? Html::badge('missing', 'warn') : Html::badge($ok ? 'OK' : 'FAIL', $ok ? 'ok' : 'bad') ?></div>
      <div><span class="label"><?= e($label) ?></span><span class="detail"><?= e($detail) ?></span></div>
      <?php endforeach ?>
    </div>
    <?php if (!$zfsGroup): ?><p class="actions"><?= Html::action('zfsgroup', 'Create group zfs', [], 'sm') ?></p><?php endif ?>
  </section>

  <section class="card">
    <h2>Packages <span class="count"><?= count(array_filter(Setup::PACKAGES, fn($p) => isset($pkgs[$p]))) ?>/<?= count(Setup::PACKAGES) ?></span></h2>
    <div class="pkgs">
      <?php foreach (Setup::PACKAGES as $p) echo Html::badge($p, isset($pkgs[$p]) ? 'ok' : 'bad'); ?>
    </div>
    <p class="hint">Missing packages: <code>apt install &lt;name&gt;</code>, or re-run <code>install.sh</code>.</p>
  </section>
</section>

<section>
  <form method="post" class="card inline-form"><?= Html::csrf() ?>
    <h2>Login</h2>
    <label><span>Require login</span><input type="checkbox" name="enabled" value="1" <?= !empty($config['auth']['enabled']) ? 'checked' : '' ?>></label>
    <label><span>Username</span><input name="user" value="<?= e($config['auth']['user'] ?? 'admin') ?>"></label>
    <label><span>New password</span><input name="password" type="password" autocomplete="new-password" placeholder="leave blank to keep"></label>
    <p class="actions"><button name="action" value="login" class="primary">Save</button></p>
    <p class="hint">Stored as a bcrypt hash in <code>config.php</code> (outside the web root).</p>
  </form>

  <form method="post" class="card inline-form"><?= Html::csrf() ?>
    <h2>Timezone</h2>
    <label><span>Current</span><b><?= e($tz) ?></b> <span class="muted" style="margin-left:.5rem"><?= date('H:i T') ?></span></label>
    <label><span>Change to</span><input name="tz" list="tzlist" placeholder="Australia/Brisbane"></label>
    <datalist id="tzlist"><?php foreach (timezone_identifiers_list() as $z) echo '<option value="' . e($z) . '">'; ?></datalist>
    <p class="actions"><button name="action" value="timezone">Set timezone</button></p>
  </form>

  <section class="card">
    <h2>Paths</h2>
    <table class="kv">
      <tr><th>Web root</th><td><code><?= e(dirname($_SERVER['SCRIPT_FILENAME'])) ?></code></td></tr>
      <tr><th>Private root</th><td><code><?= e(SYSMGR_ROOT) ?></code></td></tr>
      <tr><th>Helper</th><td><code><?= e(Helper::bin()) ?></code></td></tr>
      <tr><th>Report URL</th><td><code>report.php?token=…</code> <span class="muted">token in config.php</span></td></tr>
    </table>
  </section>
</section>
</div>
<?php Html::foot();
