'use strict';

(() => {
    const form = document.getElementById('record-amendment-form');
    if (!form) return;
    const scope = form.elements.namedItem('scope');
    const row = form.elements.namedItem('row_index');
    const field = form.elements.namedItem('key');
    const rowTables = JSON.parse(form.dataset.rowTables);
    const updateFields = () => {
        const isRow = scope.value === 'row';
        row.disabled = !isRow;
        row.required = isRow;
        row.closest('[data-amendment-row]').hidden = !isRow;
        const table = rowTables[Number(row.value) - 1];
        for (const group of field.querySelectorAll('optgroup')) {
            const available = group.dataset.scope === scope.value && (!isRow || group.dataset.table === table);
            group.hidden = !available;
            group.disabled = !available;
            for (const option of group.querySelectorAll('option')) option.disabled = !available;
        }
        if (!field.selectedOptions[0] || field.selectedOptions[0].disabled) {
            const first = Array.from(field.options).findIndex(option => !option.disabled);
            field.selectedIndex = first;
        }
        field.setCustomValidity(field.selectedIndex === -1 ? 'Choose a section and row with an editable field.' : '');
    };
    scope.addEventListener('change', updateFields);
    row.addEventListener('input', updateFields);
    updateFields();
})();
