<?php
declare(strict_types=1);
// The installed CI4 release supplies its matching standard scaffold, without
// overwriting PPMS-owned files. Do not deploy without running Composer.
$root = dirname(__DIR__);
$source = $root . '/vendor/codeigniter4/framework';
function copyMissing(string $from, string $to): void {
    if (is_dir($from)) {
        if (!is_dir($to) && !mkdir($to, 0775, true) && !is_dir($to)) {
            throw new RuntimeException("Cannot create $to");
        }
        foreach (scandir($from) as $item) {
            if ($item !== '.' && $item !== '..') copyMissing("$from/$item", "$to/$item");
        }
    } elseif (!is_file($to)) {
        if (!is_dir(dirname($to))) mkdir(dirname($to), 0775, true);
        if (!copy($from, $to)) throw new RuntimeException("Cannot copy $from");
    }
}
foreach (['app/Config','app/Views/errors','app/Common.php','app/.htaccess',
    'app/Controllers/BaseController.php','public/index.php','public/.htaccess',
    'spark','writable'] as $path) {
    if (!file_exists("$source/$path")) throw new RuntimeException("CI4 scaffold missing: $path");
    copyMissing("$source/$path", "$root/$path");
}
echo "CI4 application scaffold ready.\n";
