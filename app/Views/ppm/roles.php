<?php

use Config\AuthGroups;

$isProtected = ($editingRole['code'] ?? null) === AuthGroups::ADMIN_ROLE;
$selectedPermissions = $editingRole['permissions'] ?? ['ppm.read'];
$rolePage = site_url('administration/roles');
$action = $editingRole ? site_url('administration/roles/' . $editingRole['code']) : $rolePage;
?>
<div class="page-heading">
    <div>
        <h1>Roles &amp; permissions</h1>
        <p>Define what people can do and which departments they can access.</p>
    </div>
    <a class="btn btn-outline-secondary" href="<?= site_url('administration') ?>">Manage accounts</a>
</div>

<section class="panel mb-4" aria-labelledby="role-list-heading">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
        <h2 class="mb-0" id="role-list-heading">Roles</h2>
        <a class="btn btn-primary" href="<?= $rolePage ?>#role-editor">New role</a>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr><th scope="col">Role</th><th scope="col">Department scope</th><th scope="col">Action</th></tr>
            </thead>
            <tbody>
            <?php foreach ($roles as $role): ?>
                <tr>
                    <td>
                        <strong><?= esc($role['title']) ?></strong>
                        <?php if ($role['description'] !== ''): ?>
                            <div class="small text-secondary"><?= esc($role['description']) ?></div>
                        <?php endif ?>
                    </td>
                    <td><?= $role['department_scope'] === 'all' ? 'All departments' : 'Assigned departments' ?></td>
                    <td>
                        <a class="btn btn-sm btn-outline-secondary" href="<?= $rolePage ?>?role=<?= esc($role['code'], 'attr') ?>#role-editor"
                            aria-label="<?= esc(($role['code'] === AuthGroups::ADMIN_ROLE ? 'View ' : 'Edit ') . $role['title'], 'attr') ?>">
                            <?= $role['code'] === AuthGroups::ADMIN_ROLE ? 'View' : 'Edit' ?>
                        </a>
                    </td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel" id="role-editor" aria-labelledby="role-editor-heading">
    <h2 id="role-editor-heading">
        <?= $editingRole ? esc($editingRole['title']) : 'Create a role' ?>
    </h2>
    <?php if ($isProtected): ?>
        <p>The built-in Administrator role has all permissions and access to every department. Its settings are protected.</p>
    <?php else: ?>
        <form method="post" action="<?= $action ?>" class="mt-3">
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
                    <p class="small text-secondary">Permissions are combined across an account’s roles. Sign-in requires read access. Plant-wide permissions require all departments.</p>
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
            <div class="d-flex gap-2 mt-4">
                <button class="btn btn-primary"><?= $editingRole ? 'Save role' : 'Create role' ?></button>
                <?php if ($editingRole): ?>
                    <a class="btn btn-outline-secondary" href="<?= $rolePage ?>">Cancel</a>
                <?php endif ?>
            </div>
        </form>
    <?php endif ?>
</section>
