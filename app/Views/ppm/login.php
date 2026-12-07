<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · PPMS</title>
    <?= view('ppm/components/theme') ?>
    <link rel="stylesheet" href="<?= base_url('assets/vendor/bootstrap.min.css') ?>">
    <link rel="stylesheet" href="<?= base_url('assets/ppm.css') ?>">
    <script src="<?= base_url('assets/ui.js') ?>" defer></script>
</head>
<body class="login-page">
<main class="login-layout">
    <section class="login-intro">
        <p class="login-headline">Connected production.<br>Confident decisions.</p>
        <p class="login-description">Keep production records, material lots, optional quality checks, and traceability together in one shared workspace.</p>
        <div class="login-feature"><?= view('ppm/components/icon', ['name' => 'production']) ?><span>Simple production capture</span></div>
        <div class="login-feature"><?= view('ppm/components/icon', ['name' => 'trace']) ?><span>Traceable from source material to finished lot</span></div>
        <div class="login-feature"><?= view('ppm/components/icon', ['name' => 'quality']) ?><span>Clear, accountable quality assurance</span></div>
    </section>
    <section class="login-card" aria-labelledby="login-title">
        <div class="login-card-brand">
            <div class="brand">
                <img class="login-logo" src="<?= base_url('assets/images/peanut-kisses.png') ?>" width="800" height="395" alt="Peanut Kisses">
                <span>PPMS</span>
            </div>
            <button class="icon-button theme-toggle" type="button" data-theme-toggle aria-label="Switch color theme">
                <span class="theme-sun"><?= view('ppm/components/icon', ['name' => 'sun']) ?></span>
                <span class="theme-moon"><?= view('ppm/components/icon', ['name' => 'moon']) ?></span>
            </button>
        </div>
        <h1 id="login-title">Welcome back</h1>
        <p class="text-secondary">Sign in to your production workspace.</p>
        <?php if (session('error')): ?>
            <div role="alert" class="alert alert-danger"><?= esc(session('error')) ?></div>
        <?php endif ?>
        <form action="<?= site_url('login') ?>" method="post">
            <?= csrf_field() ?>
            <label class="form-label" for="email">Email address</label>
            <input class="form-control mb-3" id="email" type="email" name="email" required autocomplete="username" placeholder="you@company.com">
            <label class="form-label" for="password">Password</label>
            <div class="password-field">
                <input class="form-control" id="password" type="password" name="password" required autocomplete="current-password">
                <button type="button" class="password-toggle" data-password-toggle="password" aria-label="Show password">Show</button>
            </div>
            <button type="submit" class="btn btn-primary w-100 mt-4">Sign in</button>
        </form>
        <p class="login-help">Need access? Contact your plant administrator.</p>
    </section>
</main>
<footer class="login-footer">PPMS · Production monitoring &amp; traceability</footer>
</body>
</html>
