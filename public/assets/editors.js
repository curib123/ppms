'use strict';

(() => {
    const dialog = document.querySelector('[data-record-editor]');
    if (!dialog) return;

    const ajax = { 'X-Requested-With': 'XMLHttpRequest' };
    let editorUrl;
    let request;
    let saving = false;
    let returnFocus;
    let returnTable;
    const notice = PPMS.create('div');
    notice.hidden = true;
    document.querySelector('main .page-heading').after(notice);

    function message(element, text, error) {
        element.hidden = false;
        element.className = error ? 'alert alert-danger' : 'alert alert-success';
        element.setAttribute('role', error ? 'alert' : 'status');
        element.textContent = text;
        if (error && dialog.contains(element)) {
            element.tabIndex = -1;
            element.focus();
        }
    }

    async function loadEditor(href) {
        if (saving || (dialog.open && request)) return;
        request?.abort();
        const pending = new AbortController();
        request = pending;
        const previousControls = dialog.open
            ? [...dialog.querySelectorAll('form :is(input,select,textarea,button):enabled')]
            : [];
        if (dialog.open) {
            previousControls.forEach(control => { control.disabled = true; });
            PPMS.setDialogBusy(dialog, true, 'Loading form…');
        }
        editorUrl = new URL(href, location.href);
        editorUrl.hash = '';
        editorUrl.searchParams.set('editor', '1');
        try {
            const response = await fetch(editorUrl, { headers: ajax, signal: pending.signal });
            if (request !== pending) return;
            if (response.redirected) {
                location.assign(response.url);
                return;
            }
            if (!response.ok) {
                const error = await response.json().catch(() => null);
                throw new Error(error?.message || 'The form could not be opened.');
            }
            const html = await response.text();
            if (request !== pending) return;
            dialog.querySelectorAll('select').forEach(select => select.tomselect?.destroy());
            dialog.innerHTML = html;
            PPMS.enhanceSelects(dialog);
            dialog.dispatchEvent(new Event('ppms:record-editor-loaded'));
            notice.hidden = true;
            PPMS.openDialog(dialog, returnFocus);
        } catch (error) {
            if (error.name !== 'AbortError') message(dialog.open ? editorFeedback() : notice, error.message, true);
        } finally {
            if (request === pending) {
                request = null;
                previousControls.forEach(control => { control.disabled = false; });
                PPMS.setDialogBusy(dialog, false);
            }
        }
    }

    function editorFeedback() {
        let feedback = dialog.querySelector('[data-editor-feedback]');
        if (!feedback) {
            feedback = PPMS.create('div');
            feedback.dataset.editorFeedback = '';
            dialog.querySelector('.ppm-dialog-body').prepend(feedback);
        }
        return feedback;
    }

    function refreshToken(token) {
        if (!token) return;
        for (const input of document.getElementsByName(token.name)) {
            if (input.type === 'hidden') input.value = token.value;
        }
    }

    document.addEventListener('click', event => {
        const link = event.target.closest('[data-editor-link]');
        if (link?.dataset.editorLink !== dialog.id || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;
        event.preventDefault();
        returnFocus = link;
        returnTable = link.closest('table');
        loadEditor(link.href);
    });
    dialog.addEventListener('close', () => {
        request?.abort();
        dialog.querySelectorAll('input[type="password"]').forEach(input => { input.value = ''; });
    });

    dialog.addEventListener('submit', async event => {
        if (event.defaultPrevented) return;
        const form = event.target;
        if (form.method === 'dialog') {
            if (saving) event.preventDefault();
            return;
        }
        event.preventDefault();
        if (saving || request) return;
        saving = true;
        PPMS.setDialogBusy(dialog, true);
        const submit = event.submitter;
        if (submit) submit.disabled = true;
        const feedback = editorFeedback();
        feedback.hidden = true;
        try {
            const response = await fetch(form.action, { method: 'POST', headers: ajax, body: new FormData(form) });
            if (response.redirected) {
                location.assign(response.url);
                return;
            }
            const result = await response.json().catch(() => null);
            refreshToken(result?.csrf);
            if (!response.ok || !result) {
                message(feedback, result?.message || 'The form could not be saved. Reload it and try again.', true);
                if (response.status === 409 || !result) {
                    const reload = PPMS.create('button', 'Reload form', 'btn btn-sm btn-outline-secondary ms-2');
                    reload.type = 'button';
                    reload.addEventListener('click', () => loadEditor(editorUrl));
                    feedback.append(reload);
                }
                return;
            }
            if (result.redirect) {
                location.assign(result.redirect);
                return;
            }
            PPMS.setDialogBusy(dialog, false);
            PPMS.closeDialog(dialog);
            message(notice, result.message, false);
            const roleRows = document.getElementById('role-rows');
            if (roleRows && typeof result.roleRows === 'string') roleRows.innerHTML = result.roleRows;
            document.dispatchEvent(new CustomEvent('ppms:record-editor-saved', {
                detail: { opener: returnFocus, table: returnTable },
            }));
        } catch {
            message(feedback, 'The save could not be confirmed. Check the list before retrying.', true);
        } finally {
            saving = false;
            PPMS.setDialogBusy(dialog, false);
            if (submit) submit.disabled = false;
        }
    });

    function openDeepLink() {
        if (location.hash === '#' + dialog.id) loadEditor(location.href);
    }

    if (dialog.hasAttribute('data-editor-auto-open')) loadEditor(location.href);
    else openDeepLink();
    window.addEventListener('hashchange', openDeepLink);
    document.body.dataset.editorsReady = '';
})();
