const {test, expect} = require('./fixtures.cjs');
const {openProductionChooser} = require('./helpers.cjs');
const {randomUUID} = require('node:crypto');

const password = process.env.PPMS_BROWSER_PASSWORD;

async function openWorksheet(page, name = 'Browser receipt') {
    if (!password) throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable test users.');
    await page.goto('/login');
    await page.locator('#email').fill('operator@example.test');
    await page.locator('#password').fill(password);
    await page.getByRole('button', {name:'Sign in', exact:true}).click();
    await page.goto('/production');
    await openProductionChooser(page);
    await page.getByRole('link', {name}).click();
    await page.waitForLoadState('domcontentloaded');
    await expect(page.locator('#record-form')).toBeVisible();
}

const offset = (viewport, axis) => viewport.evaluate((element, key) => element[key], axis);
const zoomPercentage = page => page.locator('#zoom-level').evaluate(element => Number.parseInt(element.textContent, 10));

async function enterFullscreen(page) {
    await page.locator('#fullscreen').click();
    await expect(page.locator('#document-wrapper')).toHaveClass(/\bdocument-fullscreen\b/);
    await expect(page.locator('#fullscreen')).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('#exit-fullscreen')).toBeVisible();
}

async function dragByMouse(page, viewport) {
    const box = await viewport.boundingBox();
    const start = box.x + Math.min(320, box.width * 0.7);
    await page.mouse.move(start, box.y + 8);
    await page.mouse.down();
    await page.mouse.move(start - 90, box.y + 8, {steps: 5});
    await page.mouse.up();
}

async function viewportSurface(viewport) {
    const box = await viewport.boundingBox();
    return {x:box.x + 16, y:box.y + 8};
}

async function touchGesture(page) {
    const client = await page.context().newCDPSession(page);
    return (type, points) => client.send('Input.dispatchTouchEvent', {
        type,
        touchPoints: points.map(([x, y], id) => ({x,y,id})),
    });
}

// A finger that lifts while still moving flings the scroller, and Chrome spends the next tap
// on stopping the fling: no click or focus follows. Rest the finger before lifting it.
async function liftAtRest(page, touch, point) {
    for (let sample = 0; sample < 2; sample++) {
        await page.waitForTimeout(100);
        await touch('touchMove', [point]);
    }
    await touch('touchEnd', []);
}

function worksheetBounds(viewport) {
    return viewport.evaluate(element => {
        const sheet = element.querySelector('.record-sheet');
        const table = sheet.querySelector('.production-table table, .sheet-page').getBoundingClientRect();
        const paper = sheet.getBoundingClientRect();
        const view = element.getBoundingClientRect();
        return {
            tableInsideSheet: table.left >= paper.left - 1 && table.right <= paper.right + 1,
            sheetInsideViewport: paper.left >= view.left - 1 && paper.right <= view.right + 1
                && view.right <= document.documentElement.clientWidth + 1,
            pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        };
    });
}

test('fullscreen viewport zoom and pan leave worksheet typing and draft saving intact', async ({page}) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({width:820,height:640});
    await openWorksheet(page);
    await expect(page.locator('#exit-fullscreen')).toBeHidden();
    await expect(page.locator('#zoom-fit')).toBeHidden();
    expect(await page.evaluate(() => !document.body.dispatchEvent(new KeyboardEvent('keydown', {
        key: ' ', code: 'Space', bubbles: true, cancelable: true,
    })))).toBe(false);
    await page.locator('#add-row').click();
    await enterFullscreen(page);
    const viewport = page.locator('#document-scroll');
    const zoomLevel = page.locator('#zoom-level');
    await expect(viewport).toBeFocused();
    await expect(zoomLevel).toHaveText('100%');
    await expect(page.locator('.document-fullscreen-title')).toBeVisible();
    await expect(page.locator('.document-fullscreen-title')).toContainText('Browser receipt');

    await page.locator('#zoom-in').click();
    await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(100);
    await page.locator('#zoom-out').click();
    await expect(zoomLevel).toHaveText('100%');
    const surface = await viewportSurface(viewport);
    await page.mouse.move(surface.x, surface.y);
    await page.mouse.wheel(0, -120);
    await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(100);
    await page.locator('#zoom-fit').click();
    await expect(zoomLevel).toHaveText('100%');
    await page.mouse.dblclick(surface.x, surface.y);
    await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(100);
    await page.mouse.dblclick(surface.x, surface.y);
    await expect(zoomLevel).toHaveText('100%');
    await page.locator('#zoom-in').click();
    await page.locator('#zoom-fit-label').click();
    await expect(zoomLevel).toHaveText('100%');

    await viewport.press('+');
    await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(100);
    await viewport.press('1');
    await expect(zoomLevel).toHaveText('100%');
    await viewport.press('+');
    await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(100);
    await viewport.press('0');
    await expect(zoomLevel).toHaveText('100%');
    for (let index = 0; index < 8; index++) await page.locator('#zoom-in').click();
    expect(await viewport.evaluate(element => element.scrollWidth - element.clientWidth)).toBeGreaterThan(100);
    await viewport.evaluate(element => element.scrollTo(0, 0));
    await viewport.press('ArrowRight');
    await expect.poll(() => offset(viewport, 'scrollLeft')).toBeGreaterThan(0);
    await viewport.press('ArrowDown');
    await expect.poll(() => offset(viewport, 'scrollTop')).toBeGreaterThan(0);
    await viewport.evaluate(element => element.scrollTo(0, 0));
    await viewport.press('PageDown');
    await expect.poll(() => offset(viewport, 'scrollTop')).toBeGreaterThan(0);
    await viewport.press('PageUp');
    await expect.poll(() => offset(viewport, 'scrollTop')).toBe(0);

    await dragByMouse(page, viewport);
    await expect.poll(() => offset(viewport, 'scrollLeft')).toBeGreaterThan(0);
    const pan = page.locator('#pan-document');
    await expect(pan).toHaveAttribute('aria-pressed', 'true');
    await pan.click();
    await expect(pan).toHaveAttribute('aria-pressed', 'false');

    await viewport.evaluate(element => element.scrollTo(0, 0));
    await viewport.focus();
    await page.keyboard.down('Space');
    try {
        await dragByMouse(page, viewport);
    } finally {
        await page.keyboard.up('Space');
    }
    await expect.poll(() => offset(viewport, 'scrollLeft')).toBeGreaterThan(0);
    await viewport.evaluate(element => element.scrollTo(0, 0));
    await pan.click();
    await expect(pan).toHaveAttribute('aria-pressed', 'true');
    await dragByMouse(page, viewport);
    await expect.poll(() => offset(viewport, 'scrollLeft')).toBeGreaterThan(0);

    const remarks = page.locator('[name="header[remarks]"]');
    await remarks.click();
    await expect(remarks).toBeFocused();
    await page.keyboard.type('Shift');
    await page.keyboard.press('Space');
    await page.keyboard.type('notes');
    await expect(remarks).toHaveValue('Shift notes');
    await page.keyboard.press('ArrowLeft');
    expect(await remarks.evaluate(input => input.selectionStart)).toBe('Shift note'.length);
    const zoomBeforeWheel = await zoomPercentage(page);
    await remarks.dblclick();
    await expect(zoomLevel).toHaveText(zoomBeforeWheel + '%');
    await expect(remarks).toBeFocused();
    const wheelSurface = await viewportSurface(viewport);
    await page.mouse.move(wheelSurface.x, wheelSurface.y);
    await page.keyboard.down('Control');
    try {
        await page.mouse.wheel(0, 120);
    } finally {
        await page.keyboard.up('Control');
    }
    await expect.poll(() => zoomPercentage(page)).toBeLessThan(zoomBeforeWheel);
    await expect(remarks).toBeFocused();

    const quantity = index => page.locator(`[name="rows[${index}][qty]"]`);
    const outputCode = index => page.locator(`[name="rows[${index}][code]"]`);
    await quantity(0).fill('3');
    await quantity(0).press('Tab');
    const firstCode = outputCode(0);
    await expect(firstCode).toBeFocused();
    await firstCode.hover();
    const beforeCellZoom = await zoomPercentage(page);
    await page.mouse.wheel(0, -90);
    await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(beforeCellZoom);
    const enlargedCellZoom = await zoomPercentage(page);
    await firstCode.hover();
    // Browsers express a trackpad pinch as a Control-modified wheel event.
    await page.keyboard.down('Control');
    try {
        await page.mouse.wheel(0, 90);
    } finally {
        await page.keyboard.up('Control');
    }
    await expect.poll(() => zoomPercentage(page)).toBeLessThan(enlargedCellZoom);
    await expect(firstCode).toBeFocused();
    const code = 'FULL-' + randomUUID();
    await page.keyboard.type(code);
    await outputCode(0).press('Enter');
    await expect(outputCode(1)).toBeFocused();
    await page.keyboard.type(code + '-B');
    await outputCode(1).press('Shift+Enter');
    await expect(outputCode(0)).toBeFocused();
    await quantity(1).fill('4');

    await page.locator('#exit-fullscreen').click();
    await expect(page.locator('#fullscreen')).toBeFocused();
    await expect(page.locator('#fullscreen')).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator('#exit-fullscreen')).toBeHidden();
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await page.reload();
    await expect(remarks).toHaveValue('Shift notes');
    await expect(outputCode(0)).toHaveValue(code);
    await expect(outputCode(1)).toHaveValue(code + '-B');
    expect(errors).toEqual([]);
});

test('fullscreen fits a wide production table inside its worksheet', async ({page}) => {
    await page.setViewportSize({width:1280,height:880});
    await openWorksheet(page, /TEST-BROWSER-5/);
    const headerCells = page.locator('.production-table thead th');
    await expect(headerCells.first()).toHaveCSS('position', 'sticky');
    await enterFullscreen(page);
    await expect.poll(() => headerCells.evaluateAll(cells => [...new Set(cells.map(cell => getComputedStyle(cell).position))]))
        .toEqual(['static']);
    const viewport = page.locator('#document-scroll');
    await expect.poll(() => worksheetBounds(viewport)).toMatchObject({
        tableInsideSheet:true,
        sheetInsideViewport:true,
    });
});

test('wheel zoom eases around the cursor without returning to the focused cell', async ({page}) => {
    await page.emulateMedia({reducedMotion:'no-preference'});
    await page.setViewportSize({width:820,height:640});
    await openWorksheet(page, /PPM-020/);
    await enterFullscreen(page);
    const viewport = page.locator('#document-scroll');
    await viewport.press('1');
    await expect(page.locator('#zoom-level')).toHaveText('100%');
    const batch = page.locator('[data-field="batch_no"]').first();
    await batch.focus();

    const gesture = await viewport.evaluate(async element => {
        const paper = element.querySelector('.record-sheet');
        const field = document.activeElement;
        const nextFrame = () => new Promise(resolve => requestAnimationFrame(resolve));
        await nextFrame();
        await nextFrame();
        element.scrollLeft = 520;
        const view = element.getBoundingClientRect();
        const x = Math.round(view.left + view.width / 2);
        const y = Math.round(view.top + view.height / 2);
        const before = paper.getBoundingClientRect();
        const anchor = (x - before.left) / before.width;
        const wasOffscreen = field.getBoundingClientRect().right < view.left;
        element.dispatchEvent(new WheelEvent('wheel', {deltaY:-120, clientX:x, clientY:y, cancelable:true}));

        const frames = [];
        for (let frame = 0; frame < 16; frame++) {
            await nextFrame();
            const {width, left} = paper.getBoundingClientRect();
            frames.push({width, anchorError:Math.abs(left + width * anchor - x)});
        }
        return {
            widthBefore:before.width,
            wasOffscreen,
            frames,
            stayedOffscreen:field.getBoundingClientRect().right < view.left,
        };
    });

    expect(gesture.wasOffscreen).toBe(true);
    expect(gesture.stayedOffscreen).toBe(true);
    await expect(batch).toBeFocused();
    const widthAfter = gesture.frames.at(-1).width;
    expect(widthAfter).toBeGreaterThan(gesture.widthBefore * 1.05);
    expect(gesture.frames.some(({width}) => width > gesture.widthBefore + 1 && width < widthAfter - 1)).toBe(true);
    expect(Math.max(...gesture.frames.map(({anchorError}) => anchorError))).toBeLessThan(12);
});

test.describe('touch worksheet', () => {
    test.use({viewport:{width:390,height:844}, hasTouch:true, isMobile:true});

    test('tablet can move a fitted worksheet sideways and recenter it after pinch zoom', async ({page,browserName}) => {
        test.skip(browserName !== 'chromium', 'Uses Chromium touch gesture emulation.');
        await page.setViewportSize({width:820,height:1024});
        await openWorksheet(page, /PPM-020/);
        await enterFullscreen(page);
        const viewport = page.locator('#document-scroll');
        const paper = viewport.locator('.record-sheet');
        const fitted = {tableInsideSheet:true, sheetInsideViewport:true, pageOverflow:0};
        await expect.poll(() => worksheetBounds(viewport)).toEqual(fitted);
        const fit = await zoomPercentage(page);
        const original = await paper.boundingBox();
        const box = await viewport.boundingBox();
        const x = box.x + box.width / 2;
        const heading = await paper.locator('.record-sheet-heading, .sheet-letterhead').first().boundingBox();
        const y = heading.y + heading.height / 2;
        const touch = await touchGesture(page);
        const left = async () => (await paper.boundingBox()).x;

        await touch('touchStart', [[x, y]]);
        await touch('touchMove', [[x - 48, y]]);
        await touch('touchMove', [[x - 112, y]]);
        await expect.poll(left).toBeLessThan(original.x - 20);
        await touch('touchMove', [[x, y]]);
        await touch('touchMove', [[x + 112, y]]);
        await expect.poll(left).toBeGreaterThan(original.x + 20);
        await liftAtRest(page, touch, [x + 112, y]);
        await expect.poll(() => zoomPercentage(page)).toBe(fit);
        await expect.poll(() => worksheetBounds(viewport)).toMatchObject({tableInsideSheet:true, pageOverflow:0});

        await page.locator('#zoom-fit').tap();
        await expect.poll(left).toBeCloseTo(original.x, 0);
        const row = await paper.locator('.sheet-table tr[data-sheet-lines]').first().boundingBox();
        const rowY = row.y + row.height / 2;
        const points = radius => [[x - radius, rowY], [x + radius, rowY]];
        await touch('touchStart', points(44));
        await touch('touchMove', points(88));
        await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(fit);
        await touch('touchMove', points(30));
        await touch('touchEnd', []);
        await expect.poll(() => zoomPercentage(page)).toBeLessThan(fit);
        await page.locator('#zoom-fit').tap();
        await expect.poll(left).toBeCloseTo(original.x, 0);
        await expect.poll(() => worksheetBounds(viewport)).toEqual(fitted);
    });

    test('wide main table fits on a phone and stays on the sheet during pinch and pan', async ({page,browserName}) => {
        test.skip(browserName !== 'chromium', 'Uses Chromium touch gesture emulation.');
        await openWorksheet(page, /PPM-020/);
        await enterFullscreen(page);
        const viewport = page.locator('#document-scroll');
        const fitted = {tableInsideSheet:true, sheetInsideViewport:true, pageOverflow:0};
        await expect.poll(() => worksheetBounds(viewport)).toEqual(fitted);
        const originalFit = await zoomPercentage(page);
        await page.setViewportSize({width:320,height:720});
        await expect.poll(() => zoomPercentage(page)).toBeLessThan(originalFit);
        await expect.poll(() => worksheetBounds(viewport)).toEqual(fitted);

        const touch = await touchGesture(page);
        const box = await viewport.boundingBox();
        const row = await viewport.locator('.sheet-table tr[data-sheet-lines]').first().boundingBox();
        const x = box.x + box.width / 2;
        const rowY = row.y + row.height / 2;
        const points = (radius, y) => [[x - radius, y], [x + radius, y]];
        const fit = await zoomPercentage(page);
        await touch('touchStart', points(30, rowY));
        await touch('touchMove', points(65, rowY));
        await touch('touchEnd', []);
        await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(fit);

        await viewport.evaluate(element => element.scrollTo(0, 0));
        const y = box.y + 6;
        await touch('touchStart', [[x + 90, y]]);
        await touch('touchMove', [[x + 45, y]]);
        await touch('touchMove', [[x - 35, y]]);
        await expect.poll(() => offset(viewport, 'scrollLeft')).toBeGreaterThan(0);
        await expect.poll(() => worksheetBounds(viewport)).toMatchObject({tableInsideSheet:true, pageOverflow:0});

        // Add the second finger after native panning has already started.
        await touch('touchStart', [[x - 35, y], [x + 65, y]]);
        await touch('touchMove', [[x - 5, y], [x + 35, y]]);
        await touch('touchEnd', []);
        await expect.poll(() => zoomPercentage(page)).toBeLessThan(fit);
        await page.locator('#zoom-fit').tap();
        await expect.poll(() => worksheetBounds(viewport)).toEqual(fitted);
    });

    test('touch fullscreen stays expanded and accepts pinch zoom while a field is open', async ({page,browserName}) => {
        test.skip(browserName !== 'chromium', 'Uses Chromium touch gesture emulation.');
        await page.addInitScript(() => {
            window.nativeFullscreenRequests = 0;
            const nativeFullscreen = Element.prototype.requestFullscreen;
            Object.defineProperty(Element.prototype, 'requestFullscreen', {
                configurable: true,
                value: function (...args) {
                    window.nativeFullscreenRequests++;
                    return nativeFullscreen.apply(this, args);
                },
            });
        });
        await openWorksheet(page);
        await enterFullscreen(page);
        await expect(page.locator('#document-wrapper')).toHaveClass(/\bdocument-expanded\b/);
        expect(await page.evaluate(() => window.nativeFullscreenRequests)).toBe(0);
        const viewport = page.locator('#document-scroll');
        const touch = await touchGesture(page);
        const box = await viewport.boundingBox();
        const middle = box.x + box.width / 2;
        const top = box.y + 8;
        const zoomBeforePinch = await zoomPercentage(page);
        await touch('touchStart', [[middle - 30, top], [middle + 30, top]]);
        await touch('touchMove', [[middle - 60, top], [middle + 60, top]]);
        await touch('touchMove', [[middle - 85, top], [middle + 85, top]]);
        await touch('touchEnd', []);
        await expect.poll(() => zoomPercentage(page)).toBeGreaterThan(zoomBeforePinch);
        await viewport.evaluate(element => element.scrollTo(0, 0));
        await touch('touchStart', [[middle + 90, top]]);
        await touch('touchMove', [[middle + 45, top]]);
        await touch('touchMove', [[middle - 35, top]]);
        await liftAtRest(page, touch, [middle - 35, top]);
        await expect.poll(() => offset(viewport, 'scrollLeft')).toBeGreaterThan(0);

        const remarks = page.locator('[name="header[remarks]"]');
        await remarks.tap();
        await expect(remarks).toBeFocused();
        const reducedHeight = 410;
        await page.evaluate(height => {
            Object.defineProperty(window.visualViewport, 'height', {configurable:true, value:height});
            Object.defineProperty(window.visualViewport, 'offsetTop', {configurable:true, value:36});
            window.visualViewport.dispatchEvent(new Event('resize'));
        }, reducedHeight);
        await expect.poll(() => page.locator('#document-wrapper').evaluate(element => element.getBoundingClientRect().height))
            .toBeCloseTo(reducedHeight, 0);
        await expect(page.locator('#document-wrapper')).toHaveClass(/\bdocument-expanded\b/);
        await expect(page.locator('#fullscreen')).toHaveAttribute('aria-expanded', 'true');
        await expect(remarks).toBeFocused();
        expect(await page.locator('#exit-fullscreen').evaluate(button => {
            const {top, bottom} = button.getBoundingClientRect();
            const viewport = button.closest('#document-wrapper').getBoundingClientRect();
            return top >= viewport.top && bottom <= viewport.bottom;
        })).toBe(true);
        await page.keyboard.type('Touch entry');
        await expect(remarks).toHaveValue('Touch entry');
        const beforeZoom = await zoomPercentage(page);
        await page.locator('#zoom-out').tap();
        await expect.poll(() => zoomPercentage(page)).toBeLessThan(beforeZoom);
        await expect(remarks).toBeFocused();
        await page.locator('#zoom-in').tap();
        await expect(page.locator('#zoom-level')).toHaveText(beforeZoom + '%');
        await expect(remarks).toBeFocused();
        await page.keyboard.type(' continued');
        const editedRemarks = 'Touch entry continued';
        await expect(remarks).toHaveValue(editedRemarks);
        const keyboardGesture = await remarks.evaluate(async field => {
            // Let the viewport finish positioning the editor after the zoom button tap.
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            const fieldRect = field.getBoundingClientRect();
            const viewportRect = field.closest('#document-scroll').getBoundingClientRect();
            const left = Math.max(fieldRect.left, viewportRect.left);
            const right = Math.min(fieldRect.right, viewportRect.right);
            return {
                middle: (left + right) / 2,
                y: (Math.max(fieldRect.top, viewportRect.top) + Math.min(fieldRect.bottom, viewportRect.bottom)) / 2,
                radius: Math.min(60, (right - left) / 4),
            };
        });
        const {middle: keyboardMiddle, y: keyboardY, radius} = keyboardGesture;
        expect(radius).toBeGreaterThan(30);
        const points = scale => [[keyboardMiddle - radius * scale, keyboardY], [keyboardMiddle + radius * scale, keyboardY]];
        await touch('touchStart', points(1));
        await touch('touchMove', points(.75));
        await touch('touchMove', points(.45));
        await touch('touchEnd', []);
        await expect.poll(() => zoomPercentage(page)).toBeLessThan(beforeZoom);
        await expect(remarks).toBeFocused();
        await expect(remarks).toHaveValue(editedRemarks);
        await expect.poll(() => remarks.evaluate(field => {
            const rectangle = field.getBoundingClientRect();
            const viewport = field.closest('#document-scroll').getBoundingClientRect();
            return rectangle.top >= viewport.top && rectangle.bottom <= viewport.bottom;
        })).toBe(true);
        await viewport.press('Escape');
        await expect(page.locator('#fullscreen')).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator('#fullscreen')).toBeFocused();
        await expect(page.locator('#document')).toHaveCSS('transform', 'none');
        await expect(page.locator('#zoom-level')).toHaveText('100%');
        await expect(page.locator('#draft-status')).toContainText('Draft saved');
        await page.reload();
        await expect(remarks).toHaveValue(editedRemarks);
    });
});
