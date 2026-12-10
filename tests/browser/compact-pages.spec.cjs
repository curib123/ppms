const {test, expect} = require('./fixtures.cjs');
const {signIn, openProductionChooser, plantDate} = require('./helpers.cjs');

test('production chooser searches permitted forms and opens a full worksheet', async ({page}) => {
    const errors=[];page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({width:390,height:844});
    await signIn(page,'operator@example.test');
    await page.goto('/production');
    await expect(page.getByRole('link',{name:/Browser receipt/})).toBeHidden();
    const chooser=await openProductionChooser(page);
    const search=chooser.getByRole('searchbox',{name:'Find a form'});
    await expect(search).toBeFocused();
    await expect(chooser.getByRole('link',{name:/Browser restricted department/})).toHaveCount(0);
    await search.fill('no-such-production-form');
    await expect(chooser.getByText('No forms match your search.',{exact:true})).toBeVisible();
    await expect(chooser.locator('[data-template-choice]:visible')).toHaveCount(0);
    await chooser.getByRole('button',{name:'Clear search',exact:true}).click();
    await expect(search).toHaveValue('');
    await search.fill('receipt TEST-BROWSER-1');
    await expect(chooser.locator('[data-template-choice]:visible')).toHaveCount(1);
    expect(await chooser.evaluate(dialog=>dialog.offsetWidth<=innerWidth && dialog.offsetHeight<=innerHeight)).toBe(true);
    // Native search fields consume the first Escape to clear their value.
    await page.keyboard.press('Escape');
    await expect(search).toHaveValue('');
    await expect(chooser.getByRole('link',{name:/Browser transformation/})).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button',{name:'New record',exact:true})).toBeFocused();
    await openProductionChooser(page);
    await expect(search).toHaveValue('');
    await search.fill('Browser receipt');
    await chooser.getByRole('link',{name:/Browser receipt/}).click();
    await expect(page.locator('#record-form')).toBeVisible();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    expect(errors).toEqual([]);
});

test('production report exports use the applied dates from one export dialog', async ({page}) => {
    await signIn(page,'admin@example.test');
    const from=plantDate(-1),to=plantDate();
    await page.goto('/reports?'+new URLSearchParams({from,to}));
    await expect(page.getByLabel('From',{exact:true})).toBeVisible();
    await expect(page.getByLabel('To',{exact:true})).toBeVisible();
    await expect(page.getByRole('link',{name:'Export Excel',exact:true})).toBeHidden();
    await page.getByRole('button',{name:'Export',exact:true}).click();
    const dialog=page.getByRole('dialog',{name:'Export production report',exact:true});
    await expect(dialog).toBeVisible();
    for(const label of ['Export Excel','Export PDF','Export CSV']){
        const link=dialog.getByRole('link',{name:label,exact:true});
        const url=new URL(await link.getAttribute('href'));
        expect(url.searchParams.get('from')).toBe(from);expect(url.searchParams.get('to')).toBe(to);
        const [download]=await Promise.all([page.waitForEvent('download'),link.click()]);
        expect(await download.failure()).toBeNull();
    }
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button',{name:'Export',exact:true})).toBeFocused();
});

test('audit details stay out of the grid and render as read-only text', async ({page}) => {
    await signIn(page,'operator@example.test');
    expect((await page.request.get('/audit')).status()).toBe(403);
    expect((await page.request.get('/audit/grid')).status()).toBe(403);
    await page.context().clearCookies();
    await signIn(page,'admin@example.test');

    // Exercise arbitrary historical payload text through the authenticated grid response.
    const literal='<img src=x onerror="window.auditPayloadExecuted=true">';
    await page.route('**/audit/grid?**',async route=>{
        const response=await route.fetch();
        const data=await response.json();
        expect(data.data.length).toBeGreaterThan(0);
        data.data[0].payload=JSON.stringify({note:literal});
        await route.fulfill({response,json:data});
    });
    await page.goto('/audit');
    const row=page.locator('#audit-grid tbody tr').first();
    await expect(row).toBeVisible();
    await expect(page.getByRole('columnheader',{name:'Payload',exact:true})).toHaveCount(0);
    await expect(row).not.toContainText(literal);
    const view=row.getByRole('button',{name:/View audit entry/});
    await view.click();
    const dialog=page.getByRole('dialog',{name:/Audit entry/});
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#audit-detail-payload')).toHaveText(JSON.stringify({note:literal},null,2));
    await expect(dialog.locator('img')).toHaveCount(0);
    expect(await page.evaluate(()=>window.auditPayloadExecuted)).toBeUndefined();
    await expect(dialog.locator('input,textarea')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(view).toBeFocused();
});
