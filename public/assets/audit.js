'use strict';

document.addEventListener('DOMContentLoaded', () => {
    const table = document.getElementById('audit-grid');
    const dialog = document.getElementById('audit-detail-dialog');
    if (!table || !dialog || typeof DataTable === 'undefined') return;

    const safe = DataTable.render.text();
    const grid = PPMS.table(table, {
        processing: true,
        serverSide: true,
        ordering: false,
        ajax: PPMS.url('audit/grid'),
        columns: [
            ...['id', 'user_id', 'action', 'target', 'created_at'].map(data => ({data, render: safe})),
            {data: 'id', searchable: false, render: (id, type) => {
                if (type !== 'display') return id;
                const button = PPMS.create('button', 'View', 'btn btn-sm btn-outline-secondary');
                button.type = 'button';
                button.dataset.auditDetails = '';
                button.setAttribute('aria-label', 'View audit entry ' + id);
                button.setAttribute('aria-haspopup', 'dialog');
                button.setAttribute('aria-controls', dialog.id);
                return button.outerHTML;
            }},
        ],
    });

    table.addEventListener('click', event => {
        const button = event.target.closest('[data-audit-details]');
        if (!button) return;
        const entry = grid.row(button.closest('tr')).data();
        if (!entry) return;

        document.getElementById('audit-detail-title').textContent = 'Audit entry ' + entry.id;
        const metadata = document.getElementById('audit-detail-metadata');
        metadata.replaceChildren();
        for (const [label, value] of [
            ['Action', entry.action],
            ['Target', entry.target],
            ['Actor ID', entry.user_id],
            ['Recorded UTC', entry.created_at],
        ]) {
            const detail = PPMS.create('div');
            detail.append(PPMS.create('dt', label), PPMS.create('dd', String(value ?? '—')));
            metadata.append(detail);
        }

        let payload = entry.payload;
        if (typeof payload === 'string') {
            try { payload = JSON.parse(payload); } catch { /* Keep older unstructured entries readable. */ }
        }
        document.getElementById('audit-detail-payload').textContent = payload == null || payload === ''
            ? 'No additional details.'
            : typeof payload === 'string' ? payload : JSON.stringify(payload, null, 2);
        PPMS.openDialog(dialog, button);
    });
});
