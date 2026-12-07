<?php
use App\Modules\Core\Values;
use App\Modules\Forms\{PaperLayout, Schema, SheetLayout};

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
$readonly = $record['status'] === 'submitted' || (int) $record['user_id'] !== (int) $user->id || !$user->can('ppm.submit');
$reversed = !empty($record['reversed_at']);
$canAmend = $record['status'] === 'submitted' && !$reversed && $user->can('ppm.amend');
$inputMappings = array_column($template['process']['inputs'] ?? [], null, 'lot_field');
$renderField = static function (array $field, string $name, mixed $value, bool $multiline = false) use ($readonly, $lots, $references, $inputMappings): string {
    $lookupMapping = $inputMappings[$field['key']] ?? null;
    return view('ppm/field', compact('field', 'name', 'value', 'readonly', 'lots', 'references', 'lookupMapping', 'multiline'));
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
                    <?= csrf_field() ?>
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
                    <span class="small">Required fields are checked when you submit.</span>
                    <button class="btn btn-primary">Save draft</button>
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
            <h2 id="record-submit-title">Submit production data</h2>
            <p>Submission validates the saved document. Once it succeeds the record is official and its material movement and traceability are worked out from it. No inspection or approval is needed first; optional reviews and quality inspections can follow afterward.</p>
        </div>
        <form method="post" action="<?= site_url('production/submit/' . $record['id']) ?>" id="submit-record">
            <?= csrf_field() ?>
            <input type="hidden" name="version" value="<?= esc($record['version'], 'attr') ?>">
            <input type="hidden" name="operation_id" value="<?= Values::uuid() ?>">
            <button class="btn btn-primary" <?= $record['version'] < 1 ? 'disabled' : '' ?>>Submit saved record</button>
        </form>
    </section>
<?php endif ?>
<?php if($outputs || $consumed):
    // Everything below is derived from the posted record; remaining quantities move as later records use these lots.
    $plain = static fn($value): string => $value === null || $value === '' ? '—' : (string) preg_replace('/(\.\d*?[1-9])0+$|\.0+$/', '$1', (string) $value);
    $availabilityLabel = ['available'=>'Available','held'=>'On hold','rejected'=>'Rejected'];
    $inspectionLabel = ['not_inspected'=>'Not inspected','pending'=>'Pending','passed'=>'Passed','failed'=>'Failed'];
    $canQa = $user->can('ppm.qa');
    $recordId = rawurlencode((string) $record['id']);
?>
<section class="panel mt-3" aria-labelledby="movement-title">
    <div class="panel-heading">
        <div><h2 id="movement-title">Material movement</h2><p>Worked out from this record, so nothing is entered twice. Inspection is optional; only a hold or rejection stops a lot being used.</p></div>
        <?php if ($canQa): ?><div class="d-flex flex-wrap gap-2"><a class="btn btn-sm btn-outline-secondary" href="<?= site_url('quality') ?>?tab=inspections&amp;record=<?= $recordId ?>">Inspections for this record</a><a class="btn btn-sm btn-outline-secondary" href="<?= site_url('quality') ?>?new_action=1&amp;record=<?= $recordId ?>">Raise corrective action</a></div><?php endif ?>
    </div>
    <?php if ($outputs): ?>
    <h3 class="fs-6">Produced</h3>
    <div class="table-responsive mb-3"><table class="table align-middle"><thead><tr><th>Row</th><th>Lot</th><th>Material</th><th>Produced</th><th>Remaining</th><th>Availability</th><th>Inspection</th><?php if ($canQa): ?><th>Quality</th><?php endif ?></tr></thead><tbody>
    <?php foreach ($outputs as $o): ?><tr>
        <td><?= esc($o['row_index']) ?></td>
        <td><a href="<?= site_url('traceability').'?root='.rawurlencode($o['id']) ?>"><?= esc($o['code']) ?></a></td>
        <td><?= esc($o['material']) ?></td>
        <td><?= esc($plain($o['quantity']).' '.$o['unit']) ?></td>
        <td><?= esc($plain($o['remaining']).' '.$o['unit']) ?></td>
        <td><span class="status-badge status-<?= esc($o['availability'],'attr') ?>"><?= esc($availabilityLabel[$o['availability']] ?? $o['availability']) ?></span></td>
        <td><span class="status-badge status-<?= esc($o['inspection_status'],'attr') ?>"><?= esc($inspectionLabel[$o['inspection_status']] ?? $o['inspection_status']) ?></span></td>
        <?php if ($canQa): ?><td><a class="btn btn-sm btn-outline-secondary" href="<?= site_url('quality') ?>?lot=<?= rawurlencode($o['id']) ?>">Inspect</a></td><?php endif ?>
    </tr><?php endforeach ?>
    </tbody></table></div>
    <?php endif ?>
    <?php if ($consumed): ?>
    <h3 class="fs-6">Used</h3>
    <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Row</th><th>Lot</th><th>Material</th><th>Used</th><th>Remaining on lot</th></tr></thead><tbody>
    <?php foreach ($consumed as $c): ?><tr>
        <td><?= esc($c['row_index']) ?></td>
        <td><a href="<?= site_url('traceability').'?root='.rawurlencode($c['id']) ?>"><?= esc($c['code']) ?></a></td>
        <td><?= esc($c['material']) ?></td>
        <td><?= esc($plain($c['quantity']).' '.$c['unit']) ?></td>
        <td><?= esc($plain($c['remaining']).' '.$c['unit']) ?></td>
    </tr><?php endforeach ?>
    </tbody></table></div>
    <?php endif ?>
</section>
<?php endif ?>
<?php if($record['status']==='submitted'): ?><section class="panel mt-3"><h2>Optional follow-up</h2><p><?= $template['review_enabled']?'Review is enabled for this revision.':'Review is not enabled for this revision.' ?> Production data remains submitted.</p>
<?php foreach($reviews as $r): ?><div class="review-row"><strong><?= esc(ucfirst($r['action'])) ?></strong><span><?= esc($r['reviewer_name'].' · '.$r['reviewer_position'].' · '.$r['created_at'].' UTC') ?> · <?= $r['record_version']!==null?'Record version '.(int)$r['record_version']:'Version not recorded' ?></span><p><?= esc($r['remarks']) ?></p></div><?php endforeach ?>
<?php if(empty($record['reversed_at'])&&$template['review_enabled']&&$user->can('ppm.review')): ?><form method="post" action="<?= site_url('production/review/'.$record['id']) ?>"><?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($record['version'],'attr') ?>"><div class="row g-2"><div class="col-md-4"><label class="form-label">Action</label><select name="action" class="form-select"><?php foreach(['evaluated','checked','reviewed','approved','note','correction_requested'] as $a): if(!$user->can(match($a){'evaluated'=>'ppm.evaluate','checked'=>'ppm.check','approved'=>'ppm.approve',default=>'ppm.review'}))continue; ?><option><?= esc($a) ?></option><?php endforeach ?></select></div><div class="col-md-4"><label class="form-label">Position (reference)</label><input name="position" required class="form-control"></div><div class="col-md-4"><label class="form-label">Remarks</label><input name="remarks" required class="form-control"></div></div><button class="btn btn-outline-primary mt-3">Record follow-up</button></form><?php endif ?></section><?php endif ?>

<?php if($record['status']==='submitted'): ?><section class="panel mt-3"><h2>Corrections and history</h2><p class="small text-secondary">Original submissions cannot be silently replaced. Corrections retain prior values and a reason. Fields that move material require reversal and resubmission; reversal is blocked once an output lot has been used by another record or was sent out under the earlier dispatch module.</p>
<?php foreach($amendments as $a): ?><details class="mb-2"><summary><?= esc($a['created_at'].' UTC · Actor '.$a['user_id'].' · '.$a['reason']) ?></summary><pre class="small text-wrap"><?= esc(json_encode(json_decode($a['changes_json'],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)) ?></pre></details><?php endforeach ?>
<?php if(empty($record['reversed_at'])&&$user->can('ppm.amend')): ?><form action="<?= site_url('production/amend/'.$record['id']) ?>" method="post" class="mb-3"><?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($record['version'],'attr') ?>"><input type="hidden" name="operation_id" value="<?= \App\Modules\Core\Values::uuid() ?>"><div class="row g-2"><div class="col-md-2"><label class="form-label">Section</label><select name="scope" class="form-select"><option value="header">Header</option><option value="row">Row</option></select></div><div class="col-md-2"><label class="form-label">Row number</label><input type="number" class="form-control" name="row_index" min="1" value="1"></div><div class="col-md-4"><label class="form-label">Field key</label><select name="key" class="form-select"><?php foreach(array_merge($schema['header'],Schema::columns($schema)) as $f): if (in_array($f['key'], $legacyLineFields, true)) continue; ?><option value="<?= esc($f['key'],'attr') ?>"><?= esc($f['label'].' ('.$f['key'].')') ?></option><?php endforeach ?></select></div><div class="col-md-4"><label class="form-label">Corrected value</label><input name="value" class="form-control"></div><div class="col-12"><label class="form-label">Reason</label><input required name="reason" class="form-control"></div></div><button class="btn btn-outline-primary mt-3">Record amendment</button></form><?php endif ?>
<?php if(empty($record['reversed_at'])&&$user->can('ppm.amend')&&$user->can('ppm.reverse')): ?><details><summary class="text-danger">Controlled reversal</summary><form action="<?= site_url('production/reverse/'.$record['id']) ?>" method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($record['version'],'attr') ?>"><input type="hidden" name="operation_id" value="<?= \App\Modules\Core\Values::uuid() ?>"><div class="alert alert-warning">Only intact, unused output lots can be reversed automatically. The record's material movements are cancelled by compensating entries (history is kept) and its output lots are retired permanently.</div><label class="form-label">Reason</label><input class="form-control" required name="reason"><label class="form-label mt-2">Type REVERSE to confirm</label><input class="form-control" required name="confirm" autocomplete="off"><button class="btn btn-outline-danger mt-3">Reverse record</button></form></details><?php endif ?></section><?php endif ?>
