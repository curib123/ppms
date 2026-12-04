'use strict';

// The sheet edits the builder's live schema. Its canvas is a preview of the record.
PPMS.paperDesigner = function ({root, spec, write, newField, openField}) {
    const el = id => document.getElementById(id);
    const {create} = PPMS;
    const tools = el('paper-author-tools');
    const sheetPicker = el('paper-author-sheet');
    const inspector = el('paper-author-inspector');
    const columnPicker = el('paper-column-select');
    const heading = el('paper-column-label');
    const left = el('paper-move-left');
    const right = el('paper-move-right');
    const remove = el('paper-remove-column');
    const revision = el('paper-revision');
    const metadataControls = {
        title: 'template-title', document_revision: 'template-revision', document_number: 'template-document',
        effective_on: 'template-effective', series_number: 'template-series',
    };
    let schema, selected = null, dragging = null, sheet = sheetPicker.value;
    const tokenOf = col => col.field + (col.choice ? '|' + col.choice : '');
    const pageOf = key => spec.pages.find(page => page.table === key);
    const columnsOf = key => schema.tables.find(table => table.key === key)?.columns ?? [];

    function columns(page) {
        const definitions = new Map(columnsOf(page.table).map(field => [field.key, field]));
        const available = new Map();
        for (const col of page.columns) {
            const field = definitions.get(col.field);
            const label = col.choice || field?.label === col.source_label ? col.caption : field?.label;
            available.set(tokenOf(col), {...col, label});
            definitions.delete(col.field);
        }
        for (const [key, field] of definitions) {
            if (key !== page.line_field && !field.formula) available.set(key, {field:key, width:54, label:field.label});
        }
        const ordered = new Map();
        for (const token of schema.paper_columns?.[page.table] ?? []) {
            if (available.has(token)) ordered.set(token, available.get(token));
        }
        for (const [token, col] of available) if (!ordered.has(token)) ordered.set(token, col);
        return [...ordered.values()];
    }

    function paintMetadata() {
        for (const [key, item] of Object.entries(spec.metadata)) {
            const value = el(metadataControls[key]).value;
            let printed = value || '–';
            if (key === 'title') printed = value.toUpperCase();
            if (key === 'effective_on' && value) {
                const [year, month, day] = value.split('-');
                printed = day + '-' + ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][Number(month)-1] + '-' + year.slice(-2);
            }
            root.querySelectorAll('[data-paper-metadata="' + key + '"]').forEach(slot => {
                slot.hidden = value === item.source;
                slot.textContent = printed;
            });
        }
    }

    function paintSheet(page) {
        const node = root.querySelector('[data-paper-page="' + CSS.escape(page.table) + '"]');
        const cols = columns(page);
        const width = cols.reduce((sum, col) => sum + col.width, 0);
        const drawing = node.querySelector('.paper-grid-drawing');
        const group = node.querySelector('.paper-grid colgroup');
        const row = node.querySelector('.paper-grid tr');
        drawing.replaceChildren();
        group.replaceChildren();
        row.replaceChildren();
        drawing.hidden = cols.length === page.columns.length && cols.every((col, index) =>
            tokenOf(col) === tokenOf(page.columns[index]) && col.label === page.columns[index].caption
        );
        for (const col of cols) {
            const percent = 100 * col.width / width + '%';
            const column = create('col');
            column.style.width = percent;
            group.append(column);
            const ink = create('div', null, 'paper-drawn-column');
            ink.style.width = percent;
            ink.append(create('span', col.label), create('i'));
            drawing.append(ink);
            const cell = create('td');
            const button = create('button', null, 'paper-edit-cell');
            button.type = 'button';
            button.draggable = true;
            button.dataset.paperColumn = tokenOf(col);
            button.dataset.paperEdit = col.field;
            button.setAttribute('aria-label', 'Select ' + page.label + ' ' + (col.label || col.field) + ' column');
            button.setAttribute('aria-pressed', String(sheet === page.table && selected === tokenOf(col)));
            button.title = col.label || col.field;
            cell.append(button);
            row.append(cell);
        }
        for (const slot of [...(page.header ?? []), ...(page.summary ?? [])]) {
            const label = [...schema.header, ...schema.summary].find(field => field.key === slot.field)?.label;
            const ink = node.querySelector('[data-paper-caption="' + CSS.escape(slot.field) + '"]');
            ink.hidden = !label || label === slot.source_label;
            ink.textContent = label ?? '';
        }
    }

    function selection() {
        const page = pageOf(sheet);
        const all = columns(page);
        if (!all.some(col => tokenOf(col) === selected)) selected = tokenOf(all[0]);
        const index = all.findIndex(col => tokenOf(col) === selected);
        const col = all[index];
        const field = columnsOf(sheet).find(item => item.key === col?.field);
        inspector.hidden = !field;
        columnPicker.replaceChildren(...all.map(column => {
            const option = create('option', column.label || column.field);
            option.value = tokenOf(column);
            return option;
        }));
        columnPicker.value = selected;
        heading.disabled = !field || Boolean(col.choice);
        heading.value = col?.choice ?? field?.label ?? '';
        remove.hidden = !col || page.columns.some(original => original.field === col.field);
        left.disabled = index <= 0;
        right.disabled = index < 0 || index === all.length - 1;
        root.querySelectorAll('[data-paper-column]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.closest('[data-paper-page]').dataset.paperPage === sheet
                && button.dataset.paperColumn === selected));
        });
        return {index, field, all};
    }

    function move(to) {
        const {index, all} = selection();
        if (index < 0 || to < 0 || to >= all.length || index === to) return;
        const order = all.map(tokenOf);
        order.splice(to, 0, order.splice(index, 1)[0]);
        (schema.paper_columns ??= {})[sheet] = order;
        const fields = columnsOf(sheet);
        const byKey = new Map(fields.map(field => [field.key, field]));
        const keys = new Set([pageOf(sheet).line_field, ...order.map(token => token.split('|')[0]), ...byKey.keys()]);
        fields.splice(0, fields.length, ...Array.from(keys, key => byKey.get(key)));
        write();
        paintSheet(pageOf(sheet));
        selection();
    }

    function selectSheet(value, scroll = false) {
        if (value !== sheet) selected = null;
        sheet = value;
        sheetPicker.value = value;
        root.querySelectorAll('[data-paper-page]').forEach(page => {
            page.classList.toggle('paper-sheet-inactive', page.dataset.paperPage !== value);
        });
        if (scroll) root.scrollTop = 0;
        selection();
    }

    sheetPicker.addEventListener('change', () => selectSheet(sheetPicker.value, true));
    columnPicker.addEventListener('change', () => {
        selected = columnPicker.value;
        selection();
    });
    el('paper-add-column').addEventListener('click', () => {
        const field = newField('New column');
        columnsOf(sheet).push(field);
        selected = field.key;
        write();
        paintSheet(pageOf(sheet));
        selectSheet(sheet, true);
        heading.focus();
        heading.select();
    });
    left.addEventListener('click', () => move(selection().index - 1));
    right.addEventListener('click', () => move(selection().index + 1));
    heading.addEventListener('input', () => {
        const field = columnsOf(sheet).find(item => item.key === selected);
        if (!field) return;
        field.label = heading.value;
        write();
        paintSheet(pageOf(sheet));
        columnPicker.selectedOptions[0].textContent = field.label || field.key;
    });
    el('paper-field-settings').addEventListener('click', () => {
        const {field} = selection();
        if (field) openField(field.key, 'fields');
    });
    remove.addEventListener('click', () => {
        const {field} = selection();
        if (!field || pageOf(sheet).columns.some(col => col.field === field.key)) return;
        const fields = columnsOf(sheet);
        fields.splice(fields.indexOf(field), 1);
        if (schema.paper_columns?.[sheet]) schema.paper_columns[sheet] = schema.paper_columns[sheet].filter(token => token !== selected);
        selected = null;
        write();
        paintSheet(pageOf(sheet));
        selection();
    });
    revision.addEventListener('input', () => {
        el(metadataControls.document_revision).value = revision.value;
        paintMetadata();
    });
    root.addEventListener('click', event => {
        const button = event.target.closest('[data-paper-edit]');
        if (!button) return;
        if (button.dataset.paperColumn) {
            sheet = button.closest('[data-paper-page]').dataset.paperPage;
            selected = button.dataset.paperColumn;
            selectSheet(sheet);
        } else {
            openField(button.dataset.paperEdit, button.dataset.paperSection);
        }
    });
    root.addEventListener('dragstart', event => {
        const button = event.target.closest('[data-paper-column]');
        if (!button) return;
        sheet = button.closest('[data-paper-page]').dataset.paperPage;
        selected = button.dataset.paperColumn;
        dragging = sheet;
        event.dataTransfer.setData('text/plain', selected);
        event.dataTransfer.effectAllowed = 'move';
        selectSheet(sheet);
    });
    root.addEventListener('dragover', event => {
        const button = event.target.closest('[data-paper-column]');
        if (button && dragging && button.closest('[data-paper-page]').dataset.paperPage === dragging) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
        }
    });
    root.addEventListener('drop', event => {
        const button = event.target.closest('[data-paper-column]');
        if (!button || !dragging || button.closest('[data-paper-page]').dataset.paperPage !== dragging) return;
        event.preventDefault();
        move(columns(pageOf(sheet)).findIndex(col => tokenOf(col) === button.dataset.paperColumn));
        dragging = null;
    });
    root.addEventListener('dragend', () => { dragging = null; });

    return {
        render(next) {
            schema = next;
            tools.hidden = false;
            revision.value = el(metadataControls.document_revision).value;
            paintMetadata();
            spec.pages.forEach(paintSheet);
            selectSheet(sheet);
        },
        hide() { tools.hidden = inspector.hidden = true; },
    };
};
