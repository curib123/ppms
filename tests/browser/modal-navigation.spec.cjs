const { randomUUID } = require('node:crypto');
const { test, expect } = require('./fixtures.cjs');
const { signIn, apiAs, password } = require('./helpers.cjs');

test('the first dialog click works when the shared dialog script loads slowly', async ({ page }) => {
    await signIn(page, 'admin@example.test');
    let release;
    let requested;
    const scriptHeld = new Promise(resolve => { release = resolve; });
    const scriptRequested = new Promise(resolve => { requested = resolve; });
    await page.route('**/assets/dialogs.js', async route => {
        requested();
        await scriptHeld;
        await route.continue();
    }, { times: 1 });

    const opener = page.getByRole('button', { name: 'New record', exact: true });
    try {
        await page.goto('/production', { waitUntil: 'commit' });
        await scriptRequested;
        await expect(opener).not.toBeVisible();
    } finally {
        release();
    }
    await opener.click();
    await expect(page.getByRole('dialog', { name: 'New record', exact: true })).toBeVisible();
});

test('workspace search supports the keyboard shortcut and arrow-key navigation', async ({ page }) => {
    await signIn(page, 'admin@example.test');
    await page.setViewportSize({ width: 1440, height: 900 });
    const search = page.getByRole('searchbox', { name: 'Find a workspace' });
    await page.keyboard.press('ControlOrMeta+k');
    await expect(search).toBeFocused();
    await search.fill('production');
    await page.keyboard.press('ArrowDown');
    await expect(page.locator('#workspace-results').getByRole('link', { name: 'Production', exact: true })).toBeFocused();
    await page.keyboard.press('ArrowUp');
    expect(await page.locator('#workspace-results').evaluate(element => element.contains(document.activeElement))).toBe(true);
    await page.keyboard.press('Escape');
    await expect(search).toBeFocused();
    await expect(search).toHaveAttribute('aria-expanded', 'false');
    await search.fill('traceability');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('heading', { name: 'Traceability', exact: true })).toBeVisible();
    await expect(page).toHaveURL(/\/traceability$/);
});

test('mobile navigation traps focus and restores the menu button on Escape', async ({ page }) => {
    await signIn(page, 'admin@example.test');
    await page.setViewportSize({ width: 390, height: 844 });
    const menu = page.getByRole('button', { name: 'Toggle navigation' });
    const sidebar = page.getByRole('navigation', { name: 'Workspace', exact: true });
    await menu.click();
    await expect(menu).toHaveAttribute('aria-expanded', 'true');
    await expect(sidebar.getByRole('link', { name: 'Dashboard', exact: true })).toBeFocused();
    expect(await page.locator('#main').evaluate(element => element.inert)).toBe(true);
    await sidebar.getByRole('button', { name: 'Sign out' }).focus();
    await page.keyboard.press('Tab');
    await expect(menu).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(sidebar.getByRole('button', { name: 'Sign out' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
    await expect(menu).toBeFocused();
    expect(await page.locator('#main').evaluate(element => element.inert)).toBe(false);
});

test('account dialogs keep keyboard focus and entered data inside a mobile viewport', async ({ page }) => {
    await signIn(page, 'admin@example.test');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/administration');
    const opener = page.getByRole('link', { name: 'Add person', exact: true });
    await opener.click();
    const dialog = page.getByRole('dialog', { name: 'Add person', exact: true });
    await expect(dialog.getByRole('heading', { name: 'Add person' })).toBeFocused();
    await expect(opener).toHaveAttribute('aria-expanded', 'true');
    const dimensions = await dialog.evaluate(element => ({
        width: element.getBoundingClientRect().width,
        height: element.getBoundingClientRect().height,
        viewportWidth: innerWidth,
        viewportHeight: innerHeight,
        horizontalOverflow: element.scrollWidth - element.clientWidth,
    }));
    expect(dimensions.width).toBeLessThanOrEqual(dimensions.viewportWidth);
    expect(dimensions.height).toBeLessThanOrEqual(dimensions.viewportHeight);
    expect(dimensions.horizontalOverflow).toBeLessThanOrEqual(1);

    await page.keyboard.press('Shift+Tab');
    expect(await dialog.evaluate(element => element.contains(document.activeElement))).toBe(true);
    await page.keyboard.press('Tab');
    expect(await dialog.evaluate(element => element.contains(document.activeElement))).toBe(true);
    await dialog.getByLabel('Username', { exact: true }).fill('unsaved_person');
    // A backdrop click is not a request to discard an account being entered.
    await page.mouse.click(1, 1);
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Username', { exact: true })).toHaveValue('unsaved_person');
    await page.keyboard.press('Escape');
    await expect(dialog).not.toBeVisible();
    await expect(opener).toBeFocused();
    await expect(opener).toHaveAttribute('aria-expanded', 'false');
    await opener.click();
    await dialog.getByRole('button', { name: 'Close dialog' }).click();
    await expect(opener).toBeFocused();
});

test('an account save stays open while pending and sends only one request', async ({ page }) => {
    await signIn(page, 'admin@example.test');
    await page.goto('/administration');
    await page.getByRole('link', { name: 'Add person', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Add person', exact: true });
    const username = 'modal_' + randomUUID().slice(0, 8);
    await dialog.getByLabel('Username', { exact: true }).fill(username);
    await dialog.getByLabel('Email', { exact: true }).fill(username + '@example.test');
    await dialog.getByLabel('Initial password', { exact: true }).fill(password);
    await dialog.getByRole('checkbox', { name: 'Production personnel', exact: true }).uncheck();
    await dialog.getByRole('checkbox', { name: 'Auditor', exact: true }).check();

    let release;
    let writes = 0;
    const pending = new Promise(resolve => { release = resolve; });
    await page.route('**/administration/users', async route => {
        if (route.request().method() !== 'POST') return route.continue();
        writes++;
        await pending;
        await route.continue();
    });
    try {
        await dialog.getByRole('button', { name: 'Create account', exact: true }).click();
        await expect(dialog).toHaveAttribute('aria-busy', 'true');
        await expect(dialog.getByRole('status')).toHaveText('Saving…');
        await expect.poll(() => writes).toBe(1);
        await expect(dialog.getByRole('button', { name: 'Close dialog' })).toBeDisabled();
        await dialog.getByRole('button', { name: 'Close dialog' }).click({ force: true });
        await expect(dialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeVisible();
        await dialog.locator('form').evaluate(form => form.requestSubmit());
        expect(writes).toBe(1);
    } finally {
        release();
    }
    await expect(page.locator('.alert[role="status"]')).toContainText('Account created.');
    await expect(dialog).not.toBeVisible();
    expect(writes).toBe(1);
});

test('native dialog forms recover from canceled submission and retain the submitter value', async ({ page, request }) => {
    const api = await apiAs(request, 'admin@example.test');
    const device = randomUUID();
    const operation = randomUUID();
    await api.post('/api/v1/sync/devices', { id: device, name: 'Modal submission ' + device.slice(0, 8) });
    await api.post('/api/v1/sync/push', {
        device_id: device,
        operations: [{ operation_id: operation, type: 'unsupported', payload: {} }],
    });
    await signIn(page, 'admin@example.test');
    await page.goto('/synchronization?tab=conflicts');
    await page.getByRole('button', { name: 'Resolve', exact: true }).first().click();
    const dialog = page.getByRole('dialog', { name: 'Resolve conflict', exact: true });
    const notes = 'Modal native-submit verification ' + operation;
    await dialog.getByLabel('Resolution notes').fill(notes);
    const submit = dialog.getByRole('button', { name: 'Mark resolved', exact: true });
    await submit.evaluate(button => {
        button.name = 'resolution_action';
        button.value = 'acknowledge';
        // A later page listener can reject a submit after shared dialog handling.
        document.addEventListener('submit', event => event.preventDefault(), { once: true });
    });
    await submit.click();
    await expect(dialog).toBeVisible();
    await expect(dialog).not.toHaveAttribute('aria-busy', 'true');
    await expect(submit).toBeEnabled();

    const posted = page.waitForRequest(value => value.method() === 'POST' && /\/synchronization\/conflicts\/[^/]+\/resolve$/.test(new URL(value.url()).pathname));
    await submit.click();
    const payload = new URLSearchParams((await posted).postData());
    expect(payload.get('resolution_action')).toBe('acknowledge');
    expect(payload.get('resolution')).toBe(notes);
    await expect(page).toHaveURL(/\/synchronization\?tab=conflicts$/);
    await expect(page.getByText(notes, { exact: true })).toBeVisible();
});
