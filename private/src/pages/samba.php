<?php
declare(strict_types=1);

if (is_post()) {
    if (post('action') === 'restart') {
        report_result(Samba::restart(), 'Samba restarted');
    } else {
        $errors = Samba::save(Store::rows(Samba::FIELDS, 'name'), $config);
        if ($errors) foreach ($errors as $e) flash('err', $e); else flash('ok', 'Shares saved and smbd reloaded');
    }
    redirect('samba');
}

$shares = Samba::shares();
$smb = Samba::status();
Html::head('Samba shares');

$row = function (int|string $i, array $r): string {
    return '<tr>'
        . '<td>' . Html::input('name', $i, $r['name'], ['size' => 12, 'placeholder' => 'blank = remove']) . '</td>'
        . '<td>' . Html::input('comment', $i, $r['comment'], ['size' => 16]) . '</td>'
        . '<td>' . Html::input('path', $i, $r['path'], ['size' => 34, 'placeholder' => '/mnt/tank/…']) . '</td>'
        . '<td>' . Html::input('force_user', $i, $r['force_user'], ['size' => 9, 'title' => 'Files are created as this user (optional)']) . '</td>'
        . '<td>' . Html::input('valid_users', $i, $r['valid_users'], ['size' => 22, 'title' => 'Space-separated; blank = anyone the share allows']) . '</td>'
        . '<td>' . Html::check('guest', $i, $r['guest'], 'Guest access') . '</td>'
        . '<td>' . Html::check('readonly', $i, $r['readonly'], 'Read only') . '</td>'
        . '<td>' . Html::check('shadow', $i, $r['shadow'], 'Expose ZFS snapshots as Previous Versions') . '</td>'
        . '<td><button type="button" class="link" data-remove>✕</button></td></tr>';
};
$blank = ['name' => '', 'comment' => '', 'path' => '', 'force_user' => '', 'valid_users' => '', 'guest' => false, 'readonly' => false, 'shadow' => false];
?>
<form method="post" class="card"><?= Html::csrf() ?>
<table class="list edit" data-template="row-tpl">
  <tr><th>Name</th><th>Comment</th><th>Path</th><th>Force user</th><th>Valid users</th><th>Guest</th><th>RO</th><th>Snapshots</th><th></th></tr>
  <?php foreach ($shares as $i => $r) echo $row($i, $r); ?>
</table>
<template id="row-tpl"><?= $row('__i__', $blank) ?></template>
<p class="actions">
  <button type="button" data-add>+ Add share</button>
  <button name="action" value="save" class="primary">Save &amp; reload</button>
  <button name="action" value="restart" data-confirm="Restart smbd? Open sessions will drop.">Restart Samba</button>
</p>
<p class="muted">Rendered to <code><?= e(Helper::path('samba-shares')) ?></code> and checked with <code>testparm</code> before reload.</p>
</form>

<div class="grid">
<section class="card flush">
  <h2>Active sessions <span class="count"><?= count($smb['sessions']) ?></span></h2>
  <?php if ($smb['error']): ?><p class="empty">⚠ <?= e($smb['error']) ?></p>
  <?php elseif (!$smb['sessions']): ?><p class="empty">No one connected.</p><?php else: ?>
  <table class="list"><thead><tr><th>User</th><th>Machine</th><th>Address</th><th>Protocol</th><th>Encryption</th></tr></thead><tbody>
  <?php foreach ($smb['sessions'] as $s): ?>
  <tr><td><b><?= e($s['user']) ?></b><?= $s['group'] ? '<div class="muted">' . e($s['group']) . '</div>' : '' ?></td>
      <td><?= e($s['host']) ?></td><td class="muted"><?= e($s['ip']) ?></td><td><?= e($s['proto']) ?></td>
      <td class="muted"><?= e(trim(($s['enc'] && $s['enc'] !== '-' ? $s['enc'] : '') . ' ' . ($s['signing'] && $s['signing'] !== '-' ? 'signed' : ''))) ?: '—' ?></td></tr>
  <?php endforeach ?></tbody></table><?php endif ?>
</section>
<section class="card flush">
  <h2>Open shares <span class="count"><?= count($smb['shares']) ?></span></h2>
  <?php if (!$smb['shares']): ?><p class="empty">No share connections.</p><?php else: ?>
  <table class="list"><thead><tr><th>Share</th><th>Machine</th><th>Connected</th></tr></thead><tbody>
  <?php foreach ($smb['shares'] as $t): ?>
  <tr><td><b><?= e($t['share']) ?></b></td><td class="muted"><?= e($t['host']) ?></td><td class="muted"><?= ($ts = strtotime($t['since'])) ? date('D j M H:i', $ts) : e($t['since']) ?></td></tr>
  <?php endforeach ?></tbody></table><?php endif ?>
</section>
</div>
<?php Html::foot();
