<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$errors = 0;
foreach (['app','tools','tests'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'php') continue;
        passthru(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f->getPathname()), $status);
        $errors += $status !== 0 ? 1 : 0;
    }
}
exit($errors ? 1 : 0);
