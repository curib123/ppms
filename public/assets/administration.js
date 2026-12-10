(() => {
  'use strict';
  const escape = value => {
    const span = document.createElement('span');
    span.textContent = String(value ?? '');
    return span.innerHTML;
  };
  const base = document.body.dataset.site || '';
  const accountEditor = document.getElementById('account-editor');
  accountEditor?.addEventListener('ppms:record-editor-loaded', () => {
    const password = accountEditor.querySelector('#account-password');
    const encoder = new TextEncoder();
    const minBytes = Number(password.dataset.minBytes);
    const maxBytes = Number(password.dataset.maxBytes);
    const validatePassword = () => {
      const bytes = encoder.encode(password.value).length;
      const invalidLength = password.value !== '' && (bytes < minBytes || bytes > maxBytes);
      let message = '';
      if (password.value.includes('\0')) {
        message = 'Passwords must be valid UTF-8 text without null bytes.';
      } else if (invalidLength) {
        message = password.dataset.passwordPolicy;
      }
      password.setCustomValidity(message);
    };
    password.addEventListener('input', validatePassword);
    password.form.addEventListener('submit', event => {
      validatePassword();
      if (!password.checkValidity()) {
        event.preventDefault();
        password.reportValidity();
      }
    });
    validatePassword();
  });
  const table = (element, options) => window.PPMS?.table ? window.PPMS.table(element, options) : new DataTable(element, options);
  const refreshGrid = (grid, focus) => {
    // A row can open before DataTables' search debounce runs. Commit the visible
    // query before reloading, otherwise its search event restores the old query.
    const search = grid.table().container().querySelector('.dt-search input');
    if (search && search.value !== grid.search()) {
      grid.search(search.value);
      grid.page('first');
    }
    const opener = focus?.table === grid.table().node() ? focus.opener : null;
    grid.ajax.reload(() => {
      if (!opener) return;
      const active = document.activeElement;
      // A user may have moved to a stable control while the rows were loading.
      if (active !== document.body && active !== opener && active?.isConnected) return;
      const replacement = [...grid.table().node().querySelectorAll('a[data-editor-link]')]
        .find(link => link.href === opener.href);
      (replacement || search)?.focus({ preventScroll: true });
    }, false);
  };
  const people = document.querySelector('#people-grid');
  if (people) {
    const accountState = document.querySelector('#account-state-filter');
    const grid = table(people, {
      processing: true,
      serverSide: true,
      order: [],
      searching: true,
      ajax: {
        url: people.dataset.source,
        data: data => {
          data.state = accountState.value;
        },
      },
      columns: [
        { data: 'username', render: escape },
        { data: 'email', render: escape },
        { data: 'role_titles', render: values => values.map(escape).join(', ') },
        { data: 'departments', render: values => values.map(escape).join(', ') || '—' },
        { data: 'enabled', render: enabled => `<span class="status-badge status-${enabled ? 'submitted' : 'held'}">${enabled ? 'Active' : 'Disabled'}</span>` },
        { data: 'id', orderable: false, searchable: false, render: id => `<a class="btn btn-sm btn-outline-secondary" data-editor-link="account-editor" aria-haspopup="dialog" href="${base}/administration?user=${encodeURIComponent(id)}#account-editor">Edit account</a>` }
      ]
    });
    accountState.addEventListener('change', () => grid.ajax.reload());
    document.addEventListener('ppms:record-editor-saved', event => refreshGrid(grid, event.detail));
  }
  const master = document.querySelector('#master-data-grid');
  if (master) {
    const grid = table(master, {
      processing: true, serverSide: true, order: [],
      ajax: master.dataset.source,
      columns: [
        { data: 'code', render: escape }, { data: 'name', render: escape },
        { data: 'active', render: active => `<span class="status-badge status-${Number(active) ? 'submitted' : 'held'}">${Number(active) ? 'Active' : 'Archived'}</span>` },
        { data: 'version', render: escape },
        { data: 'id', orderable: false, searchable: false, render: id => `<a class="btn btn-sm btn-outline-secondary" data-editor-link="master-editor" aria-haspopup="dialog" href="${base}/administration?type=${encodeURIComponent(master.dataset.type)}&master=${encodeURIComponent(id)}#master-editor">Edit</a>` }
      ]
    });
    document.addEventListener('ppms:record-editor-saved', event => refreshGrid(grid, event.detail));
  }
})();
