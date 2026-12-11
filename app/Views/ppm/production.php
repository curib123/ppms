<div class="page-heading">
    <div><div class="eyebrow">Operations</div><h1>Production records</h1><p>Save a draft or open an existing record.</p></div>
    <?php if ($user->can('ppm.submit')): ?>
        <div class="page-actions">
        <?php if ($user->can(\Config\AuthGroups::OFFLINE_PRODUCTION)): ?>
            <a class="btn btn-outline-secondary" href="<?= base_url('offline-production.html') ?>">Offline production</a>
        <?php endif ?>
        <button class="btn btn-primary" type="button" data-dialog-open="new-record-dialog" aria-haspopup="dialog" aria-controls="new-record-dialog">New record</button>
        </div>
    <?php endif ?>
</div>

<section class="panel">
    <h2>Records</h2>
    <div class="table-responsive"><table class="table align-middle" id="records-grid"><thead><tr><th>Document</th><th>Process</th><th>Production date</th><th>Status</th><th>Record</th></tr></thead><tbody></tbody></table></div>
</section>

<?php if ($user->can('ppm.submit')): ?>
<dialog class="ppm-dialog ppm-dialog-wide" id="new-record-dialog" aria-labelledby="new-record-title">
    <?= view('ppm/components/dialog_header', ['heading' => 'new-record-title', 'title' => 'New record']) ?>
    <div class="ppm-dialog-body">
        <?php if (!$templates): ?>
            <p class="mb-0">No published forms are assigned to your department. Ask an administrator to publish a form and check your department access.</p>
        <?php else: ?>
            <div class="template-picker-search">
                <label class="form-label" for="template-picker-search">Find a form</label>
                <input class="form-control" type="search" id="template-picker-search" placeholder="Name, number or department" autocomplete="off" aria-controls="template-picker-list" autofocus>
                <p class="form-text mb-0">Choose a form to open its worksheet.</p>
            </div>
            <p class="small text-secondary my-3" id="template-picker-status" role="status" aria-live="polite"><?= count($templates) ?> forms available</p>
            <ul class="template-picker-list list-unstyled mb-0" id="template-picker-list">
                <?php foreach ($templates as $template): ?>
                <li data-template-choice>
                    <a class="template-choice template-link" href="<?= site_url('production/new/' . $template['id']) ?>">
                        <span class="template-choice-meta"><?= esc($template['document_number']) ?> · rev <?= esc($template['revision']) ?></span>
                        <strong><?= esc($template['title']) ?></strong>
                        <span class="small text-secondary"><?= esc($template['department']) ?></span>
                    </a>
                </li>
                <?php endforeach ?>
            </ul>
            <div class="template-picker-empty" id="template-picker-empty" hidden>
                <p>No forms match your search.</p>
                <button class="btn btn-outline-secondary" type="button" id="template-picker-clear">Clear search</button>
            </div>
        <?php endif ?>
    </div>
</dialog>
<?php endif ?>
