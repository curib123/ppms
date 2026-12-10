const { randomUUID } = require('node:crypto');
const { test, expect } = require('./fixtures.cjs');
const { signIn, apiAs, password } = require('./helpers.cjs');

test('People and Master data load one table at a time and preserve the selected category', async ({ page, request }) => {
    const suffix = randomUUID().slice(0, 8);
    const supplierName = 'Tab test supplier ' + suffix;
    const controllerEmail = 'tabs_' + suffix + '@example.test';
    const administrator = await apiAs(request, 'admin@example.test');
    await administrator.post('/api/v1/administration/users', {
        username: 'tabs_' + suffix,
        email: controllerEmail,
        password,
        groups: ['document_controller'],
        department_ids: [],
        enabled: true,
    });

    await signIn(page, 'admin@example.test');
    await page.goto('/administration');
    const tabs = page.getByRole('navigation', { name: 'Administration sections' });
    await expect(tabs.getByRole('link', { name: 'People' })).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('#people-grid')).toBeVisible();
    await expect(page.locator('#master-data-grid')).toHaveCount(0);

    await tabs.getByRole('link', { name: 'Master data' }).click();
    await expect(tabs.getByRole('link', { name: 'Master data' })).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('#master-data-grid')).toBeVisible();
    await expect(page.locator('#people-grid')).toHaveCount(0);
    await page.getByLabel('Reference category').selectOption('suppliers');
    await page.getByRole('button', { name: 'Open', exact: true }).click();
    await page.getByRole('link', { name: 'Add master record', exact: true }).click();
    await expect(page.getByRole('dialog', { name: 'Add master record' })).toBeVisible();
    await page.getByLabel('Code', { exact: true }).fill('TAB-' + suffix);
    await page.getByLabel('Name', { exact: true }).fill(supplierName);
    await page.getByRole('button', { name: 'Add master data' }).click();
    await expect(page.locator('.alert[role="status"]')).toContainText('Master record created.');
    await expect(page).toHaveURL(/\?type=suppliers$/);
    await expect(page.getByLabel('Reference category')).toHaveValue('suppliers');

    await page.locator('#master-data-grid_wrapper input[type="search"]').fill(supplierName);
    await page.getByRole('row').filter({ hasText: supplierName }).getByRole('link', { name: 'Edit', exact: true }).click();
    await expect(page.getByLabel('Name', { exact: true })).toHaveValue(supplierName);
    await page.getByLabel('Name', { exact: true }).fill(supplierName + ' updated');
    await page.getByLabel('Reason for change').fill('Verify the supplier tab after saving.');
    await page.getByRole('button', { name: 'Save master data' }).click();
    await expect(page.locator('.alert[role="status"]')).toContainText('Master data updated.');
    await expect(page.locator('#master-data-grid_wrapper input[type="search"]')).toHaveValue(supplierName);
    await expect(page.getByLabel('Reference category')).toHaveValue('suppliers');
    await expect(page.locator('#people-grid')).toHaveCount(0);
    const editedSupplier = page.getByRole('row').filter({ hasText: supplierName }).getByRole('link', { name: 'Edit', exact: true });
    await expect(editedSupplier).toBeFocused();

    // Renaming a result out of the active search returns focus to that search.
    await editedSupplier.click();
    await page.getByLabel('Name', { exact: true }).fill('Renamed supplier ' + suffix);
    await page.getByLabel('Reason for change').fill('Verify focus when an edited record leaves the search.');
    await page.getByRole('button', { name: 'Save master data' }).click();
    await expect(page.locator('#master-data-grid tbody')).not.toContainText(supplierName);
    await expect(page.locator('#master-data-grid_wrapper input[type="search"]')).toBeFocused();
    await expect(page.locator('#master-data-grid_wrapper input[type="search"]')).toHaveValue(supplierName);

    await page.setViewportSize({ width: 390, height: 844 });
    await tabs.getByRole('link', { name: 'People' }).click();
    await expect(page.locator('#people-grid')).toBeVisible();
    await expect(page.locator('#master-data-grid')).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
    await page.getByRole('link', { name: 'Add person' }).click();
    const mobileEditor = page.getByRole('dialog', { name: 'Add person' });
    await expect(mobileEditor).toBeVisible();
    expect(await mobileEditor.evaluate(dialog => dialog.offsetWidth <= window.innerWidth && dialog.offsetHeight <= window.innerHeight)).toBe(true);
    await page.keyboard.press('Escape');
    await expect(mobileEditor).not.toBeVisible();

    await page.context().clearCookies();
    await signIn(page, controllerEmail);
    await page.goto('/administration');
    await expect(page.locator('#master-data-grid')).toBeVisible();
    await expect(page.locator('#people-grid')).toHaveCount(0);
    await expect(tabs).toHaveCount(0);
});

test('Synchronization shows either devices or conflicts and returns to the active section', async ({ page, request }) => {
    const id = randomUUID();
    const deviceName = 'Tab test device ' + id.slice(0, 8);
    const api = await apiAs(request, 'admin@example.test');
    await api.post('/api/v1/sync/devices', { id, name: deviceName });
    const [operation] = await api.post('/api/v1/sync/push', {
        device_id: id,
        operations: [{ operation_id: randomUUID(), type: 'unsupported', payload: {} }],
    });
    expect(operation.status).toBe('rejected');

    await signIn(page, 'admin@example.test');
    await page.goto('/synchronization');
    const tabs = page.getByRole('navigation', { name: 'Synchronization sections' });
    await expect(tabs.getByRole('link', { name: 'Devices' })).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('main table')).toHaveCount(1);
    await expect(page.getByRole('row').filter({ hasText: deviceName })).toBeVisible();
    await tabs.getByRole('link', { name: 'Conflicts' }).click();
    await expect(tabs.getByRole('link', { name: 'Conflicts' })).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('main table')).toHaveCount(1);
    const conflict = page.getByRole('row').filter({ hasText: 'Unsupported operation.' }).filter({ has: page.getByRole('button', { name: 'Resolve', exact: true }) }).first();
    await conflict.getByRole('button', { name: 'Resolve', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Resolve conflict' });
    await expect(dialog.getByText('Unsupported operation.', { exact: true })).toBeVisible();
    await dialog.getByLabel('Resolution notes').fill('Reviewed the operation.');
    await dialog.getByRole('button', { name: 'Mark resolved' }).click();
    await expect(page).toHaveURL(/synchronization\?tab=conflicts$/);
    await expect(page.getByText('Reviewed the operation.', { exact: true })).toBeVisible();
    await expect(page.locator('main table')).toHaveCount(1);
});
