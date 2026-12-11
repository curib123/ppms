'use strict';

(() => {
    const states = new WeakMap();
    const submissions = new WeakMap();
    let pendingOpener;
    const resolve = target => typeof target === 'string' ? document.getElementById(target.replace(/^#/, '')) : target;
    const isBusy = dialog => dialog.hasAttribute('data-dialog-busy');

    function register(dialog) {
        if (!(dialog instanceof HTMLDialogElement)) return null;
        if (states.has(dialog)) return states.get(dialog);
        const state = { opener: null };
        states.set(dialog, state);
        dialog.addEventListener('cancel', event => {
            if (isBusy(dialog)) event.preventDefault();
        });
        // Let the native dialog handle Escape before a surrounding worksheet or
        // workspace overlay sees it. Child controls can still consume Escape.
        dialog.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !event.isComposing) event.stopPropagation();
        });
        dialog.addEventListener('close', () => {
            setDialogBusy(dialog, false);
            submissions.delete(dialog);
            state.opener?.setAttribute('aria-expanded', 'false');
            const active = document.activeElement;
            const restore = active === document.body || active === state.opener || dialog.contains(active);
            let target = state.opener;
            if (!target?.isConnected || target.closest('[inert]')) {
                const id = CSS.escape(dialog.id);
                const openers = [...document.querySelectorAll(`[data-dialog-open="${id}"], [data-editor-link="${id}"]`)];
                // Role rows can be replaced synchronously before the native
                // close event. Prefer the same action in the replacement row.
                target = openers.find(link => state.opener?.href && link.href === state.opener.href)
                    || openers[0] || document.getElementById('main');
            }
            if (restore) target?.focus({ preventScroll: true });
            dialog.dispatchEvent(new CustomEvent('ppms:dialog-closed'));
        });
        return state;
    }

    function openDialog(target, opener) {
        const dialog = resolve(target);
        const state = register(dialog);
        if (!state) return false;
        if (!dialog.open) {
            const candidate = opener || document.activeElement;
            state.opener = candidate instanceof HTMLElement && candidate !== document.body
                && candidate !== document.documentElement && !dialog.contains(candidate) ? candidate : null;
            state.opener?.setAttribute('aria-expanded', 'true');
            dialog.showModal();
            dialog.scrollTop = 0;
            dialog.querySelector('.ppm-dialog-body')?.scrollTo({ top: 0 });
        }
        const alert = dialog.querySelector('[role="alert"]:not([hidden])');
        if (alert) alert.tabIndex = -1;
        const focus = alert || dialog.querySelector('[autofocus], [data-dialog-initial-focus]')
            || document.getElementById(dialog.getAttribute('aria-labelledby'))
            || dialog.querySelector('h2, button, input, select, textarea, a[href]');
        focus?.focus({ preventScroll: true });
        dialog.dispatchEvent(new CustomEvent('ppms:dialog-opened', { detail: { opener: state.opener } }));
        return true;
    }

    function closeDialog(target) {
        const dialog = resolve(target);
        if (!(dialog instanceof HTMLDialogElement) || !dialog.open || isBusy(dialog)) return false;
        dialog.close();
        return true;
    }

    function setDialogBusy(target, busy, text = 'Saving…') {
        const dialog = resolve(target);
        if (!(dialog instanceof HTMLDialogElement)) return;
        dialog.toggleAttribute('data-dialog-busy', busy);
        if (busy) dialog.setAttribute('aria-busy', 'true');
        else dialog.removeAttribute('aria-busy');
        dialog.querySelectorAll('[data-dialog-close], [data-editor-close]').forEach(button => {
            if (busy) button.setAttribute('aria-disabled', 'true');
            else button.removeAttribute('aria-disabled');
        });
        let status = dialog.querySelector('[data-dialog-status]');
        if (busy && !status) {
            status = document.createElement('p');
            status.dataset.dialogStatus = '';
            status.className = 'dialog-status small text-secondary';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            (dialog.querySelector('.ppm-dialog-body') || dialog).append(status);
        }
        if (status) {
            status.textContent = busy ? text : '';
            status.hidden = !busy;
        }
    }

    document.addEventListener('click', event => {
        const open = event.target.closest('[data-dialog-open]');
        if (open && !event.defaultPrevented && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            if (openDialog(open.dataset.dialogOpen, open)) {
                event.preventDefault();
            } else if (document.readyState === 'loading') {
                pendingOpener = open;
                event.preventDefault();
            }
            return;
        }
        const close = event.target.closest('[data-dialog-close], [data-editor-close]');
        const dialog = close?.closest('dialog');
        if (dialog) {
            event.preventDefault();
            closeDialog(dialog);
        }
    });

    document.addEventListener('submit', event => {
        const form = event.target;
        const dialog = form.closest('dialog.ppm-dialog');
        if (!dialog || event.defaultPrevented) return;
        register(dialog);
        if (isBusy(dialog)) {
            event.preventDefault();
            return;
        }
        if (form.method !== 'post' || form.dataset.dialogSubmitGuard === 'off') return;
        const previous = submissions.get(dialog);
        if (previous && !previous.defaultPrevented) {
            event.preventDefault();
            return;
        }
        submissions.set(dialog, event);
        // Other listeners may reject the submit. Keep the first native submit
        // intact, including its submitter's name/value, then announce progress.
        setTimeout(() => {
            if (submissions.get(dialog) !== event) return;
            if (event.defaultPrevented) submissions.delete(dialog);
            else if (dialog.open) setDialogBusy(dialog, true, form.dataset.dialogBusyText || 'Saving…');
        }, 0);
    });

    window.addEventListener('pageshow', () => {
        document.querySelectorAll('dialog.ppm-dialog').forEach(dialog => {
            submissions.delete(dialog);
            setDialogBusy(dialog, false);
        });
    });
    window.PPMS = Object.assign(window.PPMS || {}, { openDialog, closeDialog, setDialogBusy });
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-dialog-open]').forEach(button => {
            button.setAttribute('aria-haspopup', 'dialog');
            button.setAttribute('aria-controls', button.dataset.dialogOpen);
            if (!button.hasAttribute('aria-expanded')) button.setAttribute('aria-expanded', 'false');
        });
        if (pendingOpener?.isConnected && openDialog(pendingOpener.dataset.dialogOpen, pendingOpener)) return;
        const dialog = document.querySelector('dialog[data-dialog-auto-open]');
        if (dialog && !document.querySelector('dialog[open]')) openDialog(dialog);
    });
})();
