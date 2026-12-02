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
    $('menu-toggle')?.addEventListener('click', () => $('sidebar')?.classList.toggle('open'));

    // DataTables is for management grids, not editable production documents.
    if (typeof DataTable !== 'undefined') {
        const safe = DataTable.render.text();
        if ($('records-grid')) new DataTable('#records-grid', {
            processing:true,serverSide:true,ajax:url('grid/records'),pageLength:25,order:[[2,'desc']],
            columns:[
                {data:'document_number',render:safe},{data:'title',render:safe},
                {data:'production_date',render:safe},{data:'status',render:safe},
                {data:'id',orderable:false,searchable:false,render:(id,type)=>{
                    if(type!=='display')return id;
                    const a=create('a','Open');a.href=url('production/record/'+encodeURIComponent(id));return a.outerHTML;
                }}
            ]
        });
        if ($('lots-grid')) {
            const table=$('lots-grid');
            new DataTable(table,{
                processing:true,serverSide:true,ajax:url('grid/lots'),pageLength:25,
                columns:[
                    {data:'code',render:safe},{data:'material',render:safe},{data:'quantity',render:safe},
                    {data:'unit',render:safe},{data:'quality_status',render:safe},{data:'expires_on',defaultContent:'—',render:safe},
                    {data:'id',orderable:false,searchable:false,render:(id,type)=>{
                        if(type!=='display')return id;
                        const div=create('div',undefined,'d-flex gap-2');
                        const a=create('a','Trace','btn btn-sm btn-outline-secondary');a.href=url('traceability')+'?root='+encodeURIComponent(id);div.append(a);
                        if(table.dataset.canQuality==='1'){
                            const b=create('button','Quality','btn btn-sm btn-outline-primary quality-action');
                            b.type='button';b.dataset.lot=id;div.append(b);
                        }
                        return div.outerHTML;
                    }}
                ]
            });
            table.addEventListener('click',event=>{
                const b=event.target.closest('.quality-action');
                if(b&&$('quality-form')&&typeof bootstrap!=='undefined'){
                    $('quality-form').action=url('inventory/quality/'+encodeURIComponent(b.dataset.lot));
                    bootstrap.Modal.getOrCreateInstance($('quality-modal')).show();
                }
            });
        }
        if ($('templates-grid')) new DataTable('#templates-grid',{pageLength:25,order:[[0,'asc']]});
        if ($('report-grid')) new DataTable('#report-grid',{pageLength:25,order:[[2,'desc']]});
        document.querySelectorAll('.simple-grid').forEach(table=>new DataTable(table,{pageLength:25}));
        if($('audit-grid'))new DataTable('#audit-grid',{processing:true,serverSide:true,ordering:false,ajax:url('audit/grid'),columns:['id','user_id','action','target','payload','created_at'].map(data=>({data,render:safe}))});
    } else if ($('records-grid') || $('lots-grid')) {
        const e=create('p','UI assets are missing. Run php tools/assets.php on the server.','alert alert-warning');
        ($('records-grid')||$('lots-grid')).before(e);
    }

    // A document layout, not a DataTable. Reindex dynamic rows and send one
    // JSON payload so PHP max_input_vars cannot silently truncate a wide form.
    const body=$('record-rows'), form=$('record-form');
    function reindex(){
        if(!body)return;
        Array.from(body.rows).forEach((row,i)=>{
            row.querySelector('.row-no').textContent=String(i+1);
            row.querySelectorAll('[name]').forEach(input=>input.name=input.name.replace(/^rows\[[^\]]+\]/,'rows['+i+']'));
        });
    }
    $('add-row')?.addEventListener('click',()=>{
        if(body.rows.length>=500){alert('A record supports up to 500 rows.');return;}
        body.append($('row-template').content.cloneNode(true));reindex();
    });
    body?.addEventListener('click',e=>{
        if(e.target.closest('.remove-row')){e.target.closest('tr').remove();reindex();}
    });
    if(form){
        let dirty=false;
        form.addEventListener('input',()=>{dirty=true;});
        form.addEventListener('change',()=>{dirty=true;});
        $('add-row')?.addEventListener('click',()=>{dirty=true;});
        body?.addEventListener('click',e=>{if(e.target.closest('.remove-row'))dirty=true;});
        $('submit-record')?.addEventListener('submit',e=>{
            if(dirty){e.preventDefault();alert('Save your latest changes before submission.');}
            else if(!confirm('Submit this saved record as official production data?'))e.preventDefault();
        });
        form.addEventListener('submit',()=>{
            reindex();
            const data={header:{},rows:[]};
            const names=['id','form_version_id','version','production_date','operation_id'];
            const controls=Array.from(form.querySelectorAll('input[name],select[name],textarea[name]'));
            for(const input of controls){
                const name=input.name;
                if(names.includes(name)){data[name]=input.value;input.disabled=true;continue;}
                let m=name.match(/^header\[([^\]]+)\]$/);
                if(m){data.header[m[1]]=input.value;input.disabled=true;continue;}
                m=name.match(/^rows\[(\d+)\]\[([^\]]+)\]$/);
                if(m){const i=Number(m[1]);data.rows[i]??={};data.rows[i][m[2]]=input.value;input.disabled=true;}
            }
            const payload=create('input');payload.type='hidden';payload.name='record_json';payload.value=JSON.stringify(data);form.append(payload);
            dirty=false;
        });
    }
    let zoom=1;
    function applyZoom(){if($('document'))$('document').style.zoom=String(zoom);if($('zoom-level'))$('zoom-level').textContent=Math.round(zoom*100)+'%';}
    $('zoom-in')?.addEventListener('click',()=>{zoom=Math.min(2,zoom+.1);applyZoom();});
    $('zoom-out')?.addEventListener('click',()=>{zoom=Math.max(.5,zoom-.1);applyZoom();});
    $('fullscreen')?.addEventListener('click',()=>{const w=$('document-wrapper');if(w?.requestFullscreen)w.requestFullscreen().catch(()=>alert('Fullscreen is unavailable in this browser.'));});
    $('exit-fullscreen')?.addEventListener('click',()=>{if(document.fullscreenElement)document.exitFullscreen();});

    // Lightweight visual schema builder. The canonical schema remains JSON.
    const builder=$('visual-builder'), schemaInput=$('schema-json');
    if(builder&&schemaInput){
        const types=['text','decimal','number','date','time','select','lot_reference','supplier_reference','equipment_reference','location_reference','boolean'];
        let schema, dragging=null;
        const write=()=>{schemaInput.value=JSON.stringify(schema,null,2);};
        const read=()=>{
            try{
                const value=JSON.parse(schemaInput.value);
                if(!value||!Array.isArray(value.header)||!Array.isArray(value.columns)||!Array.isArray(value.summary))throw new Error('Expected header, columns and summary arrays.');
                schema=value;render();
            }catch(e){builder.replaceChildren(create('p','Invalid schema JSON: '+e.message,'text-danger'));}
        };
        function render(){
            builder.replaceChildren();
            for(const section of ['header','columns']){
                const group=create('div',undefined,'border rounded p-2 mb-3');group.append(create('strong',section==='header'?'Header fields':'Table columns'));
                schema[section].forEach((field,i)=>{
                    const row=create('div',undefined,'builder-row');row.dataset.index=String(i);
                    const handle=create('span','⠿','drag-handle');handle.draggable=true;handle.title='Drag to reorder';
                    handle.addEventListener('dragstart',e=>{dragging={section,i};e.dataTransfer.setData('text/plain',String(i));row.classList.add('dragging');});
                    handle.addEventListener('dragend',()=>{dragging=null;row.classList.remove('dragging');});
                    row.addEventListener('dragover',e=>{if(dragging?.section===section)e.preventDefault();});
                    row.addEventListener('drop',e=>{
                        e.preventDefault();if(dragging?.section!==section)return;
                        const [item]=schema[section].splice(dragging.i,1);schema[section].splice(i,0,item);dragging=null;write();render();
                    });
                    const key=create('input',undefined,'form-control form-control-sm');key.value=field.key||'';key.placeholder='field_key';key.setAttribute('aria-label','Field key');
                    key.addEventListener('input',()=>{field.key=key.value;write();});
                    const label=create('input',undefined,'form-control form-control-sm');label.value=field.label||'';label.placeholder='Label';label.setAttribute('aria-label','Field label');
                    label.addEventListener('input',()=>{field.label=label.value;write();});
                    const type=create('select',undefined,'form-select form-select-sm');type.setAttribute('aria-label','Field type');
                    for(const t of types){const o=create('option',t);o.value=t;o.selected=t===field.type;type.append(o);}
                    type.addEventListener('change',()=>{field.type=type.value;if(type.value==='select'&&!field.options)field.options=['Option 1'];write();});
                    const required=create('label',undefined,'small');const cb=create('input');cb.type='checkbox';cb.checked=!!field.required;cb.className='form-check-input me-1';cb.addEventListener('change',()=>{field.required=cb.checked;write();});required.append(cb,document.createTextNode('Required'));
                    const remove=create('button','×','btn btn-sm btn-outline-danger');remove.type='button';remove.setAttribute('aria-label','Remove field');remove.addEventListener('click',()=>{schema[section].splice(i,1);write();render();});
                    row.append(handle,key,label,type,required,remove);group.append(row);
                });
                if(!schema[section].length)group.append(create('p','No fields yet.','small text-secondary mb-0 mt-2'));
                builder.append(group);
            }
        }
        function add(section){
            if(!schema)return;
            const id='field_'+(schema.header.length+schema.columns.length+1)+'_'+Date.now().toString(36);
            schema[section].push({key:id,label:'New field',type:'text',required:false});write();render();
        }
        $('builder-add-header')?.addEventListener('click',()=>add('header'));
        $('builder-add-column')?.addEventListener('click',()=>add('columns'));
        $('builder-reload')?.addEventListener('click',read);
        read();
    }

    // Stateful BFS pages: preserve prior graph elements, display all edges,
    // and require a restart on stale / expired traversal cursor.
    const trace=$('trace-controls');
    if(trace){
        let root=trace.dataset.root||'',cursor=null,direction='backward',busy=false,epoch=0,cy=null;
        const nodes=new Map(),edges=new Map();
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
            const p=create('p','Balance: '+n.quantity+' '+n.unit+' · Quality: '+n.quality_status+' · Expires: '+(n.expires_on||'not set'),'mb-1');
            detail.append(title,p,create('div','Lot ID: '+n.id));
        }
        function reset(){
            nodes.clear();edges.clear();list.replaceChildren();relations.replaceChildren();detail.textContent='Select a node to view details.';
            if(cy){cy.destroy();cy=null;}
            if(typeof cytoscape==='function'){
                cy=cytoscape({container:$('trace-graph'),elements:[],style:[
                    {selector:'node',style:{label:'data(label)','text-wrap':'wrap','text-max-width':120,'font-size':10,'background-color':'#a11e2b','color':'#334155','text-valign':'bottom','text-margin-y':6,width:32,height:32}},
                    {selector:'node[quality = "held"], node[quality = "rejected"]',style:{'background-color':'#d97706'}},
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
                    const b=create('button',n.code+' · '+n.material+' · '+n.quality_status,'btn btn-sm btn-outline-secondary');
                    b.type='button';b.addEventListener('click',()=>{inspect(n);if(cy)cy.getElementById(n.id).select();});list.append(b);
                    elements.push({data:{id:n.id,label:n.code,quality:n.quality_status}});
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
                for(const m of matches){const b=create('button',m.code+' · '+m.material,'btn btn-sm btn-outline-secondary me-2 mb-1');b.type='button';b.addEventListener('click',()=>{if(!busy)selectRoot(m.id,m.code);});results.append(b);}
                setStatus(matches.length+' matching lot(s). Select the relevant lot.');
            }catch(e){setStatus(e.message);}
        });
        start.addEventListener('click',()=>load(true));more.addEventListener('click',()=>load(false));
        $('trace-direction').addEventListener('change',()=>{cursor=null;more.hidden=true;if(root)setStatus('Direction changed. Start a new trace.');});
        if(root){start.disabled=false;load(true);}
    }
});
