const {test,expect}=require('./fixtures.cjs');
const {randomUUID}=require('node:crypto');
const {plantDate,signIn,apiAs,formVersion,submitRecord,findLot}=require('./helpers.cjs');

async function selectRevision(native,value,searchTerm){
  if(await native.evaluate(node=>Boolean(node.tomselect))){
    const wrapper=native.locator('..').locator('.ts-wrapper');
    await wrapper.locator('.ts-control').click();
    await wrapper.locator('.ts-control input:not(.items-placeholder), .ts-dropdown input.dropdown-input').first().fill(searchTerm);
    await wrapper.locator(`.ts-dropdown .option[data-value="${value}"]:visible`).click();
  }else await native.selectOption(String(value));
  await expect(native).toHaveValue(String(value));
}

test('lots, balances and genealogy come from production records, and reports and exports keep working',async({page,request})=>{
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  const admin=await apiAs(request,'admin@example.test');
  const receipt=await formVersion(admin,'browser_receipt'),transform=await formVersion(admin,'browser_transform');
  const prefix='OPS-'+Date.now(),date=plantDate(),month=date.slice(0,7);
  await submitRecord(admin,receipt,[{qty:'10',code:prefix+'-RAW'}],{remarks:'Browser operations acceptance'});
  const raw=await findLot(admin,prefix+'-RAW');
  const made=await submitRecord(admin,transform,[{source:raw.id,qty:'2',code:prefix+'-FIN-A'},{source:raw.id,qty:'3',code:prefix+'-FIN-B'}],{remarks:'Browser operations acceptance'});
  expect(made.status).toBe('submitted');

  // Nothing was typed into a stock screen: the balance is what the two records say, and each
  // finished lot knows which record made it.
  const lot=await admin.get('/api/v1/lots/'+raw.id);
  expect(Number(lot.produced)).toBe(10);
  expect(Number(lot.consumed)).toBe(5);
  expect(Number(lot.quantity)).toBe(5);
  expect(lot.availability).toBe('available');
  const forward=await admin.get(`/api/v1/traceability/${raw.id}/forward`);
  expect(forward.nodes.map(node=>node.code).sort()).toEqual([prefix+'-FIN-A',prefix+'-FIN-B',prefix+'-RAW'].sort());
  expect(forward.edges).toHaveLength(2);
  const finished=await findLot(admin,prefix+'-FIN-A');
  const backward=await admin.get(`/api/v1/traceability/${finished.id}/backward`);
  expect(backward.nodes.map(node=>node.code)).toContain(prefix+'-RAW');
  expect((await admin.get('/api/v1/lots/'+finished.id)).record_id).toBe(made.id);

  await signIn(page,'admin@example.test');
  await page.getByRole('link',{name:'Traceability',exact:true}).click();
  await page.getByText('Browse lots',{exact:true}).click();
  await page.locator('#lots-grid_wrapper input[type="search"]').fill(prefix);
  const rawRow=page.locator('#lots-grid tbody tr').filter({hasText:prefix+'-RAW'});
  await expect(page.locator('#lots-grid tbody tr')).toHaveCount(3);
  await expect(rawRow).toContainText('5 kg');
  // The source record column names the document that made each lot.
  await expect(rawRow).toContainText('TEST-BROWSER-1');
  await expect(rawRow).toContainText('Available');
  await expect(page.locator('#lots-grid tbody tr').filter({hasText:prefix+'-FIN-B'})).toContainText('TEST-BROWSER-2');

  await page.goto('/reports/monthly?'+new URLSearchParams({key:'egg',month}));
  await expect(page.getByText(/Effectivity: 01-Apr-2021/)).toBeVisible();
  // Use the visible mapping builder to add an exact published source revision.
  const metric=page.locator('#report-rules > section').filter({has:page.getByRole('heading',{name:'Accepted Whole Eggs (pcs)',exact:true})});
  while(await metric.getByRole('button',{name:'Remove source'}).count())await metric.getByRole('button',{name:'Remove source'}).first().click();
  await metric.getByRole('button',{name:'Add source'}).click();
  const revision=metric.locator('.report-rule select').filter({has:page.locator(`option[value="${receipt}"]`)});
  await expect(revision).toHaveCount(1);
  await selectRevision(revision,receipt,'Browser receipt');
  const sourceField=metric.getByLabel('Accepted Whole Eggs source field',{exact:true});
  await expect(sourceField).toBeEnabled();
  await expect(sourceField.locator('option[value="qty"]')).toHaveCount(1);
  await sourceField.selectOption('qty');
  await page.getByRole('button',{name:'Publish report mapping',exact:true}).click();
  await expect(page.getByText('Controlled report mapping published.',{exact:true})).toBeVisible();
  await page.getByRole('button',{name:'Export',exact:true}).click();
  const monthlyExportDialog=page.getByRole('dialog',{name:'Export monthly summary',exact:true});
  await expect(monthlyExportDialog).toBeVisible();
  for(const format of ['xlsx','pdf']){
    const link=monthlyExportDialog.getByRole('link',{name:format==='xlsx'?'Export Excel':'Export PDF',exact:true});
    const url=new URL(await link.getAttribute('href'));
    expect(url.searchParams.get('key')).toBe('egg');expect(url.searchParams.get('month')).toBe(month);
    const [download]=await Promise.all([page.waitForEvent('download'),link.click()]);
    const chunks=[];for await(const chunk of await download.createReadStream())chunks.push(chunk);
    const bytes=Buffer.concat(chunks);expect(bytes.subarray(0,format==='pdf'?5:2).toString()).toBe(format==='pdf'?'%PDF-':'PK');
  }
  await page.keyboard.press('Escape');
  await expect(page.getByRole('button',{name:'Export',exact:true})).toBeFocused();
  // Material movement follows posting timestamps, not a backdated document date.
  // Include both plant dates if this scenario happens to cross midnight.
  const operationalQuery=new URLSearchParams({mode:'inventory',from:date,to:plantDate()});
  await page.goto('/reports/operations?'+operationalQuery);
  await expect(page.getByRole('heading',{name:'Operational reports',exact:true})).toBeVisible();
  await expect(page.locator('#operational-report-grid')).toBeVisible();
  await page.locator('#operational-report-grid_wrapper input[type="search"]').fill(prefix+'-RAW');
  await expect(page.locator('#operational-report-grid tbody')).toContainText(prefix+'-RAW');
  await page.getByRole('button',{name:'Export',exact:true}).click();
  const operationalExportDialog=page.getByRole('dialog',{name:'Export operational report',exact:true});
  await expect(operationalExportDialog).toBeVisible();
  const exportUrl=await operationalExportDialog.getByRole('link',{name:'Export Excel',exact:true}).getAttribute('href');
  expect(new URL(exportUrl).searchParams.get('mode')).toBe('inventory');
  const operationalExport=await page.request.get(exportUrl);
  expect(operationalExport.ok()).toBeTruthy();
  expect((await operationalExport.body()).subarray(0,2).toString()).toBe('PK');
  expect(errors).toEqual([]);
});

test('a reversed record retires the lots it made and its genealogy stays readable',async({request})=>{
  const admin=await apiAs(request,'admin@example.test');
  const receipt=await formVersion(admin,'browser_receipt'),transform=await formVersion(admin,'browser_transform');
  const prefix='REV-'+randomUUID().slice(0,8).toUpperCase();
  await submitRecord(admin,receipt,[{qty:'8',code:prefix+'-RAW'}]);
  const raw=await findLot(admin,prefix+'-RAW');
  const made=await submitRecord(admin,transform,[{source:raw.id,qty:'3',code:prefix+'-FIN'}]);
  expect(Number((await admin.get('/api/v1/lots/'+raw.id)).quantity)).toBe(5);
  const reversal=await admin.raw.post(`/api/v1/records/${made.id}/reverse`,{operation_id:randomUUID(),version:made.version,reason:'Browser acceptance reversal of a mistaken record.'});
  expect(reversal.ok(),await reversal.text()).toBeTruthy();
  // The source quantity returns, the lot that was made is retired, and both stay traceable.
  expect(Number((await admin.get('/api/v1/lots/'+raw.id)).quantity)).toBe(8);
  expect((await admin.get('/api/v1/lots/'+(await findLot(admin,prefix+'-FIN')).id)).retired_at).not.toBeNull();
});
