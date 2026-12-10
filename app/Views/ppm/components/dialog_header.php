<header class="ppm-dialog-header">
    <h2 id="<?= esc($heading, 'attr') ?>" tabindex="-1"><?= esc($title) ?></h2>
    <button class="icon-button" type="button" data-dialog-close aria-label="Close dialog">
        <?= view('ppm/components/icon', ['name' => 'close']) ?>
    </button>
</header>
