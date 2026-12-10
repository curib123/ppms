'use strict';

(() => {
    const dialog = document.getElementById('conflict-editor');
    if (!dialog) return;
    const form = document.getElementById('conflict-resolution-form');
    const issue = document.getElementById('conflict-editor-message');
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-conflict-action]');
        if (!button) return;
        form.reset();
        form.action = button.dataset.conflictAction;
        issue.textContent = button.dataset.conflictMessage;
        dialog.showModal();
        document.getElementById('conflict-editor-title').focus();
    });
    document.querySelectorAll('[data-conflict-action]').forEach(button => { button.disabled = false; });
})();
