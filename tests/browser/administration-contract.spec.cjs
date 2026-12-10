const { randomUUID } = require('node:crypto');
const { test, expect } = require('./fixtures.cjs');
const { password, signIn, apiAs } = require('./helpers.cjs');

test('editing an assigned role reauthenticates the acting administrator only when access changes', async ({ page, browser, request, baseURL }) => {
    const suffix = randomUUID().slice(0, 8);
    const code = 'self_' + suffix;
    const title = 'Self role ' + suffix;
    const email = code + '@example.test';
    const admin = await apiAs(request, 'admin@example.test');

    await signIn(page, 'admin@example.test');
    await page.goto('/administration/roles');
    await page.getByRole('link', { name: 'New role' }).click();
    await page.getByLabel('Role name').fill(title);
    await page.getByLabel('Role key').fill(code);
    await page.getByLabel('Department scope').selectOption('all');
    await page.getByRole('button', { name: 'Create role', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Role created.');

    // A separate administrator keeps the shared test account unchanged.
    await admin.post('/api/v1/administration/users', {
        username: code,
        email,
        password,
        groups: ['admin', code],
        department_ids: [],
        enabled: true,
    });

    const actor = await browser.newContext({ baseURL });
    try {
        const actorPage = await actor.newPage();
        await signIn(actorPage, email);
        await actorPage.goto('/administration/roles?role=' + code);
        await actorPage.getByLabel('Description', { exact: false }).fill('Metadata change without changing permissions.');
        await actorPage.getByRole('button', { name: 'Save role' }).click();
        await expect(actorPage.getByRole('status')).toContainText('Role updated.');
        await expect(actorPage).toHaveURL(/\/administration\/roles\?role=/);
        expect((await actorPage.request.get('/administration/roles')).status()).toBe(200);

        await actorPage.getByRole('link', { name: 'Edit ' + title }).click();
        await actorPage.getByLabel('Record optional review actions').check();
        await actorPage.getByRole('button', { name: 'Save role' }).click();
        await expect(actorPage).toHaveURL(/\/login$/);
        await expect(actorPage.getByRole('alert')).toContainText('Your account changed. Please sign in again.');

        await signIn(actorPage, email);
        await actorPage.goto('/administration/roles?role=' + code);
        await expect(actorPage.getByLabel('Record optional review actions')).toBeChecked();
    } finally {
        await actor.close();
    }
});
