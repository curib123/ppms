<?php use App\Modules\Core\{Values}; ?>
<div class="page-heading">
  <div><div class="eyebrow">Quality control</div><h1>Quality assurance</h1><p>Inspect material, manage specifications, and follow corrective actions through verification.</p></div>
  <?php if($canSpecify): ?><a class="btn btn-primary" href="#specification-editor">New specification</a><?php endif ?>
</div>

<?php if($canQa): ?>
<section class="panel mb-4">
  <form method="get" action="<?= site_url('quality') ?>" class="row g-3 align-items-end">
    <div class="col-md-9"><label for="quality-lot" class="form-label">Find a lot to inspect</label><select id="quality-lot" name="lot" class="form-select" data-searchable data-lookup="lots" required><option value="">Search lot code or material</option><?php foreach($lots as $lot): ?><option value="<?= esc($lot['id'],'attr') ?>" <?= ($selectedLot['id']??'')===$lot['id']?'selected':'' ?>><?= esc($lot['code'].' · '.$lot['material'].' · '.$lot['quality_status']) ?></option><?php endforeach ?></select></div>
    <div class="col-md-3"><button class="btn btn-outline-primary w-100">Open lot</button></div>
  </form>
</section>
<?php endif ?>

<?php if($selectedLot): ?>
<section class="panel mb-4" id="lot-inspection">
  <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start mb-3"><div><div class="eyebrow">Selected lot</div><h2><?= esc($selectedLot['code']) ?></h2><p class="mb-0"><?= esc($selectedLot['material']) ?> · <span class="status-badge status-<?= esc($selectedLot['quality_status'],'attr') ?>"><?= esc(ucfirst($selectedLot['quality_status'])) ?></span><?php if($selectedLot['expires_on']): ?> · Expires <?= esc($selectedLot['expires_on']) ?><?php endif ?></p></div><a class="btn btn-sm btn-outline-secondary" href="<?= site_url('traceability').'?root='.rawurlencode($selectedLot['id']) ?>">Trace lot</a></div>
  <?php if($canQa && $selectedLot['retired_at']===null): ?>
    <?php if($currentSpecification): ?>
    <div class="alert alert-light border"><strong><?= esc($currentSpecification['document_number'].' · '.$currentSpecification['title']) ?></strong><br><span class="small">Document revision <?= esc($currentSpecification['document_revision']) ?> · Version <?= esc($currentSpecification['revision']) ?> · Effective <?= esc($currentSpecification['effective_on']) ?></span><p class="small mt-2 mb-0 text-break" style="white-space:pre-line"><?= esc($currentSpecification['description']) ?></p></div>
    <form method="post" action="<?= site_url('quality/inspections') ?>" id="quality-inspection-form">
      <?= csrf_field() ?><input type="hidden" name="operation_id" value="<?= Values::uuid() ?>"><input type="hidden" name="lot_id" value="<?= esc($selectedLot['id'],'attr') ?>"><input type="hidden" name="specification_id" value="<?= esc($currentSpecification['id'],'attr') ?>">
      <h3>Record inspection</h3><p class="text-secondary small">Enter the observed results, including values outside the limits. A failed check places the lot on hold.</p>
      <div class="row g-3">
      <?php foreach($currentSpecification['criteria'] as $check): $inputId='measurement-'.$check['key']; ?>
        <div class="col-md-6"><label for="<?= esc($inputId,'attr') ?>" class="form-label"><?= esc($check['label']) ?><?= $check['unit']?' ('.esc($check['unit']).')':'' ?> <span class="text-danger" aria-hidden="true">*</span></label>
          <?php if($check['type']==='decimal'): ?><input id="<?= esc($inputId,'attr') ?>" class="form-control" name="measurements[<?= esc($check['key'],'attr') ?>]" inputmode="decimal" type="number" step="0.000001" required aria-describedby="<?= esc($inputId,'attr') ?>-hint"><div id="<?= esc($inputId,'attr') ?>-hint" class="form-text">Accepted: <?= $check['min']===null?'no lower limit':esc($check['min']) ?> to <?= $check['max']===null?'no upper limit':esc($check['max']) ?></div>
          <?php else: ?><input id="<?= esc($inputId,'attr') ?>" class="form-control" name="measurements[<?= esc($check['key'],'attr') ?>]" list="<?= esc($inputId,'attr') ?>-options" maxlength="120" required aria-describedby="<?= esc($inputId,'attr') ?>-hint"><datalist id="<?= esc($inputId,'attr') ?>-options"><?php foreach($check['options'] as $option): ?><option value="<?= esc($option,'attr') ?>"><?php endforeach ?></datalist><div id="<?= esc($inputId,'attr') ?>-hint" class="form-text">Accepted: <?= esc(implode(', ',$check['options'])) ?>. Enter a different observed result when the check fails.</div><?php endif ?>
        </div>
      <?php endforeach ?>
        <div class="col-md-4"><label for="inspection-disposition" class="form-label">Disposition if all checks pass</label><select id="inspection-disposition" class="form-select" name="disposition"><option value="held">Keep on hold</option><option value="released">Release for use</option><option value="pending">Pending further checks</option><option value="rejected">Reject lot</option></select></div>
        <div class="col-md-8"><label for="inspection-notes" class="form-label">Inspection notes / sampling reference</label><textarea id="inspection-notes" class="form-control" name="notes" rows="2" maxlength="2000" required></textarea></div>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-3 mt-3"><button class="btn btn-primary">Save inspection</button><span class="small text-secondary">Release also requires verified corrective actions and an unexpired lot.</span></div>
    </form>
    <?php else: ?><div class="alert alert-light border mb-0">No effective specification is configured for this material. Publish its approved criteria to begin inspections.</div><?php endif ?>
  <?php endif ?>
</section>

<?php if($inspections): ?>
<section class="panel mb-4"><h2>Inspection history</h2><?php if(count($inspections)===200): ?><p class="small text-secondary">Showing the latest 200 inspections for this lot. Earlier inspections remain stored.</p><?php endif ?><div class="table-responsive"><table class="table align-middle" data-grid><thead><tr><th>Inspected</th><th>Specification</th><th>Result</th><th>Disposition</th><th>Inspector</th><th>Details</th></tr></thead><tbody>
<?php foreach($inspections as $inspection): ?><tr><td><?= esc($inspection['created_at']) ?></td><td><?= esc($inspection['document_number'].' · '.$inspection['document_revision']) ?><div class="small text-secondary">Version <?= esc($inspection['revision']) ?></div></td><td><span class="status-badge status-<?= $inspection['passed']?'submitted':'held' ?>"><?= $inspection['passed']?'Passed':'Failed' ?></span></td><td><?= esc(ucfirst($inspection['disposition'])) ?></td><td><?= esc($inspection['inspector']??'User '.$inspection['inspected_by']) ?></td><td><details><summary>View results</summary><ul class="mt-2"><?php foreach(Values::decode($inspection['results_json']) as $result): ?><li><?= esc($result['label'].': '.$result['value'].' — '.($result['passed']?'Passed':'Failed')) ?></li><?php endforeach ?></ul><p class="small text-break"><?= esc($inspection['notes']) ?></p></details></td></tr><?php endforeach ?>
</tbody></table></div></section>
<?php endif ?>
<?php endif ?>

<section class="panel mb-4" id="corrective-actions">
  <div class="d-flex justify-content-between gap-3 align-items-start mb-3"><div><h2><?= $canQa?'Corrective actions':'My corrective actions' ?></h2><p class="text-secondary small mb-0">Move work from open to in progress, resolved, and independently verified.</p></div><?php if($canQa): ?><a class="btn btn-sm btn-outline-primary" href="#new-corrective-action">New action</a><?php endif ?></div>
  <?php if(count($actions)===1000): ?><p class="small text-secondary">Showing the latest 1,000 actions. Open a specific lot above to focus its workload.</p><?php endif ?>
  <?php if(!$actions): ?><div class="empty-state"><h3>No corrective actions<?= $canQa?'':' assigned' ?></h3><p><?= $selectedLot?'There are no corrective actions for this lot.':'Actions will appear here when QA assigns follow-up work.' ?></p></div><?php else: ?>
  <div class="table-responsive"><table class="table align-middle" data-grid><thead><tr><th>Action</th><th>Lot</th><th>Owner</th><th>Due</th><th>Status</th><th>Follow up</th></tr></thead><tbody>
  <?php foreach($actions as $action): $nextStates=['open'=>['in_progress'=>'Start work'],'in_progress'=>['resolved'=>'Mark resolved'],'resolved'=>['in_progress'=>'Reopen work','verified'=>'Verify resolution'],'verified'=>[]][$action['status']]; ?>
    <tr><td><strong><?= esc($action['title']) ?></strong><div class="small text-secondary text-break"><?= esc(mb_strimwidth($action['description'],0,140,'…')) ?></div></td><td><a href="<?= site_url('quality').'?lot='.rawurlencode($action['lot_id']) ?>"><?= esc($action['code']) ?></a></td><td><?= esc($action['assignee']) ?></td><td><?= esc($action['due_on']) ?></td><td><span class="status-badge status-<?= esc($action['status'],'attr') ?>"><?= esc(ucwords(str_replace('_',' ',$action['status']))) ?></span></td><td>
      <details><summary>Open action</summary><div class="py-3" style="min-width:240px;max-width:460px"><p class="small text-break"><?= nl2br(esc($action['description'])) ?></p>
      <?php if($action['resolution']): ?><p class="small"><strong>Resolution:</strong> <?= nl2br(esc($action['resolution'])) ?></p><?php endif ?>
      <?php if($nextStates): ?><form method="post" action="<?= site_url('quality/actions/'.$action['id']) ?>"><?= csrf_field() ?><input type="hidden" name="version" value="<?= esc($action['version'],'attr') ?>"><label for="action-state-<?= esc($action['id'],'attr') ?>" class="form-label">Next step</label><select id="action-state-<?= esc($action['id'],'attr') ?>" name="status" class="form-select mb-2"><?php foreach($nextStates as $value=>$label): if($value==='verified' && (!$canQa || (int)$action['assigned_to']===(int)$user->id || (int)($action['resolved_by']??0)===(int)$user->id))continue; ?><option value="<?= esc($value,'attr') ?>"><?= esc($label) ?></option><?php endforeach ?></select><label for="action-note-<?= esc($action['id'],'attr') ?>" class="form-label">Work performed / evidence</label><textarea id="action-note-<?= esc($action['id'],'attr') ?>" name="remarks" class="form-control" rows="3" required maxlength="6000"></textarea><button class="btn btn-primary btn-sm mt-2">Update action</button></form><?php endif ?>
      <details class="mt-3"><summary>Activity history</summary><?php foreach($history as $entry): if($entry['action_id']!==$action['id'])continue; ?><div class="border-top pt-2 mt-2"><div class="small"><strong><?= esc(ucwords(str_replace('_',' ',$entry['new_status']))) ?></strong> · <?= esc($entry['actor']??'User '.$entry['actor_id']) ?></div><div class="small text-secondary"><?= esc($entry['created_at']) ?></div><p class="small text-break"><?= nl2br(esc($entry['remarks'])) ?></p></div><?php endforeach ?></details></div></details>
    </td></tr>
  <?php endforeach ?>
  </tbody></table></div><?php endif ?>
</section>

<?php if($canQa): ?>
<details class="panel mb-4" id="new-corrective-action"><summary><strong>Create a corrective action</strong></summary>
  <form method="post" action="<?= site_url('quality/actions') ?>" class="mt-3"><?= csrf_field() ?><input type="hidden" name="id" value="<?= Values::uuid() ?>">
    <div class="row g-3"><div class="col-md-6"><label for="action-lot" class="form-label">Affected lot</label><select name="lot_id" id="action-lot" class="form-select" data-searchable data-lookup="lots" required><option value="">Select lot</option><?php foreach($lots as $lot): ?><option value="<?= esc($lot['id'],'attr') ?>" <?= ($selectedLot['id']??'')===$lot['id']?'selected':'' ?>><?= esc($lot['code'].' · '.$lot['material']) ?></option><?php endforeach ?></select></div>
      <div class="col-md-6"><label for="action-title" class="form-label">Action title</label><input id="action-title" class="form-control" name="title" maxlength="180" required></div>
      <div class="col-md-6"><label for="action-owner" class="form-label">Assigned person</label><select id="action-owner" class="form-select" name="assigned_to" data-searchable required><option value="">Select responsible person</option><?php foreach($people as $person): ?><option value="<?= esc($person['id'],'attr') ?>"><?= esc($person['username']) ?></option><?php endforeach ?></select></div>
      <div class="col-md-3"><label for="action-due" class="form-label">Due date</label><input id="action-due" class="form-control" type="date" name="due_on" required></div>
      <div class="col-md-3"><label for="action-inspection" class="form-label">Related inspection</label><select id="action-inspection" name="inspection_id" class="form-select"><option value="">No related inspection</option><?php foreach($inspections as $inspection): ?><option value="<?= esc($inspection['id'],'attr') ?>"><?= esc($inspection['created_at'].' · '.($inspection['passed']?'Passed':'Failed')) ?></option><?php endforeach ?></select></div>
      <div class="col-12"><label for="action-description" class="form-label">Deviation and required follow-up</label><textarea id="action-description" class="form-control" name="description" rows="3" maxlength="6000" required></textarea></div>
    </div><p class="small text-secondary mt-3">Opening an action holds the affected lot. The assigned person resolves it; another quality officer verifies the work.</p><button class="btn btn-primary">Create action</button>
  </form>
</details>
<?php endif ?>

<?php if($canSpecify): ?>
<section class="panel mb-4"><h2>Specification library</h2><p class="small text-secondary">Each revision retains its effective date and acceptance criteria. Select a revision to use it as the starting point for an update.</p>
<?php if(count($specifications)===500): ?><p class="small text-secondary">Showing the latest 500 specification revisions. Opening a lot always loads its current effective specification.</p><?php endif ?>
<div class="table-responsive"><table class="table align-middle" data-grid><thead><tr><th>Material / product</th><th>Document</th><th>Version</th><th>Effective</th><th>Action</th></tr></thead><tbody><?php foreach($specifications as $spec): ?><tr><td><?= esc($spec['material']) ?></td><td><?= esc($spec['document_number'].' · '.$spec['title']) ?><div class="small text-secondary">Document revision <?= esc($spec['document_revision']) ?></div></td><td><?= esc($spec['revision']) ?></td><td><?= esc($spec['effective_on']) ?></td><td><button class="btn btn-sm btn-outline-secondary" type="button" data-revise-spec="<?= esc($spec['id'],'attr') ?>">Create new revision</button></td></tr><?php endforeach ?></tbody></table></div>
</section>
<section class="panel" id="specification-editor">
  <h2>Specification builder</h2><p class="text-secondary">Describe the approved product or material, then add its measurable acceptance criteria.</p>
  <form method="post" action="<?= site_url('quality/specifications') ?>" id="specification-form"><?= csrf_field() ?><input type="hidden" name="expected_revision" id="spec-expected" value="0">
    <div class="row g-3"><div class="col-md-6"><label for="spec-material" class="form-label">Material / product</label><select id="spec-material" class="form-select" name="material_id" data-searchable required><option value="">Choose material</option><?php foreach($materials as $material): ?><option value="<?= esc($material['id'],'attr') ?>"><?= esc($material['code'].' · '.$material['name']) ?></option><?php endforeach ?></select></div>
      <div class="col-md-6"><label for="spec-title" class="form-label">Specification title</label><input id="spec-title" class="form-control" name="title" maxlength="180" required></div>
      <div class="col-md-4"><label for="spec-document" class="form-label">Document number</label><input id="spec-document" class="form-control" name="document_number" maxlength="40" placeholder="PI-001" required></div>
      <div class="col-md-4"><label for="spec-revision" class="form-label">Controlled revision</label><input id="spec-revision" class="form-control" name="document_revision" maxlength="30" required></div>
      <div class="col-md-4"><label for="spec-effective" class="form-label">Effective date</label><input id="spec-effective" class="form-control" name="effective_on" type="date" required></div>
      <div class="col-12"><label for="spec-description" class="form-label">Product description, packaging, storage and sampling instructions</label><textarea id="spec-description" class="form-control" name="description" rows="4" maxlength="12000" required></textarea><div class="form-text">Use the controlled plant document. Shelf life and manufacturing limits must be specified by authorized QA.</div></div>
    </div>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mt-4 mb-3"><h3 class="mb-0">Acceptance criteria</h3><button type="button" class="btn btn-outline-secondary btn-sm" id="add-quality-criterion">Add check</button></div>
    <div id="quality-criteria"></div>
    <div class="d-flex flex-wrap gap-3 mt-4 align-items-center"><button class="btn btn-primary">Publish specification</button><span class="small text-secondary">Publishing creates a new immutable version.</span></div>
  </form>
</section>
<script type="application/json" id="quality-specifications"><?= json_encode($specifications,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<script type="application/json" id="quality-specification-revisions"><?= json_encode($specificationRevisions,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php endif ?>
