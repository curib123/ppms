/* Quality assurance: specifications, optional inspections and corrective actions on one tabbed page.
   Every acceptance rule, hold rule and permission is enforced by the server; this file only presents them. */
(() => {
    'use strict';
    const configNode = document.getElementById('quality-config');
    if (!configNode || typeof PPMS === 'undefined') return;
    const config = JSON.parse(configNode.textContent || '{}');
    const deepLink = config.open || {};
    const { create, url } = PPMS;
    const $ = id => document.getElementById(id);
    const NONE = '—';

    const LABELS = {
        available: 'Available', held: 'On hold', rejected: 'Rejected', released: 'Available',
        not_inspected: 'Not inspected', pending: 'Pending', passed: 'Passed', failed: 'Failed',
        open: 'Open', in_progress: 'In progress', resolved: 'Resolved', verified: 'Verified',
        current: 'Current', scheduled: 'Scheduled', superseded: 'Superseded', overdue: 'Overdue'
    };
    // Lot states as stored: pending and released are both usable, so people see them as "Available".
    const qualityLabel = status => (status === 'held' ? 'On hold' : status === 'rejected' ? 'Rejected' : 'Available');
    const show = value => (value === null || value === undefined || value === '' ? NONE : String(value));
    const stamp = value => (value ? String(value).slice(0, 16) : NONE);
    const number = value => (value === null || value === undefined || value === '' ? NONE : String(value).replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1'));
    const quantity = (value, unit) => (value === null || value === undefined || value === '' ? NONE : number(value) + (unit ? ' ' + unit : ''));
    const badge = value => create('span', LABELS[value] || show(value).replaceAll('_', ' '), 'status-badge status-' + String(value || '').replace(/[^a-z0-9_-]/gi, ''));
    const button = (label, className, data = {}) => {
        const node = create('button', label, 'btn ' + className);
        node.type = 'button';
        Object.assign(node.dataset, data);
        return node;
    };
    const link = (label, path, className) => {
        const node = create('a', label, className);
        node.href = url(path);
        return node;
    };
    const uuid = () => {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        // randomUUID needs a secure context; plant tablets often use plain http on the local network.
        const bytes = window.crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = [...bytes].map(byte => byte.toString(16).padStart(2, '0'));
        return [hex.slice(0, 4), hex.slice(4, 6), hex.slice(6, 8), hex.slice(8, 10), hex.slice(10)].map(part => part.join('')).join('-');
    };
    const today = (offsetDays = 0) => {
        const date = new Date();
        date.setDate(date.getDate() + offsetDays);
        return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
    };
    async function getJson(path) {
        const response = await fetch(url(path), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        let body = null;
        try { body = await response.json(); } catch { /* not JSON */ }
        if (!response.ok) throw new Error(body?.message || 'The request could not be completed (' + response.status + ').');
        return body;
    }
    const modalFor = id => {
        const element = $(id);
        return element && typeof bootstrap !== 'undefined' ? bootstrap.Modal.getOrCreateInstance(element) : null;
    };
    const definitionList = (pairs, className = 'detail-list') => {
        const list = create('dl', null, className);
        pairs.filter(Boolean).forEach(([term, value]) => {
            const group = create('div');
            const description = create('dd');
            if (value instanceof Node) description.append(value); else description.textContent = show(value);
            group.append(create('dt', term), description);
            list.append(group);
        });
        return list;
    };
    const recordLink = (row, withDate = true) => {
        if (!row.record_id) return null;
        return link((row.document_number || 'Production record') + (withDate && row.production_date ? ' · ' + row.production_date : ''), 'production/record/' + encodeURIComponent(row.record_id));
    };
    const parseJson = value => {
        try { return JSON.parse(value || '[]'); } catch { return []; }
    };
    const setLookupValue = (select, option, silent = false) => {
        if (!select) return;
        if (select.tomselect) {
            select.tomselect.addOption(option);
            select.tomselect.setValue(option.value, silent);
            return;
        }
        if (![...select.options].some(item => item.value === option.value)) select.append(new Option(option.label, option.value));
        select.value = option.value;
        if (!silent) select.dispatchEvent(new Event('change', { bubbles: true }));
    };
    const clearLookup = select => {
        if (select?.tomselect) select.tomselect.clear(true); else if (select) select.value = '';
    };
    async function presetLookup(select, id) {
        try {
            const data = await getJson('lookups/' + encodeURIComponent(select.dataset.lookup) + '?id=' + encodeURIComponent(id));
            if (data.options?.[0]) setLookupValue(select, data.options[0]);
        } catch { /* the person can still choose it by hand */ }
    }
    const afterHidden = (id, work) => {
        const element = $(id);
        if (!element || !element.classList.contains('show')) { work(); return; }
        element.addEventListener('hidden.bs.modal', work, { once: true });
        modalFor(id).hide();
    };

    /* ------------------------------------------------------------------ grids */

    const safe = typeof DataTable !== 'undefined' ? DataTable.render.text() : undefined;
    const html = build => (value, type, row) => (type === 'display' ? build(value, row).outerHTML : value);
    const stacked = (primary, secondary) => {
        const box = create('div');
        box.append(create('strong', primary));
        if (secondary) box.append(create('span', secondary, 'cell-secondary'));
        return box;
    };
    const grids = {};
    const builders = {
        specifications() {
            return PPMS.table('#specifications-grid', {
                processing: true, serverSide: true, ajax: $('specifications-grid').dataset.gridSource, order: [[4, 'desc']],
                filters: [{ name: 'status', label: 'All statuses', choices: [{ value: 'current', label: 'Current' }, { value: 'scheduled', label: 'Scheduled' }, { value: 'superseded', label: 'Superseded' }] }],
                columns: [
                    { data: 'material', render: html((value, row) => stacked(value, [row.material_code, row.unit].filter(Boolean).join(' · '))) },
                    { data: 'document_number', render: html((value, row) => stacked(value, row.document_revision ? 'Revision ' + row.document_revision : '')) },
                    { data: 'revision', render: html(value => create('span', 'v' + value)) },
                    { data: 'title', render: safe },
                    { data: 'effective_on', render: html(value => create('span', show(value), 'text-nowrap')) },
                    { data: 'checks', render: safe },
                    { data: 'status', render: html(value => badge(value)) },
                    { data: 'id', orderable: false, searchable: false, render: html(id => {
                        const box = create('div', null, 'row-actions');
                        box.append(button('View', 'btn-outline-secondary', { act: 'view-spec', id }));
                        if (config.canSpecify) box.append(button('New revision', 'btn-outline-primary', { act: 'revise-spec', id }));
                        return box;
                    }) }
                ]
            });
        },
        inspections() {
            const filters = [
                { name: 'availability', label: 'All availability', choices: [{ value: 'available', label: 'Available' }, { value: 'held', label: 'On hold' }, { value: 'rejected', label: 'Rejected' }] },
                { name: 'inspection_status', label: 'All inspection results', choices: [{ value: 'not_inspected', label: 'Not inspected' }, { value: 'pending', label: 'Inspection pending' }, { value: 'passed', label: 'Passed' }, { value: 'failed', label: 'Failed' }] },
                { name: 'from', label: 'Produced from', type: 'date' },
                { name: 'to', label: 'Produced to', type: 'date' }
            ];
            return PPMS.table('#inspections-grid', {
                processing: true, serverSide: true, ajax: $('inspections-grid').dataset.gridSource, order: [[2, 'desc']], filters,
                baseParams: deepLink.record ? { record_id: deepLink.record } : {},
                columns: [
                    { data: 'code', render: html((value, row) => {
                        // The lot code opens its genealogy.
                        const box = create('div');
                        const code = link(value, 'traceability?root=' + encodeURIComponent(row.id), 'lot-link');
                        code.title = 'Show where this lot came from and where it went';
                        box.append(code);
                        if (row.expires_on) box.append(create('span', 'Expires ' + row.expires_on, 'cell-secondary text-nowrap'));
                        return box;
                    }) },
                    { data: 'material', render: html((value, row) => stacked(value, row.material_code)) },
                    { data: 'production_date', type: 'string', render: html((value, row) => {
                        // The record that made the lot, with the date it was produced.
                        const box = create('div');
                        box.append(recordLink(row, false) || create('span', NONE, 'text-secondary'));
                        if (value) box.append(create('span', value, 'cell-secondary text-nowrap'));
                        return box;
                    }) },
                    { data: 'quantity', render: html((value, row) => create('span', quantity(value, row.unit), 'text-nowrap')) },
                    { data: 'availability', render: html(value => badge(value)) },
                    { data: 'inspection_status', render: html((value, row) => {
                        // The latest result, with when and by whom it was recorded.
                        const box = create('div');
                        box.append(badge(value));
                        if (row.inspected_at) box.append(create('span', stamp(row.inspected_at) + (row.inspector ? ' · ' + row.inspector : ''), 'cell-secondary'));
                        return box;
                    }) },
                    { data: 'id', orderable: false, searchable: false, render: html((id, row) => {
                        const box = create('div', null, 'row-actions');
                        box.append(button('Inspect', 'btn-outline-primary', { act: 'inspect', id, label: row.code + ' · ' + row.material }));
                        const decision = row.availability === 'available' ? 'Hold / reject' : row.availability === 'held' ? 'Release / reject' : 'Release / hold';
                        box.append(button(decision, 'btn-outline-secondary', { act: 'decide', id, code: row.code, material: row.material, availability: row.availability, inspection: row.inspection_status }));
                        return box;
                    }) }
                ]
            });
        },
        actions() {
            return PPMS.table('#actions-grid', {
                processing: true, serverSide: true, ajax: $('actions-grid').dataset.gridSource, order: [[5, 'desc']],
                filters: [
                    { name: 'status', label: 'All statuses', choices: [{ value: 'open', label: 'Open' }, { value: 'in_progress', label: 'In progress' }, { value: 'resolved', label: 'Resolved' }, { value: 'verified', label: 'Verified' }] },
                    { name: 'assignee', label: 'Everyone', choices: [{ value: 'me', label: 'Assigned to me' }] },
                    { name: 'overdue', label: 'Any target date', choices: [{ value: '1', label: 'Overdue' }] }
                ],
                columns: [
                    { data: 'title', render: html(value => create('strong', value)) },
                    { data: 'lot_code', render: html((value, row) => {
                        const box = create('div');
                        if (value) box.append(create('div', 'Lot ' + value));
                        const record = recordLink(row, false);
                        if (record) {
                            const line = create('div');
                            line.append(record);
                            if (row.production_date) line.append(document.createTextNode(' '), create('span', '· ' + row.production_date, 'text-secondary text-nowrap'));
                            box.append(line);
                        }
                        if (!value && !record) box.append(create('span', row.inspection_id ? 'Inspection' : NONE, 'text-secondary'));
                        return box;
                    }) },
                    { data: 'assignee', render: html(value => create('span', show(value))) },
                    { data: 'due_on', render: html((value, row) => {
                        const box = create('div');
                        box.append(create('span', show(value), 'text-nowrap'));
                        if (Number(row.overdue) === 1) box.append(document.createTextNode(' '), badge('overdue'));
                        return box;
                    }) },
                    { data: 'status', render: html(value => badge(value)) },
                    { data: 'updated_at', render: html(value => create('span', stamp(value), 'text-nowrap')) },
                    { data: 'id', orderable: false, searchable: false, render: html(id => button('Open', 'btn-outline-secondary btn-sm', { act: 'open-action', id })) }
                ]
            });
        }
    };
    function ensureGrid(name) {
        if (grids[name]) { grids[name].columns?.adjust?.(); return grids[name]; }
        const node = $(name + '-grid');
        if (!node || !builders[name]) return null;
        if (typeof DataTable === 'undefined') {
            node.before(create('p', 'UI assets are missing. Run php tools/assets.php on the server.', 'alert alert-warning'));
            return null;
        }
        grids[name] = builders[name]();
        return grids[name];
    }
    if (deepLink.record && $('panel-inspections')) {
        const notice = create('div', null, 'alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2');
        notice.append(create('span', 'Showing only the lots made by one production record.'), link('Show all lots', 'quality?tab=inspections', 'btn btn-sm btn-outline-secondary'));
        $('panel-inspections').querySelector('.panel-heading').after(notice);
    }

    /* ------------------------------------------------------------------ tabs */

    const tabNames = [...document.querySelectorAll('[data-tab]')].map(tab => tab.dataset.tab);
    function activate(name, { focus = false, updateUrl = true } = {}) {
        if (!tabNames.includes(name)) return;
        document.querySelectorAll('[data-tab]').forEach(tab => {
            const selected = tab.dataset.tab === name;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
            if (selected && focus) tab.focus();
        });
        ['specifications', 'inspections', 'actions'].forEach(panel => { if ($('panel-' + panel)) $('panel-' + panel).hidden = panel !== name; });
        document.querySelectorAll('[data-tab-action]').forEach(action => { action.hidden = action.dataset.tabAction !== name; });
        ensureGrid(name);
        if (updateUrl) {
            const address = new URL(location.href);
            address.searchParams.set('tab', name);
            history.replaceState(null, '', address);
        }
    }
    document.querySelectorAll('[data-tab]').forEach(tab => {
        tab.addEventListener('click', () => activate(tab.dataset.tab));
        tab.addEventListener('keydown', event => {
            const index = tabNames.indexOf(tab.dataset.tab);
            const target = { ArrowRight: tabNames[(index + 1) % tabNames.length], ArrowLeft: tabNames[(index + tabNames.length - 1) % tabNames.length], Home: tabNames[0], End: tabNames.at(-1) }[event.key];
            if (target) { event.preventDefault(); activate(target, { focus: true }); }
        });
    });
    document.querySelectorAll('[data-quick]').forEach(chip => chip.addEventListener('click', () => {
        const [tab, pair] = chip.dataset.quick.split('|');
        const [name, value] = pair.split('=');
        activate(tab);
        grids[tab]?.ppmsFilter?.({ [name]: value });
    }));

    /* ------------------------------------------------------------------ inspections */

    const inspectionForm = $('inspection-form');
    let inspectionState = null;
    let lotRequest = 0;

    function limitText(criterion) {
        const unit = criterion.unit ? ' ' + criterion.unit : '';
        const min = criterion.min === null || criterion.min === undefined ? null : number(criterion.min);
        const max = criterion.max === null || criterion.max === undefined ? null : number(criterion.max);
        if (min !== null && max !== null) return 'Accepted: ' + min + ' to ' + max + unit;
        return min !== null ? 'Accepted: at least ' + min + unit : 'Accepted: at most ' + max + unit;
    }
    function judge(criterion, raw) {
        if (raw === '') return '';
        if (criterion.type === 'select') return criterion.options.includes(raw) ? 'Accepted value' : 'Not an accepted value: this check will fail';
        const value = Number(raw);
        if (Number.isNaN(value)) return '';
        const within = (criterion.min === null || criterion.min === undefined || value >= Number(criterion.min)) && (criterion.max === null || criterion.max === undefined || value <= Number(criterion.max));
        return within ? 'Within limits' : 'Outside limits: this check will fail';
    }
    function measurementField(criterion, index) {
        const column = create('div', null, 'col-md-6');
        const card = create('div', null, 'measurement-card');
        const id = 'measurement-' + index;
        const label = create('label', criterion.label + (criterion.unit ? ' (' + criterion.unit + ')' : ''), 'form-label');
        label.htmlFor = id;
        const limits = create('span', criterion.type === 'decimal' ? limitText(criterion) : 'Accepted: ' + criterion.options.join(', '), 'measurement-limits');
        const input = create('input', null, 'form-control');
        input.id = id;
        input.name = 'measurements[' + criterion.key + ']';
        input.dataset.measurement = '';
        if (criterion.type === 'decimal') {
            input.type = 'number'; input.step = '0.000001'; input.inputMode = 'decimal';
        } else {
            input.type = 'text'; input.maxLength = 120;
            const options = create('datalist');
            options.id = id + '-options';
            criterion.options.forEach(accepted => { const option = create('option'); option.value = accepted; options.append(option); });
            input.setAttribute('list', options.id);
            card.append(options);
        }
        const verdict = create('span', null, 'form-text');
        verdict.setAttribute('aria-live', 'polite');
        input.addEventListener('input', () => { verdict.textContent = judge(criterion, input.value.trim()); suggestResult(); });
        card.append(label, limits, input, verdict);
        column.append(card);
        return column;
    }
    function suggestResult() {
        if (!inspectionState?.specification || inspectionForm.elements.result.value) return;
        const inputs = [...document.querySelectorAll('#inspection-measurements [data-measurement]')];
        if (!inputs.length || inputs.some(input => input.value.trim() === '')) return;
        const verdicts = inputs.map((input, index) => judge(inspectionState.specification.criteria[index], input.value.trim()));
        const failed = verdicts.some(verdict => verdict.startsWith('Outside') || verdict.startsWith('Not an accepted'));
        const radio = inspectionForm.querySelector('input[name="result"][value="' + (failed ? 'failed' : 'passed') + '"]');
        if (radio) { radio.checked = true; radio.dispatchEvent(new Event('change', { bubbles: true })); }
    }
    function syncRequirements() {
        const result = inspectionForm.elements.result.value;
        // Results that are still pending need no measurements; a failure needs a description of what failed.
        document.querySelectorAll('#inspection-measurements [data-measurement]').forEach(input => { input.required = result !== '' && result !== 'pending'; });
        inspectionForm.elements.findings.required = result === 'failed';
        $('inspection-result-hint').textContent = result === 'failed'
            ? 'A failed inspection places the lot on hold until QA decides otherwise. Describe what failed.'
            : result === 'pending' ? 'A pending inspection never blocks the use of a lot.'
            : 'Passed results keep the lot available. Values outside the specification are recorded as failed.';
    }
    function dispositionChoices(result, availability) {
        const keep = ['keep', availability === 'held' ? 'Keep on hold' : availability === 'rejected' ? 'Keep rejected' : 'Keep available'];
        const hold = ['held', availability === 'held' ? 'Keep on hold' : 'Place on hold'];
        const reject = ['rejected', 'Reject the lot'];
        const release = ['released', 'Release for use'];
        if (result === 'failed') return availability === 'rejected' ? [['rejected', 'Keep rejected']] : [hold, reject];
        if (result === 'passed') return availability === 'available' ? [keep, hold, reject] : availability === 'held' ? [keep, release, reject] : [keep, release, hold];
        return availability === 'available' ? [keep, hold, reject] : availability === 'held' ? [keep, reject] : [keep, hold];
    }
    function updateDisposition() {
        if (!inspectionState) return;
        const select = $('inspection-disposition');
        const lot = inspectionState.lot;
        const result = inspectionForm.elements.result.value || 'passed';
        const previous = select.value;
        const choices = dispositionChoices(result, lot.availability);
        select.replaceChildren(...choices.map(([value, label]) => { const option = create('option', label); option.value = value; return option; }));
        select.value = choices.some(([value]) => value === previous) ? previous : choices[0][0];
        $('inspection-disposition-hint').textContent = result === 'failed' ? 'A failed inspection always holds or rejects the lot.' : result === 'pending' ? 'Hold the lot only if the plant requires it while results are awaited.' : lot.availability === 'available' ? 'Inspection alone does not change availability.' : 'Releasing needs verified corrective actions and an unexpired lot.';
        updateCascade();
    }
    function updateCascade() {
        const wrap = $('inspection-cascade-wrap');
        if (!inspectionState) { wrap.hidden = true; return; }
        const result = inspectionForm.elements.result.value || 'passed';
        const chosen = $('inspection-disposition').value;
        const current = inspectionState.lot.quality_status;
        const resulting = result === 'failed' ? (chosen === 'rejected' ? 'rejected' : 'held') : chosen === 'keep' ? current : chosen;
        const changes = (resulting === 'held' || resulting === 'rejected') && resulting !== current;
        wrap.hidden = !changes;
        if (!changes) wrap.querySelector('input').checked = false;
    }
    function applySpecification(on) {
        const spec = inspectionState?.specification;
        const container = $('inspection-measurements');
        inspectionForm.elements.specification_id.value = on && spec ? spec.id : '';
        container.replaceChildren();
        container.hidden = !(on && spec);
        if (on && spec) spec.criteria.forEach((criterion, index) => container.append(measurementField(criterion, index)));
        syncRequirements();
    }
    function renderLotFacts(data) {
        const { lot, quantities } = data;
        const info = $('inspection-lot-info');
        info.replaceChildren(definitionList([
            ['Lot', lot.code], ['Material', lot.material + (lot.material_code ? ' · ' + lot.material_code : '')],
            ['Source record', recordLink(lot) || 'Not made by a production record'],
            ['Produced', quantity(quantities.produced, lot.unit)], ['Consumed', quantity(quantities.consumed, lot.unit)], ['Remaining', quantity(quantities.remaining, lot.unit)],
            ['Expires', lot.expires_on], lot.supplier || lot.supplier_code ? ['Supplier', lot.supplier || lot.supplier_code] : null,
            ['Availability', badge(lot.availability)], ['Inspection', badge(lot.inspection_status)]
        ], 'lot-info'));
        info.hidden = false;
    }
    function renderInspectionSpec(data) {
        const box = $('inspection-spec');
        const fields = $('inspection-fields');
        box.replaceChildren();
        inspectionForm.elements.specification_id.value = '';
        $('inspection-measurements').replaceChildren();
        if (data.lot.retired) {
            box.className = 'alert alert-warning';
            box.textContent = 'This lot was retired. Its history is shown, but it can no longer be inspected.';
            fields.disabled = true;
            return;
        }
        fields.disabled = false;
        box.className = 'alert alert-info';
        const spec = data.specification;
        if (!spec) {
            box.textContent = 'No specification is effective for this material. Record the result and your findings; measurements are not required.';
            $('inspection-measurements').hidden = true;
            syncRequirements();
            return;
        }
        const title = create('div');
        title.append(create('strong', spec.document_number + ' · revision ' + spec.document_revision), document.createTextNode(' — ' + spec.title + ' (version ' + spec.revision + ', effective ' + spec.effective_on + ')'));
        const toggle = create('label', null, 'form-check mt-2 mb-0');
        const checkbox = create('input', null, 'form-check-input');
        checkbox.type = 'checkbox'; checkbox.checked = true; checkbox.id = 'inspection-use-spec';
        toggle.append(checkbox, create('span', 'Measure against this specification', 'form-check-label'));
        checkbox.addEventListener('change', () => applySpecification(checkbox.checked));
        box.append(title, toggle);
        applySpecification(true);
    }
    const historyBlock = (title, items, extra) => {
        const block = create('div');
        const heading = create('h4', title, 'fs-6 mt-3');
        if (extra) heading.append(document.createTextNode(' '), extra);
        block.append(heading);
        if (!items.length) { block.append(create('p', 'None recorded.', 'history-empty')); return block; }
        const list = create('ul', null, 'history-list');
        items.forEach(item => list.append(item));
        block.append(list);
        return block;
    };
    function inspectionEntry(entry) {
        const item = create('li');
        const head = create('div');
        head.append(badge(entry.result), document.createTextNode(' ' + (entry.inspector || 'Unknown inspector')));
        const basis = entry.document_number ? entry.document_number + ' revision ' + entry.document_revision : 'no specification';
        item.append(head, create('span', stamp(entry.created_at) + ' · ' + basis, 'when'));
        const results = parseJson(entry.results_json);
        if (results.length) item.append(create('span', results.map(result => result.label + ': ' + result.value + (result.passed ? '' : ' (outside limits)')).join(' · '), 'note'));
        if (entry.findings) item.append(create('span', 'Findings: ' + entry.findings, 'note'));
        if (entry.notes) item.append(create('span', 'Remarks: ' + entry.notes, 'note'));
        return item;
    }
    function holdEntry(entry) {
        const item = create('li');
        item.append(create('div', qualityLabel(entry.previous_status) + ' → ' + qualityLabel(entry.new_status) + ' · ' + (entry.actor || 'System')), create('span', stamp(entry.created_at), 'when'), create('span', entry.reason, 'note'));
        return item;
    }
    function actionEntry(entry) {
        const item = create('li');
        const head = create('div');
        head.append(link(entry.title, 'quality?tab=actions&action=' + encodeURIComponent(entry.id)), document.createTextNode(' '), badge(entry.status));
        item.append(head, create('span', 'Responsible: ' + show(entry.assignee) + ' · target ' + show(entry.due_on), 'when'));
        return item;
    }
    function renderInspectionHistory(data) {
        const raise = config.canQa ? link('Raise a corrective action', 'quality?new_action=1&lot=' + encodeURIComponent(data.lot.id), 'btn btn-sm btn-outline-secondary ms-2') : null;
        $('inspection-history').replaceChildren(
            historyBlock('Inspections', data.inspections.map(inspectionEntry)),
            historyBlock('Hold and release decisions', data.holds.map(holdEntry)),
            historyBlock('Corrective actions', data.actions.map(actionEntry), raise)
        );
    }
    async function loadInspectionLot(id) {
        const token = ++lotRequest;
        const info = $('inspection-lot-info');
        const details = $('inspection-details');
        const submit = $('inspection-submit');
        inspectionState = null;
        submit.disabled = true;
        details.hidden = true;
        if (!id) { info.hidden = true; return; }
        info.hidden = false;
        info.replaceChildren(create('p', 'Loading lot details…', 'text-secondary mb-0'));
        try {
            const data = await getJson('quality/lots/' + encodeURIComponent(id));
            if (token !== lotRequest) return;
            inspectionState = data;
            renderLotFacts(data);
            renderInspectionSpec(data);
            renderInspectionHistory(data);
            updateDisposition();
            details.hidden = false;
            submit.disabled = Boolean(data.lot.retired);
        } catch (error) {
            if (token !== lotRequest) return;
            info.replaceChildren(create('p', error.message, 'text-danger mb-0'));
        }
    }
    function resetInspection() {
        lotRequest++;
        inspectionState = null;
        inspectionForm.reset();
        clearLookup($('inspection-lot'));
        inspectionForm.elements.operation_id.value = uuid();
        inspectionForm.elements.specification_id.value = '';
        $('inspection-lot-info').hidden = true;
        $('inspection-details').hidden = true;
        $('inspection-submit').disabled = true;
        $('inspection-measurements').replaceChildren();
    }
    async function openInspection(lotId, label) {
        resetInspection();
        modalFor('inspection-modal')?.show();
        if (!lotId) return;
        if (label) setLookupValue($('inspection-lot'), { value: lotId, label }); else await presetLookup($('inspection-lot'), lotId);
    }
    if (inspectionForm) {
        $('inspection-lot').addEventListener('change', () => loadInspectionLot($('inspection-lot').value));
        inspectionForm.querySelectorAll('input[name="result"]').forEach(radio => radio.addEventListener('change', () => { syncRequirements(); updateDisposition(); }));
        $('inspection-disposition').addEventListener('change', updateCascade);
        $('inspection-modal').addEventListener('hidden.bs.modal', resetInspection);
        document.querySelectorAll('[data-open-inspection]').forEach(trigger => trigger.addEventListener('click', () => openInspection()));
        resetInspection();
    }

    /* ------------------------------------------------------------------ hold, reject and release */

    const statusForm = $('status-form');
    let statusLot = null;
    function updateStatusForm() {
        if (!statusLot) return;
        const choice = $('status-value').value;
        const holds = choice === 'held' || choice === 'rejected';
        $('status-cascade-wrap').hidden = !holds;
        if (!holds) $('status-cascade-wrap').querySelector('input').checked = false;
        const acknowledge = choice === 'released' && statusLot.inspection === 'failed';
        $('status-acknowledge-wrap').hidden = !acknowledge;
        const box = $('status-acknowledge-wrap').querySelector('input');
        box.required = acknowledge;
        if (!acknowledge) box.checked = false;
        $('status-hint').textContent = choice === 'held' ? 'Production cannot use this lot until QA releases it.'
            : choice === 'rejected' ? 'A rejected lot cannot be used. QA can still release it later if the decision is reversed.'
            : 'Release is refused while corrective actions for this lot are not verified, or when the lot has expired.';
    }
    function openStatus(data) {
        statusLot = data;
        statusForm.reset();
        statusForm.action = url('quality/lots/' + encodeURIComponent(data.id) + '/status');
        const heading = $('status-lot');
        heading.replaceChildren(create('strong', data.code), document.createTextNode(' · ' + data.material + ' '), badge(data.availability));
        const choices = data.availability === 'available' ? [['held', 'Place on hold'], ['rejected', 'Reject the lot']]
            : data.availability === 'held' ? [['released', 'Release for use'], ['rejected', 'Reject the lot']]
            : [['released', 'Release for use'], ['held', 'Place on hold']];
        $('status-value').replaceChildren(...choices.map(([value, label]) => { const option = create('option', label); option.value = value; return option; }));
        updateStatusForm();
        modalFor('status-modal')?.show();
    }
    if (statusForm) $('status-value').addEventListener('change', updateStatusForm);

    /* ------------------------------------------------------------------ corrective actions */

    const actionForm = $('action-form');
    let pendingInspection = '';
    let actionLotRequest = 0;
    async function onActionLot() {
        const lotId = $('action-lot').value;
        const select = $('action-inspection');
        const wrap = $('action-hold-wrap');
        wrap.hidden = !lotId;
        if (!lotId) wrap.querySelector('input').checked = false;
        select.replaceChildren();
        select.disabled = true;
        if (!lotId) { select.append(new Option('Choose a lot first', '')); return; }
        select.append(new Option('Loading inspections…', ''));
        const token = ++actionLotRequest;
        try {
            const data = await getJson('quality/lots/' + encodeURIComponent(lotId));
            if (token !== actionLotRequest) return;
            select.replaceChildren(new Option('Not about one specific inspection', ''));
            data.inspections.forEach(entry => select.append(new Option(stamp(entry.created_at) + ' · ' + (LABELS[entry.result] || entry.result) + (entry.inspector ? ' · ' + entry.inspector : ''), entry.id)));
            select.disabled = false;
            if (pendingInspection) { select.value = pendingInspection; pendingInspection = ''; }
        } catch (error) {
            if (token === actionLotRequest) select.replaceChildren(new Option('Inspections could not be loaded', ''));
        }
    }
    async function openAction(preset = {}) {
        actionForm.reset();
        clearLookup($('action-record'));
        clearLookup($('action-lot'));
        actionLotRequest++;
        pendingInspection = preset.inspection || '';
        actionForm.elements.id.value = uuid();
        actionForm.elements.due_on.min = today();
        actionForm.elements.due_on.value = today(7);
        $('action-hold-wrap').hidden = true;
        const inspection = $('action-inspection');
        inspection.replaceChildren(new Option('Choose a lot first', ''));
        inspection.disabled = true;
        modalFor('action-modal')?.show();
        if (preset.record) await presetLookup($('action-record'), preset.record);
        if (preset.lot) await presetLookup($('action-lot'), preset.lot);
    }
    if (actionForm) {
        $('action-lot').addEventListener('change', onActionLot);
        document.querySelectorAll('[data-open-action]').forEach(trigger => trigger.addEventListener('click', () => openAction()));
        actionForm.addEventListener('submit', event => {
            if (!actionForm.elements.record_id.value && !actionForm.elements.lot_id.value) {
                event.preventDefault();
                $('action-record').tomselect?.focus();
                alertInModal(actionForm, 'Link the corrective action to a production record or a material lot.');
            }
        });
    }
    function alertInModal(form, message) {
        let note = form.querySelector('.form-error');
        if (!note) {
            note = create('p', null, 'form-error alert alert-danger');
            note.setAttribute('role', 'alert');
            form.querySelector('.modal-body').prepend(note);
        }
        note.textContent = message;
    }
    function actionUpdateForm(action) {
        const wrap = create('div');
        const next = { open: ['in_progress'], in_progress: ['resolved'], resolved: ['in_progress', 'verified'], verified: [] }[action.status] || [];
        const mine = Number(action.assigned_to) === Number(config.me) || (action.resolver && action.resolver === config.meName);
        const choices = next.filter(status => status !== 'verified' || (config.canQa && !mine));
        if (!next.length) { wrap.append(create('p', 'This action is verified and closed. Its history is kept.', 'text-secondary mb-0')); return wrap; }
        if (!choices.length) { wrap.append(create('p', 'Waiting for another quality officer to verify this action.', 'text-secondary mb-0')); return wrap; }
        const form = create('form');
        form.method = 'post';
        form.action = url('quality/actions/' + encodeURIComponent(action.id));
        const token = create('input'); token.type = 'hidden'; token.name = config.csrf.name; token.value = config.csrf.hash;
        const version = create('input'); version.type = 'hidden'; version.name = 'version'; version.value = action.version;
        const statusLabel = create('label', 'Next step', 'form-label'); statusLabel.htmlFor = 'action-next';
        const select = create('select', null, 'form-select mb-3'); select.id = 'action-next'; select.name = 'status'; select.dataset.search = 'off'; select.required = true;
        const names = { in_progress: action.status === 'resolved' ? 'Reopen: back to in progress' : 'Start work: in progress', resolved: 'Mark as resolved', verified: 'Verify and close' };
        choices.forEach(status => { const option = create('option', names[status]); option.value = status; select.append(option); });
        const remarksLabel = create('label', 'Remarks', 'form-label'); remarksLabel.htmlFor = 'action-remarks';
        const remarks = create('textarea', null, 'form-control mb-3'); remarks.id = 'action-remarks'; remarks.name = 'remarks'; remarks.rows = 3; remarks.maxLength = 6000; remarks.required = true;
        const submit = create('button', 'Save update', 'btn btn-primary'); submit.type = 'submit';
        form.append(token, version, statusLabel, select, remarksLabel, remarks);
        if (next.includes('verified') && !choices.includes('verified')) form.append(create('p', config.canQa ? 'Another quality officer must verify this action; you are responsible for it or resolved it.' : 'A quality officer verifies resolved actions.', 'form-text'));
        form.append(submit);
        wrap.append(form);
        return wrap;
    }
    function renderAction(body, action) {
        $('action-view-title').textContent = action.title;
        const status = create('span');
        status.append(badge(action.status));
        if (action.overdue) status.append(document.createTextNode(' '), badge('overdue'));
        let lotNode = null;
        if (action.lot) {
            lotNode = create('span');
            const code = config.canQa ? link(action.lot.code, 'quality?tab=inspections&lot=' + encodeURIComponent(action.lot.id)) : create('span', action.lot.code);
            lotNode.append(code, document.createTextNode(' · ' + action.lot.material + ' '), badge(action.lot.availability), document.createTextNode(' '), badge(action.lot.inspection_status));
        }
        const record = action.record_id ? link((action.document_number || 'Production record') + (action.production_date ? ' · ' + action.production_date : ''), 'production/record/' + encodeURIComponent(action.record_id)) : null;
        const facts = definitionList([
            ['Status', status], ['Responsible', action.assignee], ['Target date', action.due_on],
            record ? ['Production record', record] : null, lotNode ? ['Material lot', lotNode] : null,
            action.inspection_id ? ['Inspection', 'Linked to an inspection of this lot'] : null,
            ['Opened', stamp(action.created_at) + (action.creator ? ' by ' + action.creator : '')],
            action.resolved_at ? ['Resolved', stamp(action.resolved_at) + (action.resolver ? ' by ' + action.resolver : '')] : null,
            action.verified_at ? ['Verified', stamp(action.verified_at) + (action.verifier ? ' by ' + action.verifier : '')] : null
        ]);
        const description = create('p', action.description, 'mb-3');
        description.style.whiteSpace = 'pre-wrap';
        const history = create('ul', null, 'history-list');
        (action.history || []).forEach(entry => {
            const item = create('li');
            item.append(create('div', (entry.previous_status ? LABELS[entry.previous_status] : 'Opened') + ' → ' + LABELS[entry.new_status] + ' · ' + (entry.actor || 'System')), create('span', stamp(entry.created_at), 'when'));
            if (entry.remarks) item.append(create('span', entry.remarks, 'note'));
            history.append(item);
        });
        const parts = [facts, create('h3', 'Deviation and required follow-up', 'fs-6'), description];
        if (action.resolution) {
            const resolution = create('p', action.resolution, 'mb-3');
            resolution.style.whiteSpace = 'pre-wrap';
            parts.push(create('h3', 'Resolution', 'fs-6'), resolution);
        }
        parts.push(create('h3', 'History', 'fs-6'), history, create('h3', 'Update', 'fs-6'), actionUpdateForm(action));
        body.replaceChildren(...parts);
    }
    async function openActionView(id) {
        const body = $('action-view').querySelector('[data-body]');
        body.replaceChildren(create('p', 'Loading…', 'text-secondary'));
        modalFor('action-view')?.show();
        try {
            renderAction(body, await getJson('quality/actions/' + encodeURIComponent(id)));
        } catch (error) {
            body.replaceChildren(create('p', error.message, 'text-danger'));
        }
    }

    /* ------------------------------------------------------------------ specifications */

    const specificationForm = $('specification-form');
    const criteria = $('quality-criteria');
    let criterionSequence = 0;
    let viewedSpecification = null;
    let expectedRequest = 0;

    const element = (tag, attributes = {}, text = '') => {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attributes)) node.setAttribute(key, value);
        if (text) node.textContent = text;
        return node;
    };
    function field(parent, label, input, className = 'col-md-4') {
        const wrapper = element('div', { class: className });
        wrapper.append(element('label', { class: 'form-label', for: input.id }, label), input);
        parent.append(wrapper);
        return wrapper;
    }
    function renumber() {
        criteria.querySelectorAll('[data-criterion]').forEach((card, index) => {
            card.querySelector('[data-check-title]').textContent = 'Check ' + (index + 1);
            card.querySelectorAll('[data-property]').forEach(input => { input.name = 'criteria[' + index + '][' + input.dataset.property + ']'; });
        });
    }
    function addCriterion(initial = {}) {
        const sequence = ++criterionSequence;
        const card = element('fieldset', { class: 'border rounded-3 p-3 mb-3', 'data-criterion': '', 'aria-labelledby': 'quality-check-' + sequence });
        const heading = element('div', { class: 'd-flex justify-content-between align-items-center mb-3' });
        heading.append(element('h4', { id: 'quality-check-' + sequence, class: 'fs-6 fw-semibold mb-0 w-auto', 'data-check-title': '' }));
        const buttons = element('div', { class: 'd-flex gap-1' });
        for (const [text, direction] of [['Move up', -1], ['Move down', 1], ['Remove', 0]]) {
            const control = element('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary' }, text);
            control.addEventListener('click', () => {
                if (direction === -1 && card.previousElementSibling) criteria.insertBefore(card, card.previousElementSibling);
                else if (direction === 1 && card.nextElementSibling) criteria.insertBefore(card.nextElementSibling, card);
                else if (direction === 0) card.remove();
                renumber();
            });
            buttons.append(control);
        }
        heading.append(buttons);
        card.append(heading);
        const row = element('div', { class: 'row g-3' });
        const input = (property, type = 'text') => {
            const node = element('input', { id: 'criterion-' + sequence + '-' + property, class: 'form-control', type, 'data-property': property });
            node.value = initial[property] ?? '';
            return node;
        };
        const key = input('key');
        key.type = 'hidden';
        key.value = initial.key || 'check_' + sequence + '_' + Date.now().toString(36);
        card.append(key);
        const label = input('label');
        label.required = true; label.maxLength = 120;
        field(row, 'Check name', label, 'col-md-6');
        const type = element('select', { id: 'criterion-' + sequence + '-type', class: 'form-select', 'data-property': 'type', 'data-search': 'off' });
        type.append(element('option', { value: 'decimal' }, 'Numeric limits'), element('option', { value: 'select' }, 'Accepted choices'));
        type.value = initial.type || 'decimal';
        field(row, 'Check type', type, 'col-md-3');
        const unit = input('unit');
        unit.maxLength = 30;
        field(row, 'Unit', unit, 'col-md-3');
        const minimum = input('min', 'number');
        const maximum = input('max', 'number');
        minimum.step = maximum.step = '0.000001';
        // Stored limits carry six decimals; show them without the trailing zeros.
        if (initial.min !== undefined && initial.min !== null) minimum.value = number(initial.min);
        if (initial.max !== undefined && initial.max !== null) maximum.value = number(initial.max);
        const minWrapper = field(row, 'Minimum accepted', minimum, 'col-md-6');
        const maxWrapper = field(row, 'Maximum accepted', maximum, 'col-md-6');
        const options = element('textarea', { id: 'criterion-' + sequence + '-options', class: 'form-control', rows: '3', 'data-property': 'options', placeholder: 'One accepted value per line' });
        options.value = (initial.options || []).join('\n');
        const optionsWrapper = field(row, 'Accepted results', options, 'col-12');
        optionsWrapper.append(element('div', { class: 'form-text' }, 'Inspectors can enter a different observed value; the result will fail this check.'));
        const refresh = () => {
            const numeric = type.value === 'decimal';
            minWrapper.hidden = maxWrapper.hidden = !numeric;
            minimum.disabled = maximum.disabled = !numeric;
            optionsWrapper.hidden = numeric;
            options.disabled = numeric;
            options.required = !numeric;
        };
        type.addEventListener('change', refresh);
        refresh();
        card.append(row);
        criteria.append(card);
        renumber();
        return card;
    }
    async function refreshExpected() {
        const material = $('spec-material').value;
        const expected = $('spec-expected');
        const hint = $('spec-material-hint');
        const token = ++expectedRequest;
        // Without the current version the server simply numbers the next one; with it, a concurrent edit is detected.
        expected.disabled = true;
        hint.textContent = '';
        if (!material) return;
        try {
            const query = new URLSearchParams({ draw: '1', start: '0', length: '1', material_id: material, 'order[0][column]': '2', 'order[0][dir]': 'desc' });
            const page = await getJson('quality/specifications/grid?' + query);
            if (token !== expectedRequest) return;
            const latest = page.data[0];
            expected.value = latest ? latest.revision : 0;
            expected.disabled = false;
            hint.textContent = latest ? 'This material has ' + page.recordsFiltered + ' earlier version(s). This will be version ' + (Number(latest.revision) + 1) + '. Earlier versions stay unchanged.' : 'This is the first specification for this material.';
        } catch (error) {
            if (token === expectedRequest) hint.textContent = error.message;
        }
    }
    function openSpecification(source) {
        specificationForm.reset();
        criteria.replaceChildren();
        clearLookup($('spec-material'));
        $('spec-expected').disabled = true;
        $('spec-material-hint').textContent = '';
        $('specification-title').textContent = source ? 'New version of ' + source.material : 'New specification';
        if (source) {
            const fields = { 'spec-title': source.title, 'spec-document': source.document_number, 'spec-description': source.description };
            for (const [id, value] of Object.entries(fields)) $(id).value = value;
            (source.criteria || []).forEach(addCriterion);
            setLookupValue($('spec-material'), { value: String(source.material_id), label: source.material + (source.material_code ? ' · ' + source.material_code : '') });
            $('spec-revision').placeholder = 'Previous: ' + source.document_revision;
        } else {
            $('spec-revision').placeholder = '';
            addCriterion();
        }
        modalFor('specification-modal')?.show();
        if (source) $('spec-revision').focus({ preventScroll: true });
    }
    function criteriaTable(list) {
        const table = create('table', null, 'table criteria-table');
        const head = create('thead');
        const row = create('tr');
        ['Check', 'Accepted', 'Unit'].forEach(title => row.append(create('th', title)));
        head.append(row);
        const body = create('tbody');
        list.forEach(criterion => {
            const line = create('tr');
            line.append(create('td', criterion.label), create('td', criterion.type === 'decimal' ? limitText({ ...criterion, unit: '' }).replace('Accepted: ', '') : criterion.options.join(', ')), create('td', show(criterion.unit)));
            body.append(line);
        });
        table.append(head, body);
        const wrapper = create('div', null, 'table-responsive mb-3');
        wrapper.append(table);
        return wrapper;
    }
    function renderSpecification(body, spec) {
        $('specification-view-title').textContent = spec.material + ' — ' + spec.title;
        const description = create('p', spec.description, 'mb-3');
        description.style.whiteSpace = 'pre-wrap';
        const versions = create('ul', null, 'history-list');
        spec.revisions.forEach(revision => {
            const item = create('li');
            const head = create('div');
            head.append(create('strong', 'v' + revision.revision), document.createTextNode(' · ' + revision.document_number + ' revision ' + revision.document_revision + ' · effective ' + revision.effective_on + ' '));
            if (Number(revision.id) === Number(spec.id)) head.append(create('span', 'Viewing', 'status-badge status-current'));
            else head.append(button('View', 'btn-outline-secondary btn-sm', { act: 'load-spec', id: revision.id }));
            item.append(head, create('span', 'Published ' + stamp(revision.created_at) + (revision.author ? ' by ' + revision.author : ''), 'when'));
            versions.append(item);
        });
        body.replaceChildren(
            definitionList([
                ['Material / product', spec.material + (spec.material_code ? ' · ' + spec.material_code : '')], ['Document', spec.document_number + ' · revision ' + spec.document_revision],
                ['Version', 'v' + spec.revision], ['Effective', spec.effective_on], ['Status', badge(spec.status)], ['Published', stamp(spec.created_at) + (spec.author ? ' by ' + spec.author : '')]
            ]),
            create('h3', 'Description, sampling and storage', 'fs-6'), description,
            create('h3', 'Acceptance criteria', 'fs-6'), criteriaTable(spec.criteria || []),
            create('h3', 'All versions', 'fs-6'), versions
        );
        const revise = document.querySelector('[data-revise-from-view]');
        if (revise) revise.hidden = false;
    }
    async function loadSpecification(id, showModal = false) {
        const body = $('specification-view').querySelector('[data-body]');
        body.replaceChildren(create('p', 'Loading…', 'text-secondary'));
        const revise = document.querySelector('[data-revise-from-view]');
        if (revise) revise.hidden = true;
        if (showModal) modalFor('specification-view')?.show();
        try {
            viewedSpecification = await getJson('quality/specifications/' + encodeURIComponent(id));
            renderSpecification(body, viewedSpecification);
        } catch (error) {
            body.replaceChildren(create('p', error.message, 'text-danger'));
        }
    }
    if (specificationForm) {
        $('add-quality-criterion').addEventListener('click', () => addCriterion().querySelector('[data-property="label"]').focus());
        $('spec-material').addEventListener('change', refreshExpected);
        document.querySelectorAll('[data-open-specification]').forEach(trigger => trigger.addEventListener('click', () => openSpecification()));
        document.querySelector('[data-revise-from-view]')?.addEventListener('click', () => {
            const source = viewedSpecification;
            if (source) afterHidden('specification-view', () => openSpecification(source));
        });
        specificationForm.addEventListener('submit', event => {
            if (!criteria.querySelector('[data-criterion]')) {
                event.preventDefault();
                addCriterion().querySelector('[data-property="label"]').focus();
                return;
            }
            renumber();
        });
    }

    /* ------------------------------------------------------------------ table actions */

    document.addEventListener('click', event => {
        const trigger = event.target.closest('[data-act]');
        if (!trigger) return;
        const { act, id } = trigger.dataset;
        if (act === 'view-spec') loadSpecification(id, true);
        else if (act === 'load-spec') loadSpecification(id);
        else if (act === 'revise-spec') getJson('quality/specifications/' + encodeURIComponent(id)).then(openSpecification).catch(error => window.alert(error.message));
        else if (act === 'inspect') openInspection(id, trigger.dataset.label);
        else if (act === 'decide') openStatus({ id, code: trigger.dataset.code, material: trigger.dataset.material, availability: trigger.dataset.availability, inspection: trigger.dataset.inspection });
        else if (act === 'open-action') openActionView(id);
    });

    // One submit per dialog: the server also treats repeated operations idempotently.
    document.addEventListener('submit', event => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || !form.closest('.modal')) return;
        form.querySelectorAll('button[type="submit"],button:not([type])').forEach(control => { control.disabled = true; control.dataset.locked = '1'; });
    });
    window.addEventListener('pageshow', () => document.querySelectorAll('button[data-locked]').forEach(control => { control.disabled = false; delete control.dataset.locked; }));

    /* ------------------------------------------------------------------ start */

    document.addEventListener('DOMContentLoaded', () => {
        activate(config.tab, { updateUrl: false });
        if (deepLink.action) openActionView(deepLink.action);
        else if (deepLink.new_action && config.canQa) openAction({ lot: deepLink.lot, record: deepLink.record, inspection: deepLink.inspection });
        else if (deepLink.lot && config.canQa) openInspection(deepLink.lot);
        // A refresh should not reopen what a link opened.
        const address = new URL(location.href);
        ['lot', 'action', 'new_action', 'inspection'].forEach(name => address.searchParams.delete(name));
        history.replaceState(null, '', address);
    });
})();
