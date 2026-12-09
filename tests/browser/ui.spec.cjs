const {test,expect}=require('./fixtures.cjs');
const password=process.env.PPMS_BROWSER_PASSWORD;

async function login(page) {
    if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be configured for the disposable test accounts.');
    await page.emulateMedia({reducedMotion:'reduce'});
    await page.goto('/login');
    await page.locator('#email').fill('admin@example.test');
    await page.locator('#password').fill(password);
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Production dashboard'})).toBeVisible();
}
async function screenshot(page,testInfo,name) {
    await page.evaluate(()=>window.scrollTo({top:0,left:0,behavior:'instant'}));
    const path=testInfo.outputPath(name+'.png');
    await page.screenshot({path,fullPage:true,animations:'disabled'});
    await testInfo.attach(name,{path,contentType:'image/png'});
}
async function theme(page,value) {
    if(await page.locator('html').getAttribute('data-bs-theme')!==value)await page.locator('[data-theme-toggle]').click();
    await expect(page.locator('html')).toHaveAttribute('data-bs-theme',value);
}

test('a legacy Eggyolk template opens and saves as a worksheet',async({page})=>{
    const errors=[];
    page.on('pageerror',error=>errors.push(error.message));
    await page.setViewportSize({width:390,height:844});
    await login(page);
    await page.goto('/configuration');
    await page.getByRole('row').filter({has:page.getByRole('cell',{name:'PPM-003',exact:true})})
        .getByRole('link',{name:'Edit',exact:true}).first().click();
    await expect(page.getByRole('tab',{name:'Design worksheet',exact:true})).toHaveAttribute('aria-selected','true');
    await expect(page.locator('[data-worksheet-name="ric_line"], [data-worksheet-name="wic_line"]')).toHaveCount(0);
    await expect(page.locator('[data-worksheet-name="ric_temp"]')).toBeVisible();
    await page.locator('[data-worksheet-name="wic_temp"]').fill('WIC temperature (°C)');
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1)).toBe(true);
    await page.getByRole('button',{name:'Save draft template',exact:true}).click();
    await expect(page.getByText('Template draft saved. Continue editing or publish when ready.',{exact:true})).toBeVisible();
    await expect(page.locator('[data-worksheet-name="wic_temp"]')).toHaveValue('WIC temperature (°C)');
    const saved = await page.request.get(new URL(page.url()).pathname + '/data');
    expect((await saved.json()).schema).not.toHaveProperty('paper_layout');
    expect(errors).toEqual([]);
});

test('shared interface supports persistent themes, real charts, table filters and responsive navigation',async({page},testInfo)=>{
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    await page.setViewportSize({width:1440,height:1000});
    await login(page);
    await theme(page,'light');
    await expect(page.locator('#production-chart')).toHaveCount(1);
    await expect(page.locator('#department-chart')).toHaveCount(1);
    await expect(page.locator('#dashboard-data')).toHaveCount(1);
    await screenshot(page,testInfo,'ui-dashboard-light');
    await theme(page,'dark');
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-bs-theme','dark');
    await screenshot(page,testInfo,'ui-dashboard-dark');
    await page.getByRole('link',{name:'Forms & configuration',exact:true}).click();
    await expect(page.locator('#templates-grid')).toBeVisible();
    const search=page.locator('#templates-grid_wrapper input[type="search"]');
    await search.fill('Browser receipt');
    await expect(page.locator('#templates-grid tbody')).toContainText('Browser receipt');
    await expect(page.locator('#templates-grid tbody')).not.toContainText('Browser transformation');
    await page.locator('#templates-grid_wrapper').getByRole('button',{name:'Clear filters'}).click();
    await expect(search).toHaveValue('');
    await theme(page,'light');
    await page.getByRole('link',{name:'Dashboard',exact:true}).click();
    await page.setViewportSize({width:390,height:844});
    await page.getByRole('button',{name:'Toggle navigation'}).click();
    await expect(page.getByRole('link',{name:'Production',exact:true})).toBeVisible();
    await expect(page.locator('#menu-toggle')).toHaveAttribute('aria-expanded','true');
    await page.keyboard.press('Escape');
    await expect(page.locator('#menu-toggle')).toHaveAttribute('aria-expanded','false');
    await screenshot(page,testInfo,'ui-dashboard-mobile');
    expect(await page.evaluate(()=>document.documentElement.scrollWidth <= window.innerWidth+1)).toBe(true);
    expect(errors).toEqual([]);
});

test('visual builder creates, saves, publishes and renders a multi-table production form without JSON editing',async({page},testInfo)=>{
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    page.on('dialog',dialog=>dialog.accept());
    await page.setViewportSize({width:1440,height:1000});
    await login(page);await theme(page,'light');
    await page.getByRole('link',{name:'Forms & configuration',exact:true}).click();
    await page.getByRole('link',{name:'New form',exact:true}).click();
    await expect(page.getByRole('tab',{name:'Form details',exact:true})).toHaveAttribute('aria-selected','true');
    const suffix=Date.now().toString(36),title='UI acceptance '+suffix;
    await page.locator('#template-title').fill(title);
    await page.locator('#template-document').fill('UI-'+suffix);
    await page.locator('#template-department').evaluate(select => {
        const value=[...select.options].find(option=>option.value)?.value;
        if(select.tomselect) select.tomselect.setValue(value);
        else select.value=value;
    });
    await page.getByText('Revision and other form details',{exact:true}).click();
    await page.locator('#template-revision').fill('001');
    await page.locator('#template-effective').fill('2026-12-02');
    await page.getByRole('tab',{name:'Field settings',exact:true}).click();
    await page.locator('#builder-add-header').click();
    let field=page.locator('[data-builder-key="header_1"]');
    await field.getByLabel('Field label',{exact:true}).fill('Shift note');
    await field.getByLabel('Default value',{exact:true}).fill('Day shift');
    const main=page.locator('.builder-section').filter({has:page.getByRole('heading',{name:/Main production table/})});
    await main.getByRole('button',{name:'Add field',exact:true}).click();
    field=main.locator('.builder-field').last();
    await field.getByLabel('Field label',{exact:true}).fill('Output weight');
    await field.getByLabel('Field type',{exact:true}).selectOption('decimal');
    await field.getByLabel('Column group',{exact:true}).fill('Production');
    await field.getByLabel('Required field',{exact:true}).check();
    await page.locator('#builder-add-table').click();
    const extra=page.locator('.builder-section').last();
    await extra.getByLabel('Table title',{exact:true}).fill('Personnel notes');
    await extra.getByRole('button',{name:'Add field',exact:true}).click();
    field=page.locator('.builder-section').last().locator('.builder-field').last();
    await field.getByLabel('Field label',{exact:true}).fill('Operator note');
    await field.getByLabel('Default value',{exact:true}).fill('Ready');
    await page.getByRole('tab',{name:'Calculations',exact:true}).click();
    await page.locator('#builder-add-summary').click();
    await page.getByLabel('Calculation label',{exact:true}).fill('Total output');
    await page.getByLabel('Source field',{exact:true}).selectOption('field_1');
    await page.getByRole('tab',{name:'Material tracking',exact:true}).click();
    await page.getByRole('button',{name:'Add material output',exact:true}).click();
    await expect(page.locator('#process-builder .ts-wrapper')).toHaveCount(1);
    await page.getByLabel('Generated code format',{exact:true}).selectOption('sequence');
    await expect(page.getByLabel('Code prefix',{exact:true})).toHaveValue('LOT');
    await page.getByLabel('Code prefix',{exact:true}).fill('UI');
    await page.getByRole('button',{name:'Remove',exact:true}).click();
    await page.getByRole('tab',{name:'Review & publish',exact:true}).click();
    await expect(page.locator('#builder-preview')).toContainText('Output weight');
    await expect(page.locator('#builder-preview')).toContainText('Personnel notes');
    await expect(page.locator('#builder-preview')).toContainText('Total output');
    await screenshot(page,testInfo,'ui-form-builder-preview');
    await page.getByRole('button',{name:'Save draft template',exact:true}).click();
    await expect(page.getByText('Template draft saved. Continue editing or publish when ready.',{exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Review & publish',exact:true}).click();
    await expect(page.locator('#template-review-title')).toHaveText(title);
    await page.getByRole('button',{name:'Publish revision',exact:true}).click();
    await expect(page.getByText('New immutable template revision published.',{exact:true})).toBeVisible();
    await page.getByRole('link',{name:'Production',exact:true}).click();
    await page.getByRole('link',{name:new RegExp(title)}).click();
    await expect(page.locator('[name="header[header_1]"]')).toHaveValue('Day shift');
    await page.locator('[name="rows[0][field_1]"]').fill('12.5');
    await expect(page.locator('[name="tables[table_1][0][field_2]"]')).toHaveValue('Ready');
    await page.getByRole('button',{name:'Save draft',exact:true}).click();
    await expect(page.getByText('Draft saved.',{exact:true})).toBeVisible();
    await page.getByRole('button',{name:'Submit saved record'}).click();
    await expect(page.getByText('Submitted. Production data is official.',{exact:true})).toBeVisible();
    await expect(page.locator('[data-summary="total_1"]')).toHaveText('12.500000');
    await theme(page,'dark');
    await expect(page.locator('#document')).toHaveCSS('background-color','rgb(255, 255, 255)');
    await screenshot(page,testInfo,'ui-production-document-dark');
    await page.setViewportSize({width:390,height:844});
    await page.getByRole('button',{name:'Simplified entry',exact:true}).click();
    await expect(page.locator('#document-scroll')).toHaveCSS('max-height','none');
    expect(await page.locator('#document-scroll').evaluate(element=>element.scrollHeight<=element.clientHeight+1)).toBe(true);
    await expect(page.locator('#exit-fullscreen')).not.toBeVisible();
    await screenshot(page,testInfo,'ui-production-document-mobile');
    expect(errors).toEqual([]);
});
