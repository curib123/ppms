const {test, expect} = require('./fixtures.cjs');
const {openProductionChooser} = require('./helpers.cjs');
const {randomUUID} = require('node:crypto');

const password = process.env.PPMS_BROWSER_PASSWORD;
// Source forms drawn as their paper sheets: code, printed title, sheets, and one field per table.
const forms = [
    ['PPM-001', 'PRODUCTION PROCESS MONITORING – EGG PREPARATION', 4, ['breaker', 'accepted', 'production_code', 'yolk_code']],
    ['PPM-002', 'PRODUCTION PROCESS MONITORING – EGGWHITES', 1, ['pail_code', 'released_by']],
    ['PPM-003', 'PRODUCTION PROCESS MONITORING – EGGYOLK', 2, ['code', 'wic_code']],
    ['PPM-020', 'PRODUCTION PROCESS MONITORING – FROZEN EGGYOLK', 1, ['consume_before_code']],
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

async function openSheet(page, code) {
    await openProductionChooser(page);
    await page.getByRole('link', {name:new RegExp(code)}).click();
    await page.waitForLoadState('domcontentloaded');
    await expect(page.locator('#document.sheet-document')).toBeVisible();
}

const beforePrint = async page => {
    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await page.emulateMedia({media:'print'});
};
const afterPrint = async page => {
    await page.emulateMedia({media:'screen'});
    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
};
const submit = async page => {
    const button = page.getByRole('button', {name:'Submit saved record', exact:true});
    await expect(button).toBeEnabled();
    page.once('dialog', dialog => dialog.accept());
    await button.click();
    await expect(page.getByText('Submitted. Production data is official.', {exact:true})).toBeVisible();
};

for (const [code, title, sheets, fields] of forms) {
    test(`${code} is drawn as its paper sheet without overflowing the mobile page`, async ({page}) => {
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setViewportSize({width:390,height:844});
        await loginOperator(page);
        await openSheet(page, code);

        const sheet = page.locator('#document');
        await expect(sheet.locator('.record-sheet-title')).toHaveText(title);
        await expect(sheet.locator('.sheet-page')).toHaveCount(sheets);
        await expect(sheet.locator('.sheet-letterhead').first()).toContainText(code);
        await expect(sheet.locator('.sheet-logo img').first()).toHaveJSProperty('complete', true);
        expect(await sheet.locator('.sheet-logo img').first().evaluate(image => image.naturalWidth)).toBeGreaterThan(0);
        await expect(sheet.locator('#production-date')).toBeVisible();
        await expect(sheet.locator('.production-table, #entry-mode')).toHaveCount(0);
        for (const field of fields) {
            await expect(sheet.locator(`[data-field="${field}"]`).first()).toBeVisible();
        }
        await expect(sheet).not.toContainText('Plant Manager');
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(391);
        expect(errors).toEqual([]);
    });
}

test('PPM-001 keeps line positions across sheets for typing, pasting, saving and printing', async ({page}) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({width:1400,height:900});
    await loginOperator(page);
    await openSheet(page, 'PPM-001');
    const cell = (line, field) => page.locator(`[name="tables[eggwhites][${line - 1}][${field}]"]`);

    await expect(page.getByRole('textbox', {name:'Pail production code, line 1', exact:true})).toBeVisible();
    await expect(page.getByRole('textbox', {name:'Pitcher production code, line 1', exact:true})).toBeVisible();
    await page.locator('#production-date').fill('2026-12-04');
    await expect(page.locator('[data-date-mirror]').first()).toHaveText('04 / 12 / 26');
    await page.locator('[name="tables[breakers][4][breaker]"]').fill('Fifth breaker');

    // Line 14 is the first line of the continuation sheet.
    await cell(13, 'production_code').evaluate(element => {
        element.focus();
        const clipboardData = new DataTransfer();
        clipboardData.setData('text/plain', 'CODE-13\t7\r\nCODE-14\t8\r\n');
        element.dispatchEvent(new ClipboardEvent('paste', {clipboardData, bubbles:true, cancelable:true}));
    });
    await expect(page.locator('[data-sheet-status]')).toContainText('Pasted 4 cells');
    await expect(cell(14, 'production_code')).toHaveValue('CODE-14');
    await expect(cell(14, 'pitcher')).toHaveValue('8');
    await cell(13, 'production_code').press('Enter');
    await expect(cell(14, 'production_code')).toBeFocused();

    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await page.reload();
    await expect(cell(13, 'production_code')).toHaveValue('CODE-13');
    await expect(cell(1, 'production_code')).toHaveValue('');
    await expect(page.locator('[name="tables[breakers][4][breaker]"]')).toHaveValue('Fifth breaker');

    await beforePrint(page);
    // The unused yolk continuation sheet is left out and the rest renumbered.
    await expect(page.locator('.sheet-page').nth(3)).toBeHidden();
    await expect(page.locator('[data-page-number]').nth(2)).toHaveText('3 of 3');
    await expect(page.locator('.sheet-page').nth(1).getByText('CODE-14', {exact:true})).toBeVisible();
    await expect(page.locator('#production-date')).toBeHidden();
    await expect(page.getByText('04 / 12 / 26', {exact:true}).first()).toBeVisible();
    await afterPrint(page);
    await expect(page.locator('[data-page-number]').nth(2)).toHaveText('3 of 4');

    await submit(page);
    await expect(page.locator('[data-table="eggwhites"][data-line="14"][data-field-cell="production_code"]')).toContainText('CODE-14');
    expect(errors).toEqual([]);
});

test('PPM-002 saves egg white releases and prints an official sheet on its own paper', async ({page, browserName}) => {
    await page.setViewportSize({width:1320,height:900});
    await loginOperator(page);
    await openSheet(page, 'PPM-002');
    const sheet = page.locator('#document');
    const qty = sheet.locator('[name="tables[releases][0][qty]"]');
    const pailCode = sheet.locator('[name="tables[releases][0][pail_code]"]');
    const code = 'EGG-' + randomUUID().slice(0,8);
    await qty.fill('2.75');
    await pailCode.fill(code);
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await page.reload();
    expect(Number(await qty.inputValue())).toBe(2.75);
    await expect(pailCode).toHaveValue(code);
    await expect(sheet.locator('[data-summary="total_released"]')).toHaveText('2.75');

    await beforePrint(page);
    await expect(sheet.locator('.record-print-value').filter({hasText:code})).toBeVisible();
    await expect(qty).toBeHidden();
    await afterPrint(page);
    await expect(qty).toBeVisible();

    await submit(page);
    await expect(sheet.locator('[data-summary="total_released"]')).toHaveText('2.75');
    await beforePrint(page);
    await expect(sheet.getByText(code, {exact:true})).toBeVisible();
    await expect(page.locator('.document-toolbar')).toBeHidden();
    if (browserName === 'chromium') {
        const pdf = await page.pdf({preferCSSPageSize:true});
        const mediaBoxes = [...pdf.toString('latin1').matchAll(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/g)];
        expect(mediaBoxes.length).toBe(1);
        expect(Number(mediaBoxes[0][1])).toBeCloseTo(612, 0);
        expect(Number(mediaBoxes[0][2])).toBeCloseTo(792, 0);
    }
});

test('PPM-003 checkmarks drive the totals and only entered releases are printed', async ({page}) => {
    await loginOperator(page);
    await openSheet(page, 'PPM-003');
    const line = (table, number, field) => page.locator(`[name="tables[${table}][${number - 1}][${field}]"]`);
    const box = (name, number) => page.getByRole('checkbox', {name:`${name}, line ${number}, Frozen`, exact:true});
    const remarks = page.locator('[name="header[remarks]"]');
    const code = 'WIC-' + randomUUID().slice(0,8);

    await line('wic', 26, 'wic_qty').fill('3.25');
    await box('WIC storage', 26).check();
    await line('wic', 26, 'wic_code').fill(code);
    await remarks.fill('WIC release note');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await expect(page.locator('[data-summary="total_frozen"]')).toHaveText('3.25');
    await page.reload();
    await expect(box('WIC storage', 26)).toBeChecked();
    await expect(line('wic', 26, 'wic_storage')).toHaveValue('Frozen');

    await beforePrint(page);
    await expect(page.locator('tr[data-sheet-lines]:visible')).toHaveCount(1);
    await expect(page.locator('.sheet-print-omit')).toBeHidden();
    await expect(page.locator('[data-summary="total_frozen"]')).toBeVisible();
    await expect(page.getByText(code, {exact:true})).toBeVisible();
    await afterPrint(page);
    await expect(page.locator('tr[data-sheet-lines]:visible')).toHaveCount(44);

    await submit(page);
    await expect(page.locator('[data-table="wic"][data-line="26"] .sheet-mark', {hasText:'✓'})).toHaveCount(1);
    await beforePrint(page);
    await expect(page.locator('tr[data-sheet-lines]:visible')).toHaveCount(1);
    await expect(page.locator('.sheet-print-omit')).toBeHidden();
});

test('an unconfirmed sheet draft is restored line for line after reloading', async ({page}) => {
    await loginOperator(page);
    await openSheet(page, 'PPM-003');
    const code = page.locator('[name="tables[ric][6][code]"]');
    const chilled = page.getByRole('checkbox', {name:'RIC storage, line 7, Chilled', exact:true});
    await page.route('**/production/save', route => route.abort());
    await chilled.check();
    await code.fill('LOCAL-7');
    await expect(page.locator('#draft-status')).toContainText('Draft kept on this device');
    page.once('dialog', dialog => dialog.accept());
    await page.reload();
    await expect(code).toHaveValue('');
    await page.locator('[data-restore-draft]').click();
    await expect(code).toHaveValue('LOCAL-7');
    await expect(chilled).toBeChecked();
    await page.unroute('**/production/save');
});

test('a wide sheet fits in fullscreen', async ({page}) => {
    await page.setViewportSize({width:1280,height:880});
    await loginOperator(page);
    await openSheet(page, 'PPM-001');
    await page.locator('#fullscreen').click();
    await expect(page.locator('#document-wrapper')).toHaveClass(/\bdocument-fullscreen\b/);
    await expect.poll(() => page.locator('#document-scroll').evaluate(view => {
        const bounds = view.getBoundingClientRect();
        const paper = view.querySelector('.sheet-page').getBoundingClientRect();
        return paper.width > bounds.width * .8 && paper.left >= bounds.left - 1 && paper.right <= bounds.right + 1;
    })).toBe(true);
});
