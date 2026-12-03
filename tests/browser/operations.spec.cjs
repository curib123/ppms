const {test,expect}=require('@playwright/test');
const {randomUUID}=require('node:crypto');
const password=process.env.PPMS_BROWSER_PASSWORD;

function plantDate(instant=new Date()){
  const parts=Object.fromEntries(new Intl.DateTimeFormat('en',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(instant).map(part=>[part.type,part.value]));
  return `${parts.year}-${parts.month}-${parts.day}`;
}

async function selectReference(scope,name,term){
  const native=scope.locator(`select[name="${name}"]`);
  const wrapper=native.locator('..').locator('.ts-wrapper');
  await wrapper.locator('.ts-control').click();
  const search=wrapper.locator('.ts-control input:not(.items-placeholder), .ts-dropdown input.dropdown-input').first();
  await search.fill(term);
  await wrapper.locator('.ts-dropdown .option:visible').filter({hasText:term}).first().click();
  await expect(native).not.toHaveValue('');
}

async function selectRevision(native,value,searchTerm){
  if(await native.evaluate(node=>Boolean(node.tomselect))){
    const wrapper=native.locator('..').locator('.ts-wrapper');
    await wrapper.locator('.ts-control').click();
    await wrapper.locator('.ts-control input:not(.items-placeholder), .ts-dropdown input.dropdown-input').first().fill(searchTerm);
    await wrapper.locator(`.ts-dropdown .option[data-value="${value}"]:visible`).click();
  }else await native.selectOption(String(value));
  await expect(native).toHaveValue(String(value));
}

test('multi-lot dispatch, recall follow-up and visual report mapping use the shared services',async({page,request})=>{
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  const login=await request.post('/api/v1/auth/login',{data:{email:'admin@example.test',password}});
  expect(login.ok()).toBeTruthy();const headers={Authorization:'Bearer '+(await login.json()).data.access_token};
  const get=async path=>{const response=await request.get(path,{headers});expect(response.ok()).toBeTruthy();return (await response.json()).data;};
  const post=async(path,data)=>{const response=await request.post(path,{headers,data});expect(response.ok(),await response.text()).toBeTruthy();return (await response.json()).data;};
  const templates=await get('/api/v1/templates');const receipt=templates.find(t=>t.template_key==='browser_receipt'),transform=templates.find(t=>t.template_key==='browser_transform');
  const prefix='OPS-'+Date.now(),date=plantDate(),month=date.slice(0,7);
  async function production(template,rows){const draft=await post('/api/v1/records',{id:randomUUID(),operation_id:randomUUID(),form_version_id:template.id,production_date:date,header:{remarks:'Browser operations acceptance'},rows});return post(`/api/v1/records/${draft.id}/submit`,{operation_id:randomUUID(),version:draft.version});}
  await production(receipt,[{qty:'10',code:prefix+'-RAW'}]);
  const raw=(await get('/api/v1/traceability/search?code='+encodeURIComponent(prefix+'-RAW')))[0];
  await production(transform,[{source:raw.id,qty:'2',code:prefix+'-FIN-A'},{source:raw.id,qty:'3',code:prefix+'-FIN-B'}]);
  await page.goto('/login');await page.locator('#email').fill('admin@example.test');await page.locator('#password').fill(password);await page.getByRole('button',{name:'Sign in',exact:true}).click();
  await page.getByRole('link',{name:'Dispatch & recalls',exact:true}).click();
  const shipment=page.locator('#dispatch-form');
  await selectReference(shipment,'customer_id','Browser acceptance customer');
  await shipment.locator('[name="reference"]').fill(prefix+'-SHIP');
  await selectReference(shipment,'items[0][lot_id]',prefix+'-FIN-A');
  await shipment.locator('[name="items[0][quantity]"]').fill('1');
  await shipment.getByRole('button',{name:'Add product lot'}).click();
  await selectReference(shipment,'items[1][lot_id]',prefix+'-FIN-B');
  await shipment.locator('[name="items[1][quantity]"]').fill('1');
  await shipment.getByRole('button',{name:'Post shipment',exact:true}).click();
  await expect(page.getByText('Shipment posted.',{exact:true})).toBeVisible();
  const recall=page.locator('form[action$="distribution/recall"]');
  await selectReference(recall,'lot_id',prefix+'-RAW');await recall.locator('[name="reason"]').fill('Mock recall browser acceptance');
  await recall.getByRole('button',{name:'Create recall snapshot'}).click();
  await expect(page.getByRole('heading',{name:'Recall investigation',exact:true})).toBeVisible();
  await expect(page.getByRole('cell',{name:prefix+'-SHIP',exact:true})).toHaveCount(2);
  let followup=page.locator('form[action$="/actions"]');
  await followup.locator('[name="action"]').selectOption('hold_stock');await followup.locator('[name="notes"]').fill('Warehouse stock isolated during drill.');await followup.getByRole('button',{name:'Save action'}).click();
  await expect(page.locator('[data-containment-summary]')).toContainText('3 affected lots');
  followup=page.locator('form[action$="/actions"]');await followup.locator('[name="action"]').selectOption('contained');await followup.locator('[name="shipments_verified"]').check();await followup.locator('[name="notes"]').fill('Affected customer and stock identified.');await followup.getByRole('button',{name:'Save action'}).click();
  followup=page.locator('form[action$="/actions"]');await followup.locator('[name="action"]').selectOption('closed');await followup.locator('[name="notes"]').fill('Drill completed with reconciliation.');await followup.getByRole('button',{name:'Save action'}).click();
  await expect(page.getByText('Closed',{exact:true}).first()).toBeVisible();
  expect((await get('/api/v1/lots/'+raw.id)).quality_status).toBe('held');
  await page.goto('/reports/monthly?'+new URLSearchParams({key:'egg',month}));
  await expect(page.getByText(/Effectivity: 01-Apr-2021/)).toBeVisible();
  // Use the visible mapping builder to add an exact published source revision.
  const metric=page.locator('#report-rules > section').filter({has:page.getByRole('heading',{name:'Accepted Whole Eggs (pcs)',exact:true})});
  while(await metric.getByRole('button',{name:'Remove source'}).count())await metric.getByRole('button',{name:'Remove source'}).first().click();
  await metric.getByRole('button',{name:'Add source'}).click();
  const revision=metric.locator('.report-rule select').filter({has:page.locator(`option[value="${receipt.id}"]`)});
  await expect(revision).toHaveCount(1);
  await selectRevision(revision,receipt.id,'Browser receipt');
  const sourceField=metric.getByLabel('Accepted Whole Eggs source field',{exact:true});
  await expect(sourceField).toBeEnabled();
  await expect(sourceField.locator('option[value="qty"]')).toHaveCount(1);
  await sourceField.selectOption('qty');
  await page.getByRole('button',{name:'Publish report mapping',exact:true}).click();
  await expect(page.getByText('Controlled report mapping published.',{exact:true})).toBeVisible();
  for(const format of ['xlsx','pdf']){
    const response=await page.request.get('/reports/monthly/export?'+new URLSearchParams({key:'egg',month,format}));expect(response.ok()).toBeTruthy();
    const bytes=await response.body();expect(bytes.subarray(0,format==='pdf'?5:2).toString()).toBe(format==='pdf'?'%PDF-':'PK');
  }
  // Inventory activity follows posting timestamps, not a backdated document date.
  // Include both plant dates if this scenario happens to cross midnight.
  const operationalQuery=new URLSearchParams({mode:'inventory',from:date,to:plantDate()});
  await page.goto('/reports/operations?'+operationalQuery);
  await expect(page.getByRole('heading',{name:'Operational reports',exact:true})).toBeVisible();
  await expect(page.locator('#operational-report-grid')).toBeVisible();
  await page.locator('#operational-report-grid_wrapper input[type="search"]').fill(prefix+'-RAW');
  await expect(page.locator('#operational-report-grid tbody')).toContainText(prefix+'-RAW');
  const operationalExport=await page.request.get('/reports/operations/export?'+operationalQuery+'&format=xlsx');
  expect(operationalExport.ok()).toBeTruthy();
  expect((await operationalExport.body()).subarray(0,2).toString()).toBe('PK');
  expect(errors).toEqual([]);
});
