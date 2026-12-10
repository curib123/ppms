<div class="page-heading"><div><div class="eyebrow">Workspace</div><h1>Synchronization</h1><p>Manage registered devices and resolve rejected operations before retrying a submission.</p></div></div>
<nav class="nav nav-underline mb-4" aria-label="Synchronization sections">
    <a class="nav-link <?= $showConflicts ? '' : 'active' ?>" href="<?= site_url('synchronization') ?>" <?= $showConflicts ? '' : 'aria-current="page"' ?>>Devices</a>
    <a class="nav-link <?= $showConflicts ? 'active' : '' ?>" href="<?= site_url('synchronization') ?>?tab=conflicts" <?= $showConflicts ? 'aria-current="page"' : '' ?>>Conflicts</a>
</nav>
<?php if (!$showConflicts): ?>
<section class="panel mb-4"><h2>Registered devices</h2><p class="text-secondary">Revoking a device stops its synchronization. Revoke its sign-in token separately if it is lost.</p><div class="table-responsive"><table class="table simple-grid" data-filter-columns="2"><thead><tr><th>Device</th><th>Account</th><th>Status</th><th>Last synchronized (UTC)</th><th>Action</th></tr></thead><tbody>
<?php foreach($devices as $d): ?><tr><td><?= esc($d['name']) ?></td><td><?= esc($d['user_id']) ?></td><td><?= esc($d['status']) ?></td><td><?= esc($d['last_seen_at']??'Never') ?></td><td><?php if($d['status']==='active'): ?><form method="post" action="<?= site_url('synchronization/devices/'.$d['id'].'/revoke') ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-danger" data-confirm="Revoke synchronization for this device?">Revoke device</button></form><?php endif ?></td></tr><?php endforeach ?>
</tbody></table></div></section>
<?php else: ?>
<section class="panel"><h2>Operation conflicts</h2><p class="text-secondary">Resolution notes acknowledge the investigation. They do not alter production records or material balances. Correct the draft and retry with a new operation identifier when its contents change.</p><div class="table-responsive"><table class="table simple-grid" data-filter-columns="2"><thead><tr><th>Recorded (UTC)</th><th>Issue</th><th>Status</th><th>Resolution</th></tr></thead><tbody>
<?php foreach ($conflicts as $conflict): ?>
    <tr>
        <td><?= esc($conflict['created_at']) ?></td>
        <td>
            <?= esc($conflict['message']) ?>
            <?php if ($conflict['record_id']): ?>
                <div><a href="<?= site_url('production/record/' . $conflict['record_id']) ?>">Open record</a></div>
            <?php endif ?>
        </td>
        <td><?= esc($conflict['status']) ?></td>
        <td>
            <?php if ($conflict['status'] === 'open'): ?>
                <button class="btn btn-outline-primary btn-sm" type="button" aria-haspopup="dialog" disabled
                    data-conflict-action="<?= esc(site_url('synchronization/conflicts/' . $conflict['id'] . '/resolve'), 'attr') ?>"
                    data-conflict-message="<?= esc($conflict['message'], 'attr') ?>">Resolve</button>
            <?php else: ?>
                <?= esc($conflict['resolution'] ?? '') ?>
            <?php endif ?>
        </td>
    </tr>
<?php endforeach ?>
</tbody></table></div></section>
<dialog class="ppm-dialog" id="conflict-editor" aria-labelledby="conflict-editor-title">
    <?= view('ppm/components/dialog_header', ['heading' => 'conflict-editor-title', 'title' => 'Resolve conflict']) ?>
    <div class="ppm-dialog-body">
        <p class="text-secondary" id="conflict-editor-message"></p>
        <form method="post" id="conflict-resolution-form">
            <?= csrf_field() ?>
            <label for="conflict-resolution-note" class="form-label">Resolution notes</label>
            <textarea id="conflict-resolution-note" name="resolution" class="form-control" rows="3" maxlength="1000" required></textarea>
            <div class="ppm-dialog-actions">
                <button class="btn btn-outline-secondary" type="button" data-dialog-close>Cancel</button>
                <button class="btn btn-primary" type="submit">Mark resolved</button>
            </div>
        </form>
    </div>
</dialog>
<?php endif ?>
