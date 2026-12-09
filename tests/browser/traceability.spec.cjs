const { randomUUID } = require('node:crypto');
const { test, expect } = require('./fixtures.cjs');
const { apiAs, findLot, formVersion, signIn, submitRecord } = require('./helpers.cjs');

test('trace pages keep already loaded lots and can restart after production changes', async ({ page, request }) => {
    const api = await apiAs(request, 'operator@example.test');
    const suffix = randomUUID().slice(0,8);
    const rawCode = 'TRACE-SOURCE-' + suffix;
    const outputCode = 'TRACE-OUTPUT-' + suffix;
    const receipt = await formVersion(api, 'browser_receipt');
    const transformation = await formVersion(api, 'browser_transform');
    await submitRecord(api, receipt, [{ code: rawCode, qty: '5' }]);
    const raw = await findLot(api, rawCode);
    await submitRecord(api, transformation, [{ source: raw.id, code: outputCode, qty: '2' }]);

    await signIn(page, 'operator@example.test');
    // Use the real traversal with one lot per page so a small fixture needs a continuation.
    await page.route('**/traceability/page/**', route => {
        const requestUrl = new URL(route.request().url());
        requestUrl.searchParams.set('limit', '1');
        return route.continue({ url: requestUrl.toString() });
    });
    await page.goto('/traceability?root=' + raw.id + '&direction=forward');
    const loadMore = page.getByRole('button', { name: 'Load more lots' });
    await expect(loadMore).toBeVisible();
    await expect(page.locator('#trace-list')).toContainText(rawCode);
    await expect(page.locator('#trace-list')).not.toContainText(outputCode);

    await submitRecord(api, receipt, [{ code: 'TRACE-NEW-' + suffix, qty: '1' }]);
    await loadMore.click();
    await expect(page.locator('#trace-status')).toContainText('graph changed');
    await expect(page.locator('#trace-list')).toContainText(rawCode);
    await page.getByRole('button', { name: 'Restart trace' }).click();
    await loadMore.click();
    await expect(page.getByRole('heading', { name: 'Direct outputs' })).toBeVisible();
    await expect(page.locator('#trace-list')).toContainText(outputCode);
    await expect(page.locator('#trace-list')).toContainText(rawCode);
    await expect(page.locator('#trace-count')).toHaveText('2 lots · 1 connection');
});
