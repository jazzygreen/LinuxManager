<?php
declare(strict_types=1);

if (is_post()) {
    if (post('action') === 'apply') {
        report_result(Net::apply(), 'netplan apply');
    } else {
        $errors = Net::save(Store::rows(Net::FIELDS, 'iface'));
        if ($errors) foreach ($errors as $e) flash('err', $e); else flash('ok', 'Network config saved and validated (not applied yet)');
    }
    redirect('nic');
}

$live = Net::interfaces();
$cfg = Net::configured();
Html::head('Network');
?>
<form method="post" class="card"><?= Html::csrf() ?>
<table class="list">
  <tr><th>Interface</th><th>State</th><th>Live address</th><th>DHCP</th><th>Optional</th><th>Address</th><th>/</th><th>Gateway</th><th>DNS</th></tr>
  <?php foreach ($live as $i => $if): $r = $cfg[$if['name']] ?? ['dhcp' => true, 'optional' => true, 'address' => '', 'prefix' => '24', 'gateway' => '', 'dns' => '']; ?>
  <tr data-dhcp-row class="<?= $r['dhcp'] ? 'is-dhcp' : '' ?>">
    <td><b><?= e($if['name']) ?></b><input type="hidden" name="iface[<?= $i ?>]" value="<?= e($if['name']) ?>"><div class="muted"><?= e($if['mac']) ?></div></td>
    <td><?= Html::badge($if['state'], $if['state'] === 'UP' ? 'ok' : 'muted') ?></td>
    <td class="muted"><?= e(implode(' ', $if['v4'])) ?><?= $if['v6'] ? '<br>' . e(implode(' ', $if['v6'])) : '' ?></td>
    <td><?= Html::check('dhcp', $i, (bool)$r['dhcp'], 'Use DHCP') ?></td>
    <td><?= Html::check('optional', $i, (bool)$r['optional'], "Don't block boot waiting for this link") ?></td>
    <td><?= Html::input('address', $i, $r['address'], ['size' => 14, 'data-static' => 1]) ?></td>
    <td><?= Html::input('prefix', $i, (string)$r['prefix'], ['size' => 2, 'data-static' => 1]) ?></td>
    <td><?= Html::input('gateway', $i, $r['gateway'], ['size' => 14, 'data-static' => 1]) ?></td>
    <td><?= Html::input('dns', $i, $r['dns'], ['size' => 24, 'placeholder' => '1.1.1.1 9.9.9.9', 'data-static' => 1]) ?></td>
  </tr>
  <?php endforeach ?>
</table>
<p class="actions">
  <button name="action" value="save" class="primary">Save &amp; validate</button>
  <button name="action" value="apply" data-confirm="Apply the saved netplan config now? A mistake here can take the box off the network.">Apply (netplan apply)</button>
</p>
<p class="muted">Rendered to <code><?= e(Helper::path('netplan')) ?></code>. Save runs <code>netplan generate</code> as a syntax check; Apply is separate on purpose.</p>
</form>
<details class="card"><summary>Routes</summary><pre><?= e(Net::routes()) ?></pre></details>
<?php Html::foot();
