'use strict';
// Shared browser primitives: themes, navigation, references, and management grids.
(() => {
    const create = (tag, text, className) => {
        const element = document.createElement(tag);
        if (text !== undefined && text !== null) element.textContent = String(text);
        if (className) element.className = className;
        return element;
    };
    const url = path => (document.body?.dataset.site || '') + '/' + String(path).replace(/^\/+/, '');
    function parseClipboardTable(text) {
        if (text.length > 256000) throw new Error('Copy a smaller range.');
        const source = text.replace(/\r\n?/g, '\n').replace(/\n$/, '');
        const rows = [[]];
        let value = '', quoted = false;
        for (let index = 0; index < source.length; index++) {
            const character = source[index];
            if (quoted) {
                if (character !== '"') value += character;
                else if (source[index + 1] === '"') { value += '"'; index++; }
                else if (index === source.length - 1 || /[\t\n]/.test(source[index + 1])) quoted = false;
                else throw new Error('Copy a valid range from Excel.');
            } else if (character === '\t' || character === '\n') {
                rows.at(-1).push(value);
                value = '';
                if (character === '\n') rows.push([]);
            } else if (character === '"' && value === '') {
                quoted = true;
            } else {
                value += character;
            }
        }
        if (quoted) throw new Error('Copy a valid range from Excel.');
        rows.at(-1).push(value);
        const width = rows[0].length;
        if (rows.some(row => row.length !== width)) throw new Error('Copy a rectangular range from one table.');
        if (rows.length * width > 2000) throw new Error('Copy at most 2,000 cells at a time.');
        return rows;
    }
    const labelFor = element => {
        if (element.id) {
            const explicit = document.querySelector('label[for="' + CSS.escape(element.id) + '"]');
            if (explicit) return explicit.textContent.trim();
        }
        return element.getAttribute('aria-label') || element.closest('label')?.textContent.trim() || element.previousElementSibling?.textContent.trim() || element.name || 'Select an option';
    };
    let controlId = 0;
    function enhanceSelects(root = document) {
        if (typeof TomSelect === 'undefined') return;
        root.querySelectorAll('select.form-select,select[data-searchable],select[data-lookup]').forEach(select => {
            if (select.tomselect || select.dataset.search === 'off' || select.closest('template') || select.disabled) return;
            const remote = select.dataset.lookup;
            if (!remote && !select.hasAttribute('data-searchable') && select.options.length <= 7) return;
            const label = labelFor(select);
            if (!select.id) select.id = 'ppm-select-' + (++controlId);
            const previous = select.previousElementSibling;
            if (previous?.tagName === 'LABEL' && !previous.htmlFor) previous.htmlFor = select.id;
            const config = {
                create:false, allowEmptyOption:!select.required, maxOptions:100,
                // Filter as the user types. A delayed refresh reopens the list when an option is
                // picked before it runs; server lookups are still rate limited by loadThrottle.
                refreshThrottle:0,
                placeholder:select.dataset.placeholder || 'Search or select…',
                plugins:select.multiple ? ['remove_button'] : ['dropdown_input','clear_button'],
                onInitialize() { this.control_input.setAttribute('aria-label', label); },
                render:{no_results:() => '<div class="no-results">No matching options.</div>'}
            };
            if (remote) {
                config.valueField = 'value'; config.labelField = 'label'; config.searchField = ['label'];
                config.plugins = ['virtual_scroll', ...(select.multiple ? ['remove_button'] : ['clear_button'])];
                config.preload = 'focus'; config.loadThrottle = 250;
                config.firstUrl = query => {
                    const queryParams = new URLSearchParams({q:query,page:'1'});
                    if (select.dataset.materialId) queryParams.set('material_id',select.dataset.materialId);
                    if (select.dataset.usable) queryParams.set('usable',select.dataset.usable);
                    return url('lookups/' + encodeURIComponent(remote)) + '?' + queryParams;
                };
                config.load = function(query, callback) {
                    const next = this.getUrl(query);
                    if (!next) { callback(); return; }
                    fetch(next,{headers:{Accept:'application/json'},credentials:'same-origin'})
                        .then(response => { if(!response.ok)throw new Error('Reference lookup failed.'); return response.json(); })
                        .then(data => {
                            if(data.has_more) {
                                const nextPage = new URL(next,location.href);
                                nextPage.searchParams.set('page',String(Number(nextPage.searchParams.get('page') || 1)+1));
                                this.setNextUrl(query,nextPage.href);
                            }
                            callback(data.options || []);
                        }).catch(() => callback());
                };
            }
            const instance = new TomSelect(select,config);
            select.addEventListener('invalid',() => instance.focus());
        });
    }
    function badge(value) {
        const status = String(value || '—');
        return create('span',status.replaceAll('_',' '),'status-badge status-' + status.replace(/[^a-z0-9_-]/gi,'')).outerHTML;
    }
    function table(element, options = {}) {
        const node = typeof element === 'string' ? document.querySelector(element) : element;
        if (!node || typeof DataTable === 'undefined') return null;
        if (DataTable.isDataTable(node)) return new DataTable(node);
        // `filters` describes extra server-side filters for this grid: {name,label,choices} selects or {name,label,type:'date'} inputs.
        // `baseParams` are sent with every request (for example a record the page was opened for).
        const {filters: filterDefinitions = [], baseParams = {}, ...tableOptions} = options;
        const filters = {};
        const named = {};
        const actionColumns = [...(node.tHead?.rows[0]?.cells || [])].map((cell,index)=>/^(actions?|follow.up|record)$/i.test(cell.textContent.trim())?index:null).filter(index=>index!==null);
        const settings = {
            pageLength:25, lengthMenu:[10,25,50,100], autoWidth:false,
            columnDefs:actionColumns.length?[{targets:actionColumns,orderable:false,searchable:false}]:[],
            searchDelay:300,
            layout:{topStart:'pageLength',topEnd:{search:{placeholder:'Search this table…',text:''}},bottomStart:'info',bottomEnd:'paging'},
            language:{emptyTable:'No records yet.',zeroRecords:'No matching records. Try another search or clear the filters.',lengthMenu:'Show _MENU_ rows',info:'_START_–_END_ of _TOTAL_ records',infoEmpty:'0 records',infoFiltered:'(filtered from _MAX_)',loadingRecords:'Loading records…',processing:'Loading…',paginate:{first:'First',previous:'Previous',next:'Next',last:'Last'}},
            ...tableOptions
        };
        if(typeof settings.ajax === 'string') settings.ajax = {url:settings.ajax,data:request => Object.assign(request,baseParams,filters)};
        if(!settings.serverSide && !('order' in options) && actionColumns.includes(0))settings.order=[];
        const api = new DataTable(node,settings);
        const wrapper = node.closest('.dt-container');
        const tools = create('div',null,'grid-tools');
        const summary = create('span','Search, filter, and review records.','grid-summary');
        const reset = create('button','Clear filters','btn btn-sm btn-outline-secondary'); reset.type='button';
        const refresh = create('button','Refresh','btn btn-sm btn-outline-secondary'); refresh.type='button';
        tools.append(summary,reset);
        if(settings.serverSide)tools.append(refresh);
        wrapper?.prepend(tools);
        const filterControls = [];
        const addFilter = (name,label,choices,column) => {
            const select = create('select',null,'form-select form-select-sm');
            select.setAttribute('aria-label',label);select.dataset.search='off';
            const all = create('option',label);all.value='';select.append(all);
            choices.forEach(choice => {
                const option = create('option',choice.label ?? choice);option.value = choice.value ?? choice;select.append(option);
            });
            select.style.width = 'auto';select.style.minWidth = '145px';
            select.addEventListener('change',() => {
                if(column !== undefined)api.column(column).search(select.value,{exact:true}).draw();
                else {filters[name]=select.value;api.ajax.reload();}
            });
            if(column === undefined && name) named[name] = select;
            filterControls.push(select);tools.insertBefore(select,reset);return select;
        };
        const addDateFilter = (name,label) => {
            const input = create('input',null,'form-control form-control-sm grid-date');
            input.type = 'date';input.title = label;input.setAttribute('aria-label',label);
            input.addEventListener('change',() => {filters[name]=input.value;api.ajax.reload();});
            named[name] = input;filterControls.push(input);tools.insertBefore(input,reset);return input;
        };
        if(node.id==='records-grid') addFilter('status','All statuses',['draft','submitted','reversed']);
        // Availability is what production honours; inspection status is what QA recorded. They are separate filters.
        if(node.id==='lots-grid') {
            addFilter('availability','All availability',[{value:'available',label:'Available'},{value:'held',label:'On hold'},{value:'rejected',label:'Rejected'}]);
            addFilter('inspection_status','All inspection results',[{value:'not_inspected',label:'Not inspected'},{value:'pending',label:'Inspection pending'},{value:'passed',label:'Passed'},{value:'failed',label:'Failed'}]);
        }
        filterDefinitions.forEach(definition => definition.type === 'date' ? addDateFilter(definition.name,definition.label) : addFilter(definition.name,definition.label,definition.choices || []));
        // Lets a page (for example a summary chip) set filters from outside, replacing the current ones.
        api.ppmsFilter = (values = {}) => {
            for(const key of Object.keys(filters))delete filters[key];
            filterControls.forEach(control => {control.value = '';});
            for(const [name,value] of Object.entries(values)) if(named[name]) {named[name].value = value;filters[name] = value;}
            const box = wrapper?.querySelector('.dt-search input');if(box)box.value = '';
            api.search('');api.ajax.reload();
        };
        const clientColumns = (node.dataset.filterColumns || '').split(',').filter(Boolean).map(Number);
        if(!settings.serverSide) clientColumns.forEach(index => {
            const heading=node.tHead?.rows[0]?.cells[index]?.textContent.trim() || 'All values';
            const values = [...new Set(api.column(index).data().toArray().map(value => {
                const holder=create('textarea');holder.innerHTML=String(value).replace(/<[^>]*>/g,'');return holder.value.trim();
            }))].filter(Boolean).sort();
            if(values.length) addFilter(null,'All ' + heading.toLowerCase(),values,index);
        });
        reset.addEventListener('click',() => {
            for(const key of Object.keys(filters))delete filters[key];
            filterControls.forEach(control=>control.value='');
            api.search('').columns().search('').draw();
        });
        refresh.addEventListener('click',() => api.ajax.reload(null,false));
        node.addEventListener('error.dt',() => {
            let error=wrapper?.querySelector('.grid-status');
            if(!error){error=create('p',null,'grid-status');error.setAttribute('role','alert');tools.after(error);}
            error.textContent='This table could not be loaded. Refresh to try again.';
        });
        return api;
    }
    window.PPMS = Object.assign(window.PPMS || {},{create,url,enhanceSelects,table,badge,parseClipboardTable});
    document.addEventListener('DOMContentLoaded',() => {
        const themeButtons=document.querySelectorAll('[data-theme-toggle]');
        const updateThemeLabel=() => themeButtons.forEach(button => {
            const dark=document.documentElement.dataset.bsTheme==='dark';
            button.setAttribute('aria-label','Switch to ' + (dark?'light':'dark') + ' mode');
            button.title=button.getAttribute('aria-label');
        });
        themeButtons.forEach(button=>button.addEventListener('click',() => {
            const theme=document.documentElement.dataset.bsTheme==='dark'?'light':'dark';
            document.documentElement.dataset.bsTheme=theme;document.documentElement.style.colorScheme=theme;
            try{localStorage.setItem('ppms-theme',theme);}catch{}
            updateThemeLabel();document.dispatchEvent(new CustomEvent('ppms:theme',{detail:{theme}}));
        }));
        updateThemeLabel();
        const menu=document.getElementById('menu-toggle'), sidebar=document.getElementById('sidebar'), backdrop=document.getElementById('sidebar-backdrop');
        const closeMenu=() => {sidebar?.classList.remove('open');menu?.setAttribute('aria-expanded','false');if(backdrop)backdrop.hidden=true;document.body.classList.remove('nav-open');};
        menu?.addEventListener('click',()=>{
            const open=!sidebar.classList.contains('open');sidebar.classList.toggle('open',open);menu.setAttribute('aria-expanded',String(open));backdrop.hidden=!open;document.body.classList.toggle('nav-open',open);
        });
        backdrop?.addEventListener('click',closeMenu);
        document.addEventListener('keydown',event=>{if(event.key==='Escape')closeMenu();});
        window.matchMedia('(min-width:768px)').addEventListener('change',event=>{if(event.matches)closeMenu();});
        document.querySelectorAll('[data-password-toggle]').forEach(button=>button.addEventListener('click',()=>{
            const input=document.getElementById(button.dataset.passwordToggle);if(!input)return;
            const show=input.type==='password';input.type=show?'text':'password';button.textContent=show?'Hide':'Show';button.setAttribute('aria-label',(show?'Hide':'Show')+' password');
        }));
        const search=document.getElementById('workspace-search'),results=document.getElementById('workspace-results');
        search?.addEventListener('input',()=>{
            const query=search.value.trim().toLowerCase();results.replaceChildren();results.hidden=!query;search.setAttribute('aria-expanded',String(!!query));if(!query)return;
            [...document.querySelectorAll('.sidebar .nav-item')].filter(link=>link.textContent.toLowerCase().includes(query)).forEach(link=>{const result=create('a',link.textContent.trim());result.href=link.href;results.append(result);});
            if(!results.children.length)results.append(create('p','No matching workspace.'));
        });
        search?.addEventListener('keydown',event=>{if(event.key==='Escape'){results.hidden=true;search.setAttribute('aria-expanded','false');}if(event.key==='ArrowDown'){event.preventDefault();results.querySelector('a')?.focus();}});
        document.addEventListener('click',event=>{if(results&&!event.target.closest('.workspace-search')){results.hidden=true;search.setAttribute('aria-expanded','false');}});
        // Give existing labels explicit relationships, including older form views.
        document.querySelectorAll('label.form-label').forEach(label=>{
            const control=label.nextElementSibling;
            if(!label.htmlFor&&control?.matches('input,select,textarea')){if(!control.id)control.id='ppm-field-'+(++controlId);label.htmlFor=control.id;}
        });
        enhanceSelects();
        document.querySelectorAll('table[data-grid],table.simple-grid').forEach(node=>table(node));
        if(typeof DataTable!=='undefined')DataTable.ext.errMode='none';
    });
})();
