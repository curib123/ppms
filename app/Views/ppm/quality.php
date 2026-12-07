<?php
/** Quality assurance: three tabs over production lots. Nothing here is required for a record to be official. */
$counts = $counts ?? [];
$labels = ['specifications' => 'Specifications', 'inspections' => 'Inspections', 'actions' => 'Corrective actions'];
$badge = static fn (?int $n): string => $n ? '<span class="tab-count">' . number_format($n) . '</span>' : '';
?>
<div class="page-heading">
  <div>
    <div class="eyebrow">Quality assurance</div>
    <h1>Quality assurance</h1>
    <p>Inspection is optional: production records are official as soon as they are submitted. Holds and rejections placed here are always enforced when material is used.</p>
  </div>
  <div class="page-actions">
    <?php if ($canSpecify): ?><button type="button" class="btn btn-primary" data-tab-action="specifications" data-open-specification <?= $tab === 'specifications' ? '' : 'hidden' ?>><?= view('ppm/components/icon', ['name' => 'plus']) ?>New specification</button><?php endif ?>
    <?php if ($canQa): ?>
      <button type="button" class="btn btn-primary" data-tab-action="inspections" data-open-inspection <?= $tab === 'inspections' ? '' : 'hidden' ?>><?= view('ppm/components/icon', ['name' => 'plus']) ?>Record inspection</button>
      <button type="button" class="btn btn-primary" data-tab-action="actions" data-open-action <?= $tab === 'actions' ? '' : 'hidden' ?>><?= view('ppm/components/icon', ['name' => 'plus']) ?>New corrective action</button>
    <?php endif ?>
  </div>
</div>

<?php if ($canQa): ?>
<div class="qa-summary" aria-label="Quality overview">
  <button type="button" class="qa-stat" data-quick="inspections|availability=held"><strong><?= number_format((int) ($counts['lots_held'] ?? 0)) ?></strong><span>Lots on hold</span></button>
  <button type="button" class="qa-stat" data-quick="inspections|availability=rejected"><strong><?= number_format((int) ($counts['lots_rejected'] ?? 0)) ?></strong><span>Rejected lots</span></button>
  <button type="button" class="qa-stat" data-quick="inspections|inspection_status=not_inspected"><strong><?= number_format((int) ($counts['lots_not_inspected'] ?? 0)) ?></strong><span>Not inspected</span></button>
  <button type="button" class="qa-stat" data-quick="actions|overdue=1"><strong><?= number_format((int) ($counts['actions_open'] ?? 0)) ?></strong><span>Open actions<?= !empty($counts['actions_overdue']) ? ' · ' . (int) $counts['actions_overdue'] . ' overdue' : '' ?></span></button>
</div>
<?php endif ?>

<div class="page-tabs" role="tablist" aria-label="Quality assurance sections">
  <?php foreach ($tabs as $name): ?>
    <button type="button" class="page-tab" role="tab" id="tab-<?= $name ?>" data-tab="<?= $name ?>" aria-controls="panel-<?= $name ?>" aria-selected="<?= $tab === $name ? 'true' : 'false' ?>" tabindex="<?= $tab === $name ? '0' : '-1' ?>"><?= esc($labels[$name]) ?><?= $name === 'actions' ? $badge((int) ($counts['actions_open'] ?? 0)) : '' ?></button>
  <?php endforeach ?>
</div>

<?php if (in_array('specifications', $tabs, true)): ?>
<section class="panel" id="panel-specifications" role="tabpanel" aria-labelledby="tab-specifications" <?= $tab === 'specifications' ? '' : 'hidden' ?>>
  <div class="panel-heading"><div><h2>Specifications</h2><p>Approved inspection criteria, limits and units for each material or product. Each revision is kept; a new revision never changes earlier inspections.</p></div></div>
  <div class="table-responsive"><table id="specifications-grid" class="table align-middle" data-grid-source="<?= site_url('quality/specifications/grid') ?>">
    <thead><tr><th>Material / product</th><th>Document</th><th>Version</th><th>Title</th><th>Effective</th><th>Checks</th><th>Status</th><th>Actions</th></tr></thead><tbody></tbody></table></div>
</section>
<?php endif ?>

<?php if (in_array('inspections', $tabs, true)): ?>
<section class="panel" id="panel-inspections" role="tabpanel" aria-labelledby="tab-inspections" <?= $tab === 'inspections' ? '' : 'hidden' ?>>
  <div class="panel-heading"><div><h2>Inspections</h2><p>Lots made by submitted production records. A lot that has not been inspected is shown as not inspected; it is never treated as passed, and it stays available for production.</p></div></div>
  <div class="table-responsive"><table id="inspections-grid" class="table align-middle" data-grid-source="<?= site_url('quality/inspections/grid') ?>">
    <thead><tr><th>Lot</th><th>Material</th><th>Source record</th><th>Remaining</th><th>Availability</th><th>Inspection</th><th>Actions</th></tr></thead><tbody></tbody></table></div>
</section>
<?php endif ?>

<section class="panel" id="panel-actions" role="tabpanel" aria-labelledby="tab-actions" <?= $tab === 'actions' ? '' : 'hidden' ?>>
  <div class="panel-heading"><div><h2><?= $canQa ? 'Corrective actions' : 'My corrective actions' ?></h2><p>Follow-up work linked to a production record, a lot or an inspection. The responsible person resolves it and another quality officer verifies it.</p></div></div>
  <div class="table-responsive"><table id="actions-grid" class="table align-middle" data-grid-source="<?= site_url('quality/actions/grid') ?>" data-me="<?= (int) $user->id ?>">
    <thead><tr><th>Action</th><th>Linked to</th><th>Responsible</th><th>Target date</th><th>Status</th><th>Updated</th><th>Actions</th></tr></thead><tbody></tbody></table></div>
</section>

<?php if ($canSpecify || $canQa): ?>
<!-- Specification: view -->
<div class="modal fade" id="specification-view" tabindex="-1" aria-labelledby="specification-view-title" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title fs-5" id="specification-view-title">Specification</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" data-body><p class="text-secondary">Loading…</p></div>
  <div class="modal-footer"><?php if ($canSpecify): ?><button type="button" class="btn btn-outline-primary" data-revise-from-view hidden>New revision from this version</button><?php endif ?><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
</div></div></div>
<?php endif ?>

<?php if ($canSpecify): ?>
<!-- Specification: publish a version -->
<div class="modal fade" id="specification-modal" tabindex="-1" aria-labelledby="specification-title" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
  <form method="post" action="<?= site_url('quality/specifications') ?>" id="specification-form"><?= csrf_field() ?><input type="hidden" name="expected_revision" id="spec-expected" value="0" disabled>
    <div class="modal-header"><h2 class="modal-title fs-5" id="specification-title">New specification</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <div class="row g-3">
        <div class="col-md-6"><label for="spec-material" class="form-label">Material / product</label><select id="spec-material" class="form-select" name="material_id" data-lookup="materials" data-placeholder="Search material or product…" required></select><div class="form-text" id="spec-material-hint" aria-live="polite"></div></div>
        <div class="col-md-6"><label for="spec-title" class="form-label">Specification title</label><input id="spec-title" class="form-control" name="title" maxlength="180" required></div>
        <div class="col-md-4"><label for="spec-document" class="form-label">Document number</label><input id="spec-document" class="form-control" name="document_number" maxlength="40" placeholder="PI-001" required></div>
        <div class="col-md-4"><label for="spec-revision" class="form-label">Controlled revision</label><input id="spec-revision" class="form-control" name="document_revision" maxlength="30" required></div>
        <div class="col-md-4"><label for="spec-effective" class="form-label">Effective date</label><input id="spec-effective" class="form-control" name="effective_on" type="date" required></div>
        <div class="col-12"><label for="spec-description" class="form-label">Description, sampling and storage instructions</label><textarea id="spec-description" class="form-control" name="description" rows="3" maxlength="12000" required></textarea><div class="form-text">Use the controlled plant document. Limits and shelf life must come from authorized QA.</div></div>
      </div>
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mt-4 mb-3"><h3 class="mb-0 fs-6">Acceptance criteria</h3><button type="button" class="btn btn-outline-secondary btn-sm" id="add-quality-criterion">Add check</button></div>
      <div id="quality-criteria"></div>
    </div>
    <div class="modal-footer"><span class="small text-secondary me-auto">Publishing creates a new immutable version. Earlier versions and inspections are kept.</span><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Publish specification</button></div>
  </form>
</div></div></div>
<?php endif ?>

<?php if ($canQa): ?>
<!-- Inspection: record -->
<div class="modal fade" id="inspection-modal" tabindex="-1" aria-labelledby="inspection-title" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
  <form method="post" action="<?= site_url('quality/inspections') ?>" id="inspection-form"><?= csrf_field() ?><input type="hidden" name="operation_id" value=""><input type="hidden" name="specification_id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5" id="inspection-title">Record inspection</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <div class="row g-3">
        <div class="col-12" id="inspection-lot-picker"><label for="inspection-lot" class="form-label">Lot to inspect</label><select id="inspection-lot" class="form-select" name="lot_id" data-lookup="lots" data-placeholder="Search lot code or material…" required></select></div>
      </div>
      <div id="inspection-lot-info" class="lot-info" hidden aria-live="polite"></div>
      <div id="inspection-details" hidden>
        <div id="inspection-spec" class="alert alert-info mt-3"></div>
        <fieldset id="inspection-fields" class="border-0 p-0 m-0">
          <div id="inspection-measurements" class="row g-3"></div>
          <div class="row g-3 mt-1">
            <div class="col-12"><fieldset><legend class="form-label">Result</legend>
              <div class="result-choices" role="radiogroup" aria-label="Inspection result">
                <label class="form-check form-check-inline"><input class="form-check-input" type="radio" name="result" value="passed" required><span class="form-check-label">Passed</span></label>
                <label class="form-check form-check-inline"><input class="form-check-input" type="radio" name="result" value="failed"><span class="form-check-label">Failed</span></label>
                <label class="form-check form-check-inline"><input class="form-check-input" type="radio" name="result" value="pending"><span class="form-check-label">Pending (awaiting results)</span></label>
              </div><div class="form-text" id="inspection-result-hint">A pending inspection never blocks the use of a lot.</div></fieldset></div>
            <div class="col-md-6"><label for="inspection-findings" class="form-label">Findings</label><textarea id="inspection-findings" class="form-control" name="findings" rows="3" maxlength="4000" placeholder="What was observed"></textarea></div>
            <div class="col-md-6"><label for="inspection-notes" class="form-label">Remarks / sampling reference</label><textarea id="inspection-notes" class="form-control" name="notes" rows="3" maxlength="2000"></textarea></div>
            <div class="col-md-6"><label for="inspection-disposition" class="form-label">Lot status after this inspection</label><select id="inspection-disposition" class="form-select" name="disposition" data-search="off"></select><div class="form-text" id="inspection-disposition-hint"></div></div>
            <div class="col-md-6 d-flex align-items-end"><label class="form-check mb-2" id="inspection-cascade-wrap" hidden><input class="form-check-input" type="checkbox" name="cascade" value="1"><span class="form-check-label">Also hold every lot made from this lot</span></label></div>
          </div>
        </fieldset>
        <h3 class="fs-6 mt-4 mb-0">History of this lot</h3>
        <div id="inspection-history"></div>
      </div>
    </div>
    <div class="modal-footer"><span class="small text-secondary me-auto">An inspection never changes the production record. Only a hold, a rejection or a failed inspection stops a lot being used.</span><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="inspection-submit" disabled>Save inspection</button></div>
  </form>
</div></div></div>

<!-- Lot: hold, reject or release -->
<div class="modal fade" id="status-modal" tabindex="-1" aria-labelledby="status-title" aria-hidden="true"><div class="modal-dialog"><div class="modal-content">
  <form method="post" action="" id="status-form"><?= csrf_field() ?>
    <div class="modal-header"><h2 class="modal-title fs-5" id="status-title">Lot status</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <p class="mb-3" id="status-lot"></p>
      <label for="status-value" class="form-label">Decision</label><select id="status-value" name="status" class="form-select mb-3" data-search="off" required></select>
      <label for="status-reason" class="form-label">Reason</label><textarea id="status-reason" name="reason" class="form-control" rows="3" maxlength="2000" required></textarea>
      <label class="form-check mt-3" id="status-cascade-wrap" hidden><input class="form-check-input" type="checkbox" name="cascade" value="1"><span class="form-check-label">Also hold every lot made from this lot</span></label>
      <label class="form-check mt-3" id="status-acknowledge-wrap" hidden><input class="form-check-input" type="checkbox" name="acknowledge_failed" value="1"><span class="form-check-label">The latest inspection of this lot failed. I confirm the release.</span></label>
      <p class="form-text mt-3 mb-0" id="status-hint"></p>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save decision</button></div>
  </form>
</div></div></div>

<!-- Corrective action: create -->
<div class="modal fade" id="action-modal" tabindex="-1" aria-labelledby="action-title" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
  <form method="post" action="<?= site_url('quality/actions') ?>" id="action-form"><?= csrf_field() ?><input type="hidden" name="id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5" id="action-title">New corrective action</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <p class="text-secondary small">Link the action to at least one of a production record, a lot or an inspection.</p>
      <div class="row g-3">
        <div class="col-md-6"><label for="action-record" class="form-label">Production record</label><select id="action-record" class="form-select" name="record_id" data-lookup="records" data-placeholder="Search document or date…"></select></div>
        <div class="col-md-6"><label for="action-lot" class="form-label">Material lot</label><select id="action-lot" class="form-select" name="lot_id" data-lookup="lots" data-placeholder="Search lot code or material…"></select></div>
        <div class="col-md-12"><label for="action-inspection" class="form-label">Inspection</label><select id="action-inspection" class="form-select" name="inspection_id" data-search="off" disabled><option value="">Choose a lot first</option></select></div>
        <div class="col-md-8"><label for="action-name" class="form-label">Action title</label><input id="action-name" class="form-control" name="title" maxlength="180" required></div>
        <div class="col-md-4"><label for="action-due" class="form-label">Target date</label><input id="action-due" class="form-control" type="date" name="due_on" required></div>
        <div class="col-md-6"><label for="action-owner" class="form-label">Responsible person</label><select id="action-owner" class="form-select" name="assigned_to" data-searchable data-placeholder="Select responsible person" required><option value="">Select responsible person</option><?php foreach ($people as $person): ?><option value="<?= esc($person['id'], 'attr') ?>"><?= esc($person['username']) ?></option><?php endforeach ?></select></div>
        <div class="col-md-6 d-flex align-items-end"><label class="form-check mb-2" id="action-hold-wrap" hidden><input class="form-check-input" type="checkbox" name="hold_lot" value="1"><span class="form-check-label">Place the linked lot on hold</span></label></div>
        <div class="col-12"><label for="action-description" class="form-label">Deviation and required follow-up</label><textarea id="action-description" class="form-control" name="description" rows="3" maxlength="6000" required></textarea></div>
      </div>
    </div>
    <div class="modal-footer"><span class="small text-secondary me-auto">An action does not hold a lot by itself. Tick the box to hold it deliberately.</span><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Create action</button></div>
  </form>
</div></div></div>
<?php endif ?>

<!-- Corrective action: details and follow-up (also for people assigned to an action) -->
<div class="modal fade" id="action-view" tabindex="-1" aria-labelledby="action-view-title" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title fs-5" id="action-view-title">Corrective action</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" data-body><p class="text-secondary">Loading…</p></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<script type="application/json" id="quality-config"><?= json_encode([
    'tab' => $tab, 'canQa' => $canQa, 'canSpecify' => $canSpecify, 'me' => (int) $user->id, 'meName' => (string) $user->username, 'open' => $open,
    'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
