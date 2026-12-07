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
    // Display names for lot states. "Available" covers lots nobody has held; QA inspection is optional.
    const AVAILABILITY={available:'Available',held:'On hold',rejected:'Rejected'};
    const INSPECTION={not_inspected:'Not inspected',pending:'Inspection pending',passed:'Passed',failed:'Failed'};
    const plain=value=>value===null||value===undefined||value===''?'—':String(value).replace(/(\.\d*?[1-9])0+$|\.0+$/,'$1');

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
        if ($('lots-grid')) {
            // Lots are browsed here, next to the genealogy. Availability is what production honours;
            // the inspection result is optional QA information and "not inspected" is never a pass.
            const table=$('lots-grid');
            const text=(value,className)=>create('span',value,className).outerHTML;
            const stamp=(value,labels)=>create('span',labels[value]||String(value||'—').replaceAll('_',' '),'status-badge status-'+String(value||'').replace(/[^a-z0-9_-]/gi,'')).outerHTML;
            PPMS.table(table,{
                processing:true,serverSide:true,ajax:url('grid/lots'),pageLength:25,order:[[0,'asc']],
                columns:[
                    {data:'code',render:(value,type,row)=>{
                        if(type!=='display')return value;
                        const box=create('div');box.append(create('strong',value));
                        if(row.supplier_code)box.append(create('span','Supplier code '+row.supplier_code,'cell-secondary'));
                        return box.outerHTML;
                    }},
                    {data:'material',render:safe},
                    {data:'document_number',render:(value,type,row)=>{
                        if(type!=='display')return value;
                        if(!row.record_id)return text('—','text-secondary');
                        const a=create('a',(value||'Production record')+(row.production_date?' · '+row.production_date:''));a.href=url('production/record/'+encodeURIComponent(row.record_id));return a.outerHTML;
                    }},
                    {data:'quantity',render:(value,type,row)=>type==='display'?text(plain(value)+' '+row.unit):value},
                    {data:'availability',render:(value,type)=>type==='display'?stamp(value,AVAILABILITY):value},
                    {data:'inspection_status',render:(value,type)=>type==='display'?stamp(value,INSPECTION):value},
                    {data:'expires_on',render:(value,type)=>type==='display'?text(value||'—'):value},
                    {data:'id',orderable:false,searchable:false,render:(id,type)=>{
                        if(type!=='display')return id;
                        const div=create('div',undefined,'d-flex flex-wrap gap-2');
                        const a=create('a','Trace','btn btn-sm btn-outline-secondary');a.href=url('traceability')+'?root='+encodeURIComponent(id);div.append(a);
                        if(table.dataset.canQuality==='1'){
                            const q=create('a','Inspect','btn btn-sm btn-outline-primary');q.href=url('quality')+'?lot='+encodeURIComponent(id);div.append(q);
                        }
                        return div.outerHTML;
                    }}
                ]
            });
        }
        if ($('templates-grid')) PPMS.table('#templates-grid',{pageLength:25,order:[[0,'asc']]});
        if ($('report-grid')) PPMS.table('#report-grid',{pageLength:25,order:[[2,'desc']]});
        document.querySelectorAll('.simple-grid').forEach(table=>PPMS.table(table,{pageLength:25}));
        if($('audit-grid'))PPMS.table('#audit-grid',{processing:true,serverSide:true,ordering:false,ajax:url('audit/grid'),columns:['id','user_id','action','target','payload','created_at'].map(data=>({data,render:safe}))});
    } else if ($('records-grid') || $('lots-grid')) {
        const e=create('p','UI assets are missing. Run php tools/assets.php on the server.','alert alert-warning');
        ($('records-grid')||$('lots-grid')).before(e);
    }

    // Stateful BFS pages: preserve prior graph elements, display all edges,
    // and require a restart on stale / expired traversal cursor.
    const trace=$('trace-controls');
    if(trace){
        let root=trace.dataset.root||'',cursor=null,direction='backward',busy=false,epoch=0,cy=null;
        const nodes=new Map(),edges=new Map();
        document.addEventListener('ppms:theme',()=>{if(cy)cy.style().selector('node').style('color',getComputedStyle(document.documentElement).getPropertyValue('--muted').trim()).update();});
        const status=$('trace-status'),list=$('trace-list'),relations=$('trace-edges'),more=$('trace-more');
        const detail=$('trace-detail'), start=$('trace-start');
        const setStatus=text=>{status.textContent=text;};
        async function json(path){
            const r=await fetch(path,{headers:{Accept:'application/json'},credentials:'same-origin'});
            if(!r.ok){let msg='Request failed ('+r.status+').';try{msg=(await r.json()).message||msg;}catch{}throw new Error(msg);}
            return r.json();
        }
        function selectRoot(id,label){
            root=id;start.disabled=false;cursor=null;more.hidden=true;setStatus('Selected: '+label+'. Choose a direction.');
        }
        function inspect(n){
            detail.replaceChildren();
            const title=create('strong',n.code+' — '+n.material);
            const p=create('p','Remaining: '+plain(n.quantity)+' '+n.unit+' · '+(AVAILABILITY[n.availability]||n.availability)+' · '+(INSPECTION[n.inspection_status]||n.inspection_status)+' · Expires: '+(n.expires_on||'not set'),'mb-1');
            detail.append(title,p);
            if(n.record_id){
                const a=create('a',(n.document_number||'Production record')+(n.production_date?' · '+n.production_date:''));a.href=url('production/record/'+encodeURIComponent(n.record_id));
                const made=create('div','Made by: ');made.append(a);detail.append(made);
            }
            detail.append(create('div','Lot ID: '+n.id));
        }
        function reset(){
            nodes.clear();edges.clear();list.replaceChildren();relations.replaceChildren();detail.textContent='Select a node to view details.';
            if(cy){cy.destroy();cy=null;}
            if(typeof cytoscape==='function'){
                cy=cytoscape({container:$('trace-graph'),elements:[],style:[
                    {selector:'node',style:{label:'data(label)','text-wrap':'wrap','text-max-width':120,'font-size':10,'background-color':'#b42332','color':getComputedStyle(document.documentElement).getPropertyValue('--muted').trim(),'text-valign':'bottom','text-margin-y':6,width:32,height:32}},
                    {selector:'node[availability = "held"], node[availability = "rejected"]',style:{'background-color':'#d95b69'}},
                    {selector:'edge',style:{width:1.5,'line-color':'#94a3b8','target-arrow-color':'#94a3b8','target-arrow-shape':'triangle','curve-style':'bezier'}},
                    {selector:':selected',style:{'border-width':3,'border-color':'#172033'}}
                ],layout:{name:'grid'}});
                cy.on('tap','node',e=>{const n=nodes.get(e.target.id());if(n)inspect(n);});
            }else $('trace-graph').textContent='Graph asset missing. The accessible lot list remains available.';
        }
        async function load(first){
            if(busy||!root)return;
            if(first){epoch++;cursor=null;direction=$('trace-direction').value;reset();}
            const current=epoch;busy=true;start.disabled=true;more.disabled=true;setStatus('Loading trace page…');
            try{
                const p=new URLSearchParams({limit:'100'});if(cursor)p.set('cursor',cursor);
                const page=await json(url('traceability/page/'+encodeURIComponent(root)+'/'+direction)+'?'+p);
                if(current!==epoch)return;
                const elements=[];
                for(const n of page.nodes){
                    if(nodes.has(n.id))continue;nodes.set(n.id,n);
                    const b=create('button',n.code+' · '+n.material+' · '+(AVAILABILITY[n.availability]||n.availability)+' · '+(INSPECTION[n.inspection_status]||n.inspection_status),'btn btn-sm btn-outline-secondary');
                    b.type='button';b.addEventListener('click',()=>{inspect(n);if(cy)cy.getElementById(n.id).select();});list.append(b);
                    elements.push({data:{id:n.id,label:n.code,availability:n.availability}});
                }
                for(const e of page.edges){
                    if(edges.has(String(e.id)))continue;edges.set(String(e.id),e);
                    const a=create('a','Source production record');a.href=url('production/record/'+encodeURIComponent(e.record_id));
                    const line=create('div',undefined,'edge-row');line.append(create('div',(nodes.get(e.parent_lot_id)?.code||e.parent_lot_id)+' → '+(nodes.get(e.child_lot_id)?.code||e.child_lot_id)),a);relations.append(line);
                    elements.push({data:{id:'edge-'+e.id,source:e.parent_lot_id,target:e.child_lot_id}});
                }
                if(cy&&elements.length){cy.add(elements);cy.layout({name:'breadthfirst',directed:true,spacingFactor:1.4,padding:30,animate:false}).run();}
                cursor=page.next_cursor;
                $('trace-count').textContent=nodes.size+' lots · '+edges.size+' relationships';
                more.hidden=!page.has_more;setStatus(page.has_more?'More relationships available.':'Trace complete.');
            }catch(e){cursor=null;more.hidden=true;setStatus(e.message+' Restart tracing if needed.');}
            finally{busy=false;start.disabled=!root;more.disabled=false;}
        }
        $('trace-search-form').addEventListener('submit',async e=>{
            e.preventDefault();if(busy)return;
            const results=$('trace-results');results.replaceChildren();setStatus('Searching…');
            try{
                const matches=await json(url('traceability/search')+'?'+new URLSearchParams({code:$('trace-code').value.trim()}));
                if(!matches.length)results.append(create('p','No matching lots.','text-secondary'));
                for(const m of matches){const b=create('button',m.code+' · '+m.material+' · '+(AVAILABILITY[m.availability]||m.availability),'btn btn-sm btn-outline-secondary me-2 mb-1');b.type='button';b.addEventListener('click',()=>{if(!busy)selectRoot(m.id,m.code);});results.append(b);}
                setStatus(matches.length+' matching lot(s). Select the relevant lot.');
            }catch(e){setStatus(e.message);}
        });
        start.addEventListener('click',()=>load(true));more.addEventListener('click',()=>load(false));
        $('trace-direction').addEventListener('change',()=>{cursor=null;more.hidden=true;if(root)setStatus('Direction changed. Start a new trace.');});
        if(root){start.disabled=false;load(true);}
    }
});
