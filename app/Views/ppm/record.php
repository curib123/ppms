<?php
use App\Modules\Forms\{PaperLayout,Schema};
$schema=$template['schema'];$tables=Schema::tables($schema);
$legacyTables = array_column(PaperLayout::load($schema['paper_layout'] ?? null)['pages'] ?? [], null, 'table');
$legacyLineFields = array_column($legacyTables, 'line_field');
$legacyMultilineHeaders = [];
foreach ($legacyTables as $legacyTable) {
    foreach ($legacyTable['header'] ?? [] as $slot) {
        if (!empty($slot['multiline'])) $legacyMultilineHeaders[$slot['field']] = true;
    }
}
$readonly=$record['status']==='submitted'||(int)$record['user_id']!==(int)$user->id||!$user->can('ppm.submit');
$inputMappings=[];foreach($template['process']['inputs']??[] as $mapping)$inputMappings[$mapping['lot_field']]=$mapping;
$renderField=static function($field,$name,$value,bool $multiline=false)use($readonly,$lots,$references,$inputMappings){$lookupMapping=$inputMappings[$field['key']]??null;return view('ppm/field',compact('field','name','value','readonly','lots','references','lookupMapping','multiline'));};
$header=Schema::defaults($schema['header'],$record['header'],['user_id'=>$user->id]);
$tableRows=$record['tables']??[];
if(!$tableRows&&isset($record['rows']))foreach($record['rows'] as $row)$tableRows[$row['_table']??'main'][]=$row;
$globalRow=0;
?>
<div class="page-heading">
    <div><a class="small" href="<?= site_url('production') ?>">← Production</a><h1><?= esc($template['title']) ?></h1><p><?= esc($template['document_number']) ?> · Revision <?= esc($template['revision']) ?> · <?= !empty($record['reversed_at'])?'Reversed':esc(ucfirst($record['status'])) ?></p></div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-outline-secondary" id="print-document">Print</button>
        <button type="button" class="btn btn-outline-secondary" id="fullscreen" aria-controls="document-wrapper" aria-expanded="false">Fullscreen</button>
    </div>
</div>
<?php if(!empty($record['reversed_at'])): ?><div class="alert alert-warning">Reversed: <?= esc($record['reversal_reason']) ?> · Original data and genealogy retained; excluded from active reports.</div><?php endif ?>
<?php if(!empty($schema['source'])): ?><div class="small text-secondary mb-3">Source: <?= esc($schema['source']['file']??'Controlled production form') ?>. <?= esc($schema['source']['note']??'') ?></div><?php endif ?>
<div id="draft-recovery" class="alert alert-warning d-none" role="status"><span>A local draft is available.</span> <button class="btn btn-sm btn-outline-dark" type="button" data-restore-draft>Restore draft</button> <button class="btn btn-sm btn-outline-dark" type="button" data-discard-draft>Discard local copy</button></div>
<section id="document-wrapper" class="document-wrapper" aria-label="Production worksheet" data-readonly="<?= $readonly?'true':'false' ?>">
    <div class="document-toolbar">
        <span id="draft-status" aria-live="polite"><?= $readonly?(!empty($record['reversed_at'])?'Reversed document':'Official document'):'Changes save automatically as a draft' ?></span>
        <div class="d-flex flex-wrap align-items-center gap-2" role="group" aria-label="Worksheet view controls">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="entry-mode" aria-pressed="false">Simplified entry</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="zoom-out" aria-label="Zoom out">−</button>
            <output id="zoom-level" aria-live="polite" aria-label="Worksheet zoom">100%</output>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="zoom-in" aria-label="Zoom in">+</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="pan-document" aria-pressed="false" title="Drag to pan the worksheet" hidden>Pan</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="exit-fullscreen" aria-label="Exit fullscreen" title="Exit fullscreen (Esc)" hidden>Exit</button>
        </div>
    </div>
    <p class="visually-hidden" id="document-viewport-help">In fullscreen, focus the worksheet to pan with the arrow keys or zoom with plus, minus, and zero. Focus a cell to type.</p>
    <div class="document-scroll" id="document-scroll" tabindex="0" aria-label="Worksheet viewport" aria-describedby="document-viewport-help"><div class="document" id="document">
<h2 class="text-center mb-3"><?= esc(strtoupper($template['title'])) ?></h2>
<div class="document-metadata d-flex flex-wrap justify-content-between mb-3"><span>Document: <?= esc($template['document_number']) ?></span><span>Revision: <?= esc($template['document_revision']??$template['revision']) ?></span><span>Effective: <?= esc($template['effective_on']??'—') ?></span><span>Series: <?= esc($template['series_number']??'—') ?></span></div>
<?php if(!$readonly): ?><form action="<?= site_url('production/save') ?>" method="post" id="record-form" data-user="<?= esc($user->id,'attr') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= esc($record['id'],'attr') ?>"><input type="hidden" name="form_version_id" value="<?= esc($template['id'],'attr') ?>"><input type="hidden" name="version" value="<?= esc($record['version'],'attr') ?>"><input type="hidden" name="operation_id" value="<?= \App\Modules\Core\Values::uuid() ?>"><?php endif ?>
<div class="row g-3 mb-4"><div class="col-md-4"><label class="form-label" for="production-date">Production date</label><?php if($readonly): ?><p><?= esc($record['production_date']) ?></p><?php else: ?><input class="form-control" name="production_date" id="production-date" type="date" required value="<?= esc($record['production_date'],'attr') ?>"><?php endif ?></div>
<?php foreach($schema['header'] as $f): ?><div class="col-md-<?= (int)($f['span']??4) ?>" data-field-cell="<?= esc($f['key'],'attr') ?>" data-header-field><label class="form-label"><?= esc($f['label']) ?><?= !empty($f['required'])?' *':'' ?></label><?= $renderField($f,'header['.$f['key'].']',$header[$f['key']]??'',isset($legacyMultilineHeaders[$f['key']])) ?></div><?php endforeach ?></div>
<?php if (!$readonly && $tables): ?>
<div class="record-grid-help mb-3 d-print-none">
    <strong>Paste from Excel</strong>
    <p class="mb-1">Copy the values without headers, select the first matching cell, and paste. <?= $legacyTables ? 'Paste into the existing rows for this revision.' : 'PPMS adds rows as needed.' ?> Use YYYY-MM-DD for dates.</p>
    <p class="mb-0">In spreadsheet view, Tab moves across cells and Enter moves down the column. Choose lot and other lookup values in their own fields.</p>
</div>
<?php endif ?>
<?php foreach ($tables as $table):
    $key = $table['key'];
    $lineField = $legacyTables[$key]['line_field'] ?? null;
    $dynamicRows = !$readonly && $lineField === null;
    $fields = array_values(array_filter($table['columns'], static fn ($field) => $field['key'] !== $lineField));
    $grouped = count(array_filter($fields, static fn ($field) => !empty($field['group']))) > 0;
    $rows = $tableRows[$key] ?? [];
    if ($lineField !== null) {
        $rows = array_column($rows, null, $lineField);
        if (!$readonly) {
            // An old draft can have gaps between saved line numbers.
            $rows += array_fill_keys(range(1, $legacyTables[$key]['rows']), null);
            ksort($rows, SORT_NUMERIC);
        }
    } elseif ((int) $record['version'] === 0) {
        $rows = array_fill(0, max(1, $table['min_rows'] ?? 0), []);
    }
    $prefix = $key === 'main' ? 'rows' : 'tables[' . $key . ']'; ?>
<section class="record-table-section mb-4" data-document-table="<?= esc($key,'attr') ?>" data-max-rows="<?= (int)($table['max_rows']??500) ?>" <?= !$readonly && $fields ? 'data-entry-grid' : '' ?>><div class="d-flex justify-content-between align-items-center mb-2"><h3 class="mb-0"><?= esc($table['label']) ?></h3><span class="small text-secondary" data-row-count><?= count($rows) ?> rows</span></div>
<?php if (!$readonly && $fields): ?><div class="record-grid-status small d-print-none" role="status" data-grid-status></div><?php endif ?>
<div class="table-responsive production-table"><table class="table table-bordered"><colgroup><col style="width:48px"><?php foreach($fields as $f): ?><col style="width:<?= (int)($f['width']??160) ?>px"><?php endforeach ?><?php if($dynamicRows): ?><col style="width:48px"><?php endif ?></colgroup><thead>
<?php if($grouped): ?><tr class="column-groups"><th rowspan="2" scope="col">#</th><?php for($j=0;$j<count($fields);){$f=$fields[$j];$group=$f['group']??'';$span=1;while($group!==''&&isset($fields[$j+$span])&&($fields[$j+$span]['group']??'')===$group)$span++; ?><th scope="<?= $group!==''?'colgroup':'col' ?>" <?= $group!==''?'colspan="'.$span.'"':'rowspan="2"' ?>><?= esc($group!==''?$group:$f['label']) ?></th><?php $j+=$span;} ?><?php if($dynamicRows): ?><th rowspan="2" scope="col">Action</th><?php endif ?></tr><?php endif ?>
<tr><?php if(!$grouped): ?><th scope="col">#</th><?php endif ?><?php foreach($fields as $f): ?><?php if(!$grouped||!empty($f['group'])): ?><th scope="col" style="min-width:<?= (int)($f['width']??160) ?>px"><?= esc($f['label']) ?><?= !empty($f['required'])?' *':'' ?><?php if(!empty($f['unit'])): ?><small class="d-block fw-normal"><?= esc($f['unit']) ?></small><?php endif ?></th><?php endif ?><?php endforeach ?><?php if($dynamicRows&&!$grouped): ?><th scope="col">Action</th><?php endif ?></tr></thead>
<tbody data-table-rows="<?= esc($key, 'attr') ?>" <?= $key === 'main' ? 'id="record-rows"' : '' ?>
    <?php if ($lineField !== null && !$readonly): ?>data-legacy-line="<?= esc($lineField, 'attr') ?>"<?php endif ?>>
    <?php foreach ($rows as $position => $row):
        $legacyLine = $lineField !== null && !$readonly;
        $rowNumber = $legacyLine ? (int) $position : ++$globalRow;
        $index = $legacyLine ? $rowNumber - 1 : $position;
        $row = $row === null ? [] : Schema::defaults($fields, $row, ['user_id' => $user->id]); ?>
    <tr data-record-row>
        <td class="row-no">
            <span><?= $rowNumber ?></span>
            <?php if ($legacyLine): ?>
                <input type="hidden" name="<?= esc($prefix . '[' . $index . '][' . $lineField . ']', 'attr') ?>"
                       value="<?= $rowNumber ?>" data-field="<?= esc($lineField, 'attr') ?>">
            <?php endif ?>
        </td>
        <?php foreach ($fields as $field): ?>
        <td data-field-cell="<?= esc($field['key'], 'attr') ?>" data-label="<?= esc($field['label'], 'attr') ?>">
            <?= $renderField($field, $prefix . '[' . $index . '][' . $field['key'] . ']', $row[$field['key']] ?? '') ?>
        </td>
        <?php endforeach ?>
        <?php if ($dynamicRows): ?><td><button type="button" class="btn btn-sm btn-outline-danger remove-row" aria-label="Remove row">×</button></td><?php endif ?>
    </tr>
    <?php endforeach ?>
</tbody></table></div>
<?php if($dynamicRows): ?><template data-row-template="<?= esc($key,'attr') ?>"><tr data-record-row><td class="row-no"></td><?php foreach($fields as $f): $default=Schema::defaults([$f],[],['user_id'=>$user->id]); ?><td data-field-cell="<?= esc($f['key'],'attr') ?>" data-label="<?= esc($f['label'],'attr') ?>"><?= $renderField($f,$prefix.'[__ROW__]['.$f['key'].']',$default[$f['key']]??'') ?></td><?php endforeach ?><td><button type="button" class="btn btn-sm btn-outline-danger remove-row" aria-label="Remove row">×</button></td></tr></template><button type="button" class="btn btn-outline-secondary btn-sm mt-2" data-add-row="<?= esc($key,'attr') ?>" <?= $key==='main'?'id="add-row"':'' ?>>+ Add row</button><?php endif ?></section>
<?php endforeach ?>
<?php if($schema['summary']): ?><h3 class="mt-4">Summary</h3><div class="row g-2"><?php foreach($schema['summary'] as $s): ?><div class="col-md-4"><div class="summary-cell"><span><?= esc($s['label']) ?></span><strong data-summary="<?= esc($s['key'],'attr') ?>"><?= esc((string)($record['summary'][$s['key']]??'Calculated when saved')) ?></strong></div></div><?php endforeach ?></div><?php endif ?>
<?php if(!$readonly): ?><div class="mt-4 d-flex align-items-center gap-3"><button class="btn btn-primary">Save draft</button><span class="small text-secondary">Required fields are checked when you submit.</span></div></form><?php endif ?>
</div></div></section>
<script type="application/json" id="document-schema"><?= json_encode($schema,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php if(!$readonly): ?><section class="panel mt-3"><h2>Submit production data</h2><p>Submission validates the saved document and posts inventory and traceability together. Optional reviews can follow afterward.</p><form method="post" action="<?= site_url('production/submit/'.$record['id']) ?>" id="submit-record"><?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($record['version'],'attr') ?>"><input type="hidden" name="operation_id" value="<?= \App\Modules\Core\Values::uuid() ?>"><button class="btn btn-primary" <?= $record['version']<1?'disabled':'' ?>>Submit saved record</button></form></section><?php endif ?>
<?php if($outputs): ?><section class="panel mt-3"><h2>Generated lots</h2><div class="table-responsive"><table class="table"><thead><tr><th>Row</th><th>Lot</th><th>Material</th><th>Quantity</th><th>Quality</th></tr></thead><tbody><?php foreach($outputs as $o): ?><tr><td><?= esc($o['row_index']) ?></td><td><a href="<?= site_url('traceability').'?root='.rawurlencode($o['id']) ?>"><?= esc($o['code']) ?></a></td><td><?= esc($o['material']) ?></td><td><?= esc($o['quantity'].' '.$o['unit']) ?></td><td><?= esc($o['quality_status']) ?></td></tr><?php endforeach ?></tbody></table></div></section><?php endif ?>
<?php if($record['status']==='submitted'): ?><section class="panel mt-3"><h2>Optional follow-up</h2><p><?= $template['review_enabled']?'Review is enabled for this revision.':'Review is not enabled for this revision.' ?> Production data remains submitted.</p>
<?php foreach($reviews as $r): ?><div class="review-row"><strong><?= esc(ucfirst($r['action'])) ?></strong><span><?= esc($r['reviewer_name'].' · '.$r['reviewer_position'].' · '.$r['created_at'].' UTC') ?> · <?= $r['record_version']!==null?'Record version '.(int)$r['record_version']:'Version not recorded' ?></span><p><?= esc($r['remarks']) ?></p></div><?php endforeach ?>
<?php if(empty($record['reversed_at'])&&$template['review_enabled']&&$user->can('ppm.review')): ?><form method="post" action="<?= site_url('production/review/'.$record['id']) ?>"><?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($record['version'],'attr') ?>"><div class="row g-2"><div class="col-md-4"><label class="form-label">Action</label><select name="action" class="form-select"><?php foreach(['evaluated','checked','reviewed','approved','note','correction_requested'] as $a): if(!$user->can(match($a){'evaluated'=>'ppm.evaluate','checked'=>'ppm.check','approved'=>'ppm.approve',default=>'ppm.review'}))continue; ?><option><?= esc($a) ?></option><?php endforeach ?></select></div><div class="col-md-4"><label class="form-label">Position (reference)</label><input name="position" required class="form-control"></div><div class="col-md-4"><label class="form-label">Remarks</label><input name="remarks" required class="form-control"></div></div><button class="btn btn-outline-primary mt-3">Record follow-up</button></form><?php endif ?></section><?php endif ?>

<?php if($record['status']==='submitted'): ?><section class="panel mt-3"><h2>Corrections and history</h2><p class="small text-secondary">Original submissions cannot be silently replaced. Corrections retain prior values and a reason. Stock-related fields require reversal and resubmission; reversal is blocked if the output has downstream usage or shipment history.</p>
<?php foreach($amendments as $a): ?><details class="mb-2"><summary><?= esc($a['created_at'].' UTC · Actor '.$a['user_id'].' · '.$a['reason']) ?></summary><pre class="small text-wrap"><?= esc(json_encode(json_decode($a['changes_json'],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)) ?></pre></details><?php endforeach ?>
<?php if(empty($record['reversed_at'])&&$user->can('ppm.amend')): ?><form action="<?= site_url('production/amend/'.$record['id']) ?>" method="post" class="mb-3"><?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($record['version'],'attr') ?>"><input type="hidden" name="operation_id" value="<?= \App\Modules\Core\Values::uuid() ?>"><div class="row g-2"><div class="col-md-2"><label class="form-label">Section</label><select name="scope" class="form-select"><option value="header">Header</option><option value="row">Row</option></select></div><div class="col-md-2"><label class="form-label">Row number</label><input type="number" class="form-control" name="row_index" min="1" value="1"></div><div class="col-md-4"><label class="form-label">Field key</label><select name="key" class="form-select"><?php foreach(array_merge($schema['header'],Schema::columns($schema)) as $f): if (in_array($f['key'], $legacyLineFields, true)) continue; ?><option value="<?= esc($f['key'],'attr') ?>"><?= esc($f['label'].' ('.$f['key'].')') ?></option><?php endforeach ?></select></div><div class="col-md-4"><label class="form-label">Corrected value</label><input name="value" class="form-control"></div><div class="col-12"><label class="form-label">Reason</label><input required name="reason" class="form-control"></div></div><button class="btn btn-outline-primary mt-3">Record amendment</button></form><?php endif ?>
<?php if(empty($record['reversed_at'])&&$user->can('ppm.amend')&&$user->can('ppm.adjust')): ?><details><summary class="text-danger">Controlled reversal</summary><form action="<?= site_url('production/reverse/'.$record['id']) ?>" method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($record['version'],'attr') ?>"><input type="hidden" name="operation_id" value="<?= \App\Modules\Core\Values::uuid() ?>"><div class="alert alert-warning">Only intact, unused output lots can be reversed automatically. This posts compensating ledger movements and retires outputs permanently.</div><label class="form-label">Reason</label><input class="form-control" required name="reason"><label class="form-label mt-2">Type REVERSE to confirm</label><input class="form-control" required name="confirm" autocomplete="off"><button class="btn btn-outline-danger mt-3">Reverse record</button></form></details><?php endif ?></section><?php endif ?>
