<?php

use App\Modules\Administration\AdministrationService;

$administrationUrl = site_url('administration');
$masterUrl = $administrationUrl . '?type=' . rawurlencode($masterType ?? 'materials');
$hasFormError = !empty($pageNotice['error']);
?>
<div class="page-heading">
    <div>
        <div class="eyebrow">Administration</div>
        <h1>People &amp; master data</h1>
    </div>
    <?php if ($showPeople): ?>
        <a class="btn btn-primary" data-editor-link="account-editor" aria-haspopup="dialog" href="<?= $administrationUrl ?>#account-editor">Add person</a>
    <?php else: ?>
        <a class="btn btn-primary" data-editor-link="master-editor" aria-haspopup="dialog" href="<?= $masterUrl ?>#master-editor">Add master record</a>
    <?php endif ?>
</div>

<?php if ($canManageAccounts && $canConfigure): ?>
    <nav class="nav nav-underline mb-4" aria-label="Administration sections">
        <a class="nav-link <?= $showPeople ? 'active' : '' ?>" href="<?= $administrationUrl ?>" <?= $showPeople ? 'aria-current="page"' : '' ?>>People</a>
        <a class="nav-link <?= $showPeople ? '' : 'active' ?>" href="<?= $masterUrl ?>" <?= $showPeople ? '' : 'aria-current="page"' ?>>Master data</a>
    </nav>
<?php endif ?>

<?php if ($showPeople): ?>
    <section class="panel mb-4">
        <div class="d-flex justify-content-between flex-wrap gap-3 align-items-center mb-3">
            <h2 class="mb-0">People</h2>
            <div class="d-flex gap-2 flex-wrap">
                <a class="btn btn-outline-secondary" href="<?= site_url('administration/roles') ?>">Manage roles</a>
                <div>
                    <label for="account-state-filter" class="form-label visually-hidden">Account state</label>
                    <select id="account-state-filter" class="form-select">
                        <option value="">All accounts</option>
                        <option value="active">Active accounts</option>
                        <option value="disabled">Disabled accounts</option>
                    </select>
                </div>
            </div>
        </div>
        <div class="table-responsive">
            <table id="people-grid" class="table align-middle" data-source="<?= site_url('administration/users/grid') ?>">
                <thead><tr><th>Username</th><th>Email</th><th>Roles</th><th>Departments</th><th>Status</th><th>Action</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <dialog class="ppm-dialog ppm-dialog-wide" id="account-editor" aria-labelledby="account-editor-title"
        data-record-editor <?= $editingUser || $hasFormError ? 'data-editor-auto-open' : '' ?>></dialog>
<?php else: ?>
<section class="panel mb-4"><div class="d-flex flex-wrap justify-content-between gap-3 align-items-center mb-3"><h2 class="mb-0">Master data</h2><form method="get" action="<?= site_url('administration') ?>" class="d-flex gap-2 align-items-center"><label for="master-type" class="form-label mb-0 visually-hidden">Reference category</label><select id="master-type" class="form-select" name="type"><?php foreach(AdministrationService::MASTER_TYPES as $type): ?><option value="<?= esc($type,'attr') ?>" <?= $masterType===$type?'selected':'' ?>><?= esc(ucwords(str_replace('_',' ',$type))) ?></option><?php endforeach ?></select><button class="btn btn-outline-secondary">Open</button></form></div><p class="small text-secondary">Archive unused items to remove them from new-data selectors. Codes and material stock units remain fixed to preserve history.</p><div class="table-responsive"><table id="master-data-grid" class="table align-middle" data-source="<?= site_url('administration/master/'.$masterType.'/grid') ?>" data-type="<?= esc($masterType,'attr') ?>"><thead><tr><th>Code</th><th>Name</th><th>Status</th><th>Version</th><th>Action</th></tr></thead><tbody></tbody></table></div></section>

<dialog class="ppm-dialog" id="master-editor" aria-labelledby="master-editor-title"
    data-record-editor <?= $editingMaster || $hasFormError ? 'data-editor-auto-open' : '' ?>></dialog>
<?php endif ?>
