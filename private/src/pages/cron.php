<?php
declare(strict_types=1);

if (is_post()) {
    $errors = Cron::save(Store::rows(Cron::FIELDS, 'cmd'));
    if ($errors) foreach ($errors as $e) flash('err', $e); else flash('ok', 'Cron jobs saved');
    redirect('cron');
}

$jobs = Cron::jobs();
Html::head('Cron');

$row = function (int|string $i, array $r): string {
    $t = fn($f, $title) => Html::input($f, $i, $r[$f], ['size' => 4, 'placeholder' => '*', 'title' => $title]);
    return '<tr>'
        . '<td>' . Html::check('enabled', $i, $r['enabled'], 'Enabled') . '</td>'
        . '<td>' . $t('min', 'Minute (0–59)') . '</td><td>' . $t('hour', 'Hour (0–23)') . '</td><td>' . $t('dom', 'Day of month') . '</td>'
        . '<td>' . $t('mon', 'Month') . '</td><td>' . $t('dow', 'Day of week (0–7)') . '</td>'
        . '<td>' . Html::input('user', $i, $r['user'], ['size' => 6]) . '</td>'
        . '<td>' . Html::input('cmd', $i, $r['cmd'], ['size' => 52, 'placeholder' => 'blank = remove']) . '</td>'
        . '<td><button type="button" class="link" data-remove>✕</button></td></tr>';
};
$blank = ['enabled' => true, 'min' => '', 'hour' => '', 'dom' => '', 'mon' => '', 'dow' => '', 'user' => 'root', 'cmd' => ''];
?>
<form method="post" class="card"><?= Html::csrf() ?>
<table class="list edit" data-template="row-tpl">
  <tr><th>On</th><th>Min</th><th>Hour</th><th>DoM</th><th>Mon</th><th>DoW</th><th>User</th><th>Command</th><th></th></tr>
  <?php foreach ($jobs as $i => $r) echo $row($i, $r); ?>
</table>
<template id="row-tpl"><?= $row('__i__', $blank) ?></template>
<p class="actions">
  <button type="button" data-add>+ Add job</button>
  <button name="action" value="save" class="primary">Save</button>
</p>
<p class="muted">Rendered to <code><?= e(Helper::path('cron')) ?></code> — cron picks up changes automatically. Disabled jobs are written commented-out.</p>
</form>
<?php Html::foot();
