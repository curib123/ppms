<header class="ppm-dialog-header">
    <h2 id="<?= esc($heading, 'attr') ?>" tabindex="-1"><?= esc($title) ?></h2>
    <form method="dialog">
        <button class="icon-button" type="submit" aria-label="Close dialog">
            <?= view('ppm/components/icon', ['name' => 'close']) ?>
        </button>
    </form>
</header>
