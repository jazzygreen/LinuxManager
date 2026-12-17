<?php
declare(strict_types=1);

if (is_post()) {
    $what = post('action');
    $mins = (int)post('minutes', '1');
    $label = ['reboot' => "Reboot scheduled in $mins min", 'poweroff' => "Shutdown scheduled in $mins min", 'cancel' => 'Pending power operation cancelled'][$what] ?? null;
    if ($label) report_result(Power::schedule($what, $mins), $label);
    redirect('ctrl');
}

$p = Power::pending();
Html::head('Power', true, $p['type'] ? 15 : 0);
?>
<section class="card">
  <h2>Status</h2>
  <?php if ($p['type']): ?>
    <p><?= Html::badge(strtoupper($p['type']), 'warn') ?> pending at <b><?= date('H:i:s, j M Y', $p['at']) ?></b></p>
    <?= Html::action('cancel', 'Cancel', [], 'primary') ?>
  <?php else: ?>
    <p><?= Html::badge('No power operation pending', 'ok') ?></p>
  <?php endif ?>
</section>

<div class="grid">
<form method="post" class="card inline-form"><?= Html::csrf() ?>
  <h2>Reboot</h2>
  <label><span>Delay (min)</span><input name="minutes" type="number" min="0" max="1440" value="1"></label>
  <p class="actions"><button name="action" value="reboot" class="danger" data-confirm="Reboot this machine?">Reboot</button></p>
</form>
<form method="post" class="card inline-form"><?= Html::csrf() ?>
  <h2>Shutdown</h2>
  <label><span>Delay (min)</span><input name="minutes" type="number" min="0" max="1440" value="1"></label>
  <label><span></span><input type="checkbox" data-enables="shutdown-btn"> I understand it must be powered back on manually</label>
  <p class="actions"><button id="shutdown-btn" name="action" value="poweroff" class="danger" disabled data-confirm="Power off this machine?">Shutdown</button></p>
</form>
</div>
<?php Html::foot();
