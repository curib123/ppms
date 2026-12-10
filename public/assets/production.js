'use strict';

(() => {
    const dialog = document.getElementById('new-record-dialog');
    const search = document.getElementById('template-picker-search');
    if (!dialog || !search) return;

    const choices = [...dialog.querySelectorAll('[data-template-choice]')]
        .map(node => ({node, text: node.textContent.toLocaleLowerCase()}));
    const status = document.getElementById('template-picker-status');
    const empty = document.getElementById('template-picker-empty');

    function filter() {
        const query = search.value.trim().toLocaleLowerCase();
        const words = query.split(/\s+/).filter(Boolean);
        let visible = 0;
        for (const choice of choices) {
            choice.node.hidden = !words.every(word => choice.text.includes(word));
            if (!choice.node.hidden) visible++;
        }
        empty.hidden = visible > 0;
        status.textContent = `${visible} ${visible === 1 ? 'form' : 'forms'} ${query ? 'found' : 'available'}`;
    }

    search.addEventListener('input', filter);
    document.getElementById('template-picker-clear').addEventListener('click', () => {
        search.value = '';
        filter();
        search.focus();
    });
    dialog.addEventListener('close', () => {
        search.value = '';
        filter();
    });
    filter();
})();
