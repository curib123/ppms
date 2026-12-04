<?php
$duplicating = !empty($duplicating);
$isEditing = isset($editing) && !$duplicating;
$initialSchema = $editing['schema'] ?? ['header'=>[],'columns'=>[],'tables'=>[],'summary'=>[]];
$paperSpec = \App\Modules\Forms\PaperLayout::load($initialSchema['paper_layout'] ?? null);
$paper = $paperSpec ? \App\Modules\Forms\PaperLayout::resolve($paperSpec, $initialSchema) : null;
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
?>
<div class="page-heading"><div><div class="eyebrow">Design & configuration</div><h1><?= $isEditing ? 'Edit form template' : ($duplicating ? 'Duplicate form template' : 'Forms & process configuration') ?></h1><p>Build reusable forms, connect material movements, and publish controlled revisions.</p></div><div class="page-actions"><?php if(isset($editing)): ?><a class="btn btn-outline-secondary" href="<?= site_url('configuration') ?>">Template catalog</a><?php if ($isEditing && !empty($paper['designer'])): ?><a class="btn btn-outline-secondary" href="<?= site_url('configuration/template/' . $editing['id']) ?>?duplicate=1">Duplicate paper form</a><?php endif ?><?php else: ?><a class="btn btn-primary" id="create-paper-layout" href="#template-builder"><?= view('ppm/components/icon',['name'=>'plus']) ?>Create paper layout</a><?php endif ?></div></div>
<?php if (!isset($editing)): ?>
<section class="panel mb-4"><div class="panel-heading"><div><h2>Template catalog</h2><p>Open an existing template to create its next revision, or duplicate it for a new process.</p></div><a class="text-action" href="<?= site_url('administration') ?>">Manage master data</a></div>
<div class="table-responsive"><table class="table align-middle" id="templates-grid" data-filter-columns="2,4"><thead><tr><th>Document</th><th>Title</th><th>Department</th><th>Revision</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php foreach ($templates as $templateItem): ?><tr><td><?= esc($templateItem['document_number']) ?></td><td><?= esc($templateItem['title']) ?></td><td><?= esc($templateItem['department']) ?></td><td><?= esc($templateItem['revision']) ?></td><td><span class="status-badge status-<?= esc($templateItem['status'],'attr') ?>"><?= esc(ucfirst($templateItem['status'])) ?></span></td><td><div class="d-flex gap-2"><a class="btn btn-sm btn-outline-secondary" href="<?= site_url('configuration/template/'.$templateItem['id']) ?>">Edit</a><a class="btn btn-sm btn-outline-secondary" href="<?= site_url('configuration/template/'.$templateItem['id']).'?duplicate=1' ?>">Duplicate</a></div></td></tr><?php endforeach ?>
</tbody></table></div></section>
<?php endif ?>
<section class="panel" id="template-builder"><div class="panel-heading"><div><h2><?= $isEditing ? 'Create the next revision' : 'Create a reusable template' ?></h2><p>Start with the document details, add fields, then configure the optional production process.</p></div><?php if($isEditing): ?><span class="status-badge"><?= !empty($paper['designer']) ? 'PPMS version' : 'Revision' ?> <?= esc($editing['revision']) ?></span><?php endif ?></div>
<form method="post" action="<?= site_url('configuration/template') ?>" id="builder-form" data-recovered="<?= $recovering?'1':'0' ?>"><?= csrf_field() ?>
<div class="builder-tabs" role="tablist" aria-label="Template builder sections">
<?php foreach (['preview'=>'Paper layout','details'=>'Document details','fields'=>'Fields & tables','calculations'=>'Calculations','process'=>'Production process'] as $tab=>$label): ?><button type="button" class="builder-tab" role="tab" id="builder-tab-<?= $tab ?>" aria-controls="builder-pane-<?= $tab ?>" aria-selected="<?= $tab===$initialTab?'true':'false' ?>" tabindex="<?= $tab===$initialTab?'0':'-1' ?>" data-builder-tab="<?= $tab ?>"><?= $label ?></button><?php endforeach ?>
</div>
<div role="alert" id="builder-errors" class="alert alert-danger" hidden></div>
<div id="builder-pane-details" role="tabpanel" aria-labelledby="builder-tab-details" data-builder-pane="details" <?= $initialTab === 'details' ? '' : 'hidden' ?>>
<div class="row g-3">
<div class="col-lg-8"><label class="form-label" for="template-title">Form title</label><input class="form-control" id="template-title" required name="title" value="<?= esc($details['title'],'attr') ?>" <?= $isEditing?'readonly':'' ?> placeholder="e.g. Raw peanut receiving"><div class="form-text">Use the title printed on the controlled document.</div></div>
<div class="col-lg-4"><label class="form-label" for="template-department">Department</label><select class="form-select" id="template-department" name="department_id" required data-searchable <?= $isEditing?'disabled':'' ?>><?php if($unavailableDepartment): ?><option value="<?= esc($details['department_id'],'attr') ?>" selected>Unavailable department (<?= esc($details['department_id']) ?>)</option><?php endif ?><?php foreach ($references['departments'] as $department): ?><option value="<?= esc($department['id'],'attr') ?>" <?= $details['department_id']===(string)$department['id']?'selected':'' ?>><?= esc($department['name']) ?></option><?php endforeach ?></select><?php if($isEditing): ?><input type="hidden" name="department_id" value="<?= esc($details['department_id'],'attr') ?>"><?php endif ?></div>
<div class="col-lg-4"><label class="form-label" for="template-document">Document number</label><input class="form-control" id="template-document" required name="document_number" value="<?= esc($details['document_number'],'attr') ?>" <?= $isEditing?'readonly':'' ?> placeholder="e.g. PPM-021"></div>
<div class="col-lg-4"><label class="form-label" for="template-key">Template key</label><input class="form-control" id="template-key" required pattern="[a-z][a-z0-9_\-]*" name="template_key" value="<?= esc($details['template_key'],'attr') ?>" <?= $isEditing?'readonly':'' ?> <?= $recovering?'data-manual="1"':'' ?> placeholder="e.g. raw_peanut_receiving"><div class="form-text">A unique name used to identify this form.</div></div>
<div class="col-lg-4"><label class="form-label" for="template-revision">Controlled revision</label><input class="form-control" id="template-revision" name="document_revision" value="<?= esc($details['document_revision'],'attr') ?>" placeholder="e.g. 002"></div>
<div class="col-lg-4"><label class="form-label" for="template-effective">Effectivity date</label><input class="form-control" id="template-effective" type="date" name="effective_on" value="<?= esc($details['effective_on'],'attr') ?>"></div>
<div class="col-lg-4"><label class="form-label" for="template-series">Series number</label><input class="form-control" id="template-series" name="series_number" value="<?= esc($details['series_number'],'attr') ?>" placeholder="Optional"></div>
<div class="col-lg-4 d-flex align-items-center"><label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="review_enabled" value="1" <?= $details['review_enabled']?'checked':'' ?>> Enable optional document reviews</label></div>
</div>
<div class="builder-callout mt-4">Personnel submissions become official when server validation succeeds. Optional reviews record follow-up checks and never delay posting.</div>
</div>
<div id="builder-pane-fields" role="tabpanel" aria-labelledby="builder-tab-fields" data-builder-pane="fields" hidden><div class="builder-callout">Add fields, choose their type, and drag the handle to reorder. Use the move buttons for keyboard access. Group related columns with the same group name.</div><div id="visual-builder"></div><div class="builder-toolbar"><button type="button" class="btn btn-outline-secondary" id="builder-add-header">Add header field</button><button type="button" class="btn btn-outline-secondary" id="builder-add-table">Add table</button></div></div>
<div id="builder-pane-calculations" role="tabpanel" aria-labelledby="builder-tab-calculations" data-builder-pane="calculations" hidden><div class="builder-callout">Choose an aggregate for a table column, or build a restricted arithmetic formula. Calculations run again on the server when a record is submitted.</div><div id="summary-builder"></div><button type="button" class="btn btn-outline-secondary" id="builder-add-summary">Add calculation</button></div>
<div id="builder-pane-process" role="tabpanel" aria-labelledby="builder-tab-process" data-builder-pane="process" hidden><div class="builder-callout">Monitoring-only forms can leave this section empty. Each table row creates one production event linking its input lots to its output lots. Enter only approved quantity conversions and code rules.</div><div id="process-builder"></div></div>
<div id="builder-pane-preview" role="tabpanel" aria-labelledby="builder-tab-preview" data-builder-pane="preview" <?= $initialTab === 'preview' ? '' : 'hidden' ?>>
    <div class="builder-toolbar"><span class="form-text" id="builder-preview-hint">Preview uses sample placeholders. Published records use the same field definitions.</span><button type="button" class="btn btn-sm btn-outline-secondary ms-auto" id="builder-print">Print preview</button></div>
    <div id="builder-visual-tools" class="builder-toolbar">
        <button type="button" class="btn btn-sm btn-outline-secondary" id="visual-add-header">Add header field</button>
        <button type="button" class="btn btn-sm btn-outline-primary" id="visual-add-column">Add main table column</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="visual-add-table">Add table</button>
    </div>
    <div id="visual-field-editor" class="paper-author-tools" role="group" aria-label="Selected field" hidden>
        <label class="form-label mb-0" for="visual-field-label">Field label</label>
        <input id="visual-field-label" class="form-control form-control-sm paper-author-label" maxlength="120">
        <button type="button" class="btn btn-sm btn-outline-secondary" id="visual-move-earlier">Move earlier</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="visual-move-later">Move later</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="visual-field-settings">Field settings</button>
        <button type="button" class="btn btn-sm btn-outline-danger" id="visual-remove-field">Remove field</button>
    </div>
    <div id="builder-preview" class="preview-document"></div>
    <?php if ($paper): ?>
        <?php if (!empty($paper['designer'])): ?>
        <div class="paper-author-tools" id="paper-author-tools" hidden>
            <label for="paper-author-sheet" class="form-label mb-0">Sheet</label>
            <select class="form-select form-select-sm" id="paper-author-sheet">
                <?php foreach ($paper['pages'] as $sheet): ?>
                    <option value="<?= esc($sheet['table'], 'attr') ?>"><?= esc($sheet['label']) ?></option>
                <?php endforeach ?>
            </select>
            <button type="button" class="btn btn-sm btn-outline-primary" id="paper-add-column">Add column</button>
            <label for="paper-revision" class="form-label mb-0">Printed revision</label>
            <input id="paper-revision" class="form-control form-control-sm" maxlength="20" value="<?= esc($details['document_revision'], 'attr') ?>">
        </div>
        <script id="paper-author-spec" type="application/json"><?= json_encode($paperSpec, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
        <?php endif ?>
        <div class="paper-author-workspace">
            <?php if (!empty($paper['designer'])): ?>
            <aside class="paper-author-tools paper-author-inspector" id="paper-author-inspector" aria-label="Selected column" hidden>
                <label class="form-label mb-0" for="paper-column-select">Column</label>
                <select id="paper-column-select" class="form-select form-select-sm paper-author-label"></select>
                <label class="form-label mb-0" for="paper-column-label">Heading</label>
                <input id="paper-column-label" class="form-control form-control-sm paper-author-label" maxlength="120">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="paper-move-left">Move left</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="paper-move-right">Move right</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="paper-field-settings">Field settings</button>
                <button type="button" class="btn btn-sm btn-outline-danger" id="paper-remove-column" hidden>Remove column</button>
            </aside>
            <?php endif ?>
            <div id="builder-paper-preview" data-layout="<?= esc($paper['id'], 'attr') ?>" tabindex="0" aria-label="Paper layout preview" hidden>
                <?= view('ppm/paper_layout', ['paper' => $paper, 'schema' => $initialSchema, 'mode' => 'builder', 'metadata' => $details]) ?>
            </div>
        </div>
    <?php endif ?>
</div>
<details class="mt-4"><summary class="small text-secondary">Advanced configuration</summary><p class="form-text mt-2">The visual builder manages these definitions. Existing advanced properties are preserved when you edit a field.</p><label class="form-label" for="schema-json">Form definition</label><textarea class="form-control code-editor" rows="10" id="schema-json" name="schema_json"><?= esc($schemaJson) ?></textarea><label class="form-label mt-3" for="process-json">Process definition</label><textarea class="form-control code-editor" rows="8" id="process-json" name="process_json"><?= esc($processJson) ?></textarea><button type="button" id="builder-reload" class="btn btn-sm btn-outline-secondary mt-2">Apply advanced changes</button></details>
<div class="builder-actions"><p>Save a draft while designing. Publish after verifying the fields, units, process mappings, and release rules. Historical revisions keep their original definitions.</p><div><button class="btn btn-outline-secondary" name="intent" value="draft">Save draft template</button><button class="btn btn-primary" name="intent" value="publish">Publish revision</button></div></div>
</form></section>
<?php if($isEditing && $editing['status']!=='archived'): ?><section class="panel mt-4"><details><summary class="small text-secondary">Archive this revision</summary><p class="form-text mt-3">Archived revisions remain available in historical records and cannot be selected for new production.</p><form action="<?= site_url('configuration/template/'.$editing['id'].'/archive') ?>" method="post"><?= csrf_field() ?><div class="d-flex gap-2"><input class="form-control" name="reason" aria-label="Archive reason" placeholder="Reason for archiving" required><button class="btn btn-outline-danger">Archive revision</button></div></form></details></section><?php endif ?>
<script type="application/json" id="builder-references"><?= json_encode(['materials'=>$references['materials']??[]],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
