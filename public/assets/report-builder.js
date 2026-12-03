(() => {
  'use strict';
  const form = document.getElementById('report-builder-form');
  if (!form) return;
  const config = JSON.parse(document.getElementById('report-builder-data').textContent);
  const output = document.getElementById('report-mapping-json');
  const container = document.getElementById('report-rules');
  const error = document.getElementById('report-builder-error');
  const publish = document.getElementById('report-publish');
  const schemas = new Map();
  const sourceStates = new Map();
  let mapping, mappingLoaded = false, requestSequence = 0;
  const element = (tag, cls, text) => {
    const node = document.createElement(tag); node.className = cls || '';
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const serialize = () => { output.value = JSON.stringify(mapping, null, 2); };
  const showError = message => { error.textContent = message; error.classList.remove('d-none'); };
  const sourcesReady = () => [...sourceStates].every(([node, state]) => !node.isConnected || state === 'ready');
  const updatePublish = () => { publish.disabled = !mappingLoaded || !sourcesReady(); };
  function select(label, choices, value, onChange, parent) {
    const wrap = element('label', 'form-label mb-0'); wrap.append(element('span', 'd-block small mb-1', label));
    const control = element('select', 'form-select form-select-sm');
    control.setAttribute('aria-label', label);
    if(label === 'Form revision') control.dataset.searchable = '';
    else control.dataset.search = 'off';
    choices.forEach(([key, title]) => { const option = new Option(title, key); option.selected = String(value) === String(key); control.add(option); });
    if (value !== undefined && value !== '' && !choices.some(([key]) => String(key) === String(value))) {
      const missing = new Option(`Unavailable selection (${value})`, String(value)); missing.selected = true; control.add(missing);
    }
    control.addEventListener('change', () => { onChange(control.value); serialize(); });
    wrap.append(control); parent.append(wrap); return control;
  }
  async function template(id) {
    if (!id) return null;
    if (!schemas.has(String(id))) schemas.set(String(id), fetch(PPMS.url(`configuration/template/${encodeURIComponent(id)}/data`), {headers: {'Accept':'application/json'}}).then(async response => {
      if (!response.ok) throw new Error('Could not load the source fields.'); return response.json();
    }).catch(e => {schemas.delete(String(id)); throw e;}));
    return schemas.get(String(id));
  }
  async function fields(rule, selectNode) {
    const request = String(++requestSequence), revision = String(rule.form_version_id || ''), section = rule.section;
    selectNode.dataset.request = request;
    selectNode.disabled = true;
    selectNode.replaceChildren(new Option('Loading source fields…', ''));
    sourceStates.set(selectNode, 'loading'); updatePublish();
    const current = () => selectNode.isConnected && selectNode.dataset.request === request && String(rule.form_version_id || '') === revision && rule.section === section;
    try {
      const source = await template(revision);
      if (!current()) return;
      const schema = source?.schema || {};
      const candidates = section === 'rows' ? [...(schema.columns || []), ...(schema.tables || []).flatMap(t => t.columns || [])] : schema[section] || [];
      selectNode.replaceChildren(new Option('Choose source field', ''));
      candidates.forEach(f => { const option = new Option(f.label, f.key); option.selected = f.key === rule.field; selectNode.add(option); });
      if (rule.field && !candidates.some(f => f.key === rule.field)) {
        const missing = new Option(`Unavailable field (${rule.field})`, rule.field); missing.selected = true; selectNode.add(missing);
      }
      selectNode.disabled = false;
      sourceStates.set(selectNode, 'ready'); updatePublish();
    } catch(e) {
      if (!current()) return;
      sourceStates.set(selectNode, 'error');
      selectNode.replaceChildren(new Option('Source fields unavailable', ''));
      showError(e.message + ' Select the form revision again to retry.'); updatePublish();
    }
  }
  function render() {
    container.querySelectorAll('select').forEach(control => control.tomselect?.destroy());
    container.replaceChildren(); sourceStates.clear(); error.classList.add('d-none');
    Object.entries(config.metrics).forEach(([metric, [label, unit]]) => {
      const section = element('section', 'border rounded p-3 mb-3');
      const heading = element('div', 'd-flex justify-content-between align-items-center gap-2 mb-2');
      heading.append(element('h3', 'h6 mb-0', label + (unit ? ` (${unit})` : '')));
      const add = element('button','btn btn-sm btn-outline-secondary','Add source'); add.type = 'button';
      add.addEventListener('click', () => { const rules = mapping[metric] ||= []; rules.push({form_version_id:'',section:'rows',field:'',op:rules[0]?.op || 'SUM',factor:'1'}); serialize(); render(); });
      heading.append(add); section.append(heading);
      if (!mapping[metric]?.length) section.append(element('p','small text-secondary mb-0','No source configured. This column will stay blank.'));
      (mapping[metric] || []).forEach((rule, index) => {
        const row = element('div', 'report-rule d-grid gap-2 align-items-end mb-2');
        row.style.gridTemplateColumns = 'repeat(auto-fit,minmax(150px,1fr))';
        const fieldSelect = element('select','form-select form-select-sm'); fieldSelect.setAttribute('aria-label', `${label} source field`);
        // Source choices arrive asynchronously; keep this control native so a refresh cannot leave a stale selection widget.
        fieldSelect.dataset.search = 'off';
        select('Form revision', [['','Choose form'],...config.templates.map(t => [t.id, `${t.document_number} · ${t.title} · v${t.revision}`])], rule.form_version_id, value => {rule.form_version_id = value; rule.field=''; fields(rule,fieldSelect);}, row);
        select('Section',[['header','Header'],['rows','Table rows'],['summary','Summary']],rule.section,value => {rule.section=value;rule.field='';fields(rule,fieldSelect);},row);
        const fieldLabel = element('label','form-label mb-0');fieldLabel.append(element('span','d-block small mb-1','Source field'),fieldSelect);row.append(fieldLabel);
        fieldSelect.addEventListener('change',()=>{rule.field=fieldSelect.value;serialize();});
        select('Calculation',[['SUM','Sum'],['COUNT','Count observations'],['DISTINCT','Count unique values'],['TEXT','Combine text']],rule.op,value=>{(mapping[metric]||[]).forEach(r=>r.op=value);serialize();render();},row);
        const factorLabel=element('label','form-label mb-0');factorLabel.append(element('span','d-block small mb-1','Conversion factor'));
        const factor=element('input','form-control form-control-sm');factor.inputMode='decimal';factor.value=rule.factor??'1';factor.disabled=rule.op!=='SUM';factor.setAttribute('aria-label',`${label} conversion factor`);factor.addEventListener('input',()=>{rule.factor=factor.value;serialize();});factorLabel.append(factor);row.append(factorLabel);
        const remove=element('button','btn btn-outline-secondary btn-sm','Remove source');remove.type='button';remove.addEventListener('click',()=>{mapping[metric].splice(index,1);serialize();render();});row.append(remove);section.append(row);fields(rule,fieldSelect);
      });
      container.append(section);
    });
    PPMS.enhanceSelects(container);
    updatePublish();
  }
  function read() {
    try {
      const value = JSON.parse(output.value);
      if (!value || Array.isArray(value) || typeof value !== 'object') throw new Error('Expected a mapping object.');
      for (const [metric, rules] of Object.entries(value)) {
        if (!Object.hasOwn(config.metrics, metric) || !Array.isArray(rules)) throw new Error('Each report metric needs an array of sources.');
        if (rules.some(rule => !rule || Array.isArray(rule) || typeof rule !== 'object' || ['form_version_id','section','field','op','factor'].some(key => rule[key] !== undefined && !['string','number'].includes(typeof rule[key])))) throw new Error('Report sources must be objects with scalar field choices.');
      }
      mapping = value; mappingLoaded = true; render();
    } catch(e) {
      mappingLoaded = false;
      container.querySelectorAll('select').forEach(control => control.tomselect?.destroy());
      container.replaceChildren(); sourceStates.clear();
      showError(e.message + ' Correct the advanced mapping definition and load it again.'); updatePublish();
    }
  }
  document.getElementById('report-reload').addEventListener('click', read);
  form.addEventListener('submit', event => {
    if (!mappingLoaded || !sourcesReady()) { event.preventDefault(); showError('Load the current source fields before publishing.'); return; }
    serialize();
    const rules = Object.values(mapping).flat();
    if (!rules.length || rules.some(r => !r.form_version_id || !r.field)) {
      event.preventDefault(); showError('Choose a form revision and source field for every source before publishing.'); error.scrollIntoView({block:'center'});
    }
  });
  read();
})();
