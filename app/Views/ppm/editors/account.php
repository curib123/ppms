<?php

use App\Modules\Administration\PasswordPolicy;

$selectedRoles = $editingUser['groups'] ?? [$defaultRole];
$accountAction = $editingUser ? 'administration/users/' . $editingUser['id'] : 'administration/users';
?>
<?= view('ppm/components/dialog_header', [
    'heading' => 'account-editor-title',
    'title' => $editingUser ? 'Edit ' . $editingUser['username'] : 'Add person',
]) ?>
<div class="ppm-dialog-body">
    <form method="post" action="<?= site_url($accountAction) ?>" autocomplete="off">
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
        <div class="ppm-dialog-actions">
            <button class="btn btn-outline-secondary" type="button" data-editor-close>Cancel</button>
            <button class="btn btn-primary"><?= $editingUser ? 'Save account' : 'Create account' ?></button>
        </div>
    </form>
</div>
