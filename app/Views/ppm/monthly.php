<?php
$c=$report['catalog'];$params=['key'=>$report['key'],'month'=>$report['month']];
$submittedMapping=old('mapping_json',null,false);
$recoveringMapping=is_string($submittedMapping)&&old('key',null,false)===$report['key'];
$mappingJson=$recoveringMapping?$submittedMapping:json_encode($report['mapping']?:array_fill_keys(array_keys($c['metrics']),[]),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
?>
<div class="page-heading"><div><div class="eyebrow">Reporting</div><h1>Monthly production summaries</h1><p>Controlled PR-003 summaries by month.</p></div><button class="btn btn-primary" type="button" data-dialog-open="report-export-dialog" aria-haspopup="dialog" aria-controls="report-export-dialog">Export</button></div>
<nav class="nav nav-underline mb-3" aria-label="Report sections"><a class="nav-link" href="<?= site_url('reports') ?>">Production reports</a><a class="nav-link active" href="<?= site_url('reports/monthly') ?>" aria-current="page">PR-003 monthly summaries</a><a class="nav-link" href="<?= site_url('reports/operations') ?>">Operational reports</a></nav>
<section class="panel mb-3"><form class="row g-2 align-items-end" method="get"><div class="col-md-5"><label class="form-label">Report</label><select class="form-select" name="key"><?php foreach($catalog as $k=>$def): ?><option value="<?= esc($k,'attr') ?>" <?= $k===$report['key']?'selected':'' ?>><?= esc($def['area'].' · '.$def['series']) ?></option><?php endforeach ?></select></div><div class="col-md-4"><label class="form-label">Month</label><input class="form-control" type="month" name="month" value="<?= esc($report['month'],'attr') ?>" required></div><div class="col-md-3"><button class="btn btn-primary">Generate summary</button></div></form></section>
<section class="panel mb-3"><h2><?= esc($c['title']) ?></h2><p class="small">PR-003 · Revision <?= esc($c['revision']) ?> · <?= esc($c['series']) ?> · Effectivity: 01-Apr-2021 · <?= esc($c['source']) ?></p>
<p class="small text-secondary">Mapping version: <?= esc((string)($report['version']??'Unconfigured draft')) ?>. Blank cells mean missing observations or unverified mappings, not zero. Distinct and text metrics have no automatic monthly sum.</p>
<?php if($report['unmapped']): ?><p class="alert alert-warning">Unmapped columns: <?= esc(implode(', ',array_map(static fn($key)=>$c['metrics'][$key][0],$report['unmapped']))) ?>. Confirm definitions before using this report for controlled reporting.</p><?php endif ?>
<div class="table-responsive"><table class="table table-sm table-bordered"><thead><tr><th>Date</th><?php foreach($c['metrics'] as [$label,$unit]): ?><th><?= esc($label) ?><?php if($unit!==''): ?><div class="small"><?= esc($unit) ?></div><?php endif ?></th><?php endforeach ?></tr></thead><tbody><?php foreach(array_merge($report['days'],[$report['totals']]) as $row): ?><tr><?php foreach($row as $v): ?><td><?= esc((string)($v??'')) ?></td><?php endforeach ?></tr><?php endforeach ?></tbody></table></div></section>
<?php if($user->can('ppm.configure')): ?>
<section class="panel" id="report-mapping-builder">
<div class="section-heading"><div><h2>Report builder</h2><p class="text-secondary">Choose the source fields for each report column. Published mappings preserve the exact form revision and calculation.</p></div></div>
<form method="post" action="<?= site_url('reports/monthly/publish') ?>" id="report-builder-form">
<?= csrf_field() ?><input type="hidden" name="key" value="<?= esc($report['key'],'attr') ?>"><input type="hidden" name="month" value="<?= esc($report['month'],'attr') ?>">
<div id="report-rules"></div>
<details class="mt-3"><summary>Advanced mapping definition</summary><label for="report-mapping-json" class="form-label mt-2">Mapping JSON</label><textarea id="report-mapping-json" name="mapping_json" rows="8" class="form-control code-editor"><?= esc($mappingJson) ?></textarea><button type="button" class="btn btn-outline-secondary btn-sm mt-2" id="report-reload">Load definition</button></details>
<div role="alert" id="report-builder-error" class="alert alert-danger mt-3 d-none"></div>
<p class="small text-secondary mt-3">Use a conversion factor only when its units have been verified. An unconfigured column stays blank.</p>
<button class="btn btn-primary" id="report-publish">Publish report mapping</button>
</form>
<script type="application/json" id="report-builder-data"><?= json_encode(['metrics'=>$c['metrics'],'templates'=>array_values(array_filter($templates,static fn($t)=>in_array($t['status'],['published','archived'],true)))],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
</section>
<?php endif ?>

<dialog class="ppm-dialog" id="report-export-dialog" aria-labelledby="report-export-title">
    <?= view('ppm/components/dialog_header', ['heading' => 'report-export-title', 'title' => 'Export monthly summary']) ?>
    <div class="ppm-dialog-body">
        <p class="report-export-context"><?= esc($c['title']) ?><br><span class="small text-secondary"><?= esc($report['month']) ?> · PR-003 revision <?= esc($c['revision']) ?></span></p>
        <div class="export-options">
            <a class="btn btn-outline-primary" href="<?= site_url('reports/monthly/export').'?'.http_build_query($params+['format'=>'xlsx']) ?>">Export Excel</a>
            <a class="btn btn-outline-primary" href="<?= site_url('reports/monthly/export').'?'.http_build_query($params+['format'=>'pdf']) ?>">Export PDF</a>
        </div>
        <p class="small text-secondary mt-3 mb-0">Exports use the selected summary and month. Unmapped values remain blank.</p>
    </div>
</dialog>
