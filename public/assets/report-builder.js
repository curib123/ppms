(() => {
  'use strict';
  const form = document.getElementById('report-builder-form');
  if (!form) return;
  const config = JSON.parse(document.getElementById('report-builder-data').textContent);
  const output = document.getElementById('report-mapping-json');
  const container = document.getElementById('report-rules');
  const error = document.getElementById('report-builder-error');
  const schemas = new Map();
  let mapping = JSON.parse(output.value);
  const element = (tag, cls, text) => {
    const node = document.createElement(tag); node.className = cls || '';
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const serialize = () => { output.value = JSON.stringify(mapping, null, 2); };
  function select(label, choices, value, onChange, parent) {
    const wrap = element('label', 'form-label mb-0'); wrap.append(element('span', 'd-block small mb-1', label));
    const control = element('select', 'form-select form-select-sm');
    control.setAttribute('aria-label', label);
    if(label === 'Form revision') control.dataset.searchable = '';
    else control.dataset.search = 'off';
    choices.forEach(([key, title]) => { const option = new Option(title, key); option.selected = String(value) === String(key); control.add(option); });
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
    selectNode.disabled = true;
    try {
      const source = await template(rule.form_version_id);
      if (!selectNode.isConnected) return;
      const schema = source?.schema || {};
      const candidates = rule.section === 'rows' ? [...(schema.columns || []), ...(schema.tables || []).flatMap(t => t.columns || [])] : schema[rule.section] || [];
      selectNode.replaceChildren(new Option('Choose source field', ''));
      candidates.forEach(f => { const option = new Option(f.label, f.key); option.selected = f.key === rule.field; selectNode.add(option); });
      selectNode.disabled = false;
    } catch(e) { error.textContent = e.message; error.classList.remove('d-none'); }
  }
  function render() {
    container.querySelectorAll('select').forEach(control => control.tomselect?.destroy());
    container.replaceChildren(); error.classList.add('d-none');
    Object.entries(config.metrics).forEach(([metric, [label, unit]]) => {
      const section = element('section', 'border rounded p-3 mb-3');
      const heading = element('div', 'd-flex justify-content-between align-items-center gap-2 mb-2');
      heading.append(element('h3', 'h6 mb-0', label + (unit ? ` (${unit})` : '')));
      const add = element('button','btn btn-sm btn-outline-secondary','Add source'); add.type = 'button';
      add.addEventListener('click', () => { (mapping[metric] ||= []).push({form_version_id:'',section:'rows',field:'',op:'SUM',factor:'1'}); serialize(); render(); });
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
        const factor=element('input','form-control form-control-sm');factor.inputMode='decimal';factor.value=rule.factor||'1';factor.disabled=rule.op!=='SUM';factor.setAttribute('aria-label',`${label} conversion factor`);factor.addEventListener('input',()=>{rule.factor=factor.value;serialize();});factorLabel.append(factor);row.append(factorLabel);
        const remove=element('button','btn btn-outline-secondary btn-sm','Remove source');remove.type='button';remove.addEventListener('click',()=>{mapping[metric].splice(index,1);serialize();render();});row.append(remove);section.append(row);fields(rule,fieldSelect);
      });
      container.append(section);
    });
    PPMS.enhanceSelects(container);
  }
  document.getElementById('report-reload').addEventListener('click',()=>{try{const value=JSON.parse(output.value);if(!value||Array.isArray(value)||typeof value!=='object')throw new Error('Expected a mapping object.');mapping=value;render();}catch(e){error.textContent=e.message;error.classList.remove('d-none');}});
  form.addEventListener('submit',event=>{serialize();const rules=Object.values(mapping).flat();if(!rules.length||rules.some(r=>!r.form_version_id||!r.field)){event.preventDefault();error.textContent='Choose a form revision and source field for every source before publishing.';error.classList.remove('d-none');error.scrollIntoView({block:'center'});}});
  render();
})();
