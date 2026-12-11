const {randomUUID} = require('node:crypto');
const fs = require('node:fs/promises');
const {test, expect} = require('./fixtures.cjs');
const {apiAs, findLot, formVersion, signIn, submitRecord, plantDate} = require('./helpers.cjs');

const passphrase = 'disposable offline workspace passphrase';

async function unlock(page, value) {
    await page.getByLabel('Offline passphrase', {exact: true}).fill(value);
    await page.getByRole('button', {name: 'Unlock workspace'}).click();
}

async function prepare(page, secret = passphrase) {
    await signIn(page, 'operator@example.test');
    await page.goto('/production');
    await page.getByRole('link', {name: 'Offline production', exact: true}).click();
    await page.getByLabel('New offline passphrase').fill(secret);
    await page.getByLabel('Confirm offline passphrase').fill(secret);
    await page.getByRole('button', {name: 'Download assigned forms'}).click();
    await expect(page.getByLabel('Assigned production form')).toBeVisible();
}

async function openSignIn(page) {
    const opened = page.context().waitForEvent('page');
    await page.getByRole('link', {name: 'Sign in to PPMS', exact: true}).click();
    const login = await opened;
    await expect(login).toHaveURL(/\/login$/);
    return login;
}

test('the offline landing page offers sign-in before preparing a device', async ({page}) => {
    await page.goto('/offline-production.html');
    const signInLink = page.getByRole('link', {name: 'Sign in to PPMS', exact: true});
    await expect(signInLink).toBeVisible();
    const login = await openSignIn(page);
    await signIn(login, 'operator@example.test');
    await login.close();
    await page.bringToFront();
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await expect(signInLink).toBeHidden();
    await expect(page.getByRole('status')).toContainText('Download your assigned forms');
});

test('assigned worksheets survive an outage and upload exactly once after reconnection', async ({page, request, browser, baseURL}) => {
    test.setTimeout(120000);
    const admin = await apiAs(request, 'admin@example.test');
    const suffix = randomUUID().slice(0, 8);
    const code = 'OFFLINE-' + suffix;
    const sourceCode = 'OFFLINE-SOURCE-' + suffix;
    const receipt = await formVersion(admin, 'browser_receipt');
    await submitRecord(admin, receipt, [{qty: '10', code: sourceCode}]);
    const source = await findLot(admin, sourceCode);
    const context = page.context();
    await prepare(page);
    const picker = page.getByLabel('Assigned production form');
    await expect(picker.locator('option').filter({hasText: 'Browser restricted department'})).toHaveCount(0);
    const transformation = await picker.locator('option').filter({hasText: 'Browser transformation'}).getAttribute('value');
    await picker.selectOption(transformation);

    await context.setOffline(true);
    await page.getByRole('button', {name: 'New offline record'}).click();
    let sheet = page.frameLocator('iframe');
    const lotSearch = sheet.locator('[name="rows[0][source]"]').locator('..').locator('.ts-control input');
    await lotSearch.fill(sourceCode);
    await sheet.locator('.ts-dropdown .option').filter({hasText: sourceCode}).click();
    await expect(sheet.locator('[name="rows[0][source]"]')).toHaveValue(source.id);
    await sheet.locator('[name="rows[0][qty]"]').fill('2.5');
    await sheet.locator('[name="rows[0][code]"]').fill(code);
    await sheet.getByRole('button', {name: 'Save on this device'}).click();
    await expect(sheet.locator('#draft-status')).toHaveText('Saved on this device.');
    await sheet.getByRole('link', {name: 'Back to offline records'}).click();
    await expect(page.getByText(/Saved here/)).toBeVisible();

    // A fresh page has no editor state in memory and the server is still unavailable.
    await page.close();
    const resumed = await context.newPage();
    await resumed.clock.setFixedTime(new Date(Date.now() + 8 * 86400000));
    const cached = await resumed.goto('/offline-production.html');
    expect(cached.fromServiceWorker()).toBeTruthy();
    await unlock(resumed, 'a different offline passphrase');
    await expect(resumed.getByRole('status')).toContainText('offline passphrase was incorrect');
    await unlock(resumed, passphrase);
    await resumed.getByRole('button', {name: 'Edit record'}).click();
    sheet = resumed.frameLocator('iframe');
    await expect(sheet.locator('[name="rows[0][qty]"]')).toHaveValue('2.5');
    await expect(sheet.locator('[name="rows[0][code]"]')).toHaveValue(code);
    await sheet.getByRole('button', {name: 'Queue for submission'}).click();
    await expect(resumed.getByText(/Waiting to upload/)).toBeVisible();
    await resumed.getByText('Encrypted recovery file', {exact: true}).click();
    const downloading = resumed.waitForEvent('download');
    await resumed.getByRole('button', {name: 'Download encrypted records'}).click();
    const recoveryPath = await (await downloading).path();
    const encrypted = await fs.readFile(recoveryPath);
    expect(encrypted.toString()).not.toContain(code);

    await context.clearCookies();
    await resumed.clock.setFixedTime(new Date());
    await context.setOffline(false);
    await expect(resumed.getByRole('link', {name: 'Sign in to PPMS', exact: true})).toBeVisible();
    await expect(resumed.getByText(/Waiting to upload/)).toBeVisible();
    const login = await openSignIn(resumed);
    await signIn(login, 'admin@example.test');
    await resumed.bringToFront();
    await resumed.evaluate(() => window.dispatchEvent(new Event('focus')));
    await expect(resumed.getByRole('status')).toContainText('This workspace belongs to cioperator');
    await expect(resumed.getByText(/Waiting to upload/)).toBeVisible();

    let committed;
    const receiptLost = new Promise(resolve => { committed = resolve; });
    await resumed.route('**/production/offline-replay', async route => {
        const result = await route.fetch();
        expect(result.ok(), await result.text()).toBeTruthy();
        await route.abort('failed');
        committed();
    }, {times: 1});
    await login.getByRole('button', {name: 'Sign out', exact: true}).click();
    await signIn(login, 'operator@example.test');
    await login.close();
    await resumed.bringToFront();
    await resumed.evaluate(() => window.dispatchEvent(new Event('focus')));
    await receiptLost;
    await expect(resumed.getByText(/Waiting to upload/)).toBeVisible();
    await resumed.getByRole('button', {name: 'Sync now'}).click();
    await expect(resumed.getByText(/Accepted by PPMS/)).toBeVisible();
    const lots = await admin.get('/api/v1/traceability/search', {code});
    expect(lots).toHaveLength(1);
    const lot = await admin.get('/api/v1/lots/' + lots[0].id);
    expect(lot.quantity).toBe('2.500000');
    const record = await admin.get('/api/v1/records/' + lot.record_id);
    expect(record.status).toBe('submitted');
    expect(Number(record.version)).toBe(2);

    const replacement = await browser.newContext({baseURL});
    try {
        const restored = await replacement.newPage();
        await prepare(restored, 'workstation replacement passphrase');
        await restored.getByText('Encrypted recovery file', {exact: true}).click();
        await restored.getByLabel('Recovery file', {exact: true}).setInputFiles({
            name: 'offline-recovery.json', mimeType: 'application/json', buffer: encrypted,
        });
        await restored.getByLabel('Recovery file passphrase').fill(passphrase);
        await restored.getByRole('button', {name: 'Restore records'}).click();
        await expect(restored.getByText(/Waiting to upload/)).toBeVisible();
        await restored.getByRole('button', {name: 'Sync now'}).click();
        await expect(restored.getByText(/Accepted by PPMS/)).toBeVisible();
        expect((await admin.get('/api/v1/lots/' + source.id)).quantity).toBe('7.500000');
        expect(await admin.get('/api/v1/traceability/search', {code})).toHaveLength(1);
    } finally {
        await replacement.close();
    }
});

test('offline upload respects the account and department and rolls back rejected posting', async ({page, request}) => {
    const admin = await apiAs(request, 'admin@example.test');
    const allowed = await formVersion(admin, 'browser_receipt');
    const restricted = await formVersion(admin, 'browser_restricted');
    await signIn(page, 'operator@example.test');
    const record = {
        id: randomUUID(), form_version_id: allowed, version: 0, operation_id: randomUUID(),
        production_date: plantDate(), rows: [{qty: '', code: 'OFFLINE-' + randomUUID().slice(0, 8)}],
    };
    const submitId = randomUUID();
    const upload = async (values, ownerOverride = null) => {
        const response = await page.request.get('/production/offline-access');
        expect(response.ok()).toBeTruthy();
        const {owner, csrf} = await response.json();
        return page.request.post('/production/offline-replay', {form: {
            [csrf.name]: csrf.hash,
            entry: JSON.stringify({owner: ownerOverride ?? owner, record: values, submit_operation_id: submitId}),
        }});
    };
    expect((await upload(record, 'another-workspace')).status()).toBe(403);
    expect((await upload({...record, form_version_id: restricted})).status()).toBe(403);
    expect((await upload(record)).status()).toBe(422);
    expect((await admin.raw.get('/api/v1/records/' + record.id)).status()).toBe(422);
    const corrected = {...record, rows: [{...record.rows[0], qty: '3'}]};
    const accepted = await upload(corrected);
    expect(accepted.ok(), await accepted.text()).toBeTruthy();
    expect((await accepted.json()).record).toMatchObject({id: record.id, status: 'submitted', version: 2});
});
