<?php
use App\Modules\Production\ReviewWorkflowService;

$currentStep = $form ? 2 : 1;
$previousInput = old('steps', null, false);
if ($form && (string) old('workflow_id', '', false) === (string) $workflowId && is_array($previousInput)) {
    $steps = array_slice($previousInput, 0, ReviewWorkflowService::MAX_STEPS);
}
$renderStep = static function (array $step = []) use ($reviewers): void {
    $action = is_string($step['action'] ?? null) ? $step['action'] : '';
    $reviewerId = is_scalar($step['reviewer_id'] ?? null) ? (string) $step['reviewer_id'] : '';
    ?>
    <fieldset class="border rounded p-3" data-workflow-row>
        <legend class="float-none w-auto px-1 fs-6 fw-semibold mb-0" data-step-label>Review step</legend>
        <div class="row g-2">
            <label class="col-sm-5">Action
                <select class="form-select mt-1" data-workflow-action data-search="off" required>
                    <option value="">Choose action</option>
                    <?php foreach (ReviewWorkflowService::ACTIONS as $key => $label): ?>
                    <option value="<?= esc($key, 'attr') ?>" <?= $key === $action ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <label class="col-sm-7">Assigned reviewer
                <select class="form-select mt-1" data-workflow-reviewer data-search="off" required>
                    <option value="">Choose reviewer</option>
                    <?php foreach ($reviewers as $reviewer): ?>
                    <option value="<?= (int) $reviewer['id'] ?>" data-actions="<?= esc(implode(' ', $reviewer['actions']), 'attr') ?>" <?= $reviewerId === (string) $reviewer['id'] ? 'selected' : '' ?>><?= esc($reviewer['name']) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-3">
            <button class="btn btn-sm btn-outline-secondary" type="button" data-workflow-row-action="up">Move up</button>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-workflow-row-action="down">Move down</button>
            <button class="btn btn-sm btn-outline-danger" type="button" data-workflow-row-action="remove">Remove</button>
        </div>
    </fieldset>
<?php }; ?>

<div class="trace-wizard" data-review-wizard data-current-step="<?= $currentStep ?>" data-max-steps="<?= ReviewWorkflowService::MAX_STEPS ?>">
    <div class="page-heading">
        <div><h1>Document review workflow</h1><p>Assign who reviews submitted records and in what order.</p></div>
    </div>
    <nav aria-label="Workflow setup progress">
        <ol class="trace-steps">
            <?php foreach ([1 => 'Choose form', 2 => 'Assign reviewers', 3 => 'Confirm workflow'] as $stepNumber => $label): ?>
            <li><button type="button" data-review-step="<?= $stepNumber ?>" <?= $stepNumber === $currentStep ? 'aria-current="step"' : '' ?> <?= $stepNumber > $currentStep ? 'disabled' : '' ?>>
                <span class="trace-step-number" aria-hidden="true"><?= $stepNumber ?></span><span><?= esc($label) ?></span>
            </button></li>
            <?php endforeach ?>
        </ol>
    </nav>
    <noscript><p class="alert alert-warning">Enable JavaScript to edit and save a review workflow.</p></noscript>

    <section class="panel trace-panel" data-review-panel="1" <?= $form ? 'hidden' : '' ?>>
        <h2 tabindex="-1">Choose the production form</h2>
        <p class="trace-intro">Only the latest published revision of each active form is available.</p>
        <?php if (!$forms): ?>
            <p class="mb-0">Publish a form before setting up its review workflow.</p>
        <?php else: ?>
            <form method="get" action="<?= site_url('reviews/workflow') ?>" data-review-form-picker>
                <label class="form-label" for="workflow-form">Form revision</label>
                <select id="workflow-form" class="form-select" name="form" required>
                    <option value="">Choose a published form</option>
                    <?php foreach ($forms as $item): ?>
                    <option value="<?= (int) $item['id'] ?>" <?= $form && $form['id'] === $item['id'] ? 'selected' : '' ?>><?= esc($item['document_number'] . ' · ' . $item['title'] . ' · ' . $item['department'] . ' · Rev ' . $item['revision']) ?></option>
                    <?php endforeach ?>
                </select>
                <button class="btn btn-primary mt-3">Continue to reviewers</button>
            </form>
        <?php endif ?>
    </section>

    <?php if ($form): ?>
    <form method="post" action="<?= site_url('reviews/workflow/' . $form['id']) ?>" data-review-workflow-form data-form-version="<?= (int) $form['id'] ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="workflow_id" value="<?= (int) $workflowId ?>">
        <section class="panel trace-panel" data-review-panel="2">
            <h2 tabindex="-1">Assign reviewers</h2>
            <p class="trace-intro"><?= esc($form['document_number'] . ' · ' . $form['title'] . ' · Rev ' . $form['revision']) ?></p>
            <?php if (!$reviewers): ?>
                <p class="alert alert-warning">No active accounts have review access to this form’s department. Review account permissions in People &amp; master data.</p>
            <?php endif ?>
            <div class="d-grid gap-3" data-workflow-rows>
                <?php foreach ($steps as $step) $renderStep(is_array($step) ? $step : []); ?>
            </div>
            <template data-workflow-template><?php $renderStep(); ?></template>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="button" class="btn btn-outline-secondary" data-workflow-add <?= !$reviewers ? 'disabled' : '' ?>>Add review step</button>
                <button type="button" class="btn btn-primary" data-review-next>Continue to confirmation</button>
            </div>
        </section>
        <section class="panel trace-panel" data-review-panel="3" hidden>
            <h2 tabindex="-1">Confirm workflow</h2>
            <p><?= esc($form['document_number'] . ' · ' . $form['title'] . ' · Rev ' . $form['revision']) ?></p>
            <ol data-workflow-summary></ol>
            <p data-workflow-empty hidden>No assigned workflow. This form uses its optional review setting.</p>
            <p class="text-secondary">This applies to records on this form revision whose review has yet to start. Reviews in progress keep their existing steps.</p>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-outline-secondary" data-review-step="2">Back to reviewers</button>
                <button type="submit" class="btn btn-primary">Save workflow</button>
            </div>
        </section>
    </form>
    <?php endif ?>
</div>
