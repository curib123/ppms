const {test,expect}=require('@playwright/test');
const {randomUUID}=require('node:crypto');
const password=process.env.PPMS_BROWSER_PASSWORD;

async function login(page) {
  if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable test users.');
  await page.emulateMedia({reducedMotion:'reduce'});
  await page.goto('/login');
  await page.locator('#email').fill('admin@example.test');
  await page.locator('#password').fill(password);
  await page.getByRole('button',{name:'Sign in',exact:true}).click();
  await expect(page.getByRole('heading',{name:'Production dashboard'})).toBeVisible();
}

async function fixtures(request) {
  const auth=await request.post('/api/v1/auth/login',{data:{email:'admin@example.test',password}});
  expect(auth.ok()).toBeTruthy();
  const headers={Authorization:'Bearer '+(await auth.json()).data.access_token};
  const response=await request.get('/api/v1/templates',{headers});
  expect(response.ok()).toBeTruthy();
  const templates=(await response.json()).data;
  const result={receipt:templates.find(t=>t.template_key==='browser_receipt'),transform:templates.find(t=>t.template_key==='browser_transform'),restricted:templates.find(t=>t.template_key==='browser_restricted')};
  for(const template of Object.values(result))expect(template).toBeTruthy();
  return result;
}

async function selectEnhanced(native,value,term) {
  if(await native.evaluate(node=>Boolean(node.tomselect))){
    const wrapper=native.locator('..').locator('.ts-wrapper');
    await wrapper.locator('.ts-control').click();
    await wrapper.locator('.ts-control input:not(.items-placeholder), .ts-dropdown input.dropdown-input').first().fill(term);
    await wrapper.locator(`.ts-dropdown .option[data-value="${value}"]:visible`).click();
  }else await native.selectOption(String(value));
  await expect(native).toHaveValue(String(value));
}

async function openAdvanced(page,id) {
  const editor=page.locator(id),details=editor.locator('..');
  if(!await details.evaluate(node=>node.open))await details.locator('summary').click();
  return editor;
}

async function loadMapping(page,mapping) {
  const editor=await openAdvanced(page,'#report-mapping-json');
  await editor.fill(JSON.stringify(mapping,null,2));
  await page.getByRole('button',{name:'Load definition',exact:true}).click();
  await expect(page.locator('#report-publish')).toBeEnabled();
}

const metric=(page,name)=>page.locator('#report-rules > section').filter({has:page.getByRole('heading',{name,exact:true})});
const mappingValue=async page=>JSON.parse(await page.locator('#report-mapping-json').inputValue());

test('rejected template drafts preserve metadata and definitions through correction and resubmission',async({page,request})=>{
  const errors=[];page.on('pageerror',error=>errors.push(error.message));
  page.on('dialog',dialog=>dialog.accept());
  const {transform,restricted}=await fixtures(request);
  await login(page);
  await page.goto(`/configuration/template/${transform.id}?duplicate=1`);
  const suffix=randomUUID().slice(0,8),title=`Recovery ${suffix} <checked> "literal"`,key='recovery_'+suffix;
  await page.locator('#template-title').fill(title);
  await page.getByText('Revision and other form details',{exact:true}).click();
  await page.locator('#template-key').fill(key);
  await page.locator('#template-document').fill('REC-'+suffix);
  await page.locator('#template-revision').fill('R-02');
  await page.locator('#template-effective').fill('2026-12-03');
  await page.locator('#template-series').fill('Recovery "A" & B');
  const department=page.locator('#template-department');
  await selectEnhanced(department,restricted.department_id,await department.locator(`option[value="${restricted.department_id}"]`).textContent());
  // The copied revision has reviews enabled. An omitted checkbox must stay unchecked after rejection.
  await page.locator('[name="review_enabled"]').uncheck();
  await page.getByRole('tab',{name:'Field settings',exact:true}).click();
  const header=page.locator('.builder-section').first().locator('.builder-field').first();
  if(!await header.evaluate(node=>node.open))await header.locator('summary').first().click();
  const literal='</textarea><script>window.__ppmsRecoveredInjection=true</script>';
  await header.getByLabel('Field label',{exact:true}).fill('Recovered shift note');
  await header.getByLabel('Default value',{exact:true}).fill(literal);
  await page.getByRole('tab',{name:'Material tracking',exact:true}).click();
  const output=page.locator('#process-builder .process-side').last();
  await output.getByLabel('Quantity conversion factor',{exact:true}).fill('2.5');
  await output.getByLabel('Quantity field',{exact:true}).selectOption('');
  const schema=await page.locator('#schema-json').inputValue(),process=await page.locator('#process-json').inputValue();
  await page.getByRole('button',{name:'Save draft template',exact:true}).click();
  await expect(page.getByText('Invalid material or quantity field.',{exact:true})).toBeVisible();
  for(const [selector,value] of Object.entries({'#template-title':title,'#template-key':key,'#template-document':'REC-'+suffix,'#template-revision':'R-02','#template-effective':'2026-12-03','#template-series':'Recovery "A" & B','#template-department':String(restricted.department_id),'#schema-json':schema,'#process-json':process}))await expect(page.locator(selector)).toHaveValue(value);
  await expect(page.locator('[name="review_enabled"]')).not.toBeChecked();
  expect(await page.evaluate(()=>window.__ppmsRecoveredInjection)).toBeUndefined();

  // A malformed definition rejected by the server must remain escaped text, not execute or reset the editor.
  const processEditor=await openAdvanced(page,'#process-json');
  const malformed='{"outputs":['+literal;
  await processEditor.fill(malformed);
  await page.locator('#builder-form').evaluate(form=>form.submit());
  await expect(page.locator('#process-json')).toHaveValue(malformed);
  await expect(page.locator('#schema-json')).toHaveValue(schema);
  await expect(page.locator('#builder-errors')).toContainText('Correct the advanced configuration');
  await expect(page.locator('#builder-add-header')).toBeDisabled();
  expect(await page.evaluate(()=>window.__ppmsRecoveredInjection)).toBeUndefined();
  await (await openAdvanced(page,'#process-json')).fill(process);
  await page.getByRole('button',{name:'Apply advanced changes',exact:true}).click();
  await page.getByRole('tab',{name:'Material tracking',exact:true}).click();
  await output.getByLabel('Quantity field',{exact:true}).selectOption('qty');
  await page.getByRole('button',{name:'Save draft template',exact:true}).click();
  await expect(page.getByText('Template draft saved. Continue editing or publish when ready.',{exact:true})).toBeVisible();
  await expect(page.locator('#template-title')).toHaveValue(title);
  await expect(page.locator('#template-key')).toHaveValue(key);
  await expect(page.locator('[name="review_enabled"]')).not.toBeChecked();
  const saved=await page.request.get(new URL(page.url()).pathname+'/data');
  expect(saved.ok()).toBeTruthy();
  const template=await saved.json();
  expect(template.schema.header[0]).toMatchObject({label:'Recovered shift note',default:literal});
  expect(template.process.inputs).toHaveLength(JSON.parse(process).inputs.length);
  expect(template.process.outputs[0]).toMatchObject({quantity_field:'qty',quantity_factor:'2.500000'});
  expect(errors).toEqual([]);
});

test('rejected report mappings preserve every edited source and can be corrected and published',async({page,request})=>{
  const errors=[];page.on('pageerror',error=>errors.push(error.message));
  const {receipt}=await fixtures(request);
  await login(page);await page.goto('/reports/monthly?key=egg');
  // Exercise a malformed source object through the real controller before loading a correctable mapping.
  await (await openAdvanced(page,'#report-mapping-json')).fill('{"accepted":[null]}');
  await page.locator('#report-builder-form').evaluate(form=>form.submit());
  await expect(page.locator('#report-mapping-json')).toHaveValue('{"accepted":[null]}');
  await expect(page.locator('#report-builder-error')).toContainText('Correct the advanced mapping definition');
  await expect(page.locator('#report-publish')).toBeDisabled();
  const mapping={
    accepted:[{form_version_id:String(receipt.id),section:'rows',field:'qty',op:'SUM',factor:'1.234567'}],
    cracked:[{form_version_id:String(receipt.id),section:'rows',field:'code',op:'SUM',factor:'1'}],
    broken:[{form_version_id:String(receipt.id),section:'rows',field:'qty',op:'SUM',factor:''}]
  };
  await loadMapping(page,mapping);
  await page.getByRole('button',{name:'Publish report mapping',exact:true}).click();
  await expect(page.getByText('SUM requires a numeric source.',{exact:true})).toBeVisible();
  expect(await mappingValue(page)).toEqual(mapping);
  const accepted=metric(page,'Accepted Whole Eggs (pcs)'),cracked=metric(page,'Cracked Eggs (pcs)'),broken=metric(page,'Total Whole Eggs Broke (pcs)');
  await expect(accepted.getByLabel('Accepted Whole Eggs conversion factor',{exact:true})).toHaveValue('1.234567');
  await expect(cracked.getByLabel('Cracked Eggs source field',{exact:true})).toHaveValue('code');
  await expect(broken.getByLabel('Total Whole Eggs Broke conversion factor',{exact:true})).toHaveValue('');
  await cracked.getByLabel('Calculation',{exact:true}).selectOption('COUNT');
  await broken.getByLabel('Total Whole Eggs Broke conversion factor',{exact:true}).fill('2.5');
  await expect(page.locator('#report-publish')).toBeEnabled();
  await page.getByRole('button',{name:'Publish report mapping',exact:true}).click();
  await expect(page.getByText('Controlled report mapping published.',{exact:true})).toBeVisible();
  const saved=await mappingValue(page);
  expect(saved.accepted[0]).toMatchObject({form_version_id:Number(receipt.id),field:'qty',op:'SUM',factor:'1.234567'});
  expect(saved.cracked[0]).toMatchObject({form_version_id:Number(receipt.id),field:'code',op:'COUNT'});
  expect(saved.broken[0]).toMatchObject({form_version_id:Number(receipt.id),field:'qty',op:'SUM',factor:'2.500000'});
  expect(errors).toEqual([]);
});

test('late report field responses cannot replace the final revision or bypass loading protection',async({page,request})=>{
  const {receipt,transform}=await fixtures(request);
  await login(page);
  let release,arrived,finished;
  const held=new Promise(resolve=>{release=resolve;}),responseReady=new Promise(resolve=>{arrived=resolve;}),lateFinished=new Promise(resolve=>{finished=resolve;});
  const sourcePath=`/configuration/template/${transform.id}/data`;
  await page.route('**'+sourcePath,async route=>{
    const response=await route.fetch();arrived();await held;
    await route.fulfill({response});finished();
  });
  try{
    await page.goto('/reports/monthly?key=baking');
    await loadMapping(page,{baked:[]});
    const baked=metric(page,'Total Baked (kls)');
    await baked.getByRole('button',{name:'Add source',exact:true}).click();
    const revision=baked.locator('select[aria-label="Form revision"]'),field=baked.getByLabel('Total Baked source field',{exact:true});
    await selectEnhanced(revision,transform.id,'Browser transformation');
    await responseReady;
    await expect(field).toBeDisabled();
    await expect(page.locator('#report-publish')).toBeDisabled();
    await selectEnhanced(revision,receipt.id,'Browser receipt');
    await expect(field).toBeEnabled();
    await expect(field.locator('option[value="source"]')).toHaveCount(0);
    await field.selectOption('qty');
    const lateResponse=page.waitForResponse(response=>new URL(response.url()).pathname===sourcePath);
    release();await lateFinished;await (await lateResponse).finished();
    await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    await expect(field).toHaveValue('qty');
    await expect(field.locator('option[value="source"]')).toHaveCount(0);
    expect((await mappingValue(page)).baked[0]).toMatchObject({form_version_id:String(receipt.id),field:'qty'});
    await page.getByRole('button',{name:'Publish report mapping',exact:true}).click();
    await expect(page.getByText('Controlled report mapping published.',{exact:true})).toBeVisible();
    expect((await mappingValue(page)).baked[0]).toMatchObject({form_version_id:Number(receipt.id),field:'qty'});
  }finally{release();}
});

test('additional report sources inherit the metric calculation and publish a consistent count',async({page,request})=>{
  const {receipt,transform}=await fixtures(request);
  await login(page);await page.goto('/reports/monthly?key=forming');
  await loadMapping(page,{batches:[{form_version_id:String(receipt.id),section:'rows',field:'qty',op:'SUM',factor:'1'}]});
  const batches=metric(page,'Total Number of Batch');
  await batches.getByLabel('Calculation',{exact:true}).selectOption('COUNT');
  await batches.getByRole('button',{name:'Add source',exact:true}).click();
  const rules=batches.locator('.report-rule');
  await expect(rules).toHaveCount(2);
  for(const row of await rules.all())await expect(row.getByLabel('Calculation',{exact:true})).toHaveValue('COUNT');
  await selectEnhanced(rules.nth(1).locator('select[aria-label="Form revision"]'),transform.id,'Browser transformation');
  const secondField=rules.nth(1).getByLabel('Total Number of Batch source field',{exact:true});
  await expect(secondField).toBeEnabled();await secondField.selectOption('code');
  expect((await mappingValue(page)).batches.map(rule=>rule.op)).toEqual(['COUNT','COUNT']);
  await page.getByRole('button',{name:'Publish report mapping',exact:true}).click();
  await expect(page.getByText('Controlled report mapping published.',{exact:true})).toBeVisible();
  const saved=(await mappingValue(page)).batches;
  expect(saved.map(rule=>rule.op)).toEqual(['COUNT','COUNT']);
  expect(saved.map(rule=>rule.form_version_id)).toEqual([Number(receipt.id),Number(transform.id)]);
});
