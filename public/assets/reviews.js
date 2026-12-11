(() => {
  'use strict';
  const reviews = document.getElementById('reviews-grid');
  if (reviews) {
    const text = value => { const node = document.createElement('span');node.textContent=value ?? '';return node.innerHTML; };
    const table = PPMS.table(reviews, {serverSide:true,processing:true,order:[[2,'desc']],orderMulti:false,ajax:{url:PPMS.url('reviews/grid'),data:p=>{p.status=document.getElementById('review-filter').value;}},columns:[
      {data:'document_number',render:text},{data:'title',render:text},{data:'production_date',render:text},
      {data:'review_status',render:value=>text(!value || value === 'pending' ? 'Awaiting review' : value.replaceAll('_', ' ').replace(/^./, char => char.toUpperCase()))},
      {data:'next_reviewer',orderable:false,render:value=>text(value || '—')},
      {data:'id',orderable:false,render:id=>`<a class="btn btn-sm btn-outline-primary" href="${PPMS.url('production/record/'+encodeURIComponent(id))}">Open record</a>`}
    ]});
    document.getElementById('review-filter').addEventListener('change',()=>table.ajax.reload());
  }
})();
