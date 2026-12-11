<?php
use App\Modules\Core\Access;
use Config\AuthGroups;

$navigation = [
    ['path'=>'', 'label'=>'Dashboard', 'icon'=>'dashboard', 'pages'=>['dashboard']],
    ['path'=>'production', 'label'=>'Production', 'icon'=>'production', 'pages'=>['production','record']],
];
if (Access::allowsInScope($user, false, AuthGroups::TRACEABILITY)) {
    $navigation[] = ['path'=>'traceability', 'label'=>'Traceability', 'icon'=>'trace', 'pages'=>['traceability']];
}
if ($user->can(AuthGroups::REPORTS)) $navigation[] = ['path'=>'reports', 'label'=>'Reports', 'icon'=>'reports', 'pages'=>['reports','monthly','operational_reports']];
$oversight = [];
if ($user->can('ppm.review')) $oversight[] = ['path'=>'reviews','label'=>'Document reviews','icon'=>'check','pages'=>['reviews','review-workflow']];
elseif ($user->can(AuthGroups::MANAGE_REVIEW_WORKFLOWS)) $oversight[] = ['path'=>'reviews/workflow','label'=>'Document review workflow','icon'=>'check','pages'=>['review-workflow']];
if ($user->can(AuthGroups::SYNCHRONIZATION)) $oversight[] = ['path'=>'synchronization','label'=>'Synchronization','icon'=>'stock','pages'=>['synchronization']];
if ($user->can('ppm.audit')) $oversight[] = ['path'=>'audit','label'=>'Audit history','icon'=>'audit','pages'=>['audit']];
$administration = [];
if ($user->can('ppm.configure')) $administration[] = ['path'=>'configuration','label'=>'Forms & configuration','icon'=>'forms','pages'=>['configuration']];
if ($user->can('ppm.manage') || $user->can('ppm.configure')) $administration[] = ['path'=>'administration','label'=>'People & master data','icon'=>'people','pages'=>['administration']];
if ($user->can('ppm.manage') && $user->inGroup(AuthGroups::ADMIN_ROLE)) {
    $administration[] = ['path' => 'administration/roles', 'label' => 'Roles & permissions', 'icon' => 'check', 'pages' => ['roles']];
}
$currentLabel = ucfirst($page);
foreach (array_merge($navigation,$oversight,$administration) as $item) if (in_array($page,$item['pages'],true)) $currentLabel = $item['label'];
$username = (string)($user->username ?? 'Personnel');
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#b42332">
<title><?= esc($currentLabel) ?> · PPMS</title>
<?= view('ppm/components/theme') ?>
<script src="<?= base_url('assets/dialogs.js') ?>"></script>
<link rel="stylesheet" href="<?= base_url('assets/vendor/bootstrap.min.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/vendor/dataTables.bootstrap5.min.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/vendor/tom-select.bootstrap5.min.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/ppm.css') ?>">
<?php if (in_array($page, ['traceability', 'review-workflow'], true)): ?>
<link rel="stylesheet" href="<?= base_url('assets/traceability.css') ?>">
<?php endif ?>
<?php if ($page === 'configuration'): ?>
<link rel="stylesheet" href="<?= base_url('assets/form-setup.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/template-worksheet.css') ?>">
<?php endif ?>
<?php if ($page === 'record'): ?>
<link rel="stylesheet" href="<?= base_url('assets/record-worksheet.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/sheet.css') ?>">
<?php endif ?>
<?php foreach (['jquery.min.js','bootstrap.bundle.min.js','dataTables.min.js','dataTables.bootstrap5.min.js','tom-select.complete.min.js','chart.umd.js','cytoscape.min.js'] as $asset): ?>
<script src="<?= base_url('assets/vendor/'.$asset) ?>" defer></script>
<?php endforeach ?>
<?php
$scripts = array_unique(array_merge(['ppm.js','builder.js','document.js','report-builder.js',$page.'.js'], $pageScripts ?? []));
if (in_array($page, ['administration', 'roles'], true)) $scripts[] = 'editors.js';
if ($page === 'record') $scripts[] = 'record-actions.js';
foreach ($scripts as $script): if (preg_match('/^[a-zA-Z0-9_.-]+\.js$/D',$script) && is_file(FCPATH.'assets/'.$script)):
?><script src="<?= base_url('assets/'.$script) ?>" defer></script><?php endif; endforeach ?>
</head><body data-site="<?= esc(rtrim(site_url('/'),'/'),'attr') ?>" data-page="<?= esc($page,'attr') ?>">
<a class="skip-link" href="#main">Skip to content</a>
<header class="topbar">
    <a href="<?= site_url('/') ?>" class="brand" aria-label="PPMS dashboard"><span class="brand-mark">P</span><span>PPMS<small>Production workspace</small></span></a>
    <button class="icon-button mobile-menu" id="menu-toggle" type="button" aria-label="Toggle navigation" aria-controls="sidebar" aria-expanded="false" disabled><?= view('ppm/components/icon',['name'=>'menu']) ?></button>
    <div class="topbar-context"><span>Workspace</span><?= view('ppm/components/icon',['name'=>'chevron']) ?><strong><?= esc($currentLabel) ?></strong></div>
    <div class="topbar-actions">
        <div class="workspace-search"><label for="workspace-search" class="visually-hidden">Find a workspace</label><?= view('ppm/components/icon',['name'=>'search']) ?><input id="workspace-search" type="search" placeholder="Find a page…" autocomplete="off" aria-controls="workspace-results" aria-expanded="false" aria-keyshortcuts="Control+k Meta+k" disabled><kbd aria-hidden="true">Ctrl K</kbd><div id="workspace-results" class="workspace-results" hidden></div></div>
        <button type="button" class="icon-button theme-toggle" data-theme-toggle aria-label="Switch color theme"><span class="theme-sun"><?= view('ppm/components/icon',['name'=>'sun']) ?></span><span class="theme-moon"><?= view('ppm/components/icon',['name'=>'moon']) ?></span></button>
        <span class="user-avatar" title="<?= esc($username,'attr') ?>"><?= esc(mb_strtoupper(mb_substr($username,0,1))) ?></span>
    </div>
</header>
<div class="sidebar-backdrop" id="sidebar-backdrop" hidden></div>
<div class="app-shell"><nav class="sidebar" id="sidebar" aria-label="Workspace">
    <div class="sidebar-main">
    <?php foreach (['Workspace'=>$navigation,'Review & tools'=>$oversight,'Administration'=>$administration] as $group=>$items): if (!$items) continue; ?>
    <div class="nav-label"><?= esc($group) ?></div>
    <?php foreach ($items as $item): $active=in_array($page,$item['pages'],true); ?>
        <a class="nav-item <?= $active?'active':'' ?>" href="<?= site_url($item['path']) ?>" <?= $active?'aria-current="page"':'' ?>><?= view('ppm/components/icon',['name'=>$item['icon']]) ?><span><?= esc($item['label']) ?></span></a>
    <?php endforeach; endforeach ?>
    </div>
    <div class="sidebar-account"><span class="user-avatar"><?= esc(mb_strtoupper(mb_substr($username,0,1))) ?></span><div><strong><?= esc($username) ?></strong><span>Plant workspace</span></div><form action="<?= site_url('logout') ?>" method="post"><?= csrf_field() ?><button class="icon-button" title="Sign out" aria-label="Sign out"><?= view('ppm/components/icon',['name'=>'logout']) ?></button></form></div>
</nav>
<main id="main" class="workspace" tabindex="-1">
<script src="<?= base_url('assets/ui.js') ?>"></script>
<?php if ($error = $pageNotice['error'] ?? session('error')): ?>
    <div role="alert" class="alert alert-danger"><?= esc($error) ?></div>
<?php endif ?>
<?php if ($success = $pageNotice['success'] ?? session('success')): ?>
    <div role="status" class="alert alert-success"><?= esc($success) ?></div>
<?php endif ?>
<?= view('ppm/'.$page,get_defined_vars()) ?>
</main></div>
</body></html>
