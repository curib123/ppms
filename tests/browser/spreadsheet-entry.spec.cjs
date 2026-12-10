const {test,expect} = require('./fixtures.cjs');
const {openProductionChooser} = require('./helpers.cjs');
const {randomUUID} = require('node:crypto');

const password = process.env.PPMS_BROWSER_PASSWORD;

async function login(page, email = 'operator@example.test') {
    if (!password) throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable test users.');
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', {name:'Sign in', exact:true}).click();
}

async function pasteRange(cell, text) {
    return cell.evaluate((element, value) => {
        element.focus();
        const clipboardData = new DataTransfer();
        clipboardData.setData('text/plain', value);
        return !element.dispatchEvent(new ClipboardEvent('paste', {clipboardData, bubbles:true, cancelable:true}));
    }, text);
}

test('Excel ranges enter production rows atomically and use the existing save and submit workflow', async ({page}) => {
    await login(page);
    await page.getByRole('link', {name:'Production', exact:true}).click();
    await openProductionChooser(page);
    await page.getByRole('link', {name:'Browser receipt', exact:false}).click();
    await page.waitForLoadState('domcontentloaded');

    const grid = page.locator('[data-entry-grid]');
    const status = grid.locator('[data-grid-status]');
    const quantity = index => grid.locator(`[name="rows[${index}][qty]"]`);
    const outputCode = index => grid.locator(`[name="rows[${index}][code]"]`);
    await expect(grid.locator('[data-record-row]')).toHaveCount(1);
    expect(await pasteRange(quantity(0), '12.50\tGOOD\r\nwrong\tBAD\r\n')).toBe(true);
    await expect(status).toContainText('Paste cancelled. Row 2');
    await expect(grid.locator('[data-record-row]')).toHaveCount(1);
    await expect(quantity(0)).toHaveValue('');

    const prefix = 'SHEET-' + randomUUID();
    expect(await pasteRange(quantity(0), `12.50\t"${prefix}-A"\r\n7.25\t${prefix}-B\r\n`)).toBe(true);
    await expect(status).toContainText('Pasted 4 cells');
    await expect(grid.locator('[data-record-row]')).toHaveCount(2);
    await expect(quantity(0)).toHaveValue('12.50');
    await expect(outputCode(1)).toHaveValue(prefix + '-B');
    await quantity(0).press('Enter');
    await expect(quantity(1)).toBeFocused();
    await quantity(1).press('Shift+Enter');
    await expect(quantity(0)).toBeFocused();

    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await page.reload();
    await expect(outputCode(0)).toHaveValue(prefix + '-A');
    await expect(outputCode(1)).toHaveValue(prefix + '-B');
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', {name:'Submit saved record', exact:true}).click();
    await expect(page.getByText('Submitted. Production data is official.', {exact:true})).toBeVisible();
    await expect(page.locator('[data-summary="total"]')).toHaveText('19.750000');
    await expect(page.locator('[data-entry-grid]')).toHaveCount(0);
});

test('legacy Eggyolk records use the worksheet and keep saved line positions and totals', async ({page,request}) => {
    const email = 'operator@example.test';
    const token = await request.post('/api/v1/auth/login', {data:{email,password}});
    expect(token.ok()).toBeTruthy();
    const headers = {Authorization:'Bearer ' + (await token.json()).data.access_token};
    const templates = await request.get('/api/v1/templates', {headers});
    const legacy = (await templates.json()).data.find(template => template.template_key === 'browser_legacy_eggyolk');
    expect(legacy).toBeTruthy();
    const id = randomUUID();
    const saved = await request.post('/api/v1/records', {headers,data:{
        id, version:0, operation_id:randomUUID(), form_version_id:Number(legacy.id), production_date:'2026-12-04',
        header:{remarks:'Legacy remarks\nSecond line'},
        tables:{
            ric:[{ric_line:'18',qty:'1.50',code:'LEGACY-LAST-RIC',storage:'Chilled'}],
            wic:[{wic_line:'26',wic_qty:'3.25',wic_code:'LEGACY-LAST-WIC',wic_storage:'Frozen'}],
        },
    }});
    expect(saved.ok()).toBeTruthy();

    await login(page);
    const ric = page.locator('[data-document-table="ric"]');
    const wic = page.locator('[data-document-table="wic"]');
    await page.goto('/production/new/' + legacy.id);
    await expect(ric.locator('[data-record-row]')).toHaveCount(18);
    await expect(ric.locator('.row-no').first()).toHaveText('1');
    await page.goto('/production/record/' + id);
    await expect(page.locator('.paper-sheet, .paper-art')).toHaveCount(0);
    await expect(ric.locator('[data-record-row]')).toHaveCount(18);
    await expect(wic.locator('[data-record-row]')).toHaveCount(26);
    await expect(wic.locator('[data-field-cell="wic_line"]')).toHaveCount(0);
    await expect(wic.locator('[data-field="wic_line"]').last()).toHaveValue('26');
    await expect(page.locator('textarea[name="header[remarks]"]')).toHaveValue('Legacy remarks\nSecond line');
    const quantity = index => ric.locator(`[name="tables[ric][${index}][qty]"]`);
    await expect(quantity(17)).toHaveValue('1.50');
    expect(await pasteRange(quantity(17), '1\tToo late\r\n2\tToo far\r\n')).toBe(true);
    await expect(ric.locator('[data-grid-status]')).toContainText('row limit');
    await expect(quantity(17)).toHaveValue('1.50');
    expect(await pasteRange(quantity(4), '2.5\tR12\tChilled\r\n2\tR13\tFrozen\r\n')).toBe(true);
    await expect(ric.locator('[data-grid-status]')).toContainText('Pasted 6 cells');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await page.reload();
    await expect(quantity(0)).toHaveValue('');
    await expect(quantity(4)).toHaveValue('2.5');
    await expect(quantity(5)).toHaveValue('2');
    await expect(quantity(17)).toHaveValue('1.50');
    await expect(page.locator('[data-summary="total_chilled"]')).toHaveText('4.000000');
    await expect(page.locator('[data-summary="total_frozen"]')).toHaveText('5.250000');

    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', {name:'Submit saved record', exact:true}).click();
    await expect(page.getByText('Submitted. Production data is official.', {exact:true})).toBeVisible();
    await expect(ric.locator('[data-record-row]')).toHaveCount(3);
    await expect(wic.locator('[data-record-row]')).toHaveCount(1);
    await expect(ric.locator('.row-no')).toHaveText(['5','6','18']);
    await expect(wic.locator('.row-no')).toHaveText('26');
    const result = await request.get('/api/v1/records/' + id, {headers});
    const record = (await result.json()).data;
    expect(record.tables.ric.map(row => Number(row.ric_line))).toEqual([5,6,18]);
    expect(record.tables.wic.map(row => Number(row.wic_line))).toEqual([26]);

    await page.getByRole('button', {name:'Sign out', exact:true}).click();
    await login(page, 'admin@example.test');
    await page.goto('/production/record/' + id);
    const ricReferences = ric.locator('.row-no small');
    const wicReference = wic.locator('.row-no small');
    await expect(ricReferences).toHaveText(['Record row 1','Record row 2','Record row 3']);
    await expect(wicReference).toHaveText('Record row 4');

    await page.emulateMedia({media:'print'});
    for (const reference of await ricReferences.all()) await expect(reference).toBeHidden();
    await expect(wicReference).toBeHidden();
    await expect(ric.locator('.row-no > span').last()).toBeVisible();
    await expect(ric.locator('.row-no > span')).toHaveText(['5','6','18']);
    await expect(wic.locator('.row-no > span')).toBeVisible();
    await expect(wic.locator('.row-no > span')).toHaveText('26');
});
