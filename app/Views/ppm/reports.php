<div class="page-heading"><div><div class="eyebrow">Reporting</div><h1>Production reports</h1><p>Submitted records for the selected dates.</p></div><button class="btn btn-primary" type="button" data-dialog-open="report-export-dialog" aria-haspopup="dialog" aria-controls="report-export-dialog">Export</button></div>
<nav class="nav nav-underline mb-3" aria-label="Report sections"><a class="nav-link active" href="<?= site_url('reports') ?>" aria-current="page">Production reports</a><a class="nav-link" href="<?= site_url('reports/monthly') ?>">PR-003 monthly summaries</a><a class="nav-link" href="<?= site_url('reports/operations') ?>">Operational reports</a></nav>
<section class="panel mb-3"><form class="row g-2 align-items-end" method="get"><div class="col-sm-4"><label class="form-label" for="report-from">From</label><input type="date" id="report-from" name="from" value="<?= esc($from,'attr') ?>" class="form-control" required></div><div class="col-sm-4"><label class="form-label" for="report-to">To</label><input type="date" id="report-to" name="to" value="<?= esc($to,'attr') ?>" class="form-control" required></div><div class="col-sm-4"><button class="btn btn-primary">Filter</button></div></form></section>
<section class="panel"><h2>Submitted records (<?= count($rows)>10000?'10,000+':count($rows) ?>)</h2><?php if(count($rows)>10000): ?><p class="alert alert-warning">Narrow the report range before export.</p><?php endif ?><div class="table-responsive"><table class="table table-sm" id="report-grid"><thead><tr><th>Document</th><th>Process</th><th>Date</th><th>Revision</th><th>Record</th></tr></thead><tbody><?php foreach(array_slice($rows,0,10000) as $r): ?><tr><td><?= esc($r['document_number']) ?></td><td><?= esc($r['title']) ?></td><td><?= esc($r['production_date']) ?></td><td><?= esc($r['revision']) ?></td><td><a href="<?= site_url('production/record/'.$r['id']) ?>">View</a></td></tr><?php endforeach ?></tbody></table></div></section>

<dialog class="ppm-dialog" id="report-export-dialog" aria-labelledby="report-export-title">
    <?= view('ppm/components/dialog_header', ['heading' => 'report-export-title', 'title' => 'Export production report']) ?>
    <div class="ppm-dialog-body">
        <p class="report-export-context">Submitted records · <?= esc($from . ' to ' . $to) ?></p>
        <div class="export-options">
            <a class="btn btn-outline-primary" href="<?= site_url('reports/native').'?'.http_build_query(['from'=>$from,'to'=>$to,'format'=>'xlsx']) ?>">Export Excel</a>
            <a class="btn btn-outline-primary" href="<?= site_url('reports/native').'?'.http_build_query(['from'=>$from,'to'=>$to,'format'=>'pdf']) ?>">Export PDF</a>
            <a class="btn btn-outline-primary" href="<?= site_url('reports/export').'?'.http_build_query(['from'=>$from,'to'=>$to]) ?>">Export CSV</a>
        </div>
        <p class="small text-secondary mt-3 mb-0">Exports use the dates applied to this report.</p>
    </div>
</dialog>
