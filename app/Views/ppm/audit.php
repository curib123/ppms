<div class="page-heading"><div><div class="eyebrow">Accountability</div><h1>Audit history</h1><p>Production, review and configuration actions.</p></div></div>
<section class="panel"><div class="table-responsive"><table class="table table-sm" id="audit-grid"><thead><tr><th>ID</th><th>Actor ID</th><th>Action</th><th>Target</th><th>Recorded UTC</th><th>Details</th></tr></thead><tbody></tbody></table></div></section>

<dialog class="ppm-dialog ppm-dialog-wide" id="audit-detail-dialog" aria-labelledby="audit-detail-title">
    <?= view('ppm/components/dialog_header', ['heading' => 'audit-detail-title', 'title' => 'Audit entry']) ?>
    <div class="ppm-dialog-body">
        <dl class="detail-list" id="audit-detail-metadata"></dl>
        <h3 class="h6" id="audit-payload-title">Recorded details</h3>
        <pre class="audit-payload mb-0" id="audit-detail-payload" aria-labelledby="audit-payload-title" tabindex="0"></pre>
    </div>
</dialog>
