/* Versioned quality criteria builder; acceptance rules are validated by the server. */
(() => {
  'use strict';
  const form = document.querySelector('#specification-form');
  if (!form) return;
  const container = document.querySelector('#quality-criteria');
  const specifications = JSON.parse(document.querySelector('#quality-specifications')?.textContent || '[]');
  const revisions = JSON.parse(document.querySelector('#quality-specification-revisions')?.textContent || '[]');
  const material = document.querySelector('#spec-material');
  let sequence = 0;

  const element = (tag, attributes = {}, text = '') => {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attributes)) node.setAttribute(key, value);
    if (text) node.textContent = text;
    return node;
  };

  function field(parent, label, input, className = 'col-md-4') {
    const wrapper = element('div', { class: className });
    wrapper.append(element('label', { class: 'form-label', for: input.id }, label), input);
    parent.append(wrapper);
    return wrapper;
  }

  function renumber() {
    container.querySelectorAll('[data-criterion]').forEach((card, index) => {
      card.querySelector('[data-check-title]').textContent = `Check ${index + 1}`;
      card.querySelectorAll('[data-property]').forEach(input => {
        input.name = `criteria[${index}][${input.dataset.property}]`;
      });
    });
  }

  function addCriterion(initial = {}) {
    const number = ++sequence;
    const card = element('fieldset', { class: 'border rounded-3 p-3 mb-3', 'data-criterion': '', 'aria-labelledby': `quality-check-${number}` });
    const heading = element('div', { class: 'd-flex justify-content-between align-items-center mb-3' });
    heading.append(element('h4', { id: `quality-check-${number}`, class: 'fs-6 fw-semibold mb-0 w-auto', 'data-check-title': '' }));
    const buttons = element('div', { class: 'd-flex gap-1' });
    for (const [text, direction] of [['Move up', -1], ['Move down', 1], ['Remove', 0]]) {
      const button = element('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary' }, text);
      button.addEventListener('click', () => {
        if (direction === -1 && card.previousElementSibling) container.insertBefore(card, card.previousElementSibling);
        else if (direction === 1 && card.nextElementSibling) container.insertBefore(card.nextElementSibling, card);
        else if (direction === 0) card.remove();
        renumber();
      });
      buttons.append(button);
    }
    heading.append(buttons);
    card.append(heading);
    const row = element('div', { class: 'row g-3' });
    const input = (property, type = 'text') => {
      const node = element('input', { id: `criterion-${number}-${property}`, class: 'form-control', type, 'data-property': property });
      node.value = initial[property] ?? '';
      return node;
    };
    const key = input('key');
    key.type = 'hidden';
    key.value = initial.key || `check_${number}_${Date.now().toString(36)}`;
    card.append(key);
    const label = input('label');
    label.required = true; label.maxLength = 120;
    field(row, 'Check name', label, 'col-md-6');
    const type = element('select', { id: `criterion-${number}-type`, class: 'form-select', 'data-property': 'type', 'data-search': 'off' });
    type.append(element('option', { value: 'decimal' }, 'Numeric limits'), element('option', { value: 'select' }, 'Accepted choices'));
    type.value = initial.type || 'decimal';
    field(row, 'Check type', type, 'col-md-3');
    const unit = input('unit'); unit.maxLength = 30;
    field(row, 'Unit', unit, 'col-md-3');
    const minimum = input('min', 'number'); minimum.step = '0.000001';
    const maximum = input('max', 'number'); maximum.step = '0.000001';
    const minWrapper = field(row, 'Minimum accepted', minimum, 'col-md-6');
    const maxWrapper = field(row, 'Maximum accepted', maximum, 'col-md-6');
    const options = element('textarea', { id: `criterion-${number}-options`, class: 'form-control', rows: '3', 'data-property': 'options', placeholder: 'One accepted value per line' });
    options.value = (initial.options || []).join('\n');
    const optionsWrapper = field(row, 'Accepted results', options, 'col-12');
    optionsWrapper.append(element('div', { class: 'form-text' }, 'Inspectors can enter a different observed value; the result will fail this check.'));
    const refresh = () => {
      const numeric = type.value === 'decimal';
      minWrapper.hidden = maxWrapper.hidden = !numeric;
      minimum.disabled = maximum.disabled = !numeric;
      optionsWrapper.hidden = numeric; options.disabled = numeric; options.required = !numeric;
    };
    type.addEventListener('change', refresh);
    refresh();
    card.append(row); container.append(card); renumber();
    return card;
  }

  function updateExpectedRevision() {
    const matching = revisions.filter(spec => String(spec.material_id) === material.value);
    document.querySelector('#spec-expected').value = matching.reduce((max, spec) => Math.max(max, Number(spec.revision)), 0);
  }

  document.querySelector('#add-quality-criterion').addEventListener('click', () => {
    const card = addCriterion(); card.querySelector('[data-property="label"]').focus();
  });
  material.addEventListener('change', updateExpectedRevision);
  document.querySelectorAll('[data-revise-spec]').forEach(button => button.addEventListener('click', () => {
    const spec = specifications.find(item => String(item.id) === button.dataset.reviseSpec);
    if (!spec) return;
    if (material.tomselect) material.tomselect.setValue(String(spec.material_id));
    else material.value = String(spec.material_id);
    for (const [id, value] of Object.entries({ 'spec-title': spec.title, 'spec-document': spec.document_number, 'spec-revision': '', 'spec-effective': '', 'spec-description': spec.description })) document.getElementById(id).value = value;
    container.replaceChildren();
    JSON.parse(spec.criteria_json).forEach(addCriterion);
    updateExpectedRevision();
    document.querySelector('#specification-editor').scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    document.querySelector('#spec-revision').focus({ preventScroll: true });
  }));
  form.addEventListener('submit', event => {
    if (!container.querySelector('[data-criterion]')) {
      event.preventDefault();
      addCriterion().querySelector('[data-property="label"]').focus();
      return;
    }
    renumber();
  });
  addCriterion(); updateExpectedRevision();
})();
