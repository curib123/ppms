<div class="page-heading"><div><div class="eyebrow">Distribution</div><h1>Dispatch & recalls</h1><p>Record actual shipments and identify customers affected by a suspect material lot.</p></div></div>
<?php if($user->can('ppm.dispatch')): ?>
<section class="panel mb-4"><h2>Post a shipment</h2><p class="text-secondary">Add the released product lots in this shipment. Quantities are checked together before the shipment is posted.</p>
<form method="post" action="<?= site_url('distribution/dispatch') ?>" id="dispatch-form">
<?= csrf_field() ?><input type="hidden" name="operation_id" value="<?= \App\Modules\Core\Values::uuid() ?>">
<div class="row g-3 mb-4">
<div class="col-md-4"><label for="dispatch-customer" class="form-label">Customer</label><select id="dispatch-customer" class="form-select" data-lookup="customers" name="customer_id" required><option value="">Choose customer</option></select></div>
<div class="col-md-4"><label for="dispatch-reference" class="form-label">Shipment reference</label><input id="dispatch-reference" class="form-control" name="reference" maxlength="160" required></div>
<div class="col-md-4"><label for="dispatch-date" class="form-label">Dispatch date</label><input id="dispatch-date" class="form-control" type="date" name="shipped_on" value="<?= (new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d') ?>" required></div>
</div>
<div id="dispatch-items"></div>
<template id="dispatch-item-template"><div class="row g-3 align-items-end border rounded p-3 mb-3 dispatch-item">
<div class="col-md-5"><label class="form-label">Product lot<select class="form-select" data-lookup="lots" data-usable="1" data-field="lot_id" required><option value="">Search lot code or material</option></select></label></div>
<div class="col-md-3"><label class="form-label">Storage location<select class="form-select" data-lookup="storage_locations" data-field="location_id" required><option value="1">Main storage</option></select></label></div>
<div class="col-md-2"><label class="form-label">Quantity<input class="form-control" inputmode="decimal" data-field="quantity" required placeholder="0.000000"></label></div>
<div class="col-md-2"><button type="button" class="btn btn-outline-secondary w-100" data-remove-item>Remove</button></div>
</div></template>
<div class="d-flex flex-wrap gap-2"><button class="btn btn-outline-secondary" id="dispatch-add-item" type="button">Add product lot</button><button class="btn btn-primary">Post shipment</button></div>
</form></section><?php endif ?>
<?php if($user->can('ppm.recall')): ?><section class="panel mb-3"><h2>Create recall investigation</h2><p class="small text-secondary">Creates an immutable snapshot of affected stock and shipments. It does not automatically change QA release status. Use the quality controls to apply holds separately.</p><form method="post" action="<?= site_url('distribution/recall') ?>"><?= csrf_field() ?><input type="hidden" name="operation_id" value="<?= \App\Modules\Core\Values::uuid() ?>"><div class="row g-2"><div class="col-md-5"><label class="form-label">Source lot</label><select required class="form-select" name="lot_id" data-lookup="lots"><option value="">Search lot code or material</option></select></div><div class="col-md-7"><label class="form-label">Investigation reason</label><input required name="reason" class="form-control"></div></div><button class="btn btn-outline-primary mt-3">Create recall snapshot</button></form></section>
<section class="panel mb-3"><h2>Recall cases</h2><div class="table-responsive"><table class="table table-sm simple-grid"><thead><tr><th>Root lot</th><th>Reason</th><th>Date UTC</th><th>Investigation</th></tr></thead><tbody><?php foreach($cases as $r): ?><tr><td><?= esc($r['code']) ?></td><td><?= esc($r['reason']) ?></td><td><?= esc($r['created_at']) ?></td><td><a href="<?= site_url('distribution/recall/'.$r['id']) ?>">Open snapshot</a></td></tr><?php endforeach ?></tbody></table></div></section><?php endif ?>
<section class="panel"><h2>Recent shipments</h2><div class="table-responsive"><table class="table table-sm simple-grid"><thead><tr><th>Reference</th><th>Customer</th><th>Dispatch date</th></tr></thead><tbody><?php foreach($shipments as $s): ?><tr><td><?= esc($s['reference']) ?></td><td><?= esc($s['customer']) ?></td><td><?= esc($s['shipped_on']) ?></td></tr><?php endforeach ?></tbody></table></div></section>
