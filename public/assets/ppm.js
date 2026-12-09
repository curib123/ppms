'use strict';
document.addEventListener('DOMContentLoaded', () => {
    const $ = id => document.getElementById(id);
    const site = document.body.dataset.site || '';
    const url = path => site + '/' + path.replace(/^\/+/, '');
    const create = (tag, text, className) => {
        const e = document.createElement(tag);
        if (text !== undefined) e.textContent = text;
        if (className) e.className = className;
        return e;
    };
    // DataTables is for management grids, not editable production documents.
    if (typeof DataTable !== 'undefined') {
        const safe = DataTable.render.text();
        if ($('records-grid')) PPMS.table('#records-grid', {
            processing:true,serverSide:true,ajax:url('grid/records'),pageLength:25,order:[[2,'desc']],
            columns:[
                {data:'document_number',render:safe},{data:'title',render:safe},
                {data:'production_date',render:safe},{data:'status',render:(value,type)=>type==='display'?PPMS.badge(value):value},
                {data:'id',orderable:false,searchable:false,render:(id,type)=>{
                    if(type!=='display')return id;
                    const a=create('a','Open','btn btn-sm btn-outline-secondary');a.href=url('production/record/'+encodeURIComponent(id));return a.outerHTML;
                }}
            ]
        });
        if ($('templates-grid')) PPMS.table('#templates-grid',{pageLength:25,order:[[0,'asc']]});
        if ($('report-grid')) PPMS.table('#report-grid',{pageLength:25,order:[[2,'desc']]});
        document.querySelectorAll('.simple-grid').forEach(table=>PPMS.table(table,{pageLength:25}));
        if($('audit-grid'))PPMS.table('#audit-grid',{processing:true,serverSide:true,ordering:false,ajax:url('audit/grid'),columns:['id','user_id','action','target','payload','created_at'].map(data=>({data,render:safe}))});
    } else if ($('records-grid')) {
        const e=create('p','UI assets are missing. Run php tools/assets.php on the server.','alert alert-warning');
        $('records-grid').before(e);
    }
});
