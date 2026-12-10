<?php
use Config\AuthGroups;
$rolePage = site_url('administration/roles');
?>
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
            <a class="btn btn-sm btn-outline-secondary" data-editor-link="role-editor" aria-haspopup="dialog" href="<?= $rolePage ?>?role=<?= esc($role['code'], 'attr') ?>#role-editor"
                aria-label="<?= esc(($role['code'] === AuthGroups::ADMIN_ROLE ? 'View ' : 'Edit ') . $role['title'], 'attr') ?>">
                <?= $role['code'] === AuthGroups::ADMIN_ROLE ? 'View' : 'Edit' ?>
            </a>
        </td>
    </tr>
<?php endforeach ?>
