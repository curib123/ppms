<?php
$duplicating = !empty($duplicating);
$isEditing = isset($editing) && !$duplicating;
$showBuilder = !empty($creating) || isset($editing);
?>
<div class="page-heading">
    <div>
        <?php if ($showBuilder): ?><a class="small" href="<?= site_url('configuration') ?>">Back to form templates</a><?php endif ?>
        <h1><?= $isEditing ? 'Edit form template' : ($duplicating ? 'Duplicate form template' : ($showBuilder ? 'New form' : 'Form templates')) ?></h1>
        <p><?= $isEditing ? esc($editing['title'] . ' · ' . $editing['document_number']) : 'Set up the forms your team fills in under Production.' ?></p>
    </div>
    <div class="page-actions">
        <button class="btn btn-outline-secondary" type="button" data-dialog-open="form-setup-guide">Setup guide</button>
        <?php if (!$showBuilder): ?>
            <?php if ($user->can(\Config\AuthGroups::MANAGE_REVIEW_WORKFLOWS)): ?>
                <a class="btn btn-outline-secondary" href="<?= site_url('reviews/workflow') ?>">Review workflows</a>
            <?php endif ?>
            <a class="btn btn-primary" href="<?= site_url('configuration') ?>?create=1"><?= view('ppm/components/icon', ['name'=>'plus']) ?>New form</a>
        <?php endif ?>
    </div>
</div>
<?php if (!$showBuilder): ?>
    <?= view('ppm/form_setup_guide') ?>
    <section class="panel mb-4">
        <div class="panel-heading">
            <div><h2>Saved templates</h2><p>Edit a draft, revise a published form, or duplicate a template to reuse its fields.</p></div>
            <a class="text-action" href="<?= site_url('administration') ?>">Manage departments and master data</a>
        </div>
        <div class="table-responsive">
            <table class="table align-middle" id="templates-grid" data-filter-columns="2,4">
                <thead><tr><th>Document</th><th>Title</th><th>Department</th><th>Revision</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($templates as $templateItem): ?>
                    <?php $templateUrl = site_url('configuration/template/' . $templateItem['id']); ?>
                    <tr>
                        <td><?= esc($templateItem['document_number']) ?></td>
                        <td><?= esc($templateItem['title']) ?></td>
                        <td><?= esc($templateItem['department']) ?></td>
                        <td><?= esc($templateItem['revision']) ?></td>
                        <td><span class="status-badge status-<?= esc($templateItem['status'], 'attr') ?>"><?= esc(ucfirst($templateItem['status'])) ?></span></td>
                        <td><div class="d-flex flex-wrap gap-2">
                            <a class="btn btn-sm btn-outline-secondary" href="<?= $templateUrl ?>">Edit</a>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= $templateUrl ?>?duplicate=1">Duplicate</a>
                            <?php if (isset($currentForms[$templateItem['id']])): ?>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= site_url('reviews/workflow') ?>?form=<?= (int) $templateItem['id'] ?>">Review workflow</a>
                            <?php endif ?>
                        </div></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </section>
<?php return; endif ?>
<?php
$initialSchema = $editing['schema'] ?? ['header'=>[],'columns'=>[],'tables'=>[],'summary'=>[]];
$submittedSchema = old('schema_json', null, false);
$recovering = is_string($submittedSchema);
$initialTab = isset($editing) && !$duplicating && !$recovering ? 'preview' : 'details';
// Keep rejected text intact, including malformed JSON, for correction in the editor.
// Escape it only at the HTML boundary; it is not a trusted schema or process yet.
$inputValue = static function (string $key, $default = '') use ($recovering): string {
    $value = $recovering ? old($key, '', false) : $default;
    return is_scalar($value) ? (string) $value : '';
};
$details = [];
foreach (['title','department_id','document_number','template_key','document_revision','effective_on','series_number','review_enabled'] as $key) {
    $details[$key] = $inputValue($key, $editing[$key] ?? '');
}
$schemaJson = $recovering ? $submittedSchema : json_encode($initialSchema,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
$processJson = $inputValue('process_json', isset($process) ? json_encode($process,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) : '');
$unavailableDepartment = $details['department_id'] !== '' && !in_array($details['department_id'],array_map('strval',array_column($references['departments'],'id')),true);
$steps = ['details'=>'Form details', 'preview'=>'Design worksheet', 'review'=>'Review & publish'];
$settings = ['fields'=>'Field settings', 'calculations'=>'Calculations', 'process'=>'Material tracking'];
?>
<?= view('ppm/form_setup_guide') ?>
<section class="panel" id="template-builder" aria-label="Form setup">
<form method="post" action="<?= site_url('configuration/template') ?>" id="builder-form" data-recovered="<?= $recovering?'1':'0' ?>"><?= csrf_field() ?>
<div class="builder-tabs template-steps" role="tablist" aria-label="Form setup">
    <?php foreach ($steps + $settings as $tab => $label): ?>
        <button type="button" class="builder-tab <?= isset($steps[$tab]) ? 'template-step' : 'template-setting' ?>" role="tab" id="builder-tab-<?= $tab ?>" aria-controls="builder-pane-<?= $tab ?>" aria-selected="<?= $tab === $initialTab ? 'true' : 'false' ?>" tabindex="<?= $tab === $initialTab ? '0' : '-1' ?>" data-builder-tab="<?= $tab ?>"><?= esc($label) ?></button>
    <?php endforeach ?>
</div>
<div role="alert" id="builder-errors" class="alert alert-danger" hidden></div>
<?php if (!empty($initialSchema['sheet'])): ?>
    <div class="alert alert-info small" role="note">This form is drawn as its source paper sheet. Material tracking and review settings can change and the sheet is kept. Adding or removing fields, removing a printed total, or changing a table's row limits switches the new revision to the standard worksheet.</div>
<?php endif ?>
<div id="builder-pane-details" role="tabpanel" aria-labelledby="builder-tab-details" data-builder-pane="details" <?= $initialTab === 'details' ? '' : 'hidden' ?>>
    <div class="template-stage-heading"><h2>Identify this form</h2><p>Choose the department whose team will use it in Production.</p></div>
    <div class="row g-3">
        <div class="col-lg-6">
            <label class="form-label" for="template-title">Form title</label>
            <input class="form-control" id="template-title" required maxlength="180" name="title" value="<?= esc($details['title'], 'attr') ?>" <?= $isEditing ? 'readonly' : '' ?> placeholder="e.g. Raw peanut receiving">
        </div>
        <div class="col-md-6 col-lg-3">
            <label class="form-label" for="template-document">Document number</label>
            <input class="form-control" id="template-document" required maxlength="40" name="document_number" value="<?= esc($details['document_number'], 'attr') ?>" <?= $isEditing ? 'readonly' : '' ?> placeholder="e.g. PPM-021">
        </div>
        <div class="col-md-6 col-lg-3">
            <label class="form-label" for="template-department">Department</label>
            <select class="form-select" id="template-department" name="department_id" required data-searchable <?= $isEditing ? 'disabled' : '' ?>>
                <option value="">Choose a department</option>
                <?php if ($unavailableDepartment): ?><option value="<?= esc($details['department_id'], 'attr') ?>" selected>Unavailable department (<?= esc($details['department_id']) ?>)</option><?php endif ?>
                <?php foreach ($references['departments'] as $department): ?>
                    <option value="<?= esc($department['id'], 'attr') ?>" <?= $details['department_id'] === (string) $department['id'] ? 'selected' : '' ?>><?= esc($department['name']) ?></option>
                <?php endforeach ?>
            </select>
            <?php if ($isEditing): ?><input type="hidden" name="department_id" value="<?= esc($details['department_id'], 'attr') ?>"><?php endif ?>
        </div>
    </div>
    <details class="template-disclosure" data-template-options <?= $recovering ? 'open' : '' ?>>
        <summary>Revision and other form details</summary>
        <div class="row g-3 mt-1">
            <div class="col-md-4">
                <label class="form-label" for="template-revision">Controlled revision</label>
                <input class="form-control" id="template-revision" name="document_revision" maxlength="20" value="<?= esc($details['document_revision'], 'attr') ?>" placeholder="e.g. 002">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="template-effective">Effectivity date</label>
                <input class="form-control" id="template-effective" type="date" name="effective_on" value="<?= esc($details['effective_on'], 'attr') ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="template-series">Series number</label>
                <input class="form-control" id="template-series" name="series_number" maxlength="80" value="<?= esc($details['series_number'], 'attr') ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="template-key">Template key</label>
                <input class="form-control" id="template-key" required maxlength="80" pattern="[a-z][a-z0-9_\-]*" name="template_key" value="<?= esc($details['template_key'], 'attr') ?>" <?= $isEditing ? 'readonly' : '' ?> <?= $recovering ? 'data-manual="1"' : '' ?> aria-describedby="template-key-help">
                <div class="form-text" id="template-key-help">PPMS generates this identifier from the form title.</div>
            </div>
            <div class="col-md-6 d-flex align-items-center">
                <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="review_enabled" value="1" <?= $details['review_enabled'] ? 'checked' : '' ?>> Enable optional document reviews</label>
            </div>
        </div>
    </details>
    <button type="button" class="btn btn-primary mt-3" data-builder-go="preview">Continue to worksheet</button>
</div>
<div id="builder-pane-fields" role="tabpanel" aria-labelledby="builder-tab-fields" data-builder-pane="fields" hidden>
    <div class="template-stage-heading"><h2>Field settings</h2><p>Set dropdown choices, default values, or rules for when a field appears.</p></div>
    <div id="visual-builder"></div>
    <div class="builder-toolbar"><button type="button" class="btn btn-outline-secondary" id="builder-add-header">Add header field</button><button type="button" class="btn btn-outline-secondary" id="builder-add-table">Add table</button></div>
</div>
<div id="builder-pane-calculations" role="tabpanel" aria-labelledby="builder-tab-calculations" data-builder-pane="calculations" hidden>
    <div class="template-stage-heading"><h2>Calculations</h2><p>Add totals or counts for the values your team enters.</p></div>
    <div id="summary-builder"></div>
    <button type="button" class="btn btn-outline-secondary" id="builder-add-summary">Add calculation</button>
</div>
<div id="builder-pane-process" role="tabpanel" aria-labelledby="builder-tab-process" data-builder-pane="process" hidden>
    <div class="template-stage-heading"><h2>Material tracking</h2><p>Use this section when submitting the form should record materials used or stock produced. For a monitoring form, leave it empty.</p></div>
    <div id="process-builder"></div>
</div>
<div id="builder-pane-preview" role="tabpanel" aria-labelledby="builder-tab-preview" data-builder-pane="preview" <?= $initialTab === 'preview' ? '' : 'hidden' ?>>
    <div class="template-stage-heading"><h2>Worksheet fields</h2><p>Use document fields for details entered once and table columns for details entered on each row.</p></div>
    <div id="builder-visual-tools" class="builder-toolbar">
        <button type="button" class="btn btn-sm btn-outline-secondary" id="visual-add-header">Add header field</button>
        <button type="button" class="btn btn-sm btn-outline-primary" id="visual-add-column">Add main table column</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="visual-add-table">Add table</button>
    </div>
    <div id="builder-sheet-status" role="status" class="small" hidden></div>
    <div id="builder-worksheet"></div>
</div>
<div id="builder-pane-review" role="tabpanel" aria-labelledby="builder-tab-review" data-builder-pane="review" hidden>
    <div class="template-stage-heading"><h2>Check the form before publishing</h2><p>Publishing makes this revision available in Production for the selected department.</p></div>
    <dl class="template-review">
        <div><dt>Form title</dt><dd id="template-review-title"></dd></div>
        <div><dt>Document number</dt><dd id="template-review-document"></dd></div>
        <div><dt>Department</dt><dd id="template-review-department"></dd></div>
        <div><dt>Fields</dt><dd id="template-review-fields"></dd></div>
        <div><dt>Production tables</dt><dd id="template-review-tables"></dd></div>
    </dl>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-builder-go="details">Edit details</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-builder-go="preview">Edit worksheet</button>
    </div>
    <section class="template-preview" aria-labelledby="template-preview-heading">
        <div class="template-preview-heading">
            <h3 id="template-preview-heading">Form preview</h3>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="builder-print">Print preview</button>
        </div>
        <div id="builder-preview" class="preview-document"></div>
    </section>
</div>
<details class="template-disclosure"><summary>Advanced configuration</summary><label class="form-label mt-3" for="schema-json">Form definition</label><textarea class="form-control code-editor" rows="10" id="schema-json" name="schema_json"><?= esc($schemaJson) ?></textarea><label class="form-label mt-3" for="process-json">Process definition</label><textarea class="form-control code-editor" rows="8" id="process-json" name="process_json"><?= esc($processJson) ?></textarea><button type="button" id="builder-reload" class="btn btn-sm btn-outline-secondary mt-2">Apply advanced changes</button></details>
<div class="builder-actions template-actions">
    <p>Save a draft to finish setting up this form later.</p>
    <div>
        <button class="btn btn-outline-secondary" name="intent" value="draft">Save draft template</button>
        <button class="btn btn-primary" type="button" id="builder-review-action" data-builder-go="review">Review &amp; publish</button>
        <button class="btn btn-primary" name="intent" value="publish" id="builder-publish-action" hidden>Publish revision</button>
    </div>
</div>
</form></section>
<?php if ($isEditing && $editing['status'] !== 'archived'):
    $recoverArchive = old('_dialog', '', false) === 'template-archive-dialog' && old('_template_id', '', false) === (string) $editing['id'];
    $archiveReason = $recoverArchive ? old('reason', '', false) : '';
    if (!is_string($archiveReason)) $archiveReason = '';
?>
<div class="d-flex justify-content-end mt-3"><button class="btn btn-outline-danger" type="button" data-dialog-open="template-archive-dialog">Archive this revision</button></div>
<dialog class="ppm-dialog" id="template-archive-dialog" aria-labelledby="template-archive-title" <?= $recoverArchive ? 'data-dialog-auto-open' : '' ?>>
    <?= view('ppm/components/dialog_header', ['heading' => 'template-archive-title', 'title' => 'Archive revision']) ?>
    <div class="ppm-dialog-body">
        <?php if ($recoverArchive && session('error')): ?><div class="alert alert-danger" role="alert"><?= esc(session('error')) ?></div><?php endif ?>
        <p><strong><?= esc($editing['title']) ?></strong> · Revision <?= esc($editing['document_revision'] ?? $editing['revision']) ?></p>
        <p class="text-secondary">This revision will no longer be available for new production. Existing records and their history remain available.</p>
        <form action="<?= site_url('configuration/template/' . $editing['id'] . '/archive') ?>" method="post" data-dialog-busy-text="Archiving revision…">
            <?= csrf_field() ?>
            <input type="hidden" name="_dialog" value="template-archive-dialog">
            <input type="hidden" name="_template_id" value="<?= esc($editing['id'], 'attr') ?>">
            <label class="form-label" for="archive-reason">Archive reason</label>
            <textarea id="archive-reason" class="form-control" name="reason" maxlength="500" rows="3" required><?= esc($archiveReason) ?></textarea>
            <div class="ppm-dialog-actions"><button class="btn btn-outline-secondary" type="button" data-dialog-close>Cancel</button><button class="btn btn-danger">Archive revision</button></div>
        </form>
    </div>
</dialog>
<?php endif ?>
<script type="application/json" id="builder-references"><?= json_encode(['materials'=>$references['materials']??[]],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
