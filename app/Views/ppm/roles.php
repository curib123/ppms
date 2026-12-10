<?php $rolePage = site_url('administration/roles'); ?>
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
        <a class="btn btn-primary" data-editor-link="role-editor" aria-haspopup="dialog" href="<?= $rolePage ?>#role-editor">New role</a>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr><th scope="col">Role</th><th scope="col">Department scope</th><th scope="col">Action</th></tr>
            </thead>
            <tbody id="role-rows">
                <?= view('ppm/components/role_rows', ['roles' => $roles]) ?>
            </tbody>
        </table>
    </div>
</section>

<dialog class="ppm-dialog ppm-dialog-wide" id="role-editor" aria-labelledby="role-editor-title"
    data-record-editor <?= $editingRole || !empty($pageNotice['error']) ? 'data-editor-auto-open' : '' ?>></dialog>
