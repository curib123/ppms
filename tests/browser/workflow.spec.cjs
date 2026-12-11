const { randomUUID } = require('node:crypto');
const {test,expect}=require('./fixtures.cjs');
const {openProductionChooser, signIn}=require('./helpers.cjs');
const password=process.env.PPMS_BROWSER_PASSWORD;
// Retired modules. Nothing may link to them.
const RETIRED_LINKS=['Inventory & quality','Stock operations','Dispatch & recalls','Quality assurance'];
const RETIRED_PAGES=['/inventory','/stock','/stock/reconcile','/distribution','/recall','/quality'];
test('authenticated browser production, genealogy, reporting and permission acceptance',async({page},testInfo)=>{
    if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable test users.');
    const suffix = randomUUID().slice(0, 8);
    const rawCode = 'BROWSER-RAW-' + suffix;
    const finishedCode = 'BROWSER-FINISHED-' + suffix;
    const errors=[];
    page.on('pageerror',error=>errors.push(error.message));
    page.on('dialog',dialog=>dialog.accept());
    await page.goto('/login');
    await page.locator('#email').fill('operator@example.test');
    await page.locator('#password').fill(password);
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Production dashboard'})).toBeVisible();
    const sidebar = page.getByRole('navigation', {name:'Workspace', exact:true});
    await expect(sidebar.getByRole('link')).toHaveText(['Dashboard', 'Production']);
    await expect(sidebar.getByText('Review & tools', {exact:true})).toHaveCount(0);
    await expect(page.getByRole('link', {name:'Open production reports'})).toHaveCount(0);
    await expect(page.getByText('Material lots', {exact:true})).toHaveCount(0);
    const restrictedPages = [
        '/traceability', '/traceability/search?code=fixture', '/grid/lots', '/reports', '/reports/export',
        '/reports/native', '/reports/monthly', '/reports/monthly/export', '/reports/operations',
        '/reports/operations/export', '/reviews', '/synchronization', '/configuration',
    ];
    for (const path of restrictedPages) expect((await page.request.get(path)).status(), path).toBe(403);
    for(const path of RETIRED_PAGES)expect((await page.request.get(path)).status(),path).toBe(404);
    await page.getByRole('link',{name:'Production',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Production records'})).toBeVisible();
    await openProductionChooser(page);
    await expect(page.getByRole('link',{name:/Browser restricted department/})).toHaveCount(0);
    await page.getByRole('link',{name:/Browser receipt/}).click();
    await page.locator('[name="header[remarks]"]').fill('Browser acceptance receipt');
    await page.locator('[name="rows[0][qty]"]').fill('10.5');
    await page.locator('[name="rows[0][code]"]').fill(rawCode);
    await page.getByRole('button',{name:'Save draft',exact:true}).click();
    await expect(page.getByText('Draft saved.',{exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Submit saved record'}).click();
    await expect(page.getByText('Submitted. Production data is official.',{exact:true})).toBeVisible();
    await expect(page.getByRole('region', {name:'Material movement'}).getByText(rawCode, {exact:true})).toBeVisible();
    await expect(page.getByRole('link', {name:rawCode, exact:true})).toHaveCount(0);
    const lookup = await page.request.get('/lookups/lots', {params:{q:rawCode, usable:1}});
    expect(lookup.ok()).toBeTruthy();
    const raw = (await lookup.json()).options[0].value;
    expect(raw).toBeTruthy();
    await page.getByRole('link',{name:'Production',exact:true}).click();
    await openProductionChooser(page);
    await page.getByRole('link',{name:/Browser transformation/}).click();
    const source = page.locator('[name="rows[0][source]"]').locator('..').locator('.ts-control input');
    await source.fill(rawCode);
    await page.locator('.ts-dropdown .option').filter({hasText:rawCode}).click();
    await expect(page.locator('[name="rows[0][source]"]')).toHaveValue(raw);
    await page.locator('[name="rows[0][qty]"]').fill('4.25');
    await page.locator('[name="rows[0][code]"]').fill(finishedCode);
    await page.getByRole('button',{name:'Save draft',exact:true}).click();
    await expect(page.getByText('Draft saved.',{exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Submit saved record'}).click();
    await expect(page.getByText('Submitted. Production data is official.',{exact:true})).toBeVisible();
    await expect(page.getByText('Review is enabled for this revision. Production data remains submitted.',{exact:true})).toBeVisible();
    await expect(page.getByRole('link', {name:finishedCode, exact:true})).toHaveCount(0);
    const finishedRecord = page.url();
    await page.getByRole('button', {name:'Sign out'}).click();
    await signIn(page, 'admin@example.test');
    await page.goto(finishedRecord);
    const finished=page.getByRole('link',{name:finishedCode,exact:true});
    await expect(finished).toBeVisible();
    await finished.click();
    await expect(page.getByRole('heading',{name:'Source lots',exact:true})).toBeVisible();
    await expect(page.locator('#trace-status')).toHaveText('Trace complete.');
    await expect(page.locator('#trace-count')).toHaveText('2 lots · 1 connection');
    await expect(page.locator('#trace-list')).toContainText(rawCode);
    await expect(page.locator('#trace-list')).toContainText(finishedCode);
    await page.screenshot({path:testInfo.outputPath('trace-desktop.png')});
    await expect(page.locator('#trace-graph canvas').first()).toHaveCount(0);
    await page.getByText('View network map',{exact:true}).click();
    await expect(page.locator('#trace-graph canvas').first()).toBeVisible();
    await page.locator('#trace-list').getByRole('button',{name:new RegExp(rawCode)}).click();
    await expect(page.getByRole('dialog',{name:rawCode})).toBeVisible();
    await expect(page.locator('#trace-detail')).toContainText('6.25 kg');
    await expect(page.locator('#trace-detail')).toContainText('Available');
    await page.keyboard.press('Escape');
    await expect(page.locator('#trace-list').getByRole('button',{name:new RegExp(rawCode)})).toBeFocused();
    await page.getByText('Connections and production records',{exact:true}).click();
    await expect(page.locator('#trace-edges')).toContainText(rawCode + ' \u2192 ' + finishedCode);
    await expect(page.locator('#trace-edges').getByRole('link',{name:'Open production record'})).toBeVisible();
    await page.getByRole('link',{name:'Reports',exact:true}).click();
    await expect(page.locator('#report-grid')).toContainText('Browser receipt');
    await expect(page.locator('#report-grid')).toContainText('Browser transformation');

    // A lot found in the grid opens the direction step of the trace.
    await page.getByRole('link',{name:'Traceability',exact:true}).click();
    await expect(page.locator('#trace-browse')).not.toHaveAttribute('open','');
    await page.getByText('Browse lots',{exact:true}).click();
    await expect(page.locator('#lots-grid')).toBeVisible();
    const search=page.locator('#lots-grid_wrapper input[type="search"]');
    await search.fill(rawCode);
    const lotRow=page.locator('#lots-grid tbody tr').filter({hasText:rawCode});
    await expect(lotRow).toHaveCount(1);
    await expect(lotRow).toContainText('6.25 kg');
    await expect(lotRow).toContainText('TEST-BROWSER-1'); // the record that made the lot
    await expect(lotRow).toContainText('Available');
    await lotRow.getByRole('link',{name:'Trace',exact:true}).click();
    await expect(page.getByRole('heading',{name:'What do you want to find?'})).toBeVisible();
    await expect(page.locator('#trace-starting-lot')).toContainText(rawCode);
    await page.getByRole('radio',{name:/Where did it go/}).check();
    await page.getByRole('button',{name:'Start trace',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Lots made from this material',exact:true})).toBeVisible();
    await expect(page.getByRole('heading',{name:'Direct outputs',exact:true})).toBeVisible();
    await expect(page.locator('#trace-list')).toContainText(finishedCode);

    // Exact search, the stepper's back action, and the result path fit a phone viewport.
    await page.setViewportSize({width:390,height:844});
    await page.getByRole('button',{name:'Find a lot',exact:true}).click();
    await page.getByRole('searchbox',{name:'Lot or supplier code'}).fill(finishedCode);
    await page.getByRole('button',{name:'Find lot',exact:true}).click();
    await page.locator('#trace-results').getByRole('button',{name:new RegExp(finishedCode)}).click();
    await page.getByRole('button',{name:'Start trace',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Direct sources',exact:true})).toBeVisible();
    expect(await page.evaluate(()=>document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
    await page.screenshot({path:testInfo.outputPath('trace-mobile.png')});
    await page.setViewportSize({width:1280,height:720});
    for(const label of RETIRED_LINKS)await expect(page.getByRole('link',{name:label,exact:true})).toHaveCount(0);
    for(const path of RETIRED_PAGES)expect((await page.request.get(path)).status(),path).toBe(404);
    await page.getByRole('link',{name:'Audit history',exact:true}).click();
    await expect(page.locator('#audit-grid tbody')).toContainText('record.submit');
    await page.waitForLoadState('domcontentloaded');
    await page.setViewportSize({width:390,height:844});
    await page.getByRole('button',{name:'Toggle navigation'}).click();
    await expect(page.getByRole('link',{name:'Production',exact:true})).toBeVisible();
    expect(errors).toEqual([]);
});
test('REST API authentication rejects anonymous access and validates a Shield token',async({request})=>{
    expect((await request.get('/api/v1/records')).status()).toBe(401);
    const login=await request.post('/api/v1/auth/login',{data:{email:'operator@example.test',password}});
    expect(login.ok()).toBeTruthy();
    const token=(await login.json()).data.access_token;
    expect(typeof token).toBe('string');
    const headers={Authorization:'Bearer '+token};
    const me=await request.get('/api/v1/auth/me',{headers});
    expect(me.ok()).toBeTruthy();
    expect((await me.json()).data.username).toBe('cioperator');
    const templates=await request.get('/api/v1/templates',{headers});
    expect(templates.ok()).toBeTruthy();
    expect((await templates.json()).data.map(t=>t.template_key)).not.toContain('browser_restricted');
    // The stock, shipment, recall and quality interfaces no longer exist; lots remain.
    for(const path of ['/api/v1/stock/reconcile','/api/v1/inventory','/api/v1/quality','/api/v1/quality/specifications'])expect((await request.get(path,{headers})).status(),path).toBe(404);
    for(const path of ['/api/v1/stock/operations','/api/v1/inventory/transfers','/api/v1/shipments','/api/v1/recalls'])expect((await request.post(path,{headers,data:{}})).status(),path).toBe(404);
    const lotId = '00000000-0000-4000-8000-000000000000';
    const restrictedPaths = [
        '/api/v1/lots', '/api/v1/lots/' + lotId, '/api/v1/traceability/search?code=fixture',
        '/api/v1/traceability/' + lotId + '/backward', '/api/v1/reports', '/api/v1/reviews/pending',
        '/api/v1/sync/devices', '/api/v1/sync/pull', '/api/v1/sync/conflicts',
    ];
    for (const path of restrictedPaths) expect((await request.get(path, {headers})).status(), path).toBe(403);
    for (const path of ['/api/v1/sync/devices', '/api/v1/sync/push', '/api/v1/sync/devices/' + lotId + '/revoke', '/api/v1/sync/conflicts/1/resolve']) {
        expect((await request.post(path, {headers, data:{}})).status(), path).toBe(403);
    }
    expect((await request.get('/api/v1/lookups/lots', {headers})).ok()).toBeTruthy();
    expect((await request.post('/api/v1/auth/logout',{headers})).ok()).toBeTruthy();
    expect((await request.get('/api/v1/auth/me',{headers})).status()).toBe(401);
});
