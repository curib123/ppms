'use strict';
// The builder edits one versioned schema. No production rules live in this UI.
document.addEventListener('DOMContentLoaded',() => {
    const form=document.getElementById('builder-form');
    if(!form)return;
    const el=id=>document.getElementById(id),create=PPMS.create;
    const schemaInput=el('schema-json'),processInput=el('process-json');
    const types={text:'Text',decimal:'Decimal quantity',number:'Whole number',date:'Date',time:'Time',datetime:'Date & time',select:'Dropdown',boolean:'Yes / no',lot_reference:'Material lot',material_reference:'Material',supplier_reference:'Supplier',equipment_reference:'Equipment',location_reference:'Storage location',personnel_reference:'Personnel'};
    let schema,process,dragging=null,dirty=false,controlCount=0,definitionLoaded=false;
    const openFields=new Set();
    const references=JSON.parse(el('builder-references')?.textContent||'{}');
    const worksheet = el('builder-worksheet');
    const worksheetStatus = el('builder-sheet-status');
    const fieldTypes = Object.entries(types).map(([value, label]) => ({value, label}));
    const setOptional=(object,key,value)=>{if(value===''||value===undefined||value===null)delete object[key];else object[key]=value;};
    const tables=()=>[{key:'main',label:'Main production table',columns:schema.columns||[]},...(schema.tables||[])];
    const allFields=()=>[...(schema.header||[]),...tables().flatMap(table=>table.columns||[])];
    const uniqueKey=prefix=>{
        const keys=new Set([...allFields(),...(schema.summary||[])].map(field=>field.key));let index=1;
        while(keys.has(prefix+'_'+index))index++;
        return prefix+'_'+index;
    };
    const slug=text=>String(text).toLowerCase().replace(/[^a-z0-9]+/g,'_').replace(/^_+|_+$/g,'').slice(0,60);
    const error=message=>{el('builder-errors').textContent=message;el('builder-errors').hidden=!message;};
    function write() {
        schemaInput.value=JSON.stringify(schema,null,2);
        processInput.value=process.inputs.length||process.outputs.length?JSON.stringify(process,null,2):'';
        dirty=true;
    }
    function newField(label) {
        return {key:uniqueKey('field'),label,type:'text',required:false};
    }
    function changeFieldType(field, type) {
        field.type = type;
        if (type === 'select' && !field.options?.length) field.options = ['Option 1'];
    }
    function button(label,action,className='btn btn-sm btn-outline-secondary') {
        const node=create('button',label,className);node.type='button';node.addEventListener('click',action);return node;
    }
    function input(label,value,change,options={}) {
        const wrapper=create('div',null,options.column||'col-md-6');
        const id='builder-control-'+(++controlCount),caption=create('label',label,'form-label');caption.htmlFor=id;
        let control;
        if(options.choices){
            control=create('select',null,'form-select');
            for(const item of options.choices){const choice=typeof item==='string'?{value:item,label:item}:item;const option=create('option',choice.label);option.value=choice.value;control.append(option);}
            control.dataset.search='off';
        }else if(options.multiline){control=create('textarea',null,'form-control');control.rows=options.rows||3;}
        else{control=create('input',null,'form-control');control.type=options.type||'text';}
        control.id=id;control.value=value??'';if(options.placeholder)control.placeholder=options.placeholder;if(options.min!==undefined)control.min=options.min;if(options.max!==undefined)control.max=options.max;if(options.step)control.step=options.step;
        if(options.readOnly)control.readOnly=true;
        if(options.lookup){delete control.dataset.search;control.dataset.lookup=options.lookup;control.dataset.searchable='';}
        const event=control.tagName==='SELECT'?'change':'input';
        control.addEventListener(event,()=>{change(control.value,control);write();});
        wrapper.append(caption,control);
        if(options.hint)wrapper.append(create('div',options.hint,'form-text'));
        return wrapper;
    }
    function checkbox(label,checked,change) {
        const wrapper=create('label',null,'form-check');const control=create('input',null,'form-check-input');control.type='checkbox';control.checked=!!checked;
        control.addEventListener('change',()=>{change(control.checked);write();});wrapper.append(control,document.createTextNode(' '+label));return wrapper;
    }
    function orderButtons(items,index,render) {
        const group=create('div',null,'builder-field-actions');
        const move=(direction)=>{const next=index+direction;if(next<0||next>=items.length)return;[items[index],items[next]]=[items[next],items[index]];write();render();};
        const up=button('Move up',()=>move(-1)),down=button('Move down',()=>move(1));up.disabled=index===0;down.disabled=index===items.length-1;
        group.append(up,down,button('Remove',()=>{items.splice(index,1);write();render();},'btn btn-sm btn-outline-danger'));
        return group;
    }
    function bindDrag(node,handle,items,index,render) {
        handle.draggable=true;handle.title='Drag to reorder';
        handle.addEventListener('dragstart',event=>{dragging={items,index};event.dataTransfer.setData('text/plain',String(index));node.classList.add('dragging');});
        handle.addEventListener('dragend',()=>{dragging=null;node.classList.remove('dragging');document.querySelectorAll('.drop-target').forEach(item=>item.classList.remove('drop-target'));});
        node.addEventListener('dragover',event=>{if(dragging?.items===items){event.preventDefault();node.classList.add('drop-target');}});
        node.addEventListener('dragleave',()=>node.classList.remove('drop-target'));
        node.addEventListener('drop',event=>{event.preventDefault();if(dragging?.items!==items)return;const [item]=items.splice(dragging.index,1);items.splice(index,0,item);dragging=null;write();render();});
    }
    function fieldCard(field,items,index,section) {
        const card=create('details',null,'builder-field');card.open=openFields.has(field.key);
        card.dataset.builderKey=field.key;
        const summary=create('summary'),handle=create('span','⠿','drag-handle'),title=create('span',field.label||'Untitled field','field-title'),kind=create('span',types[field.type]||field.type,'field-kind');
        summary.append(handle,title,kind);if(field.required)summary.append(create('span','Required','field-required'));card.append(summary);
        card.addEventListener('toggle',()=>{if(card.open)openFields.add(field.key);else openFields.delete(field.key);});
        bindDrag(card,handle,items,index,renderFields);
        const properties=create('div',null,'builder-field-properties'),row=create('div',null,'row g-3');
        row.append(input('Field label',field.label,value=>{field.label=value;title.textContent=value||'Untitled field';}),input('Field type',field.type,value=>{changeFieldType(field,value);renderFields();},{choices:fieldTypes}));
        row.append(input('Field key',field.key,value=>{const wasOpen=card.open;field.key=slug(value);if(wasOpen)openFields.add(field.key);},{hint:'Unique identifier used in formulas and process mappings.'}));
        row.append(input('Column group',field.group||'',value=>setOptional(field,'group',value),{hint:'Columns with the same adjacent group name share a heading.'}));
        if(field.type==='select')row.append(input('Dropdown options',(field.options||[]).join('\n'),value=>{field.options=value.split('\n').map(text=>text.trim()).filter(Boolean);},{multiline:true,column:'col-12',hint:'Enter one option per line.'}));
        row.append(input('Default value',field.default??'',value=>setOptional(field,'default',value),{hint:'Use $today, $now, or $user for date, timestamp, or personnel defaults.'}));
        row.append(input(section==='header'?'Header width (1–12)':'Column width (80–800 px)',section==='header'?(field.span??4):(field.width??160),value=>{const number=Number(value);setOptional(field,section==='header'?'span':'width',Number.isFinite(number)?number:null);},{type:'number',min:section==='header'?1:80,max:section==='header'?12:800}));
        if(['decimal','number'].includes(field.type))row.append(input('Calculated value',field.formula||'',value=>setOptional(field,'formula',value),{column:'col-12',placeholder:'accepted - damaged',hint:'Optional arithmetic: field names, +, -, *, /, and parentheses. The server calculates this field.'}));
        const condition=create('details',null,'mt-3'),conditionTitle=create('summary','Show this field only when…','small text-secondary');condition.append(conditionTitle);
        const conditionalRow=create('div',null,'row g-3 mt-1');
        const available=[{value:'',label:'Always show'},...(section==='header'?schema.header:[...schema.header,...items]).filter(other=>other!==field).map(other=>({value:other.key,label:other.label+' ('+other.key+')'}))];
        conditionalRow.append(input('Other field',field.visible_when?.field||'',value=>{if(!value)delete field.visible_when;else field.visible_when={...(field.visible_when||{}),field:value,operator:field.visible_when?.operator||'eq',value:field.visible_when?.value??''};},{choices:available}),input('Condition',field.visible_when?.operator||'eq',value=>{if(field.visible_when)field.visible_when.operator=value;},{choices:[{value:'eq',label:'Equals'},{value:'ne',label:'Does not equal'}],column:'col-md-3'}),input('Value',field.visible_when?.value??'',value=>{if(field.visible_when)field.visible_when.value=value;},{column:'col-md-3'}));
        condition.append(conditionalRow);
        properties.append(row,create('div',null,'mt-3'));properties.lastChild.append(checkbox('Required field',field.required,checked=>{field.required=checked;}));properties.append(condition);
        properties.append(orderButtons(items,index,renderFields));
        card.append(properties);return card;
    }
    function section(label,description,fields,key) {
        const group=create('section',null,'builder-section'),heading=create('div',null,'builder-section-heading'),copy=create('div');
        const title=create('h3',label);title.append(create('span',fields.length+' fields','builder-count'));copy.append(title,create('p',description));
        const add=button('Add field',()=>{const field={key:uniqueKey('field'),label:'New field',type:'text',required:false};fields.push(field);openFields.add(field.key);write();renderFields();});
        heading.append(copy,add);
        const body=create('div',null,'builder-section-body');fields.forEach((field,index)=>body.append(fieldCard(field,fields,index,key)));
        if(!fields.length)body.append(create('div','No fields yet. Add a field to start this section.','builder-empty'));
        group.append(heading,body);return group;
    }
    function renderFields() {
        const container=el('visual-builder');container.replaceChildren();
        container.append(section('General header','Information entered once for the whole document.',schema.header,'header'));
        container.append(section('Main production table','Repeatable rows for the main production activity.',schema.columns,'main'));
        schema.tables.forEach((table,index)=>{
            const group=section(table.label||'Additional table','An independent repeatable table in this document.',table.columns,table.key);
            const meta=create('div',null,'row g-3 mb-3');
            meta.append(input('Table title',table.label,value=>{table.label=value;},{column:'col-md-4'}),input('Table key',table.key,value=>{table.key=slug(value);},{column:'col-md-4'}),input('Minimum rows',table.min_rows??0,value=>{table.min_rows=Math.max(0,Number(value)||0);},{type:'number',min:0,max:500,column:'col-md-2'}),input('Maximum rows',table.max_rows??500,value=>{table.max_rows=Math.max(1,Number(value)||500);},{type:'number',min:1,max:500,column:'col-md-2'}));
            group.querySelector('.builder-section-body').prepend(meta);
            group.querySelector('.builder-section-body').append(orderButtons(schema.tables,index,renderFields));
            container.append(group);
        });
    }
    function renderSummary() {
        const container=el('summary-builder');container.replaceChildren();
        schema.summary.forEach((field,index)=>{
            const card=create('section',null,'process-card'),row=create('div',null,'row g-3');
            card.dataset.builderKey=field.key;
            card.append(create('h3',field.label||'Calculation'));
            row.append(input('Calculation label',field.label,value=>{field.label=value;}),input('Calculation key',field.key,value=>{field.key=slug(value);}));
            row.append(input('Calculation type',field.formula!==undefined?'formula':(field.op||'SUM'),value=>{
                if(value==='formula'){field.formula=field.formula||'';delete field.op;delete field.column;delete field.table;}
                else{field.op=value;delete field.formula;field.table=field.table||'main';field.column=field.column||tables()[0]?.columns[0]?.key||'';}
                write();renderSummary();
            },{choices:[{value:'SUM',label:'Sum'},{value:'AVERAGE',label:'Average'},{value:'COUNT',label:'Count'},{value:'MIN',label:'Minimum'},{value:'MAX',label:'Maximum'},{value:'formula',label:'Arithmetic formula'}]}));
            if(field.formula!==undefined){
                row.append(input('Formula',field.formula||'',value=>{field.formula=value;},{column:'col-12',placeholder:'SUM(main.output_qty) - SUM(main.wastage)',hint:'Use SUM, AVERAGE, COUNT, MIN, MAX and +, -, *, /. Reference columns with table_key.field_key.'}));
            }else{
                row.append(input('Source table',field.table||'main',value=>{field.table=value;field.column='';write();renderSummary();},{choices:tables().map(table=>({value:table.key,label:table.label}))}));
                const columns=tables().find(table=>table.key===(field.table||'main'))?.columns||[];
                row.append(input('Source field',field.column||'',value=>{field.column=value;},{choices:[{value:'',label:'Choose a field'},...columns.filter(column=>field.op==='COUNT'||['number','decimal'].includes(column.type)).map(column=>({value:column.key,label:column.label}))]}));
            }
            card.append(row,orderButtons(schema.summary,index,renderSummary));
            container.append(card);
        });
        if(!schema.summary.length)container.append(create('div','No calculations yet. Add totals or other summary values below.','builder-empty mb-3'));
    }
    function renderProcess() {
        const container=el('process-builder');container.replaceChildren();const journey=create('div',null,'process-journey');
        ['inputs','outputs'].forEach((kind,sideIndex)=>{
            const side=create('section',null,'process-side');side.append(create('h3',kind==='inputs'?'Material inputs':'Material outputs'),create('p',kind==='inputs'?'Use quantities from lots made by earlier records. Lots on hold or rejected cannot be used.':'Create new lots. A lot is available as soon as the record is submitted; inspection is optional.'));
            process[kind].forEach((mapping,index)=>{
                const card=create('div',null,'process-card'),heading=create('div',null,'process-card-heading');heading.append(create('strong',(kind==='inputs'?'Input ':'Output ')+(index+1)),button('Remove',()=>{process[kind].splice(index,1);write();renderProcess();},'btn btn-sm btn-outline-danger'));card.append(heading);
                const row=create('div',null,'row g-3');
                const materialOptions=[{value:'',label:'Choose a material'},...(references.materials||[]).map(material=>({value:String(material.id),label:material.name+' · '+material.code+' ('+material.unit+')'}))];
                if(mapping.material_id&&!materialOptions.some(option=>option.value===String(mapping.material_id)))materialOptions.push({value:String(mapping.material_id),label:'Material '+mapping.material_id});
                row.append(input('Material',mapping.material_id||'',value=>{mapping.material_id=Number(value);},{choices:materialOptions,lookup:'materials',column:'col-12'}));
                row.append(input('Production table',mapping.table||'main',value=>{mapping.table=value;for(const key of ['quantity_field','lot_field','code_field','location_field','supplier_field','expiry_field','supplier_code_field'])delete mapping[key];write();renderProcess();},{choices:tables().map(table=>({value:table.key,label:table.label})),column:'col-12'}));
                const columns=tables().find(table=>table.key===(mapping.table||'main'))?.columns||[];
                const choices=(allowed,emptyLabel='Choose a field')=>[{value:'',label:emptyLabel},...columns.filter(field=>allowed.includes(field.type)).map(field=>({value:field.key,label:field.label}))];
                if(kind==='inputs')row.append(input('Lot field',mapping.lot_field||'',value=>{mapping.lot_field=value;},{choices:choices(['lot_reference']),column:'col-12'}));
                row.append(input('Quantity field',mapping.quantity_field||'',value=>{mapping.quantity_field=value;},{choices:choices(['decimal','number']),column:'col-12'}));
                row.append(input('Quantity conversion factor',mapping.quantity_factor??'1',value=>{mapping.quantity_factor=value;},{hint:'Multiply the captured quantity by this approved factor. Use 1 for the material’s base unit.',column:'col-12'}));
                row.append(input('Storage location field',mapping.location_field||'',value=>{mapping.location_field=value;},{choices:choices(['location_reference'],'Main storage location'),column:'col-12'}));
                if(kind==='outputs'){
                    row.append(input('Initial lot availability',mapping.release_policy||'pending',value=>{mapping.release_policy=value;},{choices:[{value:'pending',label:'Available (inspection is optional)'},{value:'held',label:'Hold for QA release (plant requirement)'},...(mapping.release_policy==='released'?[{value:'released',label:'Available (marked released)'}]:[])],hint:'Choose a hold only when an authorized plant or food-safety requirement says this material must not be used until QA releases it.',column:'col-12'}));
                    row.append(input('Production code field',mapping.code_field||'',value=>{mapping.code_field=value;},{choices:choices(['text'],'Generate a production code'),column:'col-12'}));
                    row.append(input('Generated code format',mapping.code_rule?'sequence':'uuid',value=>{if(value==='sequence')mapping.code_rule={prefix:'LOT',date_format:'Ymd',digits:5};else delete mapping.code_rule;write();renderProcess();},{choices:[{value:'uuid',label:'Unique system identifier'},{value:'sequence',label:'Prefix, date, and sequence'}],column:'col-12'}));
                    if(mapping.code_rule){
                        row.append(input('Code prefix',mapping.code_rule.prefix,value=>{mapping.code_rule.prefix=value;},{placeholder:'PK',column:'col-12'}),input('Date format',mapping.code_rule.date_format,value=>{mapping.code_rule.date_format=value;},{choices:[{value:'Ymd',label:'YYYYMMDD'},{value:'ymd',label:'YYMMDD'},{value:'Ym',label:'YYYYMM'},{value:'none',label:'No date'}]}),input('Sequence digits',mapping.code_rule.digits,value=>{mapping.code_rule.digits=Number(value);},{type:'number',min:3,max:8}));
                    }
                    const advanced=create('details',null,'mt-3');advanced.append(create('summary','Supplier & shelf-life fields','small text-secondary'));const optional=create('div',null,'row g-3 mt-1');
                    optional.append(input('Supplier field',mapping.supplier_field||'',value=>{mapping.supplier_field=value;},{choices:choices(['supplier_reference'],'Not captured'),column:'col-12'}),input('Supplier lot code field',mapping.supplier_code_field||'',value=>{mapping.supplier_code_field=value;},{choices:choices(['text'],'Not captured'),column:'col-12'}),input('Expiry date field',mapping.expiry_field||'',value=>{mapping.expiry_field=value;},{choices:choices(['date'],'No expiry mapping'),column:'col-12'}));advanced.append(optional);card.append(row,advanced);
                }else card.append(row);
                side.append(card);
            });
            if(!process[kind].length)side.append(create('div',kind==='inputs'?'No input materials configured.':'No output materials configured.','builder-empty mb-3'));
            side.append(button(kind==='inputs'?'Add material input':'Add material output',()=>{process[kind].push({table:'main',material_id:0,quantity_field:'',quantity_factor:'1',...(kind==='inputs'?{lot_field:''}:{release_policy:'pending',code_field:''})});write();renderProcess();}));journey.append(side);
            if(sideIndex===0)journey.append(create('div','→','process-connector'));
        });
        container.append(journey);PPMS.enhanceSelects(container);
    }
    function worksheetMessage(message, error = false) {
        worksheetStatus.hidden = !message;
        worksheetStatus.textContent = message;
        worksheetStatus.classList.toggle('text-danger', error);
    }
    function focusWorksheetField(field, select = false) {
        const name = worksheet.querySelector('[data-worksheet-name="' + CSS.escape(field.key) + '"]');
        name?.focus();
        if (select) name?.select();
    }
    function addWorksheetField(fields, label) {
        if (fields.length >= 100) {
            worksheetMessage('This section can have up to 100 fields.', true);
            return;
        }
        const field = newField(label);
        fields.push(field);
        write();
        worksheetMessage('');
        renderWorksheet();
        focusWorksheetField(field, true);
    }
    function renderWorksheet() {
        worksheet.replaceChildren();
        worksheet.append(worksheetSection('Document fields', schema.header));
        worksheet.append(worksheetSection('Production rows', schema.columns));
        for (const table of schema.tables) worksheet.append(worksheetSection(table.label, table.columns, table));
    }
    function worksheetSection(title, fields, definition) {
        const section = create('section', null, 'template-worksheet-section');
        const heading = create('div', null, 'template-worksheet-heading');
        const name = create('h3', title || 'Untitled table');
        const titleId = 'worksheet-title-' + (++controlCount);
        name.id = titleId;
        section.setAttribute('aria-labelledby', titleId);
        heading.append(name);
        if (definition) {
            const titleInput = input('Table name', definition.label, value => {
                definition.label = value;
                name.textContent = value || 'Untitled table';
            });
            titleInput.className = 'template-worksheet-table-name';
            const titleControl = titleInput.querySelector('input');
            titleControl.maxLength = 120;
            titleControl.addEventListener('keydown', event => {
                if (event.key === 'Enter' && !event.isComposing) event.preventDefault();
            });
            name.classList.add('visually-hidden');
            const actions = create('div', null, 'template-worksheet-actions');
            const removeTable = button('Remove table', () => {
                schema.tables.splice(schema.tables.indexOf(definition), 1);
                write();
                renderWorksheet();
                el('visual-add-table').focus();
            }, 'btn btn-sm btn-outline-danger');
            actions.append(button('Add column', () => addWorksheetField(fields, 'New column')), removeTable);
            heading.append(titleInput, actions);
        }
        section.append(heading);
        const scroll = create('div', null, 'template-worksheet-scroll');
        scroll.tabIndex = 0;
        scroll.setAttribute('role', 'region');
        scroll.setAttribute('aria-labelledby', titleId);
        const table = create('table', null, 'template-worksheet');
        const labels = create('tr');
        for (const label of ['#', 'Field name', 'Data type', 'Required', 'Actions']) {
            const cell = create('th', label);
            cell.scope = 'col';
            labels.append(cell);
        }
        const head = create('thead');
        head.append(labels);
        const body = create('tbody');
        fields.forEach((field, index) => body.append(worksheetRow(field, fields, index, title)));
        if (!fields.length) {
            const empty = create('td', fields === schema.header
                ? 'Add a field for information entered once, such as a shift or batch number.'
                : 'Add a column for information entered on each row.', 'template-worksheet-empty');
            empty.colSpan = 5;
            const row = create('tr');
            row.append(empty);
            body.append(row);
        }
        table.append(head, body);
        scroll.append(table);
        section.append(scroll, worksheetPaste(fields));
        return section;
    }
    function worksheetRow(field, fields, index, title) {
        const row = create('tr');
        const number = create('th', String(index + 1));
        number.scope = 'row';
        const describedRow = title + ', row ' + (index + 1);
        const name = create('input', null, 'form-control form-control-sm');
        name.type = 'text';
        name.value = field.label ?? '';
        name.maxLength = 120;
        name.dataset.worksheetName = field.key;
        name.setAttribute('aria-label', 'Field name, ' + describedRow);
        name.addEventListener('input', () => {
            field.label = name.value;
            write();
        });
        name.addEventListener('keydown', event => {
            if (event.key !== 'Enter' || event.isComposing) return;
            event.preventDefault();
            const next = fields[index + (event.shiftKey ? -1 : 1)];
            if (next) focusWorksheetField(next, true);
        });
        const type = create('select', null, 'form-select form-select-sm');
        type.dataset.search = 'off';
        type.setAttribute('aria-label', 'Data type, ' + describedRow);
        for (const {value, label} of fieldTypes) {
            const option = create('option', label);
            option.value = value;
            option.disabled = Boolean(field.formula) && value !== 'number' && value !== 'decimal';
            type.append(option);
        }
        type.value = field.type;
        const choices = button('Edit choices', () => openField(field.key), 'btn btn-sm btn-link px-0');
        choices.setAttribute('aria-label', 'Edit dropdown choices, ' + describedRow);
        choices.hidden = field.type !== 'select';
        type.addEventListener('change', () => {
            changeFieldType(field, type.value);
            choices.hidden = field.type !== 'select';
            write();
        });
        const required = create('input', null, 'form-check-input');
        required.type = 'checkbox';
        required.checked = Boolean(field.required);
        required.setAttribute('aria-label', 'Required, ' + describedRow);
        required.addEventListener('change', () => {
            field.required = required.checked;
            write();
        });
        const shift = offset => {
            const target = index + offset;
            fields[index] = fields[target];
            fields[target] = field;
            write();
            renderWorksheet();
            focusWorksheetField(field);
        };
        const up = button('↑', () => shift(-1));
        up.setAttribute('aria-label', 'Move up, ' + describedRow);
        up.disabled = index === 0;
        const down = button('↓', () => shift(1));
        down.setAttribute('aria-label', 'Move down, ' + describedRow);
        down.disabled = index === fields.length - 1;
        const settings = button('Settings', () => openField(field.key));
        settings.setAttribute('aria-label', 'Settings, ' + describedRow);
        const remove = button('×', () => {
            if (fields !== schema.header && fields !== schema.columns && fields.length === 1) {
                worksheetMessage('Keep at least one column in this table, or choose Remove table.', true);
                return;
            }
            fields.splice(index, 1);
            write();
            renderWorksheet();
            const next = fields[index] ?? fields[index - 1];
            if (next) focusWorksheetField(next);
            else el(fields === schema.header ? 'visual-add-header' : 'visual-add-column').focus();
        });
        remove.setAttribute('aria-label', 'Remove field, ' + describedRow);
        const actions = create('div', null, 'template-worksheet-actions');
        actions.append(up, down, settings, remove);
        row.append(number);
        for (const control of [name, type, required, actions]) {
            const cell = create('td');
            cell.append(control);
            if (control === type) cell.append(choices);
            row.append(cell);
        }
        return row;
    }
    function worksheetPaste(fields) {
        const details = create('details', null, 'template-worksheet-paste');
        const label = create('label', 'Headings', 'form-label');
        const text = create('textarea', null, 'form-control form-control-sm');
        text.rows = 2;
        text.id = 'worksheet-headings-' + (++controlCount);
        label.htmlFor = text.id;
        const hint = create('p', 'Copy one row or one column of headings in Excel. Paste them here to add text fields.', 'form-text');
        const add = button('Add headings', () => {
            let rows;
            try {
                rows = PPMS.parseClipboardTable(text.value);
            } catch (error) {
                worksheetMessage(error.message, true);
                text.focus();
                return;
            }
            if (rows.length > 1 && rows[0].length > 1) {
                worksheetMessage('Copy one row or one column of headings at a time.', true);
                text.focus();
                return;
            }
            const names = rows.flat().map(value => value.trim()).filter(Boolean);
            if (!names.length || names.some(value => value.length > 120 || /[\t\r\n]/.test(value)) || names.length + fields.length > 100) {
                worksheetMessage('Use one line per heading, up to 120 characters per heading and 100 fields per section.', true);
                text.focus();
                return;
            }
            const start = fields.length;
            for (const value of names) fields.push(newField(value));
            write();
            renderWorksheet();
            worksheetMessage(names.length === 1 ? 'Added 1 field.' : 'Added ' + names.length + ' fields.');
            focusWorksheetField(fields[start]);
        });
        details.append(create('summary', 'Paste headings from Excel'), label, text, hint, add);
        return details;
    }
    function renderPreview() {
        const preview = el('builder-preview');
        preview.replaceChildren();
        preview.append(create('h3', el('template-title').value.trim() || 'Untitled production form'));
        const metadata = [
            ['Document', 'template-document'],
            ['Revision', 'template-revision'],
            ['Effective', 'template-effective'],
            ['Series', 'template-series'],
        ].flatMap(([label, id]) => {
            const value = el(id).value.trim();
            return value ? [label + ' ' + value] : [];
        });
        if (metadata.length) preview.append(create('p', metadata.join(' · '), 'small text-center'));

        const fieldLabel = field => (field.label || 'Unnamed field') + (field.required ? ' *' : '');
        const header = create('div', null, 'row g-3');
        for (const field of [{label:'Production date', type:'date', required:true}, ...schema.header]) {
            const width = Math.min(12, Math.max(1, Number(field.span) || 4));
            const column = create('div', null, 'col-md-' + width);
            const box = create('div', null, 'preview-field');
            box.append(create('strong', fieldLabel(field)), create('div', '—'));
            column.append(box);
            header.append(column);
        }
        preview.append(header);
        for (const {label, columns} of tables().filter(table => table.columns.length)) {
            preview.append(create('h4', label, 'h6 mt-3'));
            const wrapper = create('div', null, 'table-responsive');
            const table = create('table', null, 'table table-bordered');
            const head = create('thead');
            const row = create('tr');
            const fieldHeading = field => {
                const heading = create('th', fieldLabel(field));
                heading.scope = 'col';
                heading.style.minWidth = (Number(field.width) || 120) + 'px';
                if (field.unit) heading.append(create('small', field.unit, 'd-block fw-normal'));
                return heading;
            };
            const grouped = columns.some(field => field.group);
            if (grouped) {
                const groups = create('tr');
                for (let index = 0; index < columns.length;) {
                    const field = columns[index];
                    let span = 1;
                    while (field.group && columns[index + span]?.group === field.group) span++;
                    const heading = field.group ? create('th', field.group) : fieldHeading(field);
                    if (field.group) {
                        heading.scope = 'colgroup';
                        heading.colSpan = span;
                    } else {
                        heading.rowSpan = 2;
                    }
                    groups.append(heading);
                    index += span;
                }
                head.append(groups);
            }
            for (const field of columns) {
                if (!grouped || field.group) row.append(fieldHeading(field));
            }
            head.append(row);
            const body = create('tbody');
            for (let index = 0; index < 2; index++) {
                const sample = create('tr');
                for (const field of columns) sample.append(create('td', field.formula ? 'Calculated' : '—'));
                body.append(sample);
            }
            table.append(head, body);
            wrapper.append(table);
            preview.append(wrapper);
        }
        if (schema.summary.length) {
            const totals = create('div', null, 'preview-summary');
            for (const {label} of schema.summary) {
                const cell = create('div');
                cell.append(create('strong', label), create('div', 'Calculated'));
                totals.append(cell);
            }
            preview.append(totals);
        }
    }
    function activate(tab) {
        document.querySelectorAll('[data-builder-tab]').forEach(button=>{const active=button.dataset.builderTab===tab;button.setAttribute('aria-selected',String(active));button.tabIndex=active?0:-1;});
        document.querySelectorAll('[data-builder-pane]').forEach(pane=>pane.hidden=pane.dataset.builderPane!==tab);
        el('builder-review-action').hidden = tab === 'review';
        el('builder-publish-action').hidden = tab !== 'review';
        if (tab === 'review') renderReview();
        if (!definitionLoaded) return;
        if (tab === 'fields') renderFields();
        if (tab === 'calculations') renderSummary();
        if (tab === 'process') renderProcess();
        if (tab === 'preview') renderWorksheet();
    }
    function renderReview() {
        const department = el('template-department').selectedOptions[0];
        const values = {
            title: el('template-title').value.trim(),
            document: el('template-document').value.trim(),
            department: department?.value ? department.textContent.trim() : '',
            fields: definitionLoaded ? allFields().length : '',
            tables: definitionLoaded ? tables().filter(table => table.columns.length).length : '',
        };
        for (const [key, value] of Object.entries(values)) {
            el('template-review-' + key).textContent = value === '' ? '—' : value;
        }
        if (definitionLoaded) renderPreview();
    }
    function definitions() {
        const object=value=>value!==null&&typeof value==='object'&&!Array.isArray(value);
        const next=JSON.parse(schemaInput.value);
        if(!object(next)||!Array.isArray(next.header)||!Array.isArray(next.columns)||!Array.isArray(next.summary))throw new Error('The form needs header, columns, and summary arrays.');
        next.tables??=[];
        if(!Array.isArray(next.tables)||next.tables.some(table=>!object(table)||!Array.isArray(table.columns)))throw new Error('Each table needs a columns array.');
        const fields=[...next.header,...next.columns,...next.tables.flatMap(table=>table.columns),...next.summary];
        if(fields.some(field=>!object(field)||(field.options!==undefined&&!Array.isArray(field.options))))throw new Error('Fields and calculations must be objects with valid option arrays.');
        const nextProcess=processInput.value.trim()?JSON.parse(processInput.value):{inputs:[],outputs:[]};
        if(!object(nextProcess))throw new Error('The process must be an object.');
        nextProcess.inputs??=[];nextProcess.outputs??=[];
        if(!Array.isArray(nextProcess.inputs)||!Array.isArray(nextProcess.outputs)||[...nextProcess.inputs,...nextProcess.outputs].some(mapping=>!object(mapping)||(mapping.code_rule!==undefined&&!object(mapping.code_rule))))throw new Error('Process mappings must be arrays of objects with valid code rules.');
        return {schema:next,process:nextProcess};
    }
    function read() {
        form.querySelectorAll('[data-builder-load-disabled]').forEach(control => {
            control.disabled = false;
            delete control.dataset.builderLoadDisabled;
        });
        try{
            const next=definitions();schema=next.schema;process=next.process;definitionLoaded=true;
            error('');
            activate(form.querySelector('[data-builder-tab][aria-selected="true"]').dataset.builderTab);
        }catch(caught){
            definitionLoaded=false;
            worksheet.replaceChildren();
            worksheetMessage('');
            for(const id of ['visual-builder','summary-builder','process-builder','builder-preview'])el(id).replaceChildren();
            error('Unable to load the builder: '+caught.message+' Correct the advanced configuration and apply it again.');
        }
        if (!definitionLoaded) {
            form.querySelectorAll('[data-builder-pane]:not([data-builder-pane="details"]) :is(button, input, select):enabled').forEach(control => {
                control.disabled = true;
                control.dataset.builderLoadDisabled = '';
            });
        }
    }
    document.querySelectorAll('[data-builder-tab]').forEach((tab,index,buttons)=>{
        tab.addEventListener('click',()=>activate(tab.dataset.builderTab));
        tab.addEventListener('keydown',event=>{if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;event.preventDefault();const next=event.key==='Home'?0:event.key==='End'?buttons.length-1:(index+(event.key==='ArrowRight'?1:-1)+buttons.length)%buttons.length;buttons[next].focus();activate(buttons[next].dataset.builderTab);});
    });
    form.querySelectorAll('[data-builder-go]').forEach(control => {
        control.addEventListener('click', () => {
            const target = control.dataset.builderGo;
            activate(target);
            el('builder-tab-' + target).focus();
        });
    });
    el('builder-add-header').addEventListener('click',()=>{const field={key:uniqueKey('header'),label:'New header field',type:'text',required:false};schema.header.push(field);openFields.add(field.key);write();renderFields();});
    el('builder-add-table').addEventListener('click',()=>{let index=schema.tables.length+1;while(schema.tables.some(table=>table.key==='table_'+index))index++;schema.tables.push({key:'table_'+index,label:'Additional table '+index,columns:[],min_rows:0,max_rows:500});write();renderFields();});
    el('builder-add-summary').addEventListener('click',()=>{schema.summary.push({key:uniqueKey('total'),label:'New total',op:'SUM',table:'main',column:''});write();renderSummary();});
    el('builder-reload').addEventListener('click',read);
    el('visual-add-header').addEventListener('click',()=>addWorksheetField(schema.header,'New header field'));
    el('visual-add-column').addEventListener('click',()=>addWorksheetField(schema.columns,'New column'));
    el('visual-add-table').addEventListener('click',()=>{
        if (schema.tables.length >= 30) {
            worksheetMessage('This form can have up to 30 additional tables.', true);
            return;
        }
        let index=schema.tables.length+1;while(schema.tables.some(table=>table.key==='table_'+index))index++;
        const table = {key:'table_'+index,label:'Additional table '+index,columns:[],min_rows:0,max_rows:500};
        schema.tables.push(table);
        addWorksheetField(table.columns,'New column');
    });
    function openField(key) {
        openFields.add(key);
        activate('fields');
        const field = el('builder-pane-fields').querySelector('[data-builder-key="' + CSS.escape(key) + '"]');
        if (!field) return;
        field.open = true;
        field.scrollIntoView({block:'center'});
        field.querySelector('input,select')?.focus({preventScroll:true});
    }
    const updateTemplateKey = () => {
        const key = el('template-key');
        if (key.readOnly || key.dataset.manual) return;
        const value = slug(el('template-title').value) || slug(el('template-document').value);
        key.value = !value || /^[a-z]/.test(value) ? value : 'form_' + value;
    };
    el('template-title').addEventListener('input', updateTemplateKey);
    el('template-document').addEventListener('input', updateTemplateKey);
    el('template-key').addEventListener('input',()=>{el('template-key').dataset.manual='1';});
    form.addEventListener('invalid', event => {
        const pane = event.target.closest('[data-builder-pane]');
        if (pane) activate(pane.dataset.builderPane);
        event.target.closest('[data-template-options]')?.setAttribute('open', '');
    }, true);
    form.addEventListener('input',()=>{dirty=true;});
    form.addEventListener('submit',event=>{
        error('');
        try{
            // Parse visible advanced editors too; they are the submitted source of truth.
            const submitted = definitions().schema;
            const fields = [...submitted.header, ...submitted.columns, ...submitted.tables.flatMap(table => table.columns), ...submitted.summary];
            if (fields.some(({label}) => typeof label !== 'string' || !label.trim())) {
                throw new Error('Enter a name for every field and calculation.');
            }
            const keys = fields.map(field => field.key);
            if(keys.some(key=>!key||!/^[a-z][a-z0-9_]{0,63}$/.test(key)))throw new Error('Use a valid unique lowercase key for every field and calculation.');
            if(new Set(keys).size!==keys.length)throw new Error('Field and calculation keys must be unique across the document.');
            dirty=false;
        }catch(caught){event.preventDefault();error(caught.message);el('builder-errors').scrollIntoView({block:'center'});}
    });
    window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});
    el('builder-print').addEventListener('click', () => {
        const frame = create('iframe');
        frame.style.cssText = 'position:fixed;left:-9999px;width:1100px;height:800px';
        frame.title = 'Form print preview';
        document.body.append(frame);
        const documentCopy = frame.contentDocument;
        documentCopy.open();
        documentCopy.write(`<!doctype html><html><head><title>Form preview</title>
            <style>
                @page { size: A4 landscape; margin: 12mm; }
                body { font: 12px Arial, sans-serif; margin: 0; color: #202124; overflow-wrap: anywhere; }
                h3 { text-align: center; font-size: 18px; }
                h4 { margin-top: 24px; }
                table { border-collapse: collapse; width: 100%; table-layout: fixed; margin: 16px 0; }
                th, td { min-width: 0 !important; border: 1px solid #aaa; padding: 4px; text-align: left; }
                th { background: #eee; }
                .preview-field { padding: 10px; border: 1px solid #ccc; margin: 8px 0; }
                .preview-summary, .row { display: flex; flex-wrap: wrap; gap: 12px; }
                .preview-summary > div { padding: 12px; border: 1px solid #ccc; }
                .row > div { flex: 1 1 180px; min-width: 0; }
            </style></head><body>${el('builder-preview').innerHTML}</body></html>`);
        documentCopy.close();
        frame.contentWindow.addEventListener('afterprint', () => frame.remove(), {once:true});
        frame.contentWindow.focus();
        frame.contentWindow.print();
    });
    updateTemplateKey();
    read();
    dirty=form.dataset.recovered==='1';
});
