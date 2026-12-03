(() => {
  'use strict';
  const escape = value => {
    const span = document.createElement('span'); span.textContent = String(value ?? ''); return span.innerHTML;
  };
  const base = document.body.dataset.site || '';
  const password = document.querySelector('#account-password');
  if (password) {
    const encoder = new TextEncoder();
    const validatePassword = () => {
      const bytes = encoder.encode(password.value).length;
      const invalidLength = password.value !== '' && (bytes < Number(password.dataset.minBytes) || bytes > Number(password.dataset.maxBytes));
      password.setCustomValidity(password.value.includes('\0') ? 'Passwords must be valid UTF-8 text without null bytes.' : (invalidLength ? password.dataset.passwordPolicy : ''));
    };
    password.addEventListener('input', validatePassword);
    password.form.addEventListener('submit', event => {
      validatePassword();
      if (!password.checkValidity()) { event.preventDefault(); password.reportValidity(); }
    });
    validatePassword();
  }
  const table = (element, options) => window.PPMS?.table ? window.PPMS.table(element, options) : new DataTable(element, options);
  const people = document.querySelector('#people-grid');
  if (people) {
    const grid = table(people, {
      processing: true, serverSide: true, order: [], searching: true,
      ajax: { url: people.dataset.source, data: data => { data.state = document.querySelector('#account-state-filter').value; } },
      columns: [
        { data: 'username', render: escape }, { data: 'email', render: escape },
        { data: 'groups', render: values => values.map(value => escape(value.replaceAll('_', ' '))).join(', ') },
        { data: 'departments', render: values => values.map(escape).join(', ') || '—' },
        { data: 'enabled', render: enabled => `<span class="status-badge status-${enabled ? 'submitted' : 'held'}">${enabled ? 'Active' : 'Disabled'}</span>` },
        { data: 'id', orderable: false, searchable: false, render: id => `<a class="btn btn-sm btn-outline-secondary" href="${base}/administration?user=${encodeURIComponent(id)}#account-editor">Edit account</a>` }
      ]
    });
    document.querySelector('#account-state-filter').addEventListener('change', () => grid.ajax.reload());
  }
  const master = document.querySelector('#master-data-grid');
  if (master) table(master, {
    processing: true, serverSide: true, order: [],
    ajax: master.dataset.source,
    columns: [
      { data: 'code', render: escape }, { data: 'name', render: escape },
      { data: 'active', render: active => `<span class="status-badge status-${Number(active) ? 'submitted' : 'held'}">${Number(active) ? 'Active' : 'Archived'}</span>` },
      { data: 'version', render: escape },
      { data: 'id', orderable: false, searchable: false, render: id => `<a class="btn btn-sm btn-outline-secondary" href="${base}/administration?type=${encodeURIComponent(master.dataset.type)}&master=${encodeURIComponent(id)}#master-editor">Edit</a>` }
    ]
  });
  if (location.hash === '#account-editor') document.querySelector('#account-editor')?.setAttribute('open', '');
})();
