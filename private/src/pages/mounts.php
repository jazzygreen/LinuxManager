<?php
declare(strict_types=1);

$root = Helper::paths()['mount-root'] ?? $config['mount_root'] ?? '/mnt';   // the helper enforces it, so ask the helper

if (is_post()) {
    $dev = post('device');
    if (post('action') === 'umount') report_result(Mounts::umount($dev), "Unmounted $dev");
    if (post('action') === 'mount') report_result(Mounts::mount($dev, post('target'), post('fstype'), $root), "Mounted $dev");
    redirect('mounts');
}

$parts = Mounts::list();
$free = array_filter($parts, fn($p) => empty($p['mountpoint']) && $p['fstype'] !== '' && !in_array($p['fstype'], ['zfs_member', 'swap', 'LVM2_member', 'linux_raid_member']));

Html::head('Mounts');
?>
<section class="card flush">
<table class="list">
  <tr><th>Device</th><th>Size</th><th>FS</th><th>Label</th><th>Removable</th><th>RO</th><th>Mountpoint</th><th></th></tr>
  <?php foreach ($parts as $p): ?>
  <tr>
    <td><code><?= e($p['path']) ?></code></td><td><?= e($p['size']) ?></td><td><?= e($p['fstype']) ?></td><td><?= e($p['label']) ?></td>
    <td><?= $p['rm'] ? 'yes' : '' ?></td><td><?= $p['ro'] ? 'yes' : '' ?></td>
    <td><?= e($p['mountpoint'] ?? '') ?></td>
    <td><?php if ($p['mountpoint'] && str_starts_with($p['mountpoint'], $root . '/')) echo Html::action('umount', 'Unmount', ['device' => $p['path']], 'danger', "Unmount {$p['path']}?"); ?></td>
  </tr>
  <?php endforeach ?>
</table>
</section>

<form method="post" class="card inline-form"><?= Html::csrf() ?>
  <h2>Mount a partition</h2>
  <label><span>Device</span><select name="device" <?= $free ? '' : 'disabled' ?>>
    <?php foreach ($free as $p): ?><option value="<?= e($p['path']) ?>"><?= e($p['path']) ?> (<?= e($p['fstype']) ?>, <?= e($p['size']) ?>)</option><?php endforeach ?>
    <?php if (!$free): ?><option>nothing unmounted</option><?php endif ?>
  </select></label>
  <label><span>Mountpoint</span><input name="target" placeholder="<?= e($root) ?>/usb" required></label>
  <label><span>Type</span><input name="fstype" placeholder="auto"></label>
  <p class="actions"><button name="action" value="mount" class="primary" <?= $free ? '' : 'disabled' ?>>Mount</button></p>
  <p class="hint">Only mountpoints under <code><?= e($root) ?></code> are allowed; the directory is created if needed. Not persisted to fstab.</p>
</form>
<?php Html::foot();
