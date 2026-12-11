const { randomUUID } = require('node:crypto');
const { test, expect } = require('./fixtures.cjs');

const password = process.env.PPMS_BROWSER_PASSWORD;

async function signIn(page, email) {
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Production dashboard' })).toBeVisible();
}

async function tokenHeaders(request, email) {
    const response = await request.post('/api/v1/auth/login', { data: { email, password } });
    expect(response.ok(), await response.text()).toBeTruthy();
    return { Authorization: 'Bearer ' + (await response.json()).data.access_token };
}

test('administrators can assign and update a role and its department scope', async ({ page, browser, request, baseURL }) => {
    if (!password) throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable accounts.');

    const suffix = randomUUID().slice(0, 8);
    const code = 'review_' + suffix;
    const name = 'Production reviewer ' + suffix;
    const accountEmail = code + '@example.test';
    const adminEmail = 'admin@example.test';

    await signIn(page, adminEmail);
    await page.getByRole('link', { name: 'Roles & permissions', exact: true }).click();
    await page.getByRole('link', { name: 'View Administrator' }).click();
    await expect(page.getByText('Its settings are protected.', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Save role' })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(page.getByRole('link', { name: 'View Administrator' })).toBeFocused();

    await page.getByRole('link', { name: 'New role' }).click();
    await page.getByLabel('Role name').fill(name);
    await page.getByLabel('Role key').fill(code);
    await expect(page.getByLabel('Department scope')).toHaveValue('assigned');
    await page.getByRole('button', { name: 'Create role', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Role created.');
    await expect(page.getByRole('link', { name: 'Edit ' + name })).toBeVisible();
    await expect(page).toHaveURL(/\/administration\/roles$/);

    const adminHeaders = await tokenHeaders(request, adminEmail);
    const templates = await request.get('/api/v1/templates', { headers: adminHeaders });
    expect(templates.ok(), await templates.text()).toBeTruthy();
    const available = (await templates.json()).data;
    const ownTemplate = available.find(template => template.document_number === 'TEST-BROWSER-1');
    const outsideTemplate = available.find(template => template.document_number === 'TEST-BROWSER-3');
    expect(ownTemplate).toBeDefined();
    expect(outsideTemplate).toBeDefined();

    await page.getByRole('link', { name: 'Manage accounts' }).click();
    await page.getByRole('link', { name: 'Add person' }).click();
    await expect(page.getByRole('checkbox', { name, exact: true })).toBeVisible();
    const account = {
        username: code,
        email: accountEmail,
        password,
        groups: [code],
        department_ids: [],
        enabled: true,
    };
    const missingDepartment = await request.post('/api/v1/administration/users', { headers: adminHeaders, data: account });
    expect(missingDepartment.status()).toBe(422);

    const accountDialog = page.getByRole('dialog', { name: 'Add person' });
    await accountDialog.getByLabel('Username').fill(account.username);
    await accountDialog.getByLabel('Email').fill(account.email);
    await accountDialog.getByLabel('Initial password').fill(password);
    await accountDialog.getByRole('checkbox', { name: 'Production personnel', exact: true }).uncheck();
    await accountDialog.getByRole('checkbox', { name, exact: true }).check();
    const departmentPicker = accountDialog.locator('#account-departments').locator('..');
    await departmentPicker.locator('.ts-control input').fill(ownTemplate.department);
    await departmentPicker.locator(`.ts-dropdown .option[data-value="${ownTemplate.department_id}"]`).click();
    await accountDialog.getByRole('button', { name: 'Create account' }).click();
    await expect(page.locator('.alert[role="status"]')).toContainText('Account created.');

    const member = await browser.newContext({ baseURL });
    try {
        const memberPage = await member.newPage();
        await signIn(memberPage, accountEmail);
        await expect(memberPage.getByRole('link', { name: 'Roles & permissions' })).toHaveCount(0);
        expect((await memberPage.request.get('/administration/roles')).status()).toBe(403);
        expect((await memberPage.request.get('/reviews')).status()).toBe(403);

        const originalHeaders = await tokenHeaders(request, accountEmail);
        expect((await request.get('/api/v1/templates/' + ownTemplate.id, { headers: originalHeaders })).status()).toBe(200);
        expect((await request.get('/api/v1/templates/' + outsideTemplate.id, { headers: originalHeaders })).status()).toBe(403);

        await page.goto('/administration/roles?role=' + code);
        await expect(page.getByLabel('Role key')).not.toBeEditable();
        await page.getByLabel('Department scope').selectOption('all');
        await page.getByLabel('Record optional review actions').check();
        await page.getByRole('button', { name: 'Save role' }).click();
        await expect(page.getByRole('status')).toContainText('Role updated.');

        await memberPage.goto('/reviews');
        await expect(memberPage).toHaveURL(/\/login$/);
        expect((await request.get('/api/v1/auth/me', { headers: originalHeaders })).status()).toBe(401);

        await signIn(memberPage, accountEmail);
        await expect(memberPage.getByRole('link', { name: 'Document reviews' })).toBeVisible();
        expect((await memberPage.request.get('/reviews')).status()).toBe(200);
        const expandedHeaders = await tokenHeaders(request, accountEmail);
        expect((await request.get('/api/v1/templates/' + outsideTemplate.id, { headers: expandedHeaders })).status()).toBe(200);

        await page.getByRole('link', { name: 'Edit ' + name }).click();
        await page.getByLabel('Department scope').selectOption('assigned');
        await page.locator('#role-editor input[name="version"]').evaluate(input => { input.value = '1'; });
        await page.getByRole('button', { name: 'Save role' }).click();
        await expect(page.getByRole('alert')).toContainText('This role changed.');
        let releaseReload;
        const reloadPending = new Promise(resolve => { releaseReload = resolve; });
        await page.route(url => url.pathname === '/administration/roles' && url.searchParams.get('editor') === '1',
            async route => { await reloadPending; await route.continue(); }, { times: 1 });
        await page.getByRole('button', { name: 'Reload form' }).click();
        try {
            await expect(page.getByRole('button', { name: 'Save role' })).toBeDisabled();
        } finally {
            releaseReload();
        }
        await expect(page.locator('#role-editor input[name="version"]')).toHaveValue('2');
        await expect(page.getByLabel('Department scope')).toHaveValue('all');
        expect((await request.get('/api/v1/auth/me', { headers: expandedHeaders })).status()).toBe(200);

        await page.getByLabel('Department scope').selectOption('assigned');
        await page.getByLabel('Record optional review actions').uncheck();
        await page.getByRole('button', { name: 'Save role' }).click();
        await expect(page.getByRole('status')).toContainText('Role updated.');
        expect((await request.get('/api/v1/auth/me', { headers: expandedHeaders })).status()).toBe(401);
        const restrictedHeaders = await tokenHeaders(request, accountEmail);
        expect((await request.get('/api/v1/templates/' + outsideTemplate.id, { headers: restrictedHeaders })).status()).toBe(403);
    } finally {
        await member.close();
    }
});
