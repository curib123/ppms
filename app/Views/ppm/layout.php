<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>PPMS · <?= esc(ucfirst($page)) ?></title>
<link rel="stylesheet" href="<?= base_url('assets/vendor/bootstrap.min.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/vendor/dataTables.bootstrap5.min.css') ?>">
<link rel="stylesheet" href="<?= base_url('assets/ppm.css') ?>">
<script src="<?= base_url('assets/vendor/jquery.min.js') ?>" defer></script>
<script src="<?= base_url('assets/vendor/bootstrap.bundle.min.js') ?>" defer></script>
<script src="<?= base_url('assets/vendor/dataTables.min.js') ?>" defer></script>
<script src="<?= base_url('assets/vendor/dataTables.bootstrap5.min.js') ?>" defer></script>
<script src="<?= base_url('assets/vendor/cytoscape.min.js') ?>" defer></script>
<script src="<?= base_url('assets/ppm.js') ?>" defer></script>
</head><body data-site="<?= esc(rtrim(site_url('/'),'/'),'attr') ?>">
<a class="visually-hidden-focusable" href="#main">Skip navigation</a>
<header class="topbar"><a href="<?= site_url('/') ?>" class="brand">PPMS <small>Production monitoring</small></a>
<button class="btn btn-outline-light btn-sm d-md-none" id="menu-toggle" type="button" aria-label="Toggle navigation">Menu</button>
<div class="ms-auto d-flex align-items-center gap-3"><span class="small"><?= esc($user->username??'Personnel') ?></span><form action="<?= site_url('logout') ?>" method="post"><?= csrf_field() ?><button class="btn btn-sm btn-outline-light">Sign out</button></form></div></header>
<div class="app-shell"><nav class="sidebar" id="sidebar" aria-label="Workspace">
<div class="nav-label">Workspace</div>
<?php foreach([''=>'Dashboard','production'=>'Production','traceability'=>'Traceability','inventory'=>'Inventory & quality','reports'=>'Reports'] as $path=>$label): ?>
<a class="nav-item <?= (($page==='dashboard'&&$path==='')||($path==='production'&&in_array($page,['production','record']))||$page===$path)?'active':'' ?>" href="<?= site_url($path) ?>"><?= esc($label) ?></a>
<?php endforeach ?>
<?php if($user->can('ppm.inventory')): ?><a class="nav-item <?= $page==='stock'?'active':'' ?>" href="<?= site_url('stock') ?>">Stock operations</a><?php endif ?>
<?php if($user->can('ppm.dispatch')||$user->can('ppm.recall')): ?><a class="nav-item <?= in_array($page,['distribution','recall'])?'active':'' ?>" href="<?= site_url('distribution') ?>">Dispatch & recalls</a><?php endif ?>
<?php if($user->can('ppm.audit')): ?><a class="nav-item <?= $page==='audit'?'active':'' ?>" href="<?= site_url('audit') ?>">Audit history</a><?php endif ?>
<?php if($user->can('ppm.configure')): ?><div class="nav-label mt-4">Administration</div><a class="nav-item <?= $page==='configuration'?'active':'' ?>" href="<?= site_url('configuration') ?>">Forms & configuration</a><?php endif ?>
</nav>
<main id="main" class="workspace">
<?php if(session('error')): ?><div role="alert" class="alert alert-danger"><?= esc(session('error')) ?></div><?php endif ?>
<?php if(session('success')): ?><div role="status" class="alert alert-success"><?= esc(session('success')) ?></div><?php endif ?>
<?= view('ppm/'.$page,get_defined_vars()) ?>
</main></div><footer>PPMS · Web and centralized REST API · Implementation preview</footer>
</body></html>
