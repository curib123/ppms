<?php

use Config\AuthGroups;

$isProtected = ($editingRole['code'] ?? null) === AuthGroups::ADMIN_ROLE;
$selectedPermissions = $editingRole['permissions'] ?? ['ppm.read'];
$rolePage = site_url('administration/roles');
$action = $editingRole ? site_url('administration/roles/' . $editingRole['code']) : $rolePage;
?>
<?= view('ppm/components/dialog_header', [
    'heading' => 'role-editor-title',
    'title' => $editingRole ? $editingRole['title'] : 'Create a role',
]) ?>
<div class="ppm-dialog-body">
    <?php if ($isProtected): ?>
        <p>The built-in Administrator role has all permissions and access to every department. Its settings are protected.</p>
    <?php else: ?>
        <form method="post" action="<?= $action ?>">
            <?= csrf_field() ?>
            <?php if ($editingRole): ?>
                <input type="hidden" name="version" value="<?= esc($editingRole['version'], 'attr') ?>">
            <?php endif ?>
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="role-title" class="form-label">Role name</label>
                    <input id="role-title" name="title" class="form-control" maxlength="100" required
                        value="<?= esc($editingRole['title'] ?? '', 'attr') ?>">
                </div>
                <div class="col-md-6">
                    <label for="role-code" class="form-label">Role key</label>
                    <input id="role-code" name="code" class="form-control" pattern="[a-z][a-z0-9_]{1,49}" maxlength="50" required
                        aria-describedby="role-code-hint" value="<?= esc($editingRole['code'] ?? '', 'attr') ?>" <?= $editingRole ? 'readonly' : '' ?>>
                    <div class="form-text" id="role-code-hint">
                        Use 2–50 lowercase letters, digits or underscores, starting with a letter. The key stays the same after creation.
                    </div>
                </div>
                <div class="col-12">
                    <label for="role-description" class="form-label">Description <span class="text-secondary">(optional)</span></label>
                    <textarea id="role-description" name="description" class="form-control" rows="2"
                        maxlength="500"><?= esc($editingRole['description'] ?? '') ?></textarea>
                </div>
                <div class="col-md-6">
                    <label for="department-scope" class="form-label">Department scope</label>
                    <select id="department-scope" name="department_scope" class="form-select">
                        <option value="assigned">Assigned departments</option>
                        <option value="all" <?= ($editingRole['department_scope'] ?? '') === 'all' ? 'selected' : '' ?>>All departments</option>
                    </select>
                </div>
                <fieldset class="col-12">
                    <legend class="form-label fs-6">Permissions</legend>
                    <p class="small text-secondary">Each permission follows the department scope of the role that grants it. Sign-in requires read access. Evaluation, checking and approval also require review permission. Reversal also requires amendment permission.</p>
                    <div class="row g-2">
                        <?php foreach ($permissions as $permission => $label): ?>
                            <div class="col-md-6">
                                <label class="form-check">
                                    <input type="checkbox" class="form-check-input" name="permissions[]"
                                        value="<?= esc($permission, 'attr') ?>" <?= in_array($permission, $selectedPermissions, true) ? 'checked' : '' ?>>
                                    <span class="form-check-label"><?= esc($label) ?></span>
                                </label>
                            </div>
                        <?php endforeach ?>
                    </div>
                </fieldset>
            </div>
            <div class="ppm-dialog-actions">
                <button class="btn btn-outline-secondary" type="button" data-editor-close>Cancel</button>
                <button class="btn btn-primary"><?= $editingRole ? 'Save role' : 'Create role' ?></button>
            </div>
        </form>
    <?php endif ?>
</div>
