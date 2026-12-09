'use strict';

document.addEventListener('DOMContentLoaded', () => {
    const byId = id => document.getElementById(id);
    const wizard = byId('trace-wizard');
    if (!wizard) return;

    const { create, url } = PPMS;
    const availability = { available: 'Available', held: 'On hold', rejected: 'Rejected' };
    const directions = {
        backward: {
            title: 'Source lots',
            direct: 'Direct sources',
            further: 'Earlier sources',
            empty: 'No source lots were recorded for this lot.',
        },
        forward: {
            title: 'Lots made from this material',
            direct: 'Direct outputs',
            further: 'Later outputs',
            empty: 'No later lots were recorded using this lot.',
        },
    };
    const panels = [...wizard.querySelectorAll('[data-trace-panel]')];
    const steps = [...wizard.querySelectorAll('[data-trace-step]')];
    const searchForm = byId('trace-search-form');
    const searchButton = byId('trace-search-button');
    const searchStatus = byId('trace-search-status');
    const matches = byId('trace-results');
    const browse = byId('trace-browse');
    const directionForm = byId('trace-direction-form');
    const status = byId('trace-status');
    const count = byId('trace-count');
    const path = byId('trace-list');
    const detail = byId('trace-detail');
    const more = byId('trace-more');
    const retry = byId('trace-retry');
    const connections = byId('trace-connections');
    const map = byId('trace-map');
    const nodes = new Map();
    const edges = new Map();
    const distances = new Map();
    const groups = new Map();
    let selectedLot = null;
    let selectedCard = null;
    let inspectedId = null;
    let direction = 'backward';
    let cursor = null;
    let request = null;
    let lotGrid = null;
    let graph = null;

    function feedback(element, text, error = false) {
        element.textContent = text;
        element.hidden = !text;
        element.toggleAttribute('data-error', error);
    }

    function cancelRequest() {
        request?.abort();
        request = null;
        searchButton.disabled = false;
    }

    function showStep(number, focus = true) {
        panels.forEach((panel, index) => { panel.hidden = index + 1 !== number; });
        steps.forEach((button, index) => {
            const current = index + 1 === number;
            button.disabled = index + 1 > number;
            if (current) button.setAttribute('aria-current', 'step');
            else button.removeAttribute('aria-current');
        });
        if (focus) panels[number - 1].querySelector('h2').focus();
    }

    function updateUrl() {
        const pageUrl = new URL(location.href);
        pageUrl.searchParams.delete('root');
        pageUrl.searchParams.delete('direction');
        if (selectedLot) {
            pageUrl.searchParams.set('root', selectedLot.id);
            if (direction === 'forward') pageUrl.searchParams.set('direction', direction);
        }
        history.replaceState(null, '', pageUrl);
    }

    async function readJson(endpoint, signal) {
        const response = await fetch(endpoint, { headers: { Accept: 'application/json' }, signal });
        if (response.redirected && !response.headers.get('Content-Type')?.includes('application/json')) {
            throw new Error('Your session ended. Reload the page and sign in again.');
        }
        const content = await response.json().catch(() => null);
        if (!response.ok || content === null) {
            throw new Error(content?.message || 'The request could not be completed. Try again.');
        }
        return content;
    }

    function availabilityBadge(value) {
        return create('span', availability[value] ?? 'Unknown', 'status-badge status-' + (availability[value] ? value : 'unknown'));
    }

    function quantity(lot) {
        if (lot.quantity == null || lot.quantity === '') return '—';
        const value = String(lot.quantity).replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1');
        return [value, lot.unit].filter(Boolean).join(' ');
    }

    function lotCard(lot, className, interactive) {
        const card = create(interactive ? 'button' : 'div', null, className);
        if (interactive) card.type = 'button';
        const identity = create('span');
        identity.append(create('strong', lot.code || lot.id));
        if (lot.material) identity.append(create('small', lot.material));
        card.append(identity);
        if (lot.availability) card.append(availabilityBadge(lot.availability));
        return card;
    }

    function chooseLot(lot) {
        cancelRequest();
        selectedLot = lot;
        directionForm.querySelector('[value="backward"]').checked = true;
        byId('trace-starting-lot').replaceChildren(lotCard(lot, 'trace-starting-lot', false));
        showStep(2);
    }

    function goBack(step) {
        cancelRequest();
        if (step === 1) {
            selectedLot = null;
            updateUrl();
            showStep(1);
            return;
        }
        byId('trace-starting-lot').replaceChildren(lotCard(selectedLot, 'trace-starting-lot', false));
        showStep(2);
    }

    function recordLink(id, label) {
        const link = create('a', label);
        link.href = url('production/record/' + encodeURIComponent(id));
        return link;
    }

    function setupLotBrowser() {
        if (!browse.open || lotGrid) return;
        const table = byId('lots-grid');
        if (typeof DataTable === 'undefined') {
            if (!byId('trace-browse-error')) {
                const warning = create('p', 'Lot browsing is unavailable. Search by an exact code.', 'alert alert-warning');
                warning.id = 'trace-browse-error';
                table.before(warning);
            }
            return;
        }
        const safe = DataTable.render.text();
        const display = renderer => (value, type, row) => type === 'display' ? renderer(value, row).outerHTML : value;
        lotGrid = PPMS.table(table, {
            processing: true,
            serverSide: true,
            ajax: url('grid/lots'),
            pageLength: 25,
            order: [[0, 'asc']],
            columns: [
                { data: 'code', render: display((code, lot) => {
                    const label = create('div');
                    label.append(create('strong', code));
                    if (lot.supplier_code) label.append(create('span', 'Supplier code ' + lot.supplier_code, 'cell-secondary'));
                    return label;
                }) },
                { data: 'material', render: safe },
                { data: 'document_number', render: display((number, lot) => lot.record_id
                    ? recordLink(lot.record_id, [number || 'Production record', lot.production_date].filter(Boolean).join(' · '))
                    : create('span', '—')) },
                { data: 'quantity', render: display((value, lot) => create('span', quantity(lot))) },
                { data: 'availability', render: display(availabilityBadge) },
                { data: 'expires_on', render: display(value => create('span', value || '—')) },
                { data: 'id', orderable: false, searchable: false, render: display(id => {
                    const link = create('a', 'Trace', 'btn btn-sm btn-outline-primary');
                    link.href = url('traceability') + '?' + new URLSearchParams({ root: id });
                    link.dataset.traceLot = id;
                    return link;
                }) },
            ],
        });
        table.addEventListener('click', event => {
            const link = event.target.closest('[data-trace-lot]');
            if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            const lot = lotGrid.row(link.closest('tr')).data();
            if (!lot) return;
            event.preventDefault();
            chooseLot(lot);
        });
    }

    function inspectLot(lot, card, focus = false) {
        inspectedId = lot.id;
        selectedCard?.setAttribute('aria-pressed', 'false');
        selectedCard = card;
        card.setAttribute('aria-pressed', 'true');
        detail.replaceChildren(create('h3', lot.code), create('p', lot.material, 'mb-2 text-secondary'), availabilityBadge(lot.availability));
        const facts = create('dl');
        for (const [label, value] of [['Remaining', quantity(lot)], ['Expires', lot.expires_on || 'No date recorded']]) {
            const fact = create('div');
            fact.append(create('dt', label), create('dd', value));
            facts.append(fact);
        }
        detail.append(facts);
        if (lot.record_id) {
            detail.append(recordLink(lot.record_id, lot.document_number || 'Open production record'));
            if (lot.production_date) detail.append(create('p', lot.production_date, 'mb-0 text-secondary'));
        }
        if (graph) {
            graph.$(':selected').unselect();
            graph.getElementById(lot.id).select();
        }
        if (focus && matchMedia('(max-width:740px)').matches) detail.focus();
    }

    function appendLot(lot) {
        const distance = distances.get(lot.id);
        let group = groups.get(distance);
        if (!group) {
            const branch = create('section', null, 'trace-branch');
            let heading = 'Starting lot';
            if (distance === 1) heading = directions[direction].direct;
            if (distance > 1) heading = directions[direction].further + ' · ' + distance + ' steps away';
            group = create('div', null, 'trace-lot-cards');
            branch.append(create('h3', heading), group);
            path.append(branch);
            groups.set(distance, group);
        }
        const card = lotCard(lot, 'trace-lot-card', true);
        card.setAttribute('aria-pressed', 'false');
        card.addEventListener('click', () => inspectLot(lot, card, true));
        group.append(card);
        return card;
    }

    function appendConnection(edge) {
        const source = nodes.get(edge.parent_lot_id);
        const output = nodes.get(edge.child_lot_id);
        const row = create('li');
        row.append(create('div', (source?.code || edge.parent_lot_id) + ' → ' + (output?.code || edge.child_lot_id)));
        row.append(recordLink(edge.record_id, 'Open production record'));
        byId('trace-edges').append(row);
    }

    function destroyGraph() {
        if (!graph) return;
        graph.destroy();
        graph = null;
    }

    const graphTextColor = () => getComputedStyle(document.documentElement).getPropertyValue('--ink').trim();

    function drawGraph() {
        if (!map.open || !nodes.size) return;
        const container = byId('trace-graph');
        if (typeof cytoscape !== 'function') {
            container.textContent = 'The network map is unavailable. Use the lot path and connections above.';
            return;
        }
        destroyGraph();
        const elements = [
            ...[...nodes.values()].map(lot => ({
                data: { id: lot.id, label: lot.code, availability: lot.availability },
            })),
            ...[...edges.values()].map(edge => ({
                data: { id: 'edge-' + edge.id, source: edge.parent_lot_id, target: edge.child_lot_id },
            })),
        ];
        graph = cytoscape({
            container,
            elements,
            layout: { name: 'breadthfirst', directed: true, spacingFactor: 1.4, padding: 30 },
            style: [
                { selector: 'node', style: {
                    label: 'data(label)', 'text-wrap': 'wrap', 'text-max-width': 130, 'font-size': 11,
                    'background-color': '#b42332', color: graphTextColor(), 'text-valign': 'bottom', 'text-margin-y': 6,
                } },
                { selector: 'node[availability = "held"], node[availability = "rejected"]', style: { 'background-color': '#d95b69' } },
                { selector: 'edge', style: {
                    width: 1.5, 'line-color': '#8290a3', 'target-arrow-color': '#8290a3', 'target-arrow-shape': 'triangle', 'curve-style': 'bezier',
                } },
                { selector: 'node:selected', style: { 'border-width': 3, 'border-color': '#65748c' } },
            ],
        });
        graph.getElementById(inspectedId).select();
        graph.on('tap', 'node', event => {
            const lot = nodes.get(event.target.id());
            const cards = groups.get(distances.get(lot.id));
            const card = [...cards.children].find(button => button.dataset.lotId === lot.id);
            if (card) inspectLot(lot, card);
        });
    }

    function appendTrace(page) {
        const newLots = page.nodes.filter(lot => !nodes.has(lot.id));
        newLots.forEach(lot => nodes.set(lot.id, lot));
        // The server returns discovery edges in breadth-first order, including on later pages.
        for (const edge of page.edges) {
            const id = String(edge.id);
            if (edges.has(id)) continue;
            edges.set(id, edge);
            const from = direction === 'forward' ? edge.parent_lot_id : edge.child_lot_id;
            const to = direction === 'forward' ? edge.child_lot_id : edge.parent_lot_id;
            if (!distances.has(to)) distances.set(to, distances.get(from) + 1);
            appendConnection(edge);
        }
        for (const lot of newLots) {
            const card = appendLot(lot);
            card.dataset.lotId = lot.id;
            if (lot.id === selectedLot.id) {
                selectedLot = lot;
                inspectLot(lot, card);
            }
        }
        count.textContent = nodes.size + (nodes.size === 1 ? ' lot' : ' lots') + ' · ' + edges.size +
            (edges.size === 1 ? ' connection' : ' connections');
        count.hidden = false;
        byId('trace-result-content').hidden = false;
        connections.hidden = !edges.size;
        map.hidden = !edges.size;
        drawGraph();
    }

    async function loadTrace() {
        if (request || !selectedLot) return;
        const run = new AbortController();
        request = run;
        more.disabled = true;
        feedback(status, cursor ? 'Loading more lots…' : 'Tracing lot…');
        try {
            const params = new URLSearchParams({ limit: '100' });
            if (cursor) params.set('cursor', cursor);
            const page = await readJson(url('traceability/page/' + encodeURIComponent(selectedLot.id) + '/' + direction) + '?' + params, run.signal);
            if (request !== run) return;
            appendTrace(page);
            cursor = page.next_cursor;
            more.hidden = !page.has_more;
            feedback(status, page.has_more ? 'More lots are available.' : (edges.size ? 'Trace complete.' : directions[direction].empty));
        } catch (error) {
            if (request !== run) return;
            feedback(status, error.message, true);
            more.hidden = true;
            retry.hidden = false;
        } finally {
            if (request === run) {
                request = null;
                more.disabled = false;
            }
        }
    }

    function startTrace(chosenDirection, focus = true) {
        cancelRequest();
        direction = chosenDirection;
        directionForm.querySelector('[value="' + direction + '"]').checked = true;
        cursor = null;
        nodes.clear();
        edges.clear();
        distances.clear();
        distances.set(selectedLot.id, 0);
        groups.clear();
        inspectedId = null;
        selectedCard = null;
        path.replaceChildren();
        detail.replaceChildren();
        byId('trace-edges').replaceChildren();
        destroyGraph();
        map.open = false;
        connections.open = false;
        count.hidden = true;
        more.hidden = true;
        retry.hidden = true;
        byId('trace-result-content').hidden = true;
        byId('trace-result-title').textContent = directions[direction].title;
        updateUrl();
        showStep(3, focus);
        loadTrace();
    }

    searchForm.addEventListener('submit', async event => {
        event.preventDefault();
        cancelRequest();
        const code = byId('trace-code').value.trim();
        matches.replaceChildren();
        if (!code) {
            feedback(searchStatus, 'Enter a lot code, supplier code, or lot ID.', true);
            return;
        }
        const run = new AbortController();
        request = run;
        searchButton.disabled = true;
        feedback(searchStatus, 'Searching…');
        try {
            const lots = await readJson(url('traceability/search') + '?' + new URLSearchParams({ code }), run.signal);
            if (request !== run) return;
            for (const lot of lots) {
                const card = lotCard(lot, 'trace-lot-card', true);
                card.addEventListener('click', () => chooseLot(lot));
                matches.append(card);
            }
            feedback(searchStatus, lots.length ? 'Select a lot to continue.' : 'No matches. Check the code or browse lots.');
        } catch (error) {
            if (request === run) feedback(searchStatus, error.message, true);
        } finally {
            if (request === run) {
                request = null;
                searchButton.disabled = false;
            }
        }
    });

    browse.addEventListener('toggle', setupLotBrowser);
    map.addEventListener('toggle', () => { if (map.open) drawGraph(); });
    directionForm.addEventListener('submit', event => {
        event.preventDefault();
        startTrace(new FormData(directionForm).get('direction'));
    });
    more.addEventListener('click', loadTrace);
    retry.addEventListener('click', () => startTrace(direction));
    steps.slice(0, 2).forEach((button, index) => {
        button.addEventListener('click', () => {
            if (!button.hasAttribute('aria-current')) goBack(index + 1);
        });
    });
    wizard.querySelectorAll('[data-trace-back]').forEach(button => {
        button.addEventListener('click', () => goBack(Number(button.dataset.traceBack)));
    });
    document.addEventListener('ppms:theme', () => {
        graph?.style().selector('node').style('color', graphTextColor()).update();
    });

    setupLotBrowser();
    if (wizard.dataset.root) {
        selectedLot = { id: wizard.dataset.root };
        const linkedDirection = new URLSearchParams(location.search).get('direction');
        startTrace(linkedDirection === 'forward' ? 'forward' : 'backward', false);
    }
});
