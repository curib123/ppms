const {test, expect} = require('@playwright/test');
const {randomUUID} = require('node:crypto');

const password = process.env.PPMS_BROWSER_PASSWORD;
const forms = [
    {
        code: 'PPM-001',
        title: 'Egg preparation',
        tables: [
            ['whole_eggs', 'Whole egg receiving', 'accepted', 'Egg count'],
            ['eggwhites', 'Egg white production', 'wic_temp', 'Cold storage'],
            ['eggyolks', 'Egg yolk production', 'eggyolk_qty', 'Production output'],
            ['breakers', 'Egg breaking crew', 'breaker'],
        ],
        totals: ['total_accepted', 'total_whites', 'total_yolks'],
    },
    {
        code: 'PPM-002',
        title: 'Egg whites',
        tables: [['main', 'Egg white releases', 'pail_code', 'Pail']],
        totals: ['total_released'],
    },
    {
        code: 'PPM-003',
        title: 'Egg yolk',
        tables: [
            ['ric', 'RIC releases', 'ric_temp', 'Storage conditions'],
            ['wic', 'WIC releases', 'wic_temp', 'Storage conditions'],
        ],
        totals: ['total_chilled', 'total_frozen'],
    },
    {
        code: 'PPM-020',
        title: 'Frozen egg yolk',
        tables: [['main', 'Frozen egg yolk batches', 'output_packs', 'Packaging']],
        totals: [],
    },
];

async function loginOperator(page) {
    if (!password) throw new Error('Configure PPMS_BROWSER_PASSWORD for the disposable browser-test users.');
    await page.goto('/login');
    await page.locator('#email').fill('operator@example.test');
    await page.locator('#password').fill(password);
    await page.getByRole('button', {name:'Sign in', exact:true}).click();
    await expect(page).not.toHaveURL(/\/login(?:[/?#]|$)/);
    await page.goto('/production');
    await expect(page.getByRole('heading', {name:'Production records', exact:true})).toBeVisible();
}

async function openWorksheet(page, code) {
    await page.getByRole('link', {name:new RegExp(code)}).click();
    await page.waitForLoadState('domcontentloaded');
    await expect(page.locator('#document.record-sheet')).toBeVisible();
}

for (const {code, title, tables, totals} of forms) {
    test(`${code} worksheet organizes entry without overflowing the mobile page`, async ({page}) => {
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setViewportSize({width:390,height:844});
        await loginOperator(page);
        await openWorksheet(page, code);

        const sheet = page.locator('#document');
        await expect(sheet.locator('.record-sheet-title')).toHaveText(new RegExp(`^${title}$`, 'i'));
        await expect(sheet.locator('.record-sheet-meta')).toContainText(code);
        await expect(sheet.locator('#production-date')).toBeVisible();
        await expect(sheet.locator('.paper-sheet, .paper-art, [data-paper-page]')).toHaveCount(0);
        await expect(sheet.locator('[data-document-table]')).toHaveCount(tables.length);
        for (const [key, heading, field, group] of tables) {
            const section = sheet.locator(`[data-document-table="${key}"]`);
            await expect(section.getByRole('heading', {name:heading, exact:true})).toBeVisible();
            await expect(section.locator(`[data-field-cell="${field}"] [data-field="${field}"]`).first()).toBeVisible();
            if (group) {
                await expect(section.locator('th[scope="colgroup"]').filter({hasText: group})).toBeVisible();
            }
        }
        await expect(sheet.locator('[data-summary]')).toHaveCount(totals.length);
        for (const key of totals) {
            await expect(sheet.locator(`[data-summary="${key}"]`)).toBeVisible();
        }
        if (code === 'PPM-001') {
            const eggWhites = sheet.locator('[data-document-table="eggwhites"]');
            await expect(eggWhites.getByRole('textbox', {name:'Pail production code',exact:true})).toBeVisible();
            await expect(eggWhites.getByRole('textbox', {name:'Pitcher production code',exact:true})).toBeVisible();
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(391);
        expect(errors).toEqual([]);
    });
}

test('long worksheet labels and lookup controls fit the form on narrow screens and in print', async ({page}) => {
    await page.setViewportSize({width:320,height:640});
    await loginOperator(page);
    await openWorksheet(page, 'PPM-020');
    await page.locator('#entry-mode').click();
    const supplier = page.locator('[data-field-cell="supplier"]').first();
    await expect(supplier.locator('.ts-wrapper')).toBeVisible();
    expect(await supplier.evaluate(cell => cell.scrollWidth - cell.clientWidth)).toBeLessThanOrEqual(1);

    await page.goto('/production');
    await openWorksheet(page, 'PPM-001');
    const sheet = page.locator('#document.record-sheet');
    const longLabel = 'W'.repeat(120);
    await sheet.evaluate((form, label) => {
        const labels = form.querySelectorAll('.record-section-heading h3, .record-detail-field .form-label, .summary-cell span, .record-section-links a');
        for (const item of labels) item.textContent = label;
        form.querySelector('[data-field-cell="accepted"]').dataset.label = label;
    }, longLabel);
    await page.locator('#entry-mode').click();
    expect(await sheet.evaluate(form => form.scrollWidth - form.clientWidth)).toBeLessThanOrEqual(1);

    await page.setViewportSize({width:1047,height:720});
    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await page.emulateMedia({media:'print'});
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(1048);
});

test('PPM-002 saves egg white releases and produces a printable official worksheet', async ({page, browserName}) => {
    await page.setViewportSize({width:1320,height:900});
    await loginOperator(page);
    await openWorksheet(page, 'PPM-002');
    const sheet = page.locator('#document');
    const qty = sheet.locator('[name="rows[0][qty]"]');
    const pailCode = sheet.locator('[name="rows[0][pail_code]"]');
    const code = 'EGG-' + randomUUID().slice(0,8);
    await qty.fill('2.75');
    await pailCode.fill(code);
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await page.reload();
    expect(Number(await qty.inputValue())).toBe(2.75);
    await expect(pailCode).toHaveValue(code);
    await expect(sheet.locator('[data-summary="total_released"]')).toHaveText('2.750000');

    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await page.emulateMedia({media:'print'});
    await expect(sheet.locator('.record-print-value').filter({hasText:code})).toBeVisible();
    await expect(qty).toBeHidden();
    await page.emulateMedia({media:'screen'});
    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
    await expect(qty).toBeVisible();

    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', {name:'Submit saved record', exact:true}).click();
    await expect(page.getByText('Submitted. Production data is official.', {exact:true})).toBeVisible();
    await expect(sheet.locator('[data-summary="total_released"]')).toBeVisible();
    expect(Number(await sheet.locator('[data-summary="total_released"]').textContent())).toBe(2.75);

    await page.emulateMedia({media:'print'});
    await expect(sheet.locator('.record-sheet-title')).toHaveText(/^Egg whites$/i);
    await expect(sheet.getByText(code, {exact:true})).toBeVisible();
    await expect(sheet.locator('th[scope="colgroup"]').filter({hasText:'Pail'})).toBeVisible();
    await expect(page.locator('#print-document')).toBeHidden();
    await expect(page.locator('.document-toolbar')).toBeHidden();
    await expect(sheet.locator('thead')).toHaveCSS('display', 'table-header-group');
    const widths = await sheet.locator('col:not(.record-row-number)').evaluateAll(columns =>
        columns.map(column => column.getBoundingClientRect().width));
    expect(Math.min(...widths)).toBeGreaterThan(Math.max(...widths) * .8);
    if (browserName === 'chromium') {
        const pdf = await page.pdf({preferCSSPageSize:true});
        expect(pdf.toString('ascii', 0, 4)).toBe('%PDF');
        const mediaBoxes = [...pdf.toString('latin1').matchAll(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/g)];
        expect(mediaBoxes.length).toBeGreaterThan(0);
        for (const [, width, height] of mediaBoxes) {
            expect(Number(width)).toBeGreaterThan(Number(height));
        }
    }
});

test('PPM-003 prints only entered releases and keeps the editor intact', async ({page}) => {
    await loginOperator(page);
    await openWorksheet(page, 'PPM-003');
    const ric = page.locator('[data-document-table="ric"]');
    const wic = page.locator('[data-document-table="wic"]');
    const remarks = page.locator('[data-header-field][data-field-cell="remarks"]');
    const filledRows = wic.locator('tbody > tr:visible');
    const code = 'WIC-' + randomUUID().slice(0,8);

    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await page.emulateMedia({media:'print'});
    await expect(ric).toBeHidden();
    await expect(wic).toBeHidden();
    await expect(remarks).toBeHidden();

    await page.emulateMedia({media:'screen'});
    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
    await wic.locator('[data-field="wic_qty"]').last().fill('3.25');
    await wic.locator('[data-field="wic_storage"]').last().selectOption('Frozen');
    await wic.locator('[data-field="wic_code"]').last().fill(code);
    await remarks.getByRole('textbox').fill('WIC release note');

    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await page.emulateMedia({media:'print'});
    await expect(ric).toBeHidden();
    await expect(remarks).toBeHidden();
    await expect(wic.getByRole('heading', {name:'WIC',exact:true})).toBeVisible();
    await expect(wic.getByRole('columnheader', {name:'Quantity released (kg)',exact:true})).toBeVisible();
    await expect(wic.locator('.column-groups')).toBeHidden();
    await expect(wic.locator('[data-row-count]')).toBeHidden();
    await expect(filledRows).toHaveCount(1);
    await expect(filledRows.locator('.row-no')).toHaveText('26');
    await expect(filledRows.getByText(code, {exact:true})).toBeVisible();
    await expect(filledRows.getByText('3.25', {exact:true})).toBeVisible();

    await page.emulateMedia({media:'screen'});
    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
    await expect(ric.getByRole('heading', {name:'RIC releases',exact:true})).toBeVisible();
    await expect(wic.getByRole('heading', {name:'WIC releases',exact:true})).toBeVisible();
    await expect(ric.locator('[data-row-count]')).toHaveText('18 rows');
    await expect(wic.locator('[data-row-count]')).toHaveText('26 rows');
    await expect(filledRows).toHaveCount(26);
    await expect(wic.locator('[data-field="wic_code"]').last()).toHaveValue(code);
    await expect(remarks.getByRole('textbox')).toHaveValue('WIC release note');

    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', {name:'Submit saved record',exact:true}).click();
    await expect(page.getByText('Submitted. Production data is official.', {exact:true})).toBeVisible();
    await page.emulateMedia({media:'print'});
    await expect(ric).toBeHidden();
    await expect(filledRows).toHaveCount(1);
    await expect(filledRows.locator('.row-no > span')).toHaveText('26');
    await expect(filledRows.getByText(code, {exact:true})).toBeVisible();
    await expect(remarks).toBeHidden();
    await page.emulateMedia({media:'screen'});
    await expect(remarks.getByText('WIC release note', {exact:true})).toBeVisible();
});

test('Egg Yolk worksheet keeps both storage totals and calculated quantities after reopening a draft', async ({page}) => {
    await loginOperator(page);
    await openWorksheet(page, 'TEST-BROWSER-5');
    const ric = page.locator('[data-document-table="ric"]');
    const wic = page.locator('[data-document-table="wic"]');
    await ric.locator('[data-field="qty"]').fill('2.50');
    await ric.locator('[data-field="storage"]').selectOption('Chilled');
    await wic.locator('[data-field="wic_qty"]').fill('3.25');
    await wic.locator('[data-field="wic_storage"]').selectOption('Frozen');
    await expect(page.locator('[data-summary="total_chilled"]')).toHaveText('2.500000');
    await expect(page.locator('[data-summary="total_frozen"]')).toHaveText('3.250000');

    await page.reload();
    await expect(ric.locator('[data-field="qty"]')).toHaveValue('2.50');
    await expect(ric.locator('[data-field="chilled"]')).toHaveValue('2.500000');
    await expect(wic.locator('[data-field="wic_frozen"]')).toHaveValue('3.250000');
    await expect(page.locator('[data-summary="total_chilled"]')).toHaveText('2.500000');
    await expect(page.locator('[data-summary="total_frozen"]')).toHaveText('3.250000');
});
