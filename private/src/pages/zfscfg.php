<?php
declare(strict_types=1);

$fields = ['param' => 'str', 'value' => 'str', 'comment' => 'str', 'enabled' => 'bool'];

if (is_post()) {
    $rows = Store::rows($fields, 'param');
    $apply = post('action') === 'apply';
    $errors = Zfs::saveParams($rows, $apply);
    if ($errors) foreach ($errors as $e) flash('err', $e);
    else flash('ok', $apply ? 'Saved and applied to the running module' : 'Saved — takes effect after reboot (or Save & apply)');
    redirect('zfscfg');
}

$rows = Zfs::params();
Html::head('ZFS module tuning');
?>
<p class="muted">Written to <code><?= e(Helper::path('zfs-modprobe')) ?></code> as <code>options zfs name=value</code>. "Live" shows the value the running module currently has.</p>
<form method="post" class="card"><?= Html::csrf() ?>
<table class="list edit" data-template="row-tpl">
  <tr><th>On</th><th>Parameter</th><th>Value</th><th>Live</th><th>Comment</th><th></th></tr>
  <?php foreach ($rows as $i => $r): $live = Zfs::currentParam($r['param']); ?>
  <tr>
    <td><?= Html::check('enabled', $i, $r['enabled']) ?></td>
    <td><?= Html::input('param', $i, $r['param'], ['size' => 32, 'pattern' => '[a-z0-9_]+']) ?></td>
    <td><?= Html::input('value', $i, $r['value'], ['size' => 14]) ?></td>
    <td><?= $live === null ? '<span class="muted">—</span>' : Html::badge($live, $live === $r['value'] ? 'ok' : 'warn') ?></td>
    <td><?= Html::input('comment', $i, $r['comment'], ['size' => 48]) ?></td>
    <td><button type="button" class="link" data-remove>✕</button></td>
  </tr>
  <?php endforeach ?>
</table>
<template id="row-tpl"><tr>
    <td><?= Html::check('enabled', '__i__', true) ?></td>
    <td><?= Html::input('param', '__i__', '', ['size' => 32, 'pattern' => '[a-z0-9_]+', 'placeholder' => 'zfs_arc_max']) ?></td>
    <td><?= Html::input('value', '__i__', '', ['size' => 14]) ?></td>
    <td class="muted">—</td>
    <td><?= Html::input('comment', '__i__', '', ['size' => 48]) ?></td>
    <td><button type="button" class="link" data-remove>✕</button></td>
</tr></template>
<p class="actions">
  <button type="button" data-add>+ Add parameter</button>
  <button name="action" value="save">Save</button>
  <button name="action" value="apply" class="primary">Save &amp; apply now</button>
</p>
</form>
<?php Html::foot();
