<div class="trace-wizard" id="trace-wizard" data-root="<?= esc($root, 'attr') ?>">
    <div class="page-heading">
        <div>
            <h1>Traceability</h1>
            <p>Find a lot and follow its materials through production.</p>
        </div>
    </div>

    <nav aria-label="Trace progress">
        <ol class="trace-steps">
            <?php foreach (['Find a lot', 'Choose direction', 'Review trace'] as $index => $label): ?>
                <?php $number = $index + 1; ?>
                <li>
                    <button type="button" data-trace-step="<?= $number ?>" <?= $number === 1 ? 'aria-current="step"' : 'disabled' ?>>
                        <span class="trace-step-number" aria-hidden="true"><?= $number ?></span>
                        <span><?= esc($label) ?></span>
                    </button>
                </li>
            <?php endforeach ?>
        </ol>
    </nav>
    <noscript><p class="alert alert-warning">Turn on JavaScript to look up and trace lots.</p></noscript>

    <section class="panel trace-panel" data-trace-panel="1" aria-labelledby="trace-find-title">
        <h2 id="trace-find-title" tabindex="-1">Find a lot</h2>
        <p class="trace-intro">Enter a production lot code, supplier code, or lot ID.</p>
        <form id="trace-search-form" class="trace-search">
            <label class="visually-hidden" for="trace-code">Lot or supplier code</label>
            <input id="trace-code" class="form-control" type="search" required maxlength="160" autocomplete="off"
                placeholder="Enter an exact code">
            <button class="btn btn-primary" id="trace-search-button"><?= view('ppm/components/icon', ['name' => 'search']) ?> Find lot</button>
        </form>
        <p id="trace-search-status" class="trace-feedback" role="status" hidden></p>
        <div id="trace-results" class="trace-matches"></div>

        <details id="trace-browse" class="trace-disclosure">
            <summary>Browse lots</summary>
            <div class="table-responsive">
                <table id="lots-grid" class="table align-middle">
                    <thead><tr><th>Lot</th><th>Material</th><th>Source record</th><th>Remaining</th><th>Availability</th><th>Expires</th><th>Actions</th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
        </details>
    </section>

    <section class="panel trace-panel" data-trace-panel="2" aria-labelledby="trace-direction-title" hidden>
        <div id="trace-starting-lot"></div>
        <h2 id="trace-direction-title" tabindex="-1">What do you want to find?</h2>
        <form id="trace-direction-form">
            <fieldset class="trace-direction">
                <legend class="visually-hidden">Trace direction</legend>
                <label class="trace-direction-choice">
                    <input class="form-check-input" type="radio" name="direction" value="backward" checked>
                    <span class="trace-direction-icon" aria-hidden="true">←</span>
                    <span><strong>Where did it come from?</strong><small>Find the source lots used to make this lot.</small></span>
                </label>
                <label class="trace-direction-choice">
                    <input class="form-check-input" type="radio" name="direction" value="forward">
                    <span class="trace-direction-icon" aria-hidden="true">→</span>
                    <span><strong>Where did it go?</strong><small>Find the lots that used this material.</small></span>
                </label>
            </fieldset>
            <div class="trace-actions">
                <button class="btn btn-outline-secondary" type="button" data-trace-back="1">Change lot</button>
                <button class="btn btn-primary" id="trace-start" type="submit">Start trace</button>
            </div>
        </form>
    </section>

    <section class="panel trace-panel" data-trace-panel="3" aria-labelledby="trace-result-title" hidden>
        <div class="trace-result-header">
            <div>
                <h2 id="trace-result-title" tabindex="-1">Review trace</h2>
                <p id="trace-count" class="trace-intro" hidden></p>
            </div>
            <button class="btn btn-outline-secondary" type="button" data-trace-back="2">Change direction</button>
        </div>
        <p id="trace-status" class="trace-feedback" role="status"></p>
        <div id="trace-result-content" hidden>
            <div id="trace-list" class="trace-path" aria-label="Lots in this trace"></div>
            <div class="trace-actions">
                <button class="btn btn-outline-primary" type="button" id="trace-more" hidden>Load more lots</button>
            </div>
            <details id="trace-connections" class="trace-disclosure" hidden>
                <summary>Connections and production records</summary>
                <ul id="trace-edges" class="trace-edges"></ul>
            </details>
            <details id="trace-map" class="trace-disclosure" hidden>
                <summary>View network map</summary>
                <div id="trace-graph" role="img" aria-label="Network map of source lots and outputs"></div>
            </details>
        </div>
        <button class="btn btn-outline-primary" type="button" id="trace-retry" hidden>Restart trace</button>
    </section>
    <dialog class="ppm-dialog" id="trace-lot-dialog" aria-labelledby="trace-lot-dialog-title">
        <?= view('ppm/components/dialog_header', ['heading' => 'trace-lot-dialog-title', 'title' => 'Lot details']) ?>
        <div id="trace-detail" class="ppm-dialog-body trace-lot-detail"></div>
    </dialog>
</div>
