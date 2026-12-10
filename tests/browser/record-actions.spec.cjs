const { randomUUID } = require('node:crypto');
const { test, expect } = require('./fixtures.cjs');
const { signIn, apiAs, formVersion, submitRecord, findLot } = require('./helpers.cjs');

test('record action dialogs preserve rejected input and keep review, amendment and reversal history', async ({ page, request, browser, baseURL }) => {
    const admin = await apiAs(request, 'admin@example.test');
    const suffix = randomUUID().slice(0, 8);
    const receiptForm = await formVersion(admin, 'browser_receipt');
    const transformForm = await formVersion(admin, 'browser_transform');
    await submitRecord(admin, receiptForm, [{ qty: '12', code: 'MODAL-IN-' + suffix }]);
    const source = await findLot(admin, 'MODAL-IN-' + suffix);
    const record = await submitRecord(admin, transformForm, [{ source: source.id, qty: '4', code: 'MODAL-OUT-' + suffix }], { remarks: 'Original modal note' });

    await signIn(page, 'admin@example.test');
    await page.goto('/production/record/' + record.id);
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await page.getByRole('button', { name: 'Add follow-up' }).click();
    const review = page.getByRole('dialog', { name: 'Record follow-up' });
    await review.getByLabel('Action', { exact: true }).selectOption('reviewed');
    await review.getByLabel('Position', { exact: true }).fill(' ');
    const remarks = 'Review <literal> & details ' + suffix;
    await review.getByLabel('Remarks').fill(remarks);
    await review.getByRole('button', { name: 'Record follow-up', exact: true }).click();
    await expect(review).toBeVisible();
    await expect(review.getByRole('alert')).toBeFocused();
    await expect(review.getByLabel('Remarks')).toHaveValue(remarks);
    await expect(review.getByLabel('Action', { exact: true })).toHaveValue('reviewed');
    await review.getByLabel('Position', { exact: true }).fill('Supervisor');
    await review.getByRole('button', { name: 'Record follow-up', exact: true }).click();
    await expect(page.locator('.alert-success[role="status"]')).toContainText('Optional review recorded.');
    await expect(page.locator('.review-row')).toContainText(remarks);

    const amendButton = page.getByRole('button', { name: 'Amend record', exact: true });
    await amendButton.click();
    const amendment = page.getByRole('dialog', { name: 'Amend record', exact: true });
    await expect(amendment.getByLabel('Row number')).not.toBeVisible();
    await amendment.getByLabel('Field', { exact: true }).selectOption({ label: 'Remarks' });
    await amendment.getByLabel('Corrected value').fill('Corrected modal note');
    await amendment.getByLabel('Reason for change').fill(' ');
    await amendment.getByRole('button', { name: 'Record amendment' }).click();
    await expect(amendment).toBeVisible();
    await expect(amendment.getByRole('alert')).toBeFocused();
    await expect(amendment.getByLabel('Corrected value')).toHaveValue('Corrected modal note');
    await amendment.getByLabel('Reason for change').fill('Correct the descriptive note.');
    await amendment.getByRole('button', { name: 'Record amendment' }).click();
    await expect(page.locator('.alert-success[role="status"]')).toContainText('Audited amendment recorded.');
    await expect(page.getByText('Corrected modal note', { exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Corrections and history' })).toBeVisible();
    const amended = await admin.get('/api/v1/records/' + record.id);
    expect(amended.header.remarks).toBe('Corrected modal note');
    expect(Number(amended.version)).toBeGreaterThan(Number(record.version));

    // Actions remain permission-scoped even though the official record can be read.
    const operator = await browser.newContext({ baseURL });
    try {
        const operatorPage = await operator.newPage();
        await signIn(operatorPage, 'operator@example.test');
        await operatorPage.goto('/production/record/' + record.id);
        await expect(operatorPage.getByRole('button', { name: 'Add follow-up' })).toHaveCount(0);
        await expect(operatorPage.getByRole('button', { name: 'Amend record', exact: true })).toHaveCount(0);
        await expect(operatorPage.getByRole('button', { name: 'Controlled reversal' })).toHaveCount(0);
    } finally {
        await operator.close();
    }

    await page.getByRole('button', { name: 'Controlled reversal' }).click();
    const reversal = page.getByRole('dialog', { name: 'Controlled reversal' });
    await reversal.getByLabel('Reason for reversal').fill('Mistaken production record.');
    await reversal.getByLabel('Type REVERSE to confirm').fill('wrong');
    await reversal.getByRole('button', { name: 'Reverse record', exact: true }).click();
    await expect(reversal).toBeVisible();
    await expect(reversal.getByRole('alert')).toContainText('Type REVERSE to confirm');
    await expect(reversal.getByLabel('Reason for reversal')).toHaveValue('Mistaken production record.');
    await reversal.getByLabel('Type REVERSE to confirm').fill('REVERSE');
    await reversal.getByRole('button', { name: 'Reverse record', exact: true }).click();
    await expect(page.locator('.alert-success[role="status"]')).toContainText('Record reversed.');
    await expect(page.getByRole('button', { name: 'Controlled reversal' })).toHaveCount(0);
    const reversed = await admin.get('/api/v1/records/' + record.id);
    expect(reversed.reversed_at).toBeTruthy();
    expect(reversed.header.remarks).toBe('Corrected modal note');
    await expect(page.locator('.review-row')).toContainText(remarks);
});

test('template archive dialog requires a reason, preserves it on rejection and records it in audit history', async ({ page, request }) => {
    const admin = await apiAs(request, 'admin@example.test');
    const receipt = await formVersion(admin, 'browser_receipt');
    const suffix = randomUUID().slice(0, 8);
    await signIn(page, 'admin@example.test');
    await page.goto('/configuration/template/' + receipt + '?duplicate=1');
    await page.getByRole('button', { name: 'Setup guide' }).click();
    const guide = page.getByRole('dialog', { name: 'How to create a form' });
    await expect(guide).toContainText('Enter production data.');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Setup guide' })).toBeFocused();
    await page.getByLabel('Form title', { exact: true }).fill('Archive dialog ' + suffix);
    await page.getByLabel('Document number', { exact: true }).fill('MODAL-' + suffix);
    await page.getByRole('button', { name: 'Save draft template', exact: true }).click();
    await expect(page.locator('.alert-success[role="status"]')).toContainText('Template draft saved.');
    const templatePath = new URL(page.url()).pathname;
    const templateId = templatePath.split('/').at(-1);
    await page.getByRole('button', { name: 'Archive this revision' }).click();
    const dialog = page.getByRole('dialog', { name: 'Archive revision', exact: true });
    await dialog.getByLabel('Archive reason').fill(' ');
    await dialog.getByRole('button', { name: 'Archive revision', exact: true }).click();
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('alert')).toBeFocused();
    await expect(dialog.getByLabel('Archive reason')).toHaveValue(' ');
    const reason = 'Replaced by a revised form ' + suffix;
    await dialog.getByLabel('Archive reason').fill(reason);
    await dialog.getByRole('button', { name: 'Archive revision', exact: true }).click();
    await expect(page.locator('.alert-success[role="status"]')).toContainText('Revision archived.');
    const saved = await page.request.get(templatePath + '/data');
    expect(saved.ok()).toBeTruthy();
    expect((await saved.json()).status).toBe('archived');
    const audit = await page.request.get('/audit/grid', { params: { 'search[value]': 'template.archive', length: 100 } });
    expect(audit.ok()).toBeTruthy();
    const event = (await audit.json()).data.find(row => row.target === templateId);
    expect(event).toBeTruthy();
    expect(JSON.parse(event.payload)).toMatchObject({ reason });
});
