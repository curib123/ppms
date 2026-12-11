const { randomUUID } = require('node:crypto');
const { test, expect } = require('./fixtures.cjs');
const { apiAs, password, signIn, submitRecord } = require('./helpers.cjs');

test('the workflow wizard assigns ordered reviews to submitted records', async ({ page, request, browser, baseURL }) => {
    const admin = await apiAs(request, 'admin@example.test');
    const suffix = randomUUID().slice(0, 8);
    const username = 'reviewer_' + suffix;
    const email = username + '@example.test';
    const staff = await admin.post('/api/v1/administration/users', {
        username, email, password, groups: ['qa'], department_ids: [], enabled: true,
    });
    const reviewer = await apiAs(request, email);
    const department = (await admin.get('/api/v1/templates')).find(form => form.template_key === 'browser_receipt').department_id;
    const formKey = 'workflow_' + suffix;
    const formTitle = 'Workflow form ' + suffix;
    const document = 'TEST-REVIEW-' + suffix;

    await signIn(page, 'admin@example.test');
    await page.goto('/configuration?create=1');
    const csrf = page.locator('input[name="csrf_test_name"]').first();
    const publishForm = async () => {
        const published = await page.request.post('/configuration/template', { form: {
            csrf_test_name: await csrf.inputValue(),
            template_key: formKey,
            title: formTitle,
            document_number: document,
            department_id: department,
            schema_json: JSON.stringify({ columns: [{ key: 'qty', label: 'Quantity', type: 'decimal', required: true }] }),
        } });
        expect(published.ok()).toBe(true);
        const template = (await admin.get('/api/v1/templates')).find(form => form.template_key === formKey);
        expect(template).toBeDefined();
        return Number(template.id);
    };
    const formId = await publishForm();
    const record = await submitRecord(admin, formId, [{ qty: '2' }]);
    const recordPath = '/production/record/' + record.id;
    const recordApi = '/api/v1/records/' + record.id;
    const reviewApi = '/api/v1/reviews/' + record.id;

    await page.goto('/reviews');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.getByRole('link', { name: 'Workflow builder' }).click();
    await expect(page.getByRole('button', { name: 'Choose form' })).toHaveAttribute('aria-current', 'step');
    const picker = page.locator('[data-review-form-picker]');
    await picker.locator('.ts-control').click();
    await picker.locator('.ts-dropdown input.dropdown-input').fill(formTitle);
    await picker.locator(`.ts-dropdown .option[data-value="${formId}"]`).click();
    await page.getByRole('button', { name: 'Continue to reviewers' }).click();
    await page.getByRole('button', { name: 'Add review step' }).click();
    await page.getByRole('button', { name: 'Add review step' }).click();
    const rows = page.locator('[data-workflow-row]');
    await expect(rows).toHaveCount(2);
    await rows.nth(0).getByLabel('Action').selectOption('approved');
    await rows.nth(0).getByLabel('Assigned reviewer').selectOption(String((await admin.me()).id));
    await rows.nth(1).getByLabel('Action').selectOption('reviewed');
    await rows.nth(1).getByLabel('Assigned reviewer').selectOption(String(staff.id));
    await rows.nth(1).getByRole('button', { name: 'Move up' }).click();
    await page.getByRole('button', { name: 'Continue to confirmation' }).click();
    await expect(page.getByRole('button', { name: 'Confirm workflow' })).toHaveAttribute('aria-current', 'step');
    await expect(page.locator('[data-workflow-summary] li').first()).toHaveText('Review · ' + username);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
    await page.getByRole('button', { name: 'Save workflow' }).click();
    await expect(page.locator('.alert-success[role="status"]')).toContainText('Document review workflow saved.');

    const state = (await admin.get(recordApi)).review_workflow;
    expect(state).toMatchObject({ position: 1, can_act: false, status: 'pending' });
    const first = { version: record.version, workflow_id: state.id, workflow_step: 1, action: 'reviewed', position: 'QA', remarks: 'First review.' };
    expect((await admin.raw.post(reviewApi, first)).status()).toBe(403);
    expect((await reviewer.raw.post(reviewApi, { ...first, workflow_step: 2 })).status()).toBe(409);
    expect((await reviewer.raw.get('/api/v1/reviews/pending')).ok()).toBe(true);
    const reviewerContext = await browser.newContext({ baseURL });
    try {
        const reviewerPage = await reviewerContext.newPage();
        await signIn(reviewerPage, email);
        await reviewerPage.goto('/reviews');
        await reviewerPage.getByLabel('Show reviews', { exact: true }).selectOption('mine');
        await expect(reviewerPage.getByRole('row', { name: new RegExp(document) })).toContainText(username);
        await reviewerPage.getByRole('row', { name: new RegExp(document) }).getByRole('link', { name: 'Open record' }).click();
        const reviewButton = reviewerPage.getByRole('button', { name: 'Review assigned step' });
        await expect(reviewButton).toHaveAttribute('aria-haspopup', 'dialog');
        await reviewButton.click();
        const dialog = reviewerPage.getByRole('dialog', { name: 'Review assigned step' });
        await dialog.getByLabel('Position').fill('Quality officer');
        await dialog.getByLabel('Remarks').fill(first.remarks);
        await dialog.getByRole('button', { name: 'Save review' }).click();
        await expect(reviewerPage.locator('.alert-success[role="status"]')).toContainText('Document review recorded.');
        await expect(reviewerPage.getByRole('button', { name: 'Review assigned step' })).toHaveCount(0);
    } finally {
        await reviewerContext.close();
    }

    // An edit applies to untouched records while the started review keeps its original second step.
    await rows.nth(1).getByRole('button', { name: 'Remove' }).click();
    await page.getByRole('button', { name: 'Continue to confirmation' }).click();
    await page.getByRole('button', { name: 'Save workflow' }).click();
    await expect(page.locator('.alert-success[role="status"]')).toContainText('Document review workflow saved.');
    expect((await admin.get(recordApi)).review_workflow).toMatchObject({ id: state.id, position: 2, can_act: true });

    await page.goto(recordPath);
    const reviewButton = page.getByRole('button', { name: 'Review assigned step' });
    await expect(reviewButton).toHaveAttribute('aria-haspopup', 'dialog');
    await reviewButton.click();
    const last = page.getByRole('dialog', { name: 'Review assigned step' });
    await expect(last.getByLabel('Action')).toHaveValue('approved');
    await last.getByLabel('Position').fill('Administrator');
    await last.getByLabel('Remarks').fill('Final review.');
    await last.getByRole('button', { name: 'Save review' }).click();
    await expect(page.getByRole('list', { name: 'Review steps' }).getByText('Completed')).toHaveCount(2);
    expect((await admin.get(recordApi)).review_workflow.status).toBe('completed');

    await page.goto('/configuration?create=1');
    const newerForm = await publishForm();
    expect(newerForm).not.toBe(formId);
    const newerRecord = await submitRecord(admin, newerForm, [{ qty: '4' }]);
    const inherited = (await reviewer.get('/api/v1/records/' + newerRecord.id)).review_workflow;
    expect(inherited.steps).toHaveLength(1);
    expect(inherited).toMatchObject({ position: 1, can_act: true });
    await page.goto('/production/record/' + newerRecord.id);
    const reassign = page.getByRole('button', { name: 'Reassign current step' });
    await expect(reassign).toHaveAttribute('aria-haspopup', 'dialog');
    await reassign.click();
    const reassignment = page.getByRole('dialog', { name: 'Reassign current review step' });
    await reassignment.getByLabel('Replacement reviewer').selectOption(String((await admin.me()).id));
    await reassignment.getByLabel('Reason for reassignment').fill('Original reviewer is unavailable.');
    await reassignment.getByRole('button', { name: 'Reassign step' }).click();
    await expect(page.locator('.alert-success[role="status"]')).toContainText('Review step reassigned.');

    const correction = {
        ...first,
        version: newerRecord.version,
        workflow_id: inherited.id,
        action: 'correction_requested',
        remarks: 'Confirm the quantity.',
    };
    expect((await reviewer.raw.post('/api/v1/reviews/' + newerRecord.id, correction)).status()).toBe(403);
    await admin.post('/api/v1/reviews/' + newerRecord.id, correction);
    const returned = await reviewer.get('/api/v1/records/' + newerRecord.id);
    expect(returned.status).toBe('submitted');
    expect(returned.review_workflow).toMatchObject({ status: 'correction_requested', can_act: false });
});
