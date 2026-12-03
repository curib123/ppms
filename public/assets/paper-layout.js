'use strict';

document.addEventListener('DOMContentLoaded', () => {
    const pages = document.querySelector('[data-paper-document] .paper-pages');
    const form = pages?.closest('form');
    if (!form) return;

    const date = form.elements.namedItem('production_date');
    const datePickers = [...pages.querySelectorAll('[data-paper-date]')];
    const checkButtons = [...pages.querySelectorAll('[data-paper-choice]')];
    const entryCells = [...pages.querySelectorAll('.paper-capture')];
    const choiceField = button => button.closest('tr').querySelector('[data-field="' + CSS.escape(button.dataset.paperChoice) + '"]');

    function showDate() {
        const [year = '', month = '', day = ''] = date.value.split('-');
        for (const picker of datePickers) {
            picker.value = date.value;
            const parts = picker.closest('.paper-date');
            parts.querySelector('[data-paper-day]').textContent = day;
            parts.querySelector('[data-paper-month]').textContent = month;
            parts.querySelector('[data-paper-year]').textContent = year.slice(-2);
        }
    }

    function showChoices(row = pages) {
        for (const button of row.querySelectorAll('[data-paper-choice]')) {
            button.setAttribute('aria-pressed', String(choiceField(button).value === button.dataset.paperValue));
        }
    }

    function showEmpty(cell) {
        const input = cell.querySelector('input[type="time"]');
        if (input) cell.toggleAttribute('data-paper-empty', !input.value);
    }

    for (const picker of datePickers) {
        picker.addEventListener('click', () => {
            try { picker.showPicker?.(); } catch { /* The browser still handles native date editing. */ }
        });
        for (const event of ['input', 'change']) picker.addEventListener(event, () => {
            date.value = picker.value;
            showDate();
        });
    }

    for (const button of checkButtons) {
        button.addEventListener('click', () => {
            const field = choiceField(button);
            if (field.disabled) return;
            field.value = field.value === button.dataset.paperValue ? '' : button.dataset.paperValue;
            showChoices(button.closest('tr'));
            field.dispatchEvent(new Event('change', {bubbles: true}));
        });
    }

    pages.addEventListener('input', event => {
        const cell = event.target.closest('.paper-capture');
        if (cell) showEmpty(cell);
    });

    function refresh() {
        showDate();
        showChoices();
        entryCells.forEach(showEmpty);
    }

    form.addEventListener('paper-fields-restored', refresh);
    window.addEventListener('beforeprint', () => {
        refresh();
        for (const cell of entryCells) {
            const input = cell.querySelector('[data-field]');
            const text = cell.querySelector('.paper-print-value');
            if (!input || !text) continue;
            const value = input instanceof HTMLSelectElement ? input.selectedOptions[0]?.textContent : input.value;
            text.textContent = input.disabled || !input.value ? '' : value;
        }
    });
    refresh();
});
