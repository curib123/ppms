<?php
$analytics = $analytics ?? ['days'=>[],'departments'=>[],'recent'=>[]];
$metricCards = [
    ['submitted','Official records','production','Successfully submitted'],
    ['drafts','Draft records','forms','Saved work in progress'],
];
if (isset($metrics['lots'])) $metricCards[] = ['lots','Material lots','inventory','Lots made by submitted records'];
?>
<div class="page-heading"><div><div class="eyebrow">Your workspace at a glance</div><h1>Production dashboard</h1><p>Monitor production, follow material movement, and keep work moving.</p></div><div class="page-actions"><span class="date-chip"><?= view('ppm/components/icon',['name'=>'calendar']) ?><?= esc((new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('M j, Y')) ?></span><a class="btn btn-primary" href="<?= site_url('production') ?>"><?= view('ppm/components/icon',['name'=>'plus']) ?>Production records</a></div></div>
<div class="metrics-grid">
<?php foreach ($metricCards as [$key,$label,$icon,$caption]): ?><section class="panel metric"><div class="metric-top"><span><?= esc($label) ?></span><span class="metric-icon"><?= view('ppm/components/icon',['name'=>$icon]) ?></span></div><strong><?= number_format((int)($metrics[$key]??0)) ?></strong><p><?= esc($caption) ?></p></section><?php endforeach ?>
</div>
<div class="dashboard-charts">
    <section class="panel chart-panel">
        <div class="panel-heading">
            <div><h2>Production activity</h2><p>Official records by production date</p></div>
            <span class="subtle-label">Last 14 days</span>
        </div>
        <div class="chart-frame">
            <canvas id="production-chart" role="img" aria-label="Official production records over the last fourteen days"></canvas>
        </div>
        <div class="chart-empty" data-chart-empty="production-chart" hidden>No official records in this period. Submitted records will appear here.</div>
        <details class="chart-data">
            <summary>View chart data</summary>
            <dl class="row row-cols-2 row-cols-md-4 g-3 mt-2 mb-0 small">
                <?php foreach ($analytics['days'] as $day): ?>
                    <div class="col">
                        <dt class="text-secondary fw-normal"><?= esc($day['date']) ?></dt>
                        <dd class="mb-0"><?= esc($day['records']) ?> official <?= (int) $day['records'] === 1 ? 'record' : 'records' ?></dd>
                    </div>
                <?php endforeach ?>
            </dl>
        </details>
    </section>
</div>
<div class="dashboard-lower">
    <section class="panel"><div class="panel-heading"><div><h2>Recent production</h2><p>Latest official records in your workspace</p></div><a class="text-action" href="<?= site_url('production') ?>">View records</a></div>
    <?php if (empty($analytics['recent'])): ?><div class="empty-state"><?= view('ppm/components/icon',['name'=>'production']) ?><h3>Your production history starts here</h3><p>Choose a published template to create your first production record.</p><a class="btn btn-outline-secondary" href="<?= site_url('production') ?>">Open production</a></div>
    <?php else: ?><div class="table-responsive"><table class="table recent-table"><thead><tr><th>Document / process</th><th>Date</th><th>Status</th><th><span class="visually-hidden">Action</span></th></tr></thead><tbody><?php foreach ($analytics['recent'] as $record): ?><tr><td><strong><?= esc($record['document_number']) ?></strong><span class="cell-secondary"><?= esc($record['title']) ?></span></td><td><?= esc($record['production_date']) ?></td><td><span class="status-badge status-<?= esc($record['status'],'attr') ?>"><?= esc(ucfirst($record['status'])) ?></span></td><td><a class="btn btn-sm btn-outline-secondary" href="<?= site_url('production/record/'.$record['id']) ?>">Open</a></td></tr><?php endforeach ?></tbody></table></div><?php endif ?>
    </section>
    <section class="panel"><div class="panel-heading"><div><h2>Production by department</h2><p>Official records in the last 14 days</p></div></div><div class="chart-frame chart-frame-departments"><canvas id="department-chart" role="img" aria-label="Production records by department"></canvas></div><div class="chart-empty" data-chart-empty="department-chart" hidden>Department activity will appear after records are submitted.</div><?php if ($user->can(\Config\AuthGroups::REPORTS)): ?><a class="text-action" href="<?= site_url('reports') ?>">Open production reports</a><?php endif ?></section>
</div>
<script type="application/json" id="dashboard-data"><?= json_encode($analytics,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
