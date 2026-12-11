<?php
use App\Modules\Core\{Access, Values};
use App\Modules\Forms\{PaperLayout, Schema, SheetLayout};
use App\Modules\Production\ReviewWorkflowService;
use Config\AuthGroups;

$offlineWorksheet ??= false;
$schema = $template['schema'];
$sheet = SheetLayout::forSchema($schema);
$tables = Schema::tables($schema);
$legacyTables = array_column(PaperLayout::load($schema['paper_layout'] ?? null)['pages'] ?? [], null, 'table');
$legacyLineFields = array_column($legacyTables, 'line_field');
$multilineHeaders = ['remarks' => true, 'final_remarks' => true];
foreach ($legacyTables as $legacyTable) {
    foreach ($legacyTable['header'] ?? [] as $slot) {
        if (!empty($slot['multiline'])) {
            $multilineHeaders[$slot['field']] = true;
        }
    }
}
$readonly = $record['status'] === 'submitted' || (int) $record['user_id'] !== (int) $user->id
    || !Access::allowsInScope($user, $assignedDepartment, 'ppm.submit');
$reversed = !empty($record['reversed_at']);
$canAmend = $record['status'] === 'submitted' && !$reversed && Access::allowsInScope($user, $assignedDepartment, 'ppm.amend');
$reviewWorkflow ??= null;
$canReview = $reviewWorkflow
    ? $reviewWorkflow['can_act']
    : $record['status'] === 'submitted' && !$reversed && $template['review_enabled']
        && Access::allowsInScope($user, $assignedDepartment, 'ppm.review');
$reviewActions = ['evaluated' => 'Evaluated', 'checked' => 'Checked', 'reviewed' => 'Reviewed', 'approved' => 'Approved', 'note' => 'Note', 'correction_requested' => 'Request correction'];
if ($reviewWorkflow) {
    $assignedAction = $reviewWorkflow['steps'][$reviewWorkflow['position'] - 1]['action'];
    $reviewActions = array_intersect_key($reviewActions, [$assignedAction => true, 'correction_requested' => true]);
}
$canReverse = $canAmend && Access::allowsInScope($user, $assignedDepartment, 'ppm.reverse');
$recoveredDialog = !$offlineWorksheet && old('_record_id', '', false) === $record['id'] ? old('_dialog', '', false) : '';
if (!in_array($recoveredDialog, ['record-review-dialog', 'record-reassign-dialog', 'record-amendment-dialog', 'record-reversal-dialog'], true)) $recoveredDialog = '';
$actionValue = static function (string $dialog, string $name, string $default = '') use ($recoveredDialog): string {
    $value = $recoveredDialog === $dialog ? old($name, $default, false) : $default;
    return is_scalar($value) ? (string) $value : $default;
};
$actionError = static function (string $dialog) use ($recoveredDialog): void {
    if ($recoveredDialog === $dialog && session('error')): ?>
        <div class="alert alert-danger" role="alert" tabindex="-1" data-dialog-initial-focus><?= esc(session('error')) ?></div>
    <?php endif;
};

$canTrace = !$offlineWorksheet && Access::allowsInScope($user, false, AuthGroups::TRACEABILITY);
$inputMappings = array_column($template['process']['inputs'] ?? [], null, 'lot_field');
$renderField = static function (array $field, string $name, mixed $value, bool $multiline = false) use ($readonly, $lots, $references, $inputMappings, $canTrace): string {
    $lookupMapping = $inputMappings[$field['key']] ?? null;
    return view('ppm/field', compact('field', 'name', 'value', 'readonly', 'lots', 'references', 'lookupMapping', 'multiline', 'canTrace'));
};
$renderCells = static function (array $fields, string $prefix, int|string $rowIndex, array $row) use ($renderField): void {
    foreach ($fields as $field): ?>
        <td data-field-cell="<?= esc($field['key'], 'attr') ?>" data-label="<?= esc($field['label'], 'attr') ?>"
            data-field-type="<?= esc($field['type'], 'attr') ?>">
            <?= $renderField($field, $prefix . '[' . $rowIndex . '][' . $field['key'] . ']', $row[$field['key']] ?? '') ?>
        </td>
    <?php endforeach;
};
$requiredMark = static fn (array $field): string => !empty($field['required']) ? ' <span class="record-required">*</span>' : '';
$headingClass = static fn (array $field): string => in_array($field['type'], ['number', 'decimal'], true) ? 'record-numeric' : '';
$renderPasteHelp = static function () use ($legacyTables): void { ?>
    <details class="record-grid-help d-print-none">
        <summary>Paste from Excel</summary>
        <p>Copy the cells without their headings, select the first matching cell, and paste. <?= $legacyTables ? 'Use the existing rows for this revision.' : 'PPMS adds rows as needed.' ?> Use YYYY-MM-DD for dates.</p>
        <p>Use Tab to move across fields and Enter to move down a column. Choose lots and other lookup values in their own fields.</p>
    </details>
<?php };
$tableLabel = static fn (array $definition): string => $definition['label'];
$header = Schema::defaults($schema['header'], $record['header'], ['user_id' => $user->id]);
$tableRows = $record['tables'] ?? [];
if (!$tableRows) {
    foreach ($record['rows'] ?? [] as $row) {
        $tableRows[$row['_table'] ?? 'main'][] = $row;
    }
}
$metadata = array_filter([
    'Document' => $template['document_number'],
    'Revision' => $template['document_revision'] ?? $template['revision'],
    'Effective' => $template['effective_on'] ?? null,
    'Series' => $template['series_number'] ?? null,
], static fn (mixed $value): bool => $value !== null && $value !== '');
$globalRow = 0;
?>
<?php if ($reversed): ?>
    <div class="alert alert-warning">Reversed: <?= esc($record['reversal_reason']) ?>. Original data and genealogy retained.</div>
<?php endif ?>
<div id="draft-recovery" class="alert alert-warning d-none" role="status">
    <span>A local draft is available.</span>
    <button class="btn btn-sm btn-outline-dark" type="button" data-restore-draft>Restore draft</button>
    <button class="btn btn-sm btn-outline-dark" type="button" data-discard-draft>Discard local copy</button>
</div>
<section id="document-wrapper" class="document-wrapper" aria-label="Production worksheet" data-readonly="<?= $readonly ? 'true' : 'false' ?>">
    <div class="document-toolbar">
        <div class="document-toolbar-identity">
            <a class="record-back" href="<?= site_url('production') ?>" aria-label="Back to Production" title="Back to Production"><?= view('ppm/components/icon', ['name' => 'back']) ?><span>Production</span></a>
            <div class="record-toolbar-status">
                <span class="document-fullscreen-title" title="<?= esc($template['title'], 'attr') ?>"><?= esc($template['title']) ?></span>
                <span id="draft-status" aria-live="polite"><?= $readonly ? ($reversed ? 'Reversed document' : 'Official document') : 'Changes save automatically as a draft' ?></span>
            </div>
        </div>
        <div class="document-view-controls d-flex flex-wrap align-items-center" role="group" aria-label="Worksheet view controls">
            <?php if (!$sheet): ?>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="entry-mode" aria-pressed="false">Simplified entry</button>
            <?php endif ?>
            <div class="record-zoom">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="zoom-out" aria-label="Zoom out">−</button>
                <button type="button" class="btn btn-sm btn-outline-secondary document-zoom-label" id="zoom-fit-label" aria-label="Fit worksheet to screen" title="Fit worksheet to screen">
                    <output id="zoom-level" aria-live="polite" aria-label="Worksheet zoom">100%</output>
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="zoom-in" aria-label="Zoom in">+</button>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary document-fullscreen-fit" id="zoom-fit" title="Fit worksheet to screen">Fit</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="pan-document" aria-pressed="false" title="Drag to pan the worksheet" hidden>Pan</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="exit-fullscreen" aria-label="Exit fullscreen" title="Exit fullscreen (Esc)" hidden>Close</button>
        </div>
        <div class="record-toolbar-actions">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="print-document"><?= view('ppm/components/icon', ['name' => 'print']) ?><span>Print</span></button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="fullscreen" aria-controls="document-wrapper" aria-expanded="false"><?= view('ppm/components/icon', ['name' => 'expand']) ?><span>Fullscreen</span></button>
        </div>
    </div>
    <p class="visually-hidden" id="document-viewport-help">In fullscreen, focus the worksheet. Use plus and minus to zoom, 0 to fit, 1 for actual size, and the arrow keys or Page Up and Page Down to pan. Focus a cell to type.</p>
    <div class="document-scroll" id="document-scroll" tabindex="0" aria-label="Worksheet viewport" aria-describedby="document-viewport-help">
        <div class="document-stage" id="document-stage">
        <div class="document record-sheet<?= $sheet ? ' sheet-document' : '' ?>" id="document"<?= $sheet ? ' data-sheet="' . esc($schema['sheet'], 'attr') . '"' : '' ?><?= !empty($sheet['print']['filled_rows_only']) ? ' data-sheet-filled-only' : '' ?>>
            <?php if ($sheet): ?>
                <div class="record-sheet-eyebrow d-print-none" data-status="<?= esc($reversed ? 'reversed' : $record['status'], 'attr') ?>"><?= esc($reversed ? 'Reversed record' : ucfirst($record['status']) . ' record') ?></div>
            <?php else: ?>
                <header class="record-sheet-heading">
                    <div class="record-sheet-eyebrow" data-status="<?= esc($reversed ? 'reversed' : $record['status'], 'attr') ?>"><?= esc($reversed ? 'Reversed record' : ucfirst($record['status']) . ' record') ?></div>
                    <h1 class="record-sheet-title"><?= esc($template['title']) ?></h1>
                    <dl class="record-sheet-meta">
                        <?php foreach ($metadata as $label => $value): ?>
                            <div><dt><?= esc($label) ?></dt><dd><?= esc((string) $value) ?></dd></div>
                        <?php endforeach ?>
                    </dl>
                </header>
            <?php endif ?>
            <?php if (!$readonly): ?>
                <form action="<?= site_url('production/save') ?>" method="post" id="record-form" data-user="<?= esc($user->id, 'attr') ?>">
                    <?php if (!$offlineWorksheet): ?>
                        <script>document.currentScript.parentElement.inert = true;</script>
                        <?= csrf_field() ?>
                    <?php endif ?>
                    <input type="hidden" name="id" value="<?= esc($record['id'], 'attr') ?>">
                    <input type="hidden" name="form_version_id" value="<?= esc($template['id'], 'attr') ?>">
                    <input type="hidden" name="version" value="<?= esc($record['version'], 'attr') ?>">
                    <input type="hidden" name="operation_id" value="<?= Values::uuid() ?>">
            <?php endif ?>
            <?php if ($sheet): ?>
                <?= view('ppm/sheet', ['layout' => $sheet] + compact('schema', 'template', 'record', 'header', 'tableRows', 'readonly', 'canAmend', 'renderField'), ['saveData' => false]) ?>
            <?php else: ?>
            <section class="record-section" aria-labelledby="record-details-title">
                <div class="record-section-heading"><h2 id="record-details-title">Production details</h2></div>
                <div class="record-fields">
                    <div class="record-detail-field" data-field-type="date">
                        <label class="form-label" for="production-date">Production date</label>
                        <?php if ($readonly): ?>
                            <time class="record-value" datetime="<?= esc($record['production_date'], 'attr') ?>"><?= esc($record['production_date']) ?></time>
                        <?php else: ?>
                            <input class="form-control" name="production_date" id="production-date" type="date" required value="<?= esc($record['production_date'], 'attr') ?>">
                        <?php endif ?>
                    </div>
                    <?php foreach ($schema['header'] as $field):
                        $full = ($field['span'] ?? null) === 12;
                        $wide = $full || isset($multilineHeaders[$field['key']]); ?>
                        <div class="record-detail-field<?= $wide ? ' record-detail-field-wide' : '' ?><?= $full ? ' record-detail-field-full' : '' ?>" data-header-field
                             <?= isset($field['span']) ? 'style="--record-field-span:' . (int) $field['span'] . '"' : '' ?>
                             data-field-cell="<?= esc($field['key'], 'attr') ?>" data-field-type="<?= esc($field['type'], 'attr') ?>">
                            <label class="form-label">
                                <?= esc($field['label']) ?><?= $requiredMark($field) ?>
                                <?php if (!empty($field['unit'])): ?><small class="record-column-unit"><?= esc($field['unit']) ?></small><?php endif ?>
                            </label>
                            <?= $renderField($field, 'header[' . $field['key'] . ']', $header[$field['key']] ?? '', isset($multilineHeaders[$field['key']])) ?>
                        </div>
                    <?php endforeach ?>
                </div>
            </section>
            <?php if (count($tables) > 1): ?>
                <div class="record-tools d-print-none">
                    <nav class="record-section-links d-print-none" aria-label="Worksheet sections">
                        <?php foreach ($tables as $table): ?>
                            <a href="#record-table-<?= esc($table['key'], 'attr') ?>"><?= esc($tableLabel($table)) ?></a>
                        <?php endforeach ?>
                    </nav>
                    <?php if (!$readonly) $renderPasteHelp(); ?>
                </div>
            <?php endif ?>
            <?php foreach ($tables as $table):
                $key = $table['key'];
                $lineField = $legacyTables[$key]['line_field'] ?? null;
                $dynamicRows = !$readonly && $lineField === null;
                $fields = array_values(array_filter($table['columns'], static fn (array $field): bool => $field['key'] !== $lineField));
                $groups = [];
                $grouped = false;
                foreach ($fields as $field) {
                    $group = $field['group'] ?? '';
                    $grouped = $grouped || $group !== '';
                    $lastGroup = array_key_last($groups);
                    if ($group !== '' && $lastGroup !== null && $groups[$lastGroup]['label'] === $group) {
                        $groups[$lastGroup]['fields'][] = $field;
                    } else {
                        $groups[] = ['label' => $group, 'fields' => [$field]];
                    }
                }
                $rows = $tableRows[$key] ?? [];
                if ($lineField !== null) {
                    $rows = array_column($rows, null, $lineField);
                    if (!$readonly) {
                        $rows += array_fill_keys(range(1, $legacyTables[$key]['rows']), null);
                        ksort($rows, SORT_NUMERIC);
                    }
                } elseif ((int) $record['version'] === 0) {
                    $rows = array_fill(0, max(1, $table['min_rows'] ?? 0), []);
                }
                $prefix = $key === 'main' ? 'rows' : 'tables[' . $key . ']';
                $sectionId = 'record-table-' . $key;
                $titleId = $sectionId . '-title';
                $label = $tableLabel($table); ?>
                <section class="record-section record-table-section" id="<?= esc($sectionId, 'attr') ?>"
                         data-document-table="<?= esc($key, 'attr') ?>" data-max-rows="<?= (int) ($table['max_rows'] ?? 500) ?>"
                         aria-labelledby="<?= esc($titleId, 'attr') ?>" <?= !$readonly && $fields ? 'data-entry-grid' : '' ?>>
                    <div class="record-section-heading">
                        <h3 id="<?= esc($titleId, 'attr') ?>"><?= esc($label) ?></h3>
                        <span class="record-row-count d-print-none" data-row-count><?= count($rows) ?> <?= count($rows) === 1 ? 'row' : 'rows' ?></span>
                        <?php if (!$readonly && count($tables) === 1) $renderPasteHelp(); ?>
                    </div>
                    <?php if (!$readonly && $fields): ?>
                        <div class="record-grid-status small d-print-none" role="status" data-grid-status></div>
                    <?php endif ?>
                    <div class="table-responsive production-table" role="region" tabindex="0" aria-labelledby="<?= esc($titleId, 'attr') ?>">
                        <table class="table table-bordered" aria-labelledby="<?= esc($titleId, 'attr') ?>">
                            <colgroup><col class="record-row-number"></colgroup>
                            <?php foreach ($groups as $group): ?>
                                <colgroup>
                                    <?php foreach ($group['fields'] as $field): ?><col data-column-type="<?= esc($field['type'], 'attr') ?>"<?= isset($field['width']) ? ' style="--record-column-width:' . (int) $field['width'] . 'px"' : '' ?>><?php endforeach ?>
                                </colgroup>
                            <?php endforeach ?>
                            <?php if ($dynamicRows): ?><colgroup><col class="record-row-action"></colgroup><?php endif ?>
                            <thead>
                                <?php if ($grouped): ?>
                                    <tr class="column-groups">
                                        <th rowspan="2" scope="col">#</th>
                                        <?php foreach ($groups as $group): ?>
                                            <?php if ($group['label'] !== ''): ?>
                                                <th scope="colgroup" colspan="<?= count($group['fields']) ?>"><?= esc($group['label']) ?></th>
                                            <?php else: $field = $group['fields'][0]; ?>
                                                <th scope="col" rowspan="2" class="<?= $headingClass($field) ?>">
                                                    <?= esc($field['label']) ?><?= $requiredMark($field) ?>
                                                    <?php if (!empty($field['unit'])): ?><small class="record-column-unit"><?= esc($field['unit']) ?></small><?php endif ?>
                                                </th>
                                            <?php endif ?>
                                        <?php endforeach ?>
                                        <?php if ($dynamicRows): ?><th rowspan="2" scope="col" class="record-row-action"><span class="visually-hidden">Action</span></th><?php endif ?>
                                    </tr>
                                <?php endif ?>
                                <tr>
                                    <?php if (!$grouped): ?><th scope="col">#</th><?php endif ?>
                                    <?php foreach ($fields as $field): ?>
                                        <?php if (!$grouped || !empty($field['group'])): ?>
                                            <th scope="col" class="<?= $headingClass($field) ?>">
                                                <?= esc($field['label']) ?><?= $requiredMark($field) ?>
                                                <?php if (!empty($field['unit'])): ?><small class="record-column-unit"><?= esc($field['unit']) ?></small><?php endif ?>
                                            </th>
                                        <?php endif ?>
                                    <?php endforeach ?>
                                    <?php if ($dynamicRows && !$grouped): ?><th scope="col" class="record-row-action"><span class="visually-hidden">Action</span></th><?php endif ?>
                                </tr>
                            </thead>
                            <tbody data-table-rows="<?= esc($key, 'attr') ?>" <?= $key === 'main' ? 'id="record-rows"' : '' ?>
                                   <?= $lineField !== null && !$readonly ? 'data-legacy-line="' . esc($lineField, 'attr') . '"' : '' ?>>
                                <?php foreach ($rows as $position => $row):
                                    ++$globalRow;
                                    $rowNumber = $lineField !== null ? (int) $position : $globalRow;
                                    $editableLegacyLine = $lineField !== null && !$readonly;
                                    $index = $editableLegacyLine ? $rowNumber - 1 : $position;
                                    $row = $row === null ? [] : Schema::defaults($fields, $row, ['user_id' => $user->id]); ?>
                                    <tr data-record-row>
                                        <td class="row-no">
                                            <span><?= $rowNumber ?></span>
                                            <?php if ($lineField !== null && $canAmend): ?>
                                                <small class="d-block d-print-none text-nowrap">Record row <?= $globalRow ?></small>
                                            <?php endif ?>
                                            <?php if ($editableLegacyLine): ?>
                                                <input type="hidden" name="<?= esc($prefix . '[' . $index . '][' . $lineField . ']', 'attr') ?>"
                                                       value="<?= $rowNumber ?>" data-field="<?= esc($lineField, 'attr') ?>">
                                            <?php endif ?>
                                        </td>
                                        <?php $renderCells($fields, $prefix, $index, $row); ?>
                                        <?php if ($dynamicRows): ?>
                                            <td class="record-row-action"><button type="button" class="btn btn-sm remove-row" aria-label="Remove row" title="Remove row">×</button></td>
                                        <?php endif ?>
                                    </tr>
                                <?php endforeach ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($dynamicRows): ?>
                        <template data-row-template="<?= esc($key, 'attr') ?>">
                            <tr data-record-row>
                                <td class="row-no"></td>
                                <?php $renderCells($fields, $prefix, '__ROW__', Schema::defaults($fields, [], ['user_id' => $user->id])); ?>
                                <td class="record-row-action"><button type="button" class="btn btn-sm remove-row" aria-label="Remove row" title="Remove row">×</button></td>
                            </tr>
                        </template>
                        <div class="record-table-footer record-row-action">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-add-row="<?= esc($key, 'attr') ?>" <?= $key === 'main' ? 'id="add-row"' : '' ?>>+ Add row</button>
                        </div>
                    <?php endif ?>
                </section>
            <?php endforeach ?>
            <?php if ($schema['summary']): ?>
                <section class="record-section" aria-labelledby="record-totals-title">
                    <div class="record-section-heading"><h2 id="record-totals-title">Totals</h2></div>
                    <div class="record-totals">
                        <?php foreach ($schema['summary'] as $total): ?>
                            <div class="summary-cell"><span><?= esc($total['label']) ?></span><strong data-summary="<?= esc($total['key'], 'attr') ?>"><?= esc((string) ($record['summary'][$total['key']] ?? 'Calculated when saved')) ?></strong></div>
                        <?php endforeach ?>
                    </div>
                </section>
            <?php endif ?>
            <?php endif ?>
            <?php if (!$readonly): ?>
                <div class="record-sheet-actions">
                    <span class="small"><?= $offlineWorksheet ? 'Required fields and lots are checked after upload.' : 'Required fields are checked when you submit.' ?></span>
                    <button class="btn btn-primary"><?= $offlineWorksheet ? 'Save on this device' : 'Save draft' ?></button>
                </div>
                </form>
            <?php endif ?>
            <?php if (!empty($schema['source'])): ?>
                <details class="record-source d-print-none">
                    <summary>Source document</summary>
                    <p><?= esc($schema['source']['file'] ?? 'Controlled production form') ?>. <?= esc($schema['source']['note'] ?? '') ?></p>
                </details>
            <?php endif ?>
        </div>
        </div>
    </div>
    <div class="document-fullscreen-hint" aria-hidden="true">Scroll to zoom · Drag to pan · Double-click to fit</div>
</section>
<script type="application/json" id="document-schema"><?= json_encode($schema,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php if (!$readonly): ?>
    <section class="panel record-submit mt-3" aria-labelledby="record-submit-title">
        <div>
            <h2 id="record-submit-title"><?= $offlineWorksheet ? 'Queue production record' : 'Submit production data' ?></h2>
            <?php if ($offlineWorksheet): ?>
                <p>This record becomes official after PPMS receives and accepts it.</p>
            <?php else: ?>
                <p>Submission validates the saved document. Once it succeeds the record is official and its material movement and traceability are worked out from it. No approval is needed first; optional reviews can follow afterward.</p>
            <?php endif ?>
        </div>
        <form method="post" action="<?= site_url('production/submit/' . $record['id']) ?>" id="submit-record">
            <?php if (!$offlineWorksheet): ?>
                <script>document.currentScript.parentElement.inert = true;</script>
                <?= csrf_field() ?>
            <?php endif ?>
            <input type="hidden" name="version" value="<?= esc($record['version'], 'attr') ?>">
            <input type="hidden" name="operation_id" value="<?= Values::uuid() ?>">
            <button class="btn btn-primary" <?= $record['version'] < 1 && !$offlineWorksheet ? 'disabled' : '' ?>><?= $offlineWorksheet ? 'Queue for submission' : 'Submit saved record' ?></button>
        </form>
    </section>
<?php endif ?>
<?php if($outputs || $consumed):
    // Everything below is derived from the posted record; remaining quantities move as later records use these lots.
    $plain = static fn($value): string => $value === null || $value === '' ? '—' : (string) preg_replace('/(\.\d*?[1-9])0+$|\.0+$/', '$1', (string) $value);
    $availabilityLabel = ['available'=>'Available','held'=>'On hold','rejected'=>'Rejected'];
?>
<section class="panel mt-3" aria-labelledby="movement-title">
    <div class="panel-heading">
        <div><h2 id="movement-title">Material movement</h2><p>Worked out from this record, so nothing is entered twice. A held or rejected lot cannot be used.</p></div>
    </div>
    <?php if ($outputs): ?>
    <h3 class="fs-6">Produced</h3>
    <div class="table-responsive mb-3"><table class="table align-middle"><thead><tr><th>Row</th><th>Lot</th><th>Material</th><th>Produced</th><th>Remaining</th><th>Availability</th></tr></thead><tbody>
    <?php foreach ($outputs as $o): ?><tr>
        <td><?= esc($o['row_index']) ?></td>
        <td><?php if ($canTrace): ?><a href="<?= site_url('traceability').'?root='.rawurlencode($o['id']) ?>"><?= esc($o['code']) ?></a><?php else: ?><?= esc($o['code']) ?><?php endif ?></td>
        <td><?= esc($o['material']) ?></td>
        <td><?= esc($plain($o['quantity']).' '.$o['unit']) ?></td>
        <td><?= esc($plain($o['remaining']).' '.$o['unit']) ?></td>
        <td><span class="status-badge status-<?= esc($o['availability'],'attr') ?>"><?= esc($availabilityLabel[$o['availability']] ?? $o['availability']) ?></span></td>
    </tr><?php endforeach ?>
    </tbody></table></div>
    <?php endif ?>
    <?php if ($consumed): ?>
    <h3 class="fs-6">Used</h3>
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Row</th><th>Lot</th><th>Material</th><th>Used</th><th>Remaining on lot</th></tr></thead><tbody>
    <?php foreach ($consumed as $c): ?><tr>
        <td><?= esc($c['row_index']) ?></td>
        <td><?php if ($canTrace): ?><a href="<?= site_url('traceability').'?root='.rawurlencode($c['id']) ?>"><?= esc($c['code']) ?></a><?php else: ?><?= esc($c['code']) ?><?php endif ?></td>
        <td><?= esc($c['material']) ?></td>
        <td><?= esc($plain($c['quantity']).' '.$c['unit']) ?></td>
        <td><?= esc($plain($c['remaining']).' '.$c['unit']) ?></td>
    </tr><?php endforeach ?>
    </tbody></table></div>
    <?php endif ?>
</section>
<?php endif ?>
<?php if ($record['status'] === 'submitted'): ?>
<section class="panel mt-3" aria-labelledby="record-followup-title">
    <div class="record-actions">
        <div>
            <h2 id="record-followup-title"><?= $reviewWorkflow ? 'Document review workflow' : 'Optional follow-up' ?></h2>
            <p><?= $reviewWorkflow ? 'Reviewers act in the order shown below.' : ($template['review_enabled'] ? 'Review is enabled for this revision.' : 'Review is not enabled for this revision.') ?> Production data remains submitted.</p>
        </div>
        <div class="record-action-buttons">
            <?php if ($reviewerReplacements): ?>
                <button class="btn btn-outline-secondary" type="button" data-dialog-open="record-reassign-dialog">Reassign current step</button>
            <?php endif ?>
            <?php if ($canReview): ?>
                <button class="btn btn-outline-primary" type="button" data-dialog-open="record-review-dialog"><?= $reviewWorkflow ? 'Review assigned step' : 'Add follow-up' ?></button>
            <?php endif ?>
        </div>
    </div>
    <?php if ($reviewWorkflow): ?>
        <ol class="list-group list-group-numbered mb-3" aria-label="Review steps">
            <?php foreach ($reviewWorkflow['steps'] as $step): ?>
                <?php
                $position = (int) $step['position'];
                $isCurrent = $position === $reviewWorkflow['position'] && $reviewWorkflow['status'] !== 'completed';
                $stepStatus = match (true) {
                    $reviewWorkflow['status'] === 'completed', $position < $reviewWorkflow['position'] => 'Completed',
                    $isCurrent && $reviewWorkflow['status'] === 'correction_requested' => 'Correction requested',
                    $isCurrent => 'Awaiting review',
                    default => 'Waiting',
                };
                ?>
                <li class="list-group-item" <?= $isCurrent ? 'aria-current="step"' : '' ?>>
                    <strong><?= esc(ReviewWorkflowService::ACTIONS[$step['action']]) ?></strong>
                    <span><?= esc($step['reviewer_name']) ?></span>
                    <span class="small text-secondary">· <?= esc($stepStatus) ?></span>
                </li>
            <?php endforeach ?>
        </ol>
    <?php endif ?>
    <?php if (!$reviews): ?><p class="small text-secondary mb-0">No follow-up recorded yet.</p><?php endif ?>
    <?php foreach ($reviews as $review): ?>
        <div class="review-row">
            <strong><?= esc(ucfirst(str_replace('_', ' ', $review['action']))) ?></strong>
            <span><?= esc($review['reviewer_name'] . ' · ' . $review['reviewer_position'] . ' · ' . $review['created_at'] . ' UTC') ?> · <?= $review['record_version'] !== null ? 'Record version ' . (int) $review['record_version'] : 'Version not recorded' ?></span>
            <p><?= esc($review['remarks']) ?></p>
        </div>
    <?php endforeach ?>
</section>
<section class="panel mt-3" aria-labelledby="record-history-title">
    <div class="record-actions">
        <div><h2 id="record-history-title">Corrections and history</h2><p>Corrections keep the original values and a reason for the change.</p></div>
        <div class="record-action-buttons">
            <?php if ($canAmend): ?><button class="btn btn-outline-secondary" type="button" data-dialog-open="record-amendment-dialog">Amend record</button><?php endif ?>
            <?php if ($canReverse): ?><button class="btn btn-outline-danger" type="button" data-dialog-open="record-reversal-dialog">Controlled reversal</button><?php endif ?>
        </div>
    </div>
    <?php if (!$amendments): ?><p class="small text-secondary mb-0">No corrections recorded.</p><?php endif ?>
    <?php foreach ($amendments as $amendment): ?>
        <details class="mb-2"><summary><?= esc($amendment['created_at'] . ' UTC · Actor ' . $amendment['user_id'] . ' · ' . $amendment['reason']) ?></summary><pre class="small text-wrap"><?= esc(json_encode(json_decode($amendment['changes_json'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre></details>
    <?php endforeach ?>
</section>
<?php endif ?>

<?php if ($canReview): ?>
<dialog class="ppm-dialog" id="record-review-dialog" aria-labelledby="record-review-title" <?= $recoveredDialog === 'record-review-dialog' ? 'data-dialog-auto-open' : '' ?>>
    <?= view('ppm/components/dialog_header', ['heading' => 'record-review-title', 'title' => $reviewWorkflow ? 'Review assigned step' : 'Record follow-up']) ?>
    <div class="ppm-dialog-body">
        <?php $actionError('record-review-dialog'); ?>
        <p class="text-secondary"><?= $reviewWorkflow ? 'Review step ' . $reviewWorkflow['position'] . ' for' : 'Add an optional review to' ?> record version <?= (int) $record['version'] ?>. The production record stays official.</p>
        <form method="post" action="<?= site_url('production/review/' . $record['id']) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="version" value="<?= esc($record['version'], 'attr') ?>">
            <input type="hidden" name="_dialog" value="record-review-dialog">
            <input type="hidden" name="_record_id" value="<?= esc($record['id'], 'attr') ?>">
            <?php if ($reviewWorkflow): ?>
                <input type="hidden" name="workflow_id" value="<?= (int) $reviewWorkflow['id'] ?>">
                <input type="hidden" name="workflow_step" value="<?= (int) $reviewWorkflow['position'] ?>">
            <?php endif ?>
            <div class="row g-3">
                <div class="col-sm-6"><label class="form-label" for="review-action">Action</label><select id="review-action" name="action" class="form-select">
                    <?php foreach ($reviewActions as $action => $label):
                        if (!Access::allowsInScope($user, $assignedDepartment, ReviewWorkflowService::permission($action))) continue; ?>
                        <option value="<?= esc($action, 'attr') ?>" <?= $actionValue('record-review-dialog', 'action') === $action ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach ?>
                </select></div>
                <div class="col-sm-6"><label class="form-label" for="review-position">Position</label><input id="review-position" name="position" required maxlength="180" class="form-control" value="<?= esc($actionValue('record-review-dialog', 'position'), 'attr') ?>"></div>
                <div class="col-12"><label class="form-label" for="review-remarks">Remarks</label><textarea id="review-remarks" name="remarks" required maxlength="2000" rows="3" class="form-control"><?= esc($actionValue('record-review-dialog', 'remarks')) ?></textarea></div>
            </div>
            <div class="ppm-dialog-actions"><button class="btn btn-outline-secondary" type="button" data-dialog-close>Cancel</button><button class="btn btn-primary"><?= $reviewWorkflow ? 'Save review' : 'Record follow-up' ?></button></div>
        </form>
    </div>
</dialog>
<?php endif ?>

<?php if ($reviewerReplacements):
    $currentReviewer = $reviewWorkflow['steps'][$reviewWorkflow['position'] - 1]; ?>
<dialog class="ppm-dialog" id="record-reassign-dialog" aria-labelledby="record-reassign-title" <?= $recoveredDialog === 'record-reassign-dialog' ? 'data-dialog-auto-open' : '' ?>>
    <?= view('ppm/components/dialog_header', ['heading' => 'record-reassign-title', 'title' => 'Reassign current review step']) ?>
    <div class="ppm-dialog-body">
        <?php $actionError('record-reassign-dialog'); ?>
        <p>Step <?= (int) $reviewWorkflow['position'] ?> is assigned to <?= esc($currentReviewer['reviewer_name']) ?>.</p>
        <form method="post" action="<?= site_url('production/review/' . $record['id'] . '/reassign') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="_dialog" value="record-reassign-dialog">
            <input type="hidden" name="_record_id" value="<?= esc($record['id'], 'attr') ?>">
            <input type="hidden" name="version" value="<?= (int) $record['version'] ?>">
            <input type="hidden" name="workflow_id" value="<?= (int) $reviewWorkflow['id'] ?>">
            <input type="hidden" name="workflow_step" value="<?= (int) $reviewWorkflow['position'] ?>">
            <input type="hidden" name="current_reviewer_id" value="<?= (int) $currentReviewer['reviewer_id'] ?>">
            <label class="form-label" for="replacement-reviewer">Replacement reviewer</label>
            <select id="replacement-reviewer" class="form-select mb-3" name="reviewer_id" data-search="off" required>
                <option value="">Choose reviewer</option>
                <?php foreach ($reviewerReplacements as $replacement): ?>
                    <option value="<?= (int) $replacement['id'] ?>" <?= $actionValue('record-reassign-dialog', 'reviewer_id') === (string) $replacement['id'] ? 'selected' : '' ?>><?= esc($replacement['name']) ?></option>
                <?php endforeach ?>
            </select>
            <label class="form-label" for="review-reassignment-reason">Reason for reassignment</label>
            <textarea id="review-reassignment-reason" class="form-control" name="reason" maxlength="500" rows="3" required><?= esc($actionValue('record-reassign-dialog', 'reason')) ?></textarea>
            <div class="ppm-dialog-actions"><button class="btn btn-outline-secondary" type="button" data-dialog-close>Cancel</button><button class="btn btn-primary">Reassign step</button></div>
        </form>
    </div>
</dialog>
<?php endif ?>

<?php if ($canAmend):
    $fieldGroups = [['label' => 'Document details', 'scope' => 'header', 'table' => '', 'fields' => $schema['header']]];
    foreach ($tables as $table) $fieldGroups[] = ['label' => $table['label'], 'scope' => 'row', 'table' => $table['key'], 'fields' => $table['columns']];
    $amendmentScope = $actionValue('record-amendment-dialog', 'scope', $schema['header'] ? 'header' : 'row');
?>
<dialog class="ppm-dialog" id="record-amendment-dialog" aria-labelledby="record-amendment-title" <?= $recoveredDialog === 'record-amendment-dialog' ? 'data-dialog-auto-open' : '' ?>>
    <?= view('ppm/components/dialog_header', ['heading' => 'record-amendment-title', 'title' => 'Amend record']) ?>
    <div class="ppm-dialog-body">
        <?php $actionError('record-amendment-dialog'); ?>
        <p class="text-secondary">Correct one field and explain the change. Material quantities, source lots and other stock-related fields require a controlled reversal and new submission.</p>
        <form action="<?= site_url('production/amend/' . $record['id']) ?>" method="post" id="record-amendment-form" data-row-tables="<?= esc(json_encode(array_map(static fn ($row) => $row['_table'] ?? 'main', $record['rows']), JSON_THROW_ON_ERROR), 'attr') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="version" value="<?= esc($record['version'], 'attr') ?>">
            <input type="hidden" name="operation_id" value="<?= Values::uuid() ?>">
            <input type="hidden" name="_dialog" value="record-amendment-dialog">
            <input type="hidden" name="_record_id" value="<?= esc($record['id'], 'attr') ?>">
            <div class="row g-3">
                <div class="col-sm-6"><label class="form-label" for="amendment-scope">Section</label><select id="amendment-scope" name="scope" class="form-select"><option value="header">Document details</option><option value="row" <?= $amendmentScope === 'row' ? 'selected' : '' ?>>Table row</option></select></div>
                <div class="col-sm-6" data-amendment-row><label class="form-label" for="amendment-row">Row number</label><input id="amendment-row" type="number" class="form-control" name="row_index" min="1" max="<?= max(1, count($record['rows'])) ?>" value="<?= esc($actionValue('record-amendment-dialog', 'row_index', '1'), 'attr') ?>" aria-describedby="amendment-row-help"><div id="amendment-row-help" class="form-text">Count rows from the start of the document.</div></div>
                <div class="col-12"><label class="form-label" for="amendment-field">Field</label><select id="amendment-field" name="key" class="form-select" data-search="off" required>
                    <?php foreach ($fieldGroups as $group): ?>
                        <optgroup label="<?= esc($group['label'], 'attr') ?>" data-scope="<?= esc($group['scope'], 'attr') ?>" data-table="<?= esc($group['table'], 'attr') ?>">
                            <?php foreach ($group['fields'] as $field): if (in_array($field['key'], $legacyLineFields, true) || isset($field['formula'])) continue; ?>
                                <option value="<?= esc($field['key'], 'attr') ?>" <?= $actionValue('record-amendment-dialog', 'key') === $field['key'] && $amendmentScope === $group['scope'] ? 'selected' : '' ?>><?= esc($field['label']) ?></option>
                            <?php endforeach ?>
                        </optgroup>
                    <?php endforeach ?>
                </select></div>
                <div class="col-12"><label class="form-label" for="amendment-value">Corrected value</label><input id="amendment-value" name="value" class="form-control" value="<?= esc($actionValue('record-amendment-dialog', 'value'), 'attr') ?>"></div>
                <div class="col-12"><label class="form-label" for="amendment-reason">Reason for change</label><textarea id="amendment-reason" required maxlength="500" name="reason" class="form-control" rows="3"><?= esc($actionValue('record-amendment-dialog', 'reason')) ?></textarea></div>
            </div>
            <div class="ppm-dialog-actions"><button class="btn btn-outline-secondary" type="button" data-dialog-close>Cancel</button><button class="btn btn-primary">Record amendment</button></div>
        </form>
    </div>
</dialog>
<?php endif ?>

<?php if ($canReverse): ?>
<dialog class="ppm-dialog" id="record-reversal-dialog" aria-labelledby="record-reversal-title" <?= $recoveredDialog === 'record-reversal-dialog' ? 'data-dialog-auto-open' : '' ?>>
    <?= view('ppm/components/dialog_header', ['heading' => 'record-reversal-title', 'title' => 'Controlled reversal']) ?>
    <div class="ppm-dialog-body">
        <?php $actionError('record-reversal-dialog'); ?>
        <p>Reversing cancels this record’s material movements and permanently retires its output lots. The original document and history are kept.</p>
        <p class="small text-secondary">Only intact, unused output lots can be reversed. PPMS blocks reversal when a lot has downstream use, dispatch, reservations or other stock changes.</p>
        <form action="<?= site_url('production/reverse/' . $record['id']) ?>" method="post" data-dialog-busy-text="Reversing record…">
            <?= csrf_field() ?>
            <input type="hidden" name="version" value="<?= esc($record['version'], 'attr') ?>">
            <input type="hidden" name="operation_id" value="<?= Values::uuid() ?>">
            <input type="hidden" name="_dialog" value="record-reversal-dialog">
            <input type="hidden" name="_record_id" value="<?= esc($record['id'], 'attr') ?>">
            <label class="form-label" for="reversal-reason">Reason for reversal</label><textarea id="reversal-reason" class="form-control" required maxlength="500" name="reason" rows="3"><?= esc($actionValue('record-reversal-dialog', 'reason')) ?></textarea>
            <label class="form-label mt-3" for="reversal-confirm">Type REVERSE to confirm</label><input id="reversal-confirm" class="form-control" required name="confirm" autocomplete="off" value="<?= esc($actionValue('record-reversal-dialog', 'confirm'), 'attr') ?>">
            <div class="ppm-dialog-actions"><button class="btn btn-outline-secondary" type="button" data-dialog-close>Cancel</button><button class="btn btn-danger">Reverse record</button></div>
        </form>
    </div>
</dialog>
<?php endif ?>
