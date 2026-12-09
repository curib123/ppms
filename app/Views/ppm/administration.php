<?php

use App\Modules\Administration\{AdministrationService, PasswordPolicy};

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
        <a class="btn btn-primary" href="<?= $administrationUrl ?>#account-editor">Add person</a>
    <?php else: ?>
        <a class="btn btn-primary" href="<?= $masterUrl ?>#master-editor">Add master record</a>
    <?php endif ?>
</div>

<?php if ($canManageAccounts && $canConfigure): ?>
    <nav class="nav nav-underline mb-4" aria-label="Administration sections">
        <a class="nav-link <?= $showPeople ? 'active' : '' ?>" href="<?= $administrationUrl ?>" <?= $showPeople ? 'aria-current="page"' : '' ?>>People</a>
        <a class="nav-link <?= $showPeople ? '' : 'active' ?>" href="<?= $masterUrl ?>" <?= $showPeople ? '' : 'aria-current="page"' ?>>Master data</a>
    </nav>
<?php endif ?>

<?php if ($showPeople): ?>
    <?php
    $selectedRoles = $editingUser['groups'] ?? [$defaultRole];
    $accountAction = $editingUser ? 'administration/users/' . $editingUser['id'] : 'administration/users';
    ?>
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

    <details class="panel mb-4" id="account-editor" <?= $editingUser || $hasFormError ? 'open' : '' ?>>
        <summary><strong><?= $editingUser ? 'Edit ' . esc($editingUser['username']) : 'Create an account' ?></strong></summary>
        <form method="post" action="<?= site_url($accountAction) ?>" class="mt-3" autocomplete="off">
            <?= csrf_field() ?>
            <?php if ($editingUser): ?>
                <input type="hidden" name="version" value="<?= esc($editingUser['version'], 'attr') ?>">
            <?php endif ?>
            <div class="row g-3">
                <div class="col-md-4">
                    <label for="account-username" class="form-label">Username</label>
                    <input id="account-username" class="form-control" name="username" value="<?= esc($editingUser['username'] ?? '', 'attr') ?>"
                        pattern="[A-Za-z0-9_.\-]{3,30}" maxlength="30" required autocomplete="off">
                </div>
                <div class="col-md-4">
                    <label for="account-email" class="form-label">Email</label>
                    <input id="account-email" class="form-control" type="email" name="email" value="<?= esc($editingUser['email'] ?? '', 'attr') ?>"
                        maxlength="254" required autocomplete="off">
                </div>
                <div class="col-md-4">
                    <label for="account-password" class="form-label"><?= $editingUser ? 'New password (optional)' : 'Initial password' ?></label>
                    <input id="account-password" class="form-control" name="password" type="password"
                        data-min-bytes="<?= PasswordPolicy::MIN_BYTES ?>" data-max-bytes="<?= PasswordPolicy::maximumBytes() ?>"
                        data-password-policy="<?= esc(PasswordPolicy::message(), 'attr') ?>" aria-describedby="account-password-guidance"
                        autocomplete="new-password" <?= $editingUser ? '' : 'required' ?>>
                    <div class="form-text" id="account-password-guidance">
                        <?= $editingUser ? 'Leave blank to retain the current password. ' : '' ?>
                        <?= esc(PasswordPolicy::message()) ?> Plain letters use one byte. Accented letters and emoji may use more.
                    </div>
                </div>
                <fieldset class="col-md-6">
                    <legend class="form-label fs-6">Roles</legend>
                    <div class="row g-2">
                        <?php foreach ($roles as $key => $role): ?>
                            <div class="col-sm-6">
                                <label class="form-check">
                                    <input class="form-check-input" type="checkbox" name="groups[]" value="<?= esc($key, 'attr') ?>"
                                        <?= in_array($key, $selectedRoles, true) ? 'checked' : '' ?>>
                                    <span class="form-check-label"><?= esc($role['title']) ?></span>
                                </label>
                            </div>
                        <?php endforeach ?>
                    </div>
                </fieldset>
                <div class="col-md-6">
                    <label for="account-departments" class="form-label">Assigned departments</label>
                    <select id="account-departments" class="form-select" name="department_ids[]" data-searchable multiple>
                        <?php foreach ($departments as $department): ?>
                            <option value="<?= esc($department['id'], 'attr') ?>"
                                <?= in_array((int) $department['id'], $editingUser['department_ids'] ?? [], true) ? 'selected' : '' ?>>
                                <?= esc($department['name']) ?>
                            </option>
                        <?php endforeach ?>
                    </select>
                    <div class="form-text">Select departments for roles limited to assigned departments. An all-departments role gives access across the plant.</div>
                </div>
                <div class="col-12">
                    <input type="hidden" name="enabled" value="0">
                    <label class="form-check">
                        <input class="form-check-input" name="enabled" type="checkbox" value="1" <?= ($editingUser['enabled'] ?? true) ? 'checked' : '' ?>>
                        <span class="form-check-label">Account enabled</span>
                    </label>
                </div>
                <?php if ($editingUser): ?>
                    <div class="col-12">
                        <label for="account-reason" class="form-label">Reason for change</label>
                        <input id="account-reason" name="reason" class="form-control" maxlength="500" required>
                    </div>
                <?php endif ?>
            </div>
            <div class="d-flex gap-2 mt-4">
                <button class="btn btn-primary"><?= $editingUser ? 'Save account' : 'Create account' ?></button>
                <?php if ($editingUser): ?>
                    <a class="btn btn-outline-secondary" href="<?= site_url('administration') ?>">Cancel</a>
                <?php endif ?>
            </div>
        </form>
    </details>
<?php else: ?>
<section class="panel mb-4"><div class="d-flex flex-wrap justify-content-between gap-3 align-items-center mb-3"><h2 class="mb-0">Master data</h2><form method="get" action="<?= site_url('administration') ?>" class="d-flex gap-2 align-items-center"><label for="master-type" class="form-label mb-0 visually-hidden">Reference category</label><select id="master-type" class="form-select" name="type"><?php foreach(AdministrationService::MASTER_TYPES as $type): ?><option value="<?= esc($type,'attr') ?>" <?= $masterType===$type?'selected':'' ?>><?= esc(ucwords(str_replace('_',' ',$type))) ?></option><?php endforeach ?></select><button class="btn btn-outline-secondary">Open</button></form></div><p class="small text-secondary">Archive unused items to remove them from new-data selectors. Codes and material stock units remain fixed to preserve history.</p><div class="table-responsive"><table id="master-data-grid" class="table align-middle" data-source="<?= site_url('administration/master/'.$masterType.'/grid') ?>" data-type="<?= esc($masterType,'attr') ?>"><thead><tr><th>Code</th><th>Name</th><th>Status</th><th>Version</th><th>Action</th></tr></thead><tbody></tbody></table></div></section>

<details class="panel" id="master-editor" <?= $editingMaster || $hasFormError ? 'open' : '' ?>>
  <summary><strong><?= $editingMaster ? 'Edit ' . esc($editingMaster['name']) : 'Add master record' ?></strong></summary>
  <?php $masterAction = 'administration/master/' . $masterType . ($editingMaster ? '/' . $editingMaster['id'] : ''); ?>
  <form class="mt-3" method="post" action="<?= site_url($masterAction) ?>">
    <?= csrf_field() ?><input type="hidden" name="type" value="<?= esc($masterType,'attr') ?>"><?php if($editingMaster): ?><input type="hidden" name="version" value="<?= esc($editingMaster['version'],'attr') ?>"><?php endif ?>
    <div class="row g-3"><div class="col-md-4"><label for="master-code" class="form-label">Code</label><input id="master-code" class="form-control" name="code" required maxlength="50" value="<?= esc($editingMaster['code']??'','attr') ?>" <?= $editingMaster?'readonly':'' ?>></div><div class="col-md-8"><label for="master-name" class="form-label">Name</label><input id="master-name" class="form-control" name="name" required maxlength="<?= $masterType==='departments'?150:180 ?>" value="<?= esc($editingMaster['name']??'','attr') ?>"></div>
    <?php if($masterType==='materials'): ?><div class="col-md-4"><label for="material-unit" class="form-label">Stock unit</label><input id="material-unit" class="form-control" name="unit" required maxlength="24" placeholder="kg" value="<?= esc($editingMaster['unit']??'','attr') ?>" <?= $editingMaster?'readonly':'' ?>></div><?php endif ?>
    <?php if($editingMaster): ?><div class="col-12"><input type="hidden" name="active" value="0"><label class="form-check"><input type="checkbox" class="form-check-input" name="active" value="1" <?= $editingMaster['active']?'checked':'' ?>><span class="form-check-label">Active for new records</span></label></div><div class="col-12"><label for="master-reason" class="form-label">Reason for change</label><input id="master-reason" class="form-control" name="reason" required maxlength="500"></div><?php endif ?>
    </div><div class="d-flex gap-2 mt-4"><button class="btn btn-primary"><?= $editingMaster?'Save master data':'Add master data' ?></button><?php if($editingMaster): ?><a class="btn btn-outline-secondary" href="<?= site_url('administration').'?type='.rawurlencode($masterType) ?>">Cancel</a><?php endif ?></div>
  </form>
</details>
<?php endif ?>
