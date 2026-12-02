(() => {
  'use strict';
  const items = document.getElementById('dispatch-items');
  if (items) {
    const template = document.getElementById('dispatch-item-template');
    const addButton = document.getElementById('dispatch-add-item');
    const renumber = () => {
      [...items.children].forEach((row, index) => {
        row.querySelectorAll('[data-field]').forEach(control => control.name = `items[${index}][${control.dataset.field}]`);
        row.querySelector('[data-remove-item]').disabled = items.children.length === 1;
      });
      addButton.disabled = items.children.length >= 100;
    };
    function add() {
      const node = template.content.firstElementChild.cloneNode(true);
      node.querySelector('[data-remove-item]').addEventListener('click', () => {
        node.querySelectorAll('select').forEach(select => select.tomselect?.destroy());node.remove();renumber();
      });
      items.append(node);renumber();PPMS.enhanceSelects(node);
    }
    addButton.addEventListener('click', add);add();
  }
  const reviews = document.getElementById('reviews-grid');
  if (reviews) {
    const text = value => { const node = document.createElement('span');node.textContent=value ?? '';return node.innerHTML; };
    const table = PPMS.table(reviews, {serverSide:true,processing:true,ajax:{url:PPMS.url('reviews/grid'),data:p=>{p.status=document.getElementById('review-filter').value;}},columns:[
      {data:'document_number',render:text},{data:'title',render:text},{data:'production_date',render:text},
      {data:'review_status',render:value=>text(value || 'Awaiting review')},
      {data:'id',orderable:false,render:id=>`<a class="btn btn-sm btn-outline-primary" href="${PPMS.url('production/record/'+encodeURIComponent(id))}">Open record</a>`}
    ]});
    document.getElementById('review-filter').addEventListener('change',()=>table.ajax.reload());
  }
})();
