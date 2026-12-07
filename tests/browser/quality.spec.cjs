// Quality assurance acceptance: three tabs, optional inspections, enforceable holds and rejections,
// and corrective actions with independent verification. Production never waits for any of it.
const {test,expect}=require('./fixtures.cjs');
const {randomUUID}=require('node:crypto');
const {plantDate,signIn,apiAs,formVersion,useLot,findLot,receiveLot,selectReference,searchGrid}=require('./helpers.cjs');

const CRITERIA=[
    {key:'moisture',label:'Moisture',type:'decimal',unit:'%',min:'1',max:'5'},
    {key:'appearance',label:'Appearance',type:'select',options:['Conforming']},
];
let receiptForm,useForm;

test.beforeAll(async({playwright},workerInfo)=>{
    const request=await playwright.request.newContext({baseURL:workerInfo.project.use.baseURL});
    try{
        const admin=await apiAs(request,'admin@example.test');
        receiptForm=await formVersion(admin,'browser_qa_receipt');
        useForm=await formVersion(admin,'browser_qa_use');
        const material=(await admin.get('/api/v1/master-data')).materials.find(item=>item.code==='BROWSER_QA');
        // A specification exists for every test below. Having one never makes an inspection compulsory.
        await admin.post('/api/v1/quality/specifications',{material_id:Number(material.id),document_number:'PI-BQA',document_revision:'001',title:'Browser QA acceptance limits',effective_on:plantDate(-1),description:'Browser acceptance specification.',criteria:CRITERIA});
    }finally{await request.dispose();}
});

const flash=page=>page.locator('.alert[role="status"]');

test('specifications are published, viewed and revised from the Specifications tab',async({page,request})=>{
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    await signIn(page,'admin@example.test');
    await page.getByRole('link',{name:'Quality assurance',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Quality assurance',exact:true})).toBeVisible();
    await expect(page.getByRole('tab')).toHaveText([/^Specifications$/,/^Inspections$/,/^Corrective actions/]);
    await expect(page.getByRole('tab',{name:'Specifications'})).toHaveAttribute('aria-selected','true');

    const suffix=randomUUID().slice(0,6).toUpperCase(),title='Browser QA limits '+suffix,document='PI-UI-'+suffix;
    await page.getByRole('button',{name:'New specification',exact:true}).click();
    const modal=page.locator('#specification-modal');
    await expect(modal).toBeVisible();
    await selectReference(modal,'material_id','Browser QA material');
    await expect(modal.locator('#spec-material-hint')).toContainText('This will be version');
    await modal.locator('#spec-title').fill(title);
    await modal.locator('#spec-document').fill(document);
    await modal.locator('#spec-revision').fill('001');
    await modal.locator('#spec-effective').fill(plantDate(-1));
    await modal.locator('#spec-description').fill('Sampling and storage instructions copied from the controlled plant document.');
    const first=modal.locator('[data-criterion]').nth(0);
    await first.getByLabel('Check name',{exact:true}).fill('Moisture');
    await first.getByLabel('Unit',{exact:true}).fill('%');
    await first.getByLabel('Minimum accepted',{exact:true}).fill('1');
    await first.getByLabel('Maximum accepted',{exact:true}).fill('5');
    await modal.getByRole('button',{name:'Add check',exact:true}).click();
    const second=modal.locator('[data-criterion]').nth(1);
    await second.getByLabel('Check name',{exact:true}).fill('Appearance');
    await second.getByLabel('Check type',{exact:true}).selectOption('select');
    await second.getByLabel('Accepted results',{exact:true}).fill('Conforming');
    await modal.getByRole('button',{name:'Publish specification',exact:true}).click();
    await expect(flash(page)).toContainText('Quality specification published.');

    let rows=await searchGrid(page,'specifications-grid',document);
    await expect(rows).toHaveCount(1);
    await expect(rows).toContainText('Browser QA material');
    await expect(rows).toContainText('Current');
    await expect(rows.locator('td').nth(5)).toHaveText('2'); // two checks
    await rows.getByRole('button',{name:'View',exact:true}).click();
    const view=page.locator('#specification-view');
    await expect(view).toBeVisible();
    await expect(view).toContainText(title);
    const criteria=view.locator('.criteria-table');
    await expect(criteria).toContainText('Moisture');
    await expect(criteria).toContainText('1 to 5');
    await expect(criteria).toContainText('Conforming');

    // A revision keeps the earlier version and its history.
    await view.getByRole('button',{name:'New revision from this version',exact:true}).click();
    await expect(modal).toBeVisible();
    await expect(modal.locator('#spec-title')).toHaveValue(title);
    await expect(modal.locator('#spec-revision')).toHaveValue('');
    // The checks carry over; the controlled revision and its effective date are a deliberate new decision.
    await expect(modal.locator('[data-criterion]')).toHaveCount(2);
    await expect(modal.locator('[data-criterion]').nth(0).getByLabel('Maximum accepted',{exact:true})).toHaveValue('5');
    await expect(modal.locator('#spec-effective')).toHaveValue('');
    await modal.locator('#spec-revision').fill('002');
    await modal.locator('#spec-effective').fill(plantDate(-1));
    await modal.locator('#spec-description').fill('Revised sampling instructions from the controlled plant document.');
    await modal.getByRole('button',{name:'Publish specification',exact:true}).click();
    await expect(modal).toBeHidden(); // the page reloaded; the earlier notice is gone
    await expect(flash(page)).toContainText('Quality specification published.');
    rows=await searchGrid(page,'specifications-grid',document);
    await expect(rows).toHaveCount(2);
    await expect(rows.filter({hasText:'Current'})).toHaveCount(1);
    await expect(rows.filter({hasText:'Superseded'})).toHaveCount(1);
    await rows.filter({hasText:'Current'}).getByRole('button',{name:'View',exact:true}).click();
    await expect(view).toContainText('revision 001');
    await expect(view).toContainText('revision 002');

    // Only people who may specify can publish; personnel cannot.
    const operator=await apiAs(request,'operator@example.test');
    expect((await operator.raw.post('/api/v1/quality/specifications',{material_id:1})).status()).toBe(403);
    expect(errors).toEqual([]);
});

test('inspection is optional: uninspected and pending lots stay usable and a passing inspection changes nothing',async({page,request})=>{
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    const admin=await apiAs(request,'admin@example.test');
    const untouched=await receiveLot(admin,receiptForm);
    const inspected=await receiveLot(admin,receiptForm);

    // Right after submission the lot is official and usable; nobody has inspected it and nobody had to.
    let state=await admin.get('/api/v1/lots/'+untouched.id);
    expect(state.availability).toBe('available');
    expect(state.inspection_status).toBe('not_inspected');
    expect(Number(state.quantity)).toBe(10);
    expect((await useLot(admin,useForm,untouched.id,'1')).ok()).toBeTruthy();
    state=await admin.get('/api/v1/lots/'+untouched.id);
    expect(Number(state.quantity)).toBe(9);
    expect(state.inspection_status).toBe('not_inspected');

    await signIn(page,'admin@example.test');
    await page.goto('/quality?tab=inspections');
    await expect(page.getByRole('tab',{name:'Inspections'})).toHaveAttribute('aria-selected','true');
    let row=await searchGrid(page,'inspections-grid',inspected.code);
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('Available');
    await expect(row).toContainText('Not inspected');

    // Not inspected is a filter of its own and is never shown as passed.
    await page.getByRole('button',{name:/Not inspected/}).click();
    await expect(page.locator('#inspections-grid tbody tr').first()).toContainText('Not inspected');
    await expect(page.locator('#inspections-grid tbody tr',{hasText:'Passed'})).toHaveCount(0);
    await page.locator('#inspections-grid_wrapper').getByRole('button',{name:'Clear filters'}).click();

    // A pending inspection is recorded without any measurements and blocks nothing.
    row=await searchGrid(page,'inspections-grid',inspected.code);
    await row.getByRole('button',{name:'Inspect',exact:true}).click();
    const modal=page.locator('#inspection-modal');
    await expect(modal.locator('#inspection-details')).toBeVisible();
    await expect(modal.locator('#inspection-lot-info')).toContainText(inspected.code);
    await expect(modal.locator('#inspection-lot-info')).toContainText('Browser QA material');
    await expect(modal.locator('#inspection-spec')).toContainText('Measure against this specification');
    await modal.locator('input[name="result"][value="pending"]').check();
    await modal.getByRole('button',{name:'Save inspection',exact:true}).click();
    await expect(flash(page)).toContainText('It does not block use of the lot.');
    row=await searchGrid(page,'inspections-grid',inspected.code);
    await expect(row).toContainText('Available');
    await expect(row).toContainText('Pending');
    state=await admin.get('/api/v1/lots/'+inspected.id);
    expect(state.inspection_status).toBe('pending');
    expect(state.availability).toBe('available');
    expect((await useLot(admin,useForm,inspected.id,'1')).ok()).toBeTruthy();

    // A passing inspection records the measurements and leaves the lot available.
    await row.getByRole('button',{name:'Inspect',exact:true}).click();
    await expect(modal.locator('#inspection-details')).toBeVisible();
    await expect(modal.locator('#inspection-history')).toContainText('Pending');
    await modal.locator('#measurement-0').fill('3');
    await modal.locator('#measurement-1').fill('Conforming');
    await expect(modal.locator('input[name="result"][value="passed"]')).toBeChecked();
    await expect(modal.locator('#inspection-disposition')).toHaveValue('keep');
    await modal.getByRole('button',{name:'Save inspection',exact:true}).click();
    await expect(flash(page)).toContainText('Inspection recorded as passed.');
    row=await searchGrid(page,'inspections-grid',inspected.code);
    await expect(row).toContainText('Passed');
    await expect(row).toContainText('Available');

    // The record that made the lot is official and stays in its own place; nothing here approved it.
    const record=(await admin.get('/api/v1/lots/'+inspected.id)).record_id;
    expect((await admin.get('/api/v1/records/'+record)).status).toBe('submitted');
    expect(errors).toEqual([]);
});

test('a failed inspection holds the lot until corrective work is verified and the lot is re-inspected',async({page,request})=>{
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    const admin=await apiAs(request,'admin@example.test');
    const operator=await apiAs(request,'operator@example.test');
    const worker=await operator.me();
    const lot=await receiveLot(admin,receiptForm);

    await signIn(page,'admin@example.test');
    await page.goto('/quality?tab=inspections');
    let row=await searchGrid(page,'inspections-grid',lot.code);
    await row.getByRole('button',{name:'Inspect',exact:true}).click();
    const modal=page.locator('#inspection-modal');
    await expect(modal.locator('#inspection-details')).toBeVisible();
    await modal.locator('#measurement-0').fill('7');
    await modal.locator('#measurement-1').fill('Conforming');
    await expect(modal.locator('.measurement-card').first()).toContainText('Outside limits');
    await expect(modal.locator('input[name="result"][value="failed"]')).toBeChecked();
    await expect(modal.locator('#inspection-disposition')).toHaveValue('held');
    await modal.locator('#inspection-findings').fill('Moisture is above the accepted limit.');
    await modal.getByRole('button',{name:'Save inspection',exact:true}).click();
    await expect(flash(page)).toContainText('Inspection recorded as failed. The lot is on hold.');
    row=await searchGrid(page,'inspections-grid',lot.code);
    await expect(row).toContainText('On hold');
    await expect(row).toContainText('Failed');

    // The hold is enforced: production cannot consume the lot.
    const blocked=await useLot(admin,useForm,lot.id);
    expect(blocked.status()).toBe(409);
    expect(await blocked.text()).toMatch(/hold/i);

    // A corrective action is raised in the browser, linked to the lot and to the failed inspection.
    await page.getByRole('tab',{name:/^Corrective actions/}).click();
    await page.getByRole('button',{name:'New corrective action',exact:true}).click();
    const form=page.locator('#action-modal');
    await expect(form).toBeVisible();
    await selectReference(form,'lot_id',lot.code);
    await expect(form.locator('#action-inspection')).toBeEnabled();
    await form.locator('#action-inspection').selectOption({index:1});
    const title='Investigate moisture '+lot.code;
    await form.locator('#action-name').fill(title);
    await selectReference(form,'assigned_to',worker.username);
    await form.locator('#action-description').fill('Find the cause of the high moisture reading and document the corrective work.');
    await form.getByRole('button',{name:'Create action',exact:true}).click();
    await expect(flash(page)).toContainText('Corrective action opened and assigned.');
    let actionRow=await searchGrid(page,'actions-grid',title);
    await expect(actionRow).toHaveCount(1);
    await expect(actionRow).toContainText('Open');
    await expect(actionRow).toContainText('Lot '+lot.code);
    await expect(actionRow).toContainText(worker.username);

    // Release stays refused while the action is unfinished.
    const early=await admin.raw.post(`/api/v1/quality/lots/${lot.id}/status`,{status:'released',reason:'Early release attempt.',acknowledge_failed:true});
    expect(early.status()).toBe(409);

    // The responsible person works the action; they cannot verify their own work.
    const listed=await admin.get('/api/v1/quality/actions',{'search[value]':title});
    expect(listed.data).toHaveLength(1);
    const actionId=listed.data[0].id;
    const detail=async()=>operator.get('/api/v1/quality/actions/'+actionId);
    const advance=async(status,remarks)=>operator.raw.post('/api/v1/quality/actions/'+actionId,{version:(await detail()).version,status,remarks});
    expect((await advance('in_progress','Investigation started.')).ok()).toBeTruthy();
    expect((await advance('resolved','Cause found and corrected; retained sample conforms.')).ok()).toBeTruthy();
    expect((await advance('verified','Attempted self-verification.')).status()).toBe(403);

    // Another quality officer verifies it in the browser.
    await page.goto('/quality?tab=actions');
    actionRow=await searchGrid(page,'actions-grid',title);
    await expect(actionRow).toContainText('Resolved');
    await actionRow.getByRole('button',{name:'Open',exact:true}).click();
    const view=page.locator('#action-view');
    await expect(view).toBeVisible();
    await expect(view).toContainText('Cause found and corrected');
    await view.locator('#action-next').selectOption('verified');
    await view.locator('#action-remarks').fill('Evidence independently reviewed by quality administration.');
    await view.getByRole('button',{name:'Save update',exact:true}).click();
    await expect(flash(page)).toContainText('Corrective action updated.');
    await expect(page.locator('#action-view')).toContainText('Verified');
    expect((await detail()).status).toBe('verified');

    // Verified work still does not release the lot by itself; QA re-inspects and releases it.
    expect((await useLot(admin,useForm,lot.id)).status()).toBe(409);
    await page.goto('/quality?tab=inspections');
    row=await searchGrid(page,'inspections-grid',lot.code);
    await expect(row).toContainText('On hold');
    await row.getByRole('button',{name:'Inspect',exact:true}).click();
    await expect(modal.locator('#inspection-details')).toBeVisible();
    await expect(modal.locator('#inspection-history')).toContainText('Moisture is above the accepted limit.');
    await modal.locator('#measurement-0').fill('3');
    await modal.locator('#measurement-1').fill('Conforming');
    await expect(modal.locator('input[name="result"][value="passed"]')).toBeChecked();
    await modal.locator('#inspection-disposition').selectOption('released');
    await modal.locator('#inspection-notes').fill('Re-inspection after verified corrective action.');
    await modal.getByRole('button',{name:'Save inspection',exact:true}).click();
    await expect(flash(page)).toContainText('Inspection recorded as passed.');
    row=await searchGrid(page,'inspections-grid',lot.code);
    await expect(row).toContainText('Available');
    await expect(row).toContainText('Passed');
    expect((await useLot(admin,useForm,lot.id)).ok()).toBeTruthy();
    expect(errors).toEqual([]);
});

test('explicit QA holds and rejections stay enforceable, cascade to downstream lots and can be released',async({page,request})=>{
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    const admin=await apiAs(request,'admin@example.test');
    const held=await receiveLot(admin,receiptForm);
    const rejected=await receiveLot(admin,receiptForm);
    // Make a downstream lot out of the first one before it is held.
    const childCode='BQA-CHILD-'+randomUUID().slice(0,6).toUpperCase();
    expect((await useLot(admin,useForm,held.id,'2',childCode)).ok()).toBeTruthy();
    const child=await findLot(admin,childCode);

    await signIn(page,'admin@example.test');
    await page.goto('/quality?tab=inspections');
    let row=await searchGrid(page,'inspections-grid',held.code);
    await row.getByRole('button',{name:'Hold / reject',exact:true}).click();
    const dialog=page.locator('#status-modal');
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#status-lot')).toContainText(held.code);
    await dialog.locator('#status-value').selectOption({label:'Place on hold'});
    await dialog.locator('#status-reason').fill('Supplier notice: possible contamination. Hold while it is checked.');
    await dialog.locator('input[name="cascade"]').check();
    await dialog.getByRole('button',{name:'Save decision',exact:true}).click();
    await expect(flash(page)).toContainText('Lot placed on hold. Production cannot use it until QA releases it.');
    await expect(flash(page)).toContainText('downstream lot(s) were also placed on hold');
    row=await searchGrid(page,'inspections-grid',held.code);
    await expect(row).toContainText('On hold');
    await expect(row).toContainText('Not inspected'); // a hold is not an inspection result
    expect((await admin.get('/api/v1/lots/'+child.id)).availability).toBe('held');
    const refused=await useLot(admin,useForm,held.id);
    expect(refused.status()).toBe(409);
    expect(await refused.text()).toMatch(/hold/i);

    // The hold and the reason are kept in the lot's history.
    await row.getByRole('button',{name:'Inspect',exact:true}).click();
    const modal=page.locator('#inspection-modal');
    await expect(modal.locator('#inspection-details')).toBeVisible();
    await expect(modal.locator('#inspection-history')).toContainText('Available → On hold');
    await expect(modal.locator('#inspection-history')).toContainText('Supplier notice');
    await modal.getByRole('button',{name:'Cancel',exact:true}).click();
    await expect(modal).toBeHidden();

    // Releasing it is a separate, explicit QA decision.
    row=await searchGrid(page,'inspections-grid',held.code);
    await row.getByRole('button',{name:'Release / reject',exact:true}).click();
    await expect(dialog).toBeVisible();
    await dialog.locator('#status-value').selectOption({label:'Release for use'});
    await dialog.locator('#status-reason').fill('Supplier confirmed the lot is unaffected.');
    await dialog.getByRole('button',{name:'Save decision',exact:true}).click();
    await expect(flash(page)).toContainText('Lot released from hold.');
    row=await searchGrid(page,'inspections-grid',held.code);
    await expect(row).toContainText('Available');
    expect((await useLot(admin,useForm,held.id)).ok()).toBeTruthy();

    // A rejected lot cannot be used either, and stays in traceability.
    row=await searchGrid(page,'inspections-grid',rejected.code);
    await row.getByRole('button',{name:'Hold / reject',exact:true}).click();
    await expect(dialog).toBeVisible();
    await dialog.locator('#status-value').selectOption({label:'Reject the lot'});
    await dialog.locator('#status-reason').fill('Packaging damaged on receipt; rejected.');
    await dialog.getByRole('button',{name:'Save decision',exact:true}).click();
    await expect(flash(page)).toContainText('Lot rejected. Production cannot use it.');
    row=await searchGrid(page,'inspections-grid',rejected.code);
    await expect(row).toContainText('Rejected');
    const refusedRejected=await useLot(admin,useForm,rejected.id);
    expect(refusedRejected.status()).toBe(409);
    expect(await refusedRejected.text()).toMatch(/rejected/i);
    expect((await admin.get('/api/v1/traceability/search',{code:rejected.code}))).toHaveLength(1);
    expect(errors).toEqual([]);
});

test('personnel only see and work their own corrective actions',async({page,request})=>{
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    const admin=await apiAs(request,'admin@example.test');
    const operator=await apiAs(request,'operator@example.test');
    const worker=await operator.me();
    const lot=await receiveLot(admin,receiptForm);
    const title='Check storage temperature for '+lot.code;
    const id=randomUUID();
    await admin.post('/api/v1/quality/actions',{id,lot_id:lot.id,title,description:'Confirm the storage temperature record for this lot.',assigned_to:worker.id,due_on:plantDate(7)});

    await signIn(page,'operator@example.test');
    await page.getByRole('link',{name:'Quality assurance',exact:true}).click();
    await expect(page.getByRole('heading',{name:'My corrective actions',exact:true})).toBeVisible();
    await expect(page.getByRole('tab')).toHaveText([/^Corrective actions/]);
    await expect(page.getByRole('button',{name:'New corrective action'})).toHaveCount(0);
    await expect(page.getByRole('button',{name:'New specification'})).toHaveCount(0);
    const mine=await searchGrid(page,'actions-grid',title);
    await expect(mine).toHaveCount(1);
    await mine.getByRole('button',{name:'Open',exact:true}).click();
    const view=page.locator('#action-view');
    await expect(view).toBeVisible();
    await view.locator('#action-next').selectOption('in_progress');
    await view.locator('#action-remarks').fill('Checking the storage temperature record now.');
    await view.getByRole('button',{name:'Save update',exact:true}).click();
    await expect(flash(page)).toContainText('Corrective action updated.');
    await expect(page.locator('#action-view')).toContainText('In progress');

    // Everything else in quality assurance is refused to people without the QA permissions.
    const denied=[
        operator.raw.post('/api/v1/quality/inspections',{operation_id:randomUUID(),lot_id:lot.id,result:'pending'}),
        operator.raw.post(`/api/v1/quality/lots/${lot.id}/status`,{status:'held',reason:'Not allowed.'}),
        operator.raw.post('/api/v1/quality/actions',{id:randomUUID(),lot_id:lot.id,title:'x',description:'x',assigned_to:worker.id,due_on:plantDate(3)}),
        operator.raw.get('/api/v1/quality/specifications'),
        operator.raw.get('/api/v1/quality/inspections'),
    ];
    for(const response of await Promise.all(denied))expect(response.status()).toBe(403);
    expect((await page.request.get('/quality/inspections/grid')).status()).toBe(403);
    expect((await page.request.get('/quality/specifications/grid')).status()).toBe(403);
    expect(errors).toEqual([]);
});

test('the quality page keeps its layout in both themes and at every screen width',async({page},testInfo)=>{
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    await page.emulateMedia({reducedMotion:'reduce'});
    await page.setViewportSize({width:1440,height:1000});
    await signIn(page,'admin@example.test');
    const tabs=['specifications','inspections','actions'];
    const theme=async value=>{
        if(await page.locator('html').getAttribute('data-bs-theme')!==value)await page.locator('[data-theme-toggle]').click();
        await expect(page.locator('html')).toHaveAttribute('data-bs-theme',value);
    };
    const open=async tab=>{
        await page.goto('/quality?tab='+tab);
        await expect(page.locator(`#${tab}-grid tbody td.dt-empty`,{hasText:'Loading'})).toHaveCount(0);
        await expect(page.locator(`#${tab}-grid_wrapper .dt-processing`)).toBeHidden();
        await expect(page.locator(`#${tab}-grid tbody tr`).first()).toBeVisible();
    };
    const fits=async label=>expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),label+' pushes the page sideways').toBe(true);
    const screenshot=async name=>{
        await page.evaluate(()=>window.scrollTo({top:0,left:0,behavior:'instant'}));
        const path=testInfo.outputPath(name+'.png');
        await page.screenshot({path,fullPage:true,animations:'disabled'});
        await testInfo.attach(name,{path,contentType:'image/png'});
    };
    // Wide grids scroll inside their own panel; the page itself never scrolls sideways.
    for(const width of [1440,1280,1024,768,390]){
        await page.setViewportSize({width,height:900});
        for(const tab of tabs){await open(tab);await fits(`${tab} at ${width}px`);}
    }
    await page.setViewportSize({width:1440,height:1000});
    for(const tab of tabs){
        await open(tab);
        await theme('light');await screenshot(`quality-${tab}-light`);
        await theme('dark');await screenshot(`quality-${tab}-dark`);
    }
    // The inspection dialog is the densest screen; it must stay usable in the dark theme and on a phone.
    await page.getByRole('tab',{name:'Inspections'}).click();
    await page.locator('#inspections-grid tbody tr').first().getByRole('button',{name:'Inspect',exact:true}).click();
    await expect(page.locator('#inspection-details')).toBeVisible();
    await screenshot('quality-inspection-dialog-dark');
    await page.keyboard.press('Escape');
    await expect(page.locator('#inspection-modal')).toBeHidden();
    await theme('light');
    await page.setViewportSize({width:390,height:844});
    for(const tab of tabs){await open(tab);await screenshot(`quality-${tab}-mobile`);}
    await open('inspections');
    await page.locator('#inspections-grid tbody tr').first().getByRole('button',{name:'Inspect',exact:true}).click();
    await expect(page.locator('#inspection-details')).toBeVisible();
    await fits('the inspection dialog on a phone');
    await screenshot('quality-inspection-dialog-mobile');
    expect(errors).toEqual([]);
});
