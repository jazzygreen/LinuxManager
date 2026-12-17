<?php
declare(strict_types=1);

if (is_post()) {
    $u = post('username');
    switch (post('action')) {
        case 'create':   report_result(Users::create($u, (string)($_POST['password'] ?? ''), $config), "User $u created/updated"); break;
        case 'password': report_result(Users::setPassword($u, (string)($_POST['password'] ?? '')), "Samba password set for $u"); break;
        case 'delete':   report_result(Users::delete($u), "User $u removed"); break;
    }
    redirect('users');
}

$users = Users::list();
Html::head('Users');
?>
<section class="card flush">
<table class="list">
  <tr><th>User</th><th>UID</th><th>Groups</th><th>Shell</th><th>Samba</th><th></th></tr>
  <?php foreach ($users as $u): ?>
  <tr>
    <td><b><?= e($u['name']) ?></b></td><td><?= $u['uid'] ?></td><td class="muted"><?= e($u['groups']) ?></td>
    <td class="muted"><?= e($u['shell']) ?></td><td><?= Html::yesno($u['samba']) ?></td>
    <td class="actions"><?= Html::action('delete', 'Remove', ['username' => $u['name']], 'danger', "Delete {$u['name']} and their home directory?") ?></td>
  </tr>
  <?php endforeach ?>
</table>
</section>

<div class="grid">
<form method="post" class="card inline-form"><?= Html::csrf() ?>
  <h2>Create / update user</h2>
  <label><span>Username</span><input name="username" pattern="[a-z_][a-z0-9_-]{0,31}" required autocomplete="off"></label>
  <label><span>Password</span><input name="password" type="password" required autocomplete="new-password"></label>
  <p class="actions"><button name="action" value="create" class="primary">Create / set password</button></p>
  <p class="hint">New accounts get shell <code><?= e($config['users']['shell'] ?? '/usr/sbin/nologin') ?></code>, group <code><?= e($config['users']['primary_group'] ?? '(default)') ?></code> + <code><?= e(implode(',', $config['users']['groups'] ?? [])) ?></code>, and a Samba password. Existing accounts just get the Samba password reset.</p>
</form>
</div>
<?php Html::foot();
