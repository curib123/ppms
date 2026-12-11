(() => {
    'use strict';

    const wizard = document.querySelector('[data-review-wizard]');
    const form = wizard?.querySelector('[data-review-workflow-form]');
    if (!form) return;

    const panels = [...wizard.querySelectorAll('[data-review-panel]')];
    const navigation = [...wizard.querySelectorAll('nav [data-review-step]')];
    const rows = form.querySelector('[data-workflow-rows]');
    const add = form.querySelector('[data-workflow-add]');
    const next = form.querySelector('[data-review-next]');
    const template = form.querySelector('[data-workflow-template]');
    const summary = form.querySelector('[data-workflow-summary]');
    const hasReviewers = add.dataset.reviewersAvailable === '1';
    let current = Number(wizard.dataset.currentStep);

    function assignments() {
        return [...rows.children].map(row => ({
            row,
            action: row.querySelector('[data-workflow-action]'),
            reviewer: row.querySelector('[data-workflow-reviewer]'),
        }));
    }

    function show(step, focus = true) {
        current = step;
        for (const panel of panels) panel.hidden = Number(panel.dataset.reviewPanel) !== step;
        for (const button of navigation) {
            const target = Number(button.dataset.reviewStep);
            button.disabled = target === 3 && step !== 3;
            if (target === step) button.setAttribute('aria-current', 'step');
            else button.removeAttribute('aria-current');
        }
        if (focus) panels[step - 1].querySelector('h2').focus();
    }

    function filterReviewers(action, reviewer) {
        for (const option of reviewer.options) {
            if (!option.value) continue;
            option.disabled = !option.dataset.actions.split(' ').includes(action.value);
            option.hidden = option.disabled;
        }
        if (reviewer.selectedOptions[0]?.disabled) reviewer.value = '';
    }

    function refreshFields() {
        const entries = assignments();
        entries.forEach(({ row, action, reviewer }, index) => {
            row.querySelector('[data-step-label]').textContent = `Step ${index + 1}`;
            action.name = `steps[${index}][action]`;
            reviewer.name = `steps[${index}][reviewer_id]`;
            row.querySelector('[data-workflow-row-action="up"]').disabled = index === 0;
            row.querySelector('[data-workflow-row-action="down"]').disabled = index === entries.length - 1;
            filterReviewers(action, reviewer);
        });
        add.disabled = !hasReviewers || entries.length >= Number(wizard.dataset.maxSteps);
    }

    function confirm() {
        if (!form.reportValidity()) return;
        const entries = assignments();
        summary.replaceChildren(...entries.map(({ action, reviewer }) => {
            const item = document.createElement('li');
            item.textContent = `${action.selectedOptions[0].textContent} · ${reviewer.selectedOptions[0].textContent}`;
            return item;
        }));
        summary.hidden = entries.length === 0;
        form.querySelector('[data-workflow-empty]').hidden = entries.length !== 0;
        show(3);
    }

    wizard.addEventListener('click', event => {
        const button = event.target.closest('[data-review-step]');
        if (button) show(Number(button.dataset.reviewStep));
    });
    wizard.querySelector('[data-review-form-picker]').addEventListener('submit', event => {
        if (event.target.elements.form.value === form.dataset.formVersion) {
            event.preventDefault();
            show(2);
        }
    });
    rows.addEventListener('change', refreshFields);
    rows.addEventListener('click', event => {
        const button = event.target.closest('[data-workflow-row-action]');
        if (!button) return;
        const row = button.closest('[data-workflow-row]');
        switch (button.dataset.workflowRowAction) {
        case 'up':
            rows.insertBefore(row, row.previousElementSibling);
            break;
        case 'down':
            rows.insertBefore(row.nextElementSibling, row);
            break;
        case 'remove':
            const nearby = row.nextElementSibling || row.previousElementSibling;
            row.remove();
            refreshFields();
            (nearby?.querySelector('[data-workflow-action]') ?? add).focus();
            return;
        }
        refreshFields();
        (button.disabled ? row.querySelector('[data-workflow-action]') : button).focus();
    });
    add.addEventListener('click', () => {
        rows.append(template.content.cloneNode(true));
        refreshFields();
        rows.lastElementChild.querySelector('[data-workflow-action]').focus();
    });
    next.addEventListener('click', confirm);
    form.addEventListener('submit', event => {
        if (current === 3) return;
        event.preventDefault();
        confirm();
    });

    refreshFields();
    show(current, false);
    next.disabled = false;
})();
