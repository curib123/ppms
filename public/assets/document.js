'use strict';
// Document editing stays separate from management grids. The server owns calculations.
function initializeDocument(offline = null){
    const wrapper=document.getElementById('document-wrapper');if(!wrapper)return;
    const form=document.getElementById('record-form'),scroll=document.getElementById('document-scroll');
    const stage=document.getElementById('document-stage');
    const canvas=document.getElementById('document'),status=document.getElementById('draft-status');
    const schema=JSON.parse(document.getElementById('document-schema').textContent);
    const tables=[...(schema.columns?.length?[{key:'main',columns:schema.columns,max_rows:500}]:[]),...(schema.tables||[])];
    const fields=new Map([...schema.header,...tables.flatMap(t=>t.columns)].map(f=>[f.key,f]));
    const valueOf=input=>input.tomselect?input.tomselect.getValue():input.value;
    const enhance = root => window.PPMS?.enhanceSelects(root, offline?.lookup);
    // A sheet draws each table line across printed cells instead of one table row.
    const sheet = canvas.hasAttribute('data-sheet');
    const sheetGrid = new Map(tables.map(table => [table.key, []]));
    for (const cell of canvas.querySelectorAll('[data-table][data-line]')) {
        (sheetGrid.get(cell.dataset.table)[cell.dataset.line - 1] ??= []).push(cell);
    }
    const lineControls = cells => cells.flatMap(cell => Array.from(cell.querySelectorAll('[data-field]')));
    const printedDate = value => value.replace(/^\d{2}(\d{2})-(\d{2})-(\d{2})$/, '$3 / $2 / $1');
    // Empty date and time cells are marked so that a sheet can leave them visibly blank.
    const markBlank = input => {
        if (sheet && input.matches('input[type="date"], input[type="time"]')) input.classList.toggle('sheet-blank', !input.value);
    };
    canvas.querySelectorAll('input').forEach(markBlank);
    for (const type of ['input', 'change', 'focusout']) canvas.addEventListener(type, event => markBlank(event.target));
    const uuid=()=>crypto.randomUUID?crypto.randomUUID():([1e7]+-1e3+-4e3+-8e3+-1e11).replace(/[018]/g,c=>(c^crypto.getRandomValues(new Uint8Array(1))[0]&15>>c/4).toString(16));
    const openFullscreen = document.getElementById('fullscreen');
    const exitFullscreen = document.getElementById('exit-fullscreen');
    const panButton = document.getElementById('pan-document');
    const zoomLevel = document.getElementById('zoom-level');
    const worksheetLabel = wrapper.getAttribute('aria-label');
    const editorSelector = 'input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="combobox"]';
    const interactiveSelector = editorSelector + ', button, label, a, summary, .ts-wrapper, [role="option"]';
    const isInteractive = target => target instanceof Element && Boolean(target.closest(interactiveSelector));
    const isFullscreen = () => wrapper.classList.contains('document-fullscreen');
    const isExpanded = () => wrapper.classList.contains('document-expanded');
    const touchDevice = navigator.maxTouchPoints > 0 || window.matchMedia('(pointer: coarse)').matches;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let zoom = 1, fitZoom = 1, pan = null, pinch = null, spaceHeld = false, opening = false, viewportFrame = null;
    let zoomFrame = null, zoomRequest = null, panFrame = null;
    let fittedViewportWidth = 0;
    let touchLayout = null;
    let normalView = null;
    let inactiveBackground = [];
    const isFitted = () => Math.abs(zoom / fitZoom - 1) < .015;

    function clampZoom(value) {
        const minimum = isFullscreen() ? Math.min(.25, fitZoom / 2) : .5;
        return Math.max(minimum, Math.min(2, value));
    }

    function updateZoomLabel() {
        if (!zoomLevel) return;
        const percent = zoom * 100;
        const label = (percent < 1 ? percent.toFixed(1) : Math.round(percent)) + '%';
        if (zoomLevel.textContent !== label) zoomLevel.textContent = label;
    }

    function availableWidth() {
        const padding = getComputedStyle(scroll);
        return scroll.clientWidth - parseFloat(padding.paddingLeft) - parseFloat(padding.paddingRight);
    }

    function measureTouchLayout(available) {
        return {
            available,
            width:canvas.offsetWidth,
            height:canvas.offsetHeight,
            gutter:Math.round(Math.min(240, available * .27)),
        };
    }

    function sizeTouchStage() {
        const {available, width, height, gutter} = touchLayout;
        const sheetWidth = width * zoom;
        const stageWidth = Math.max(available, sheetWidth);
        touchLayout.left = gutter + (stageWidth - sheetWidth) / 2;
        // The stage supplies native scroll space and the scale leaves the editable table at its layout size.
        stage.style.width = Math.ceil(stageWidth + gutter * 2) + 'px';
        stage.style.height = Math.ceil(height * zoom + gutter) + 'px';
        canvas.style.transform = `translate3d(${touchLayout.left}px, 0, 0) scale(${zoom})`;
    }

    function resizeTouchStage() {
        if (!touchLayout) return;
        const available = availableWidth();
        if (available <= 0) return;
        if (available !== touchLayout.available) {
            canvas.style.setProperty('--fullscreen-sheet-min-width', Math.max(640, Math.min(1600, available)) + 'px');
        }
        const next = measureTouchLayout(available);
        if (available === touchLayout.available && next.width === touchLayout.width && next.height === touchLayout.height) return;
        const previousLeft = touchLayout.left;
        touchLayout = next;
        fitZoom = Math.min(1, available / next.width);
        sizeTouchStage();
        scroll.scrollBy(touchLayout.left - previousLeft, 0);
    }

    function applyZoom(value, anchor, destination = anchor) {
        const ratio = clampZoom(value);
        if (ratio === zoom) {
            if (anchor && destination) scroll.scrollBy(anchor.x - destination.x, anchor.y - destination.y);
            return;
        }
        let origin = anchor;
        if (!origin) {
            const viewport = scroll.getBoundingClientRect();
            origin = {x:viewport.left + viewport.width / 2, y:viewport.top + viewport.height / 2};
        }
        const target = destination ?? origin;
        const scale = ratio / zoom;
        if (touchLayout) {
            const bounds = stage.getBoundingClientRect();
            const left = scroll.scrollLeft + (origin.x - bounds.left - touchLayout.left) * scale + bounds.left - target.x;
            const top = scroll.scrollTop + (origin.y - bounds.top) * scale + bounds.top - target.y;
            zoom = ratio;
            sizeTouchStage();
            scroll.scrollTo(left + touchLayout.left, top);
            updateZoomLabel();
            return;
        }
        const before = canvas.getBoundingClientRect();
        zoom = ratio;
        canvas.style.zoom = String(zoom);
        const after = canvas.getBoundingClientRect();
        scroll.scrollBy(
            after.left + (origin.x - before.left) * scale - target.x,
            after.top + (origin.y - before.top) * scale - target.y,
        );
        updateZoomLabel();
    }

    function cancelZoom() {
        if (zoomFrame !== null) cancelAnimationFrame(zoomFrame);
        zoomFrame = null;
        zoomRequest = null;
    }

    function zoomTo(value) {
        cancelZoom();
        applyZoom(value);
        fitFullscreenToViewport();
    }

    function zoomStep(direction) {
        zoomTo(isFullscreen() ? zoom * 1.25 ** direction : zoom + direction * .1);
    }

    function renderZoom(time) {
        zoomFrame = null;
        const request = zoomRequest;
        const progress = request.duration ? Math.min(1, Math.max(0, (time - request.start) / request.duration)) : 1;
        const eased = 1 - (1 - progress) ** 2;
        const value = progress === 1 ? request.value : request.from * (request.value / request.from) ** eased;
        applyZoom(value, request.anchor, request.destination);
        if (pinch) pinch.point = request.destination;
        if (progress < 1) {
            request.frameTime = time;
            zoomFrame = requestAnimationFrame(renderZoom);
        } else zoomRequest = null;
    }

    function queueZoom(value, anchor, destination = anchor, duration = 0) {
        // Apply the latest gesture sample once per paint. CSS zoom reflows the editable table.
        const target = clampZoom(value);
        if (target === zoom && anchor === destination) {
            cancelZoom();
            return;
        }
        const start = zoomRequest?.frameTime ?? zoomRequest?.start ?? performance.now();
        zoomRequest = {value:target, anchor, destination, duration, from:zoom, start};
        if (zoomFrame === null) zoomFrame = requestAnimationFrame(renderZoom);
    }

    function endPinch() {
        if (!pinch) return;
        const request = zoomRequest;
        cancelZoom();
        if (request) applyZoom(request.value, request.anchor, request.destination);
        pinch = null;
    }

    function fitWorksheet() {
        const available = availableWidth();
        if (available <= 0) return;
        const savedZoom = canvas.style.zoom;
        const fullscreen = isFullscreen();
        if (fullscreen) {
            canvas.style.setProperty('--fullscreen-sheet-min-width', Math.max(640, Math.min(1600, available)) + 'px');
        }
        fittedViewportWidth = window.visualViewport?.width ?? window.innerWidth;
        if (wrapper.classList.contains('document-touch')) {
            cancelZoom();
            canvas.style.removeProperty('zoom');
            touchLayout = measureTouchLayout(available);
            fitZoom = Math.min(1, available / touchLayout.width);
            zoom = fitZoom;
            sizeTouchStage();
            scroll.scrollTo(touchLayout.gutter, 0);
            updateZoomLabel();
            return;
        }
        canvas.style.zoom = '1';
        const width = fullscreen ? canvas.getBoundingClientRect().width : Math.max(canvas.offsetWidth, canvas.scrollWidth);
        fitZoom = Math.min(1, available / width);
        // Cell borders can take more space than the estimated scale at low zoom levels.
        for (let attempt = 0; fullscreen && fitZoom < 1 && attempt < 3; attempt++) {
            canvas.style.zoom = String(fitZoom);
            const fittedWidth = canvas.getBoundingClientRect().width;
            if (fittedWidth <= available) break;
            fitZoom *= (available - 1) / fittedWidth;
        }
        canvas.style.zoom = savedZoom;
        zoomTo(fitZoom);
        scroll.scrollTo(0, 0);
    }

    function fitFullscreenToViewport() {
        if (!isFullscreen() || viewportFrame !== null) return;
        viewportFrame = requestAnimationFrame(() => {
            viewportFrame = null;
            if (!isFullscreen()) return;
            const viewport = window.visualViewport;
            const viewportWidth = viewport?.width ?? window.innerWidth;
            wrapper.style.setProperty('--document-viewport-width', viewportWidth + 'px');
            wrapper.style.setProperty('--document-viewport-height', (viewport?.height ?? window.innerHeight) + 'px');
            wrapper.style.setProperty('--document-viewport-left', (viewport?.offsetLeft ?? 0) + 'px');
            wrapper.style.setProperty('--document-viewport-top', (viewport?.offsetTop ?? 0) + 'px');
            // Revealing a focused field during a gesture can pull the view off the pointer.
            if (zoomRequest || pinch || pan) return;
            if (viewportWidth !== fittedViewportWidth) {
                if (isFitted()) fitWorksheet();
                else resizeTouchStage();
            }
            const field = document.activeElement;
            if (!scroll.contains(field) || !field.matches(editorSelector)) return;
            const bounds = scroll.getBoundingClientRect();
            const cell = field.getBoundingClientRect();
            if (cell.top < bounds.top || cell.bottom > bounds.bottom || cell.left < bounds.left || cell.right > bounds.right) {
                field.scrollIntoView({block:'nearest', inline:'nearest'});
            }
        });
    }

    function renderPan() {
        panFrame = null;
        scroll.scrollBy(pan.x - pan.nextX, pan.y - pan.nextY);
        pan.x = pan.nextX;
        pan.y = pan.nextY;
    }

    function stopPointerPan(pointerId) {
        if (!pan || (pointerId !== undefined && pointerId !== pan.id)) return;
        if (panFrame !== null) {
            cancelAnimationFrame(panFrame);
            renderPan();
        }
        const id = pan.id;
        pan = null;
        wrapper.classList.remove('panning');
        if (scroll.hasPointerCapture(id)) scroll.releasePointerCapture(id);
    }

    function setPanMode(enabled) {
        wrapper.classList.toggle('pan-enabled', enabled);
        panButton?.setAttribute('aria-pressed', String(enabled));
        if (!enabled) stopPointerPan();
    }

    function setExpanded(active) {
        wrapper.classList.toggle('document-expanded', active);
        document.body.classList.toggle('document-overlay-open', active);
        if (active) {
            wrapper.setAttribute('role', 'dialog');
            wrapper.setAttribute('aria-modal', 'true');
            wrapper.setAttribute('aria-label', 'Fullscreen production worksheet');
            // Keep focus and assistive technology inside the fullscreen overlay.
            for (let branch = wrapper; branch !== document.body; branch = branch.parentElement) {
                for (const sibling of branch.parentElement.children) {
                    if (sibling === branch || sibling.inert) continue;
                    inactiveBackground.push(sibling);
                    sibling.inert = true;
                }
            }
        } else {
            wrapper.removeAttribute('role');
            wrapper.removeAttribute('aria-modal');
            if (worksheetLabel === null) wrapper.removeAttribute('aria-label');
            else wrapper.setAttribute('aria-label', worksheetLabel);
            for (const element of inactiveBackground) element.inert = false;
            inactiveBackground = [];
        }
    }

    function setFullscreen(active) {
        if (active === isFullscreen()) return;
        wrapper.classList.toggle('document-fullscreen', active);
        wrapper.classList.toggle('document-touch', active && touchDevice);
        openFullscreen?.setAttribute('aria-expanded', String(active));
        if (exitFullscreen) exitFullscreen.hidden = !active;
        if (panButton) panButton.hidden = !active;
        if (active) {
            setPanMode(true);
            scroll.focus({preventScroll:true});
            fitWorksheet();
            fitFullscreenToViewport();
            return;
        }
        spaceHeld = false;
        pinch = null;
        cancelZoom();
        setPanMode(false);
        if (touchLayout) {
            touchLayout = null;
            stage.style.removeProperty('width');
            stage.style.removeProperty('height');
            canvas.style.removeProperty('transform');
        }
        canvas.style.removeProperty('--fullscreen-sheet-min-width');
        if (normalView) {
            zoom = normalView.zoom;
            canvas.style.zoom = String(zoom);
            updateZoomLabel();
            scroll.scrollTo(normalView.left, normalView.top);
            normalView = null;
        }
        openFullscreen?.focus({preventScroll:true});
    }

    const zoomControls = {
        'zoom-in': () => zoomStep(1),
        'zoom-out': () => zoomStep(-1),
        'zoom-fit': fitWorksheet,
        'zoom-fit-label': fitWorksheet,
    };
    for (const [id, action] of Object.entries(zoomControls)) {
        const button = document.getElementById(id);
        button?.addEventListener('pointerdown', event => {
            const field = document.activeElement;
            if (event.button === 0 && isFullscreen() && scroll.contains(field) && field.matches(editorSelector)) {
                event.preventDefault();
            }
        });
        button?.addEventListener('click', action);
    }
    openFullscreen?.addEventListener('click', async () => {
        if (opening || isFullscreen()) return;
        normalView = {zoom, left:scroll.scrollLeft, top:scroll.scrollTop};
        opening = true;
        try {
            // Mobile browsers may leave native fullscreen when opening the keyboard.
            const touchEditing = form && touchDevice;
            if (!touchEditing && typeof wrapper.requestFullscreen === 'function') {
                await wrapper.requestFullscreen();
                if (document.fullscreenElement === wrapper) {
                    setFullscreen(true);
                    return;
                }
            }
        } catch {
            // Element fullscreen may be restricted by the browser or host page.
        } finally {
            opening = false;
        }
        setExpanded(true);
        setFullscreen(true);
    });
    function closeFullscreen() {
        if (isExpanded()) {
            setExpanded(false);
            setFullscreen(false);
        } else if (document.fullscreenElement === wrapper) {
            document.exitFullscreen();
        }
    }
    exitFullscreen?.addEventListener('click', closeFullscreen);
    wrapper.addEventListener('keydown', event => {
        if (isExpanded() && event.key === 'Escape' && !event.defaultPrevented && !event.isComposing
            && !event.target.closest(editorSelector + ', .ts-wrapper')) {
            event.preventDefault();
            closeFullscreen();
        }
    });
    panButton?.addEventListener('click', () => setPanMode(!wrapper.classList.contains('pan-enabled')));
    document.addEventListener('fullscreenchange', () => {
        if (!isExpanded()) setFullscreen(document.fullscreenElement === wrapper);
    });
    window.addEventListener('resize', fitFullscreenToViewport);
    window.visualViewport?.addEventListener('resize', fitFullscreenToViewport);
    window.visualViewport?.addEventListener('scroll', fitFullscreenToViewport);
    if (touchDevice && 'ResizeObserver' in window) new ResizeObserver(resizeTouchStage).observe(canvas);
    scroll.addEventListener('focusin', () => {
        if (zoomRequest?.duration) cancelZoom();
        fitFullscreenToViewport();
    });

    scroll.addEventListener('keydown', event => {
        if (!isFullscreen() || event.target !== scroll || event.defaultPrevented
            || event.isComposing || event.ctrlKey || event.metaKey || event.altKey) return;
        const pageStep = scroll.clientHeight * .9;
        const movement = {
            ArrowLeft:[-72,0], ArrowRight:[72,0], ArrowUp:[0,-72], ArrowDown:[0,72],
            PageUp:[0,-pageStep], PageDown:[0,pageStep],
        };
        if (Object.hasOwn(movement, event.key) && !event.shiftKey) {
            cancelZoom();
            const [x,y] = movement[event.key];
            scroll.scrollBy(x,y);
        } else if (event.key === '+' || (event.key === '=' && !event.shiftKey)) {
            zoomStep(1);
        } else if (event.shiftKey) return;
        else if (event.key === '-') zoomStep(-1);
        else if (event.key === '0') fitWorksheet();
        else if (event.key === '1') zoomTo(1);
        else if (event.key === ' ') spaceHeld = true;
        else return;
        event.preventDefault();
    });
    scroll.addEventListener('keyup', event => { if (event.key === ' ') spaceHeld = false; });
    scroll.addEventListener('blur', () => { spaceHeld = false; });
    window.addEventListener('blur', () => {
        spaceHeld = false;
        pinch = null;
        cancelZoom();
        stopPointerPan();
    });
    scroll.addEventListener('pointerdown', event => {
        if (!isFullscreen() || pan || event.pointerType === 'touch') return;
        const draggable = event.button === 1 || (event.button === 0 && (spaceHeld
            || (wrapper.classList.contains('pan-enabled') && !isInteractive(event.target))));
        if (!draggable) return;
        cancelZoom();
        pan = {id:event.pointerId, x:event.clientX, y:event.clientY, nextX:event.clientX, nextY:event.clientY};
        scroll.setPointerCapture(event.pointerId);
        wrapper.classList.add('panning');
        event.preventDefault();
    });
    scroll.addEventListener('pointermove', event => {
        if (pan?.id !== event.pointerId) return;
        pan.nextX = event.clientX;
        pan.nextY = event.clientY;
        if (panFrame === null) panFrame = requestAnimationFrame(renderPan);
    });
    for (const type of ['pointerup', 'pointercancel', 'lostpointercapture']) {
        scroll.addEventListener(type, event => stopPointerPan(event.pointerId));
    }
    scroll.addEventListener('wheel', event => {
        if (!isFullscreen() || pinch || pan || !event.deltaY || event.altKey || event.metaKey || event.shiftKey
            || !event.cancelable) return;
        const target = event.target;
        if (!event.ctrlKey && target instanceof Element && (target.closest('.ts-dropdown')
            || (target instanceof HTMLTextAreaElement && target === document.activeElement
                && target.scrollHeight > target.clientHeight))) return;
        event.preventDefault();
        const units = event.deltaMode === 1 ? 16 : (event.deltaMode === 2 ? 120 : 1);
        const delta = event.deltaY * units;
        const smallDelta = Math.abs(delta) < 50;
        const factor = Math.exp(-delta * (event.ctrlKey && smallDelta ? .01 : .0015));
        const anchor = {x:event.clientX, y:event.clientY};
        const duration = smallDelta || reducedMotion.matches ? 0 : 100;
        queueZoom((zoomRequest?.value ?? zoom) * factor, anchor, anchor, duration);
    }, {passive:false});
    scroll.addEventListener('dblclick', event => {
        if (!isFullscreen() || isInteractive(event.target)) return;
        event.preventDefault();
        if (isFitted()) {
            cancelZoom();
            applyZoom(fitZoom * 2.5, {x:event.clientX, y:event.clientY});
        } else {
            fitWorksheet();
        }
    });

    function touchGeometry(touches) {
        const [first, second] = touches;
        return {
            x:(first.clientX + second.clientX) / 2,
            y:(first.clientY + second.clientY) / 2,
            distance:Math.hypot(first.clientX - second.clientX, first.clientY - second.clientY),
        };
    }
    scroll.addEventListener('touchstart', event => {
        endPinch();
        if (!isFullscreen() || event.touches.length !== 2) return;
        const touches = Array.from(event.touches);
        // Two contacts may span different cells. Single-touch editing and scrolling stay native.
        if (touches.some(({target}) => !scroll.contains(target))) return;
        const point = touchGeometry(touches);
        if (point.distance === 0) return;
        cancelZoom();
        pinch = {point, zoom, distance:point.distance};
        // During a native scroll fling, the first cancelable event may be the next move.
        if (event.cancelable) event.preventDefault();
    }, {passive:false});
    scroll.addEventListener('touchmove', event => {
        if (!pinch || event.touches.length !== 2) return;
        const point = touchGeometry(Array.from(event.touches));
        if (event.cancelable) event.preventDefault();
        queueZoom(pinch.zoom * point.distance / pinch.distance, pinch.point, point);
    }, {passive:false});
    for (const type of ['touchend', 'touchcancel']) scroll.addEventListener(type, endPinch);

    function clearPrintValues() {
        canvas.classList.remove('has-print-values');
        canvas.querySelectorAll('.record-print-value').forEach(value => value.remove());
        canvas.querySelectorAll('.record-print-empty').forEach(element => element.classList.remove('record-print-empty'));
        canvas.querySelectorAll('[data-screen-text]').forEach(element => {
            element.textContent = element.dataset.screenText;
            delete element.dataset.screenText;
        });
        canvas.querySelectorAll('.sheet-page').forEach(page => page.style.removeProperty('zoom'));
    }

    // Each sheet belongs on one piece of its source paper, however its rows wrap.
    function fitSheetPages() {
        const area = canvas.querySelector('.sheet-pages');
        if (!area) return;
        const savedZoom = canvas.style.zoom;
        canvas.style.zoom = '1';
        canvas.classList.add('sheet-measuring');
        const scales = Array.from(area.querySelectorAll('.sheet-page:not(.record-print-empty)'), page => [
            page, Math.min(1, area.dataset.printWidth / page.offsetWidth, area.dataset.printHeight / page.offsetHeight),
        ]);
        canvas.classList.remove('sheet-measuring');
        canvas.style.zoom = savedZoom;
        // Rounding down leaves room for borders that print wider than they measure.
        scales.forEach(([page, scale]) => { page.style.zoom = String(Math.floor(scale * 985) / 1000); });
    }

    function writtenIn(cell) {
        const control = cell.querySelector('[data-field]:not([type="hidden"])');
        if (control) return !control.disabled && control.dataset.conditionHidden !== 'true' && control.value.trim() !== '';
        return (cell.querySelector('.record-value')?.textContent.trim() ?? '') !== '';
    }

    function prepareSheetPages() {
        const filledOnly = canvas.hasAttribute('data-sheet-filled-only');
        const pages = Array.from(canvas.querySelectorAll('.sheet-page'));
        const used = pages.filter(page => Array.from(page.querySelectorAll('[data-line], [data-header-field]'))
            .some(cell => !cell.closest('.sheet-print-omit') && writtenIn(cell)));
        // A form with nothing written on it prints as blank paper.
        if (!used.length) return;
        // Filled-lines printing keeps the page that carries the totals.
        const printed = pages.filter(page => used.includes(page)
            || (filledOnly ? page.querySelector('[data-summary]') !== null : !page.hasAttribute('data-optional')));
        pages.forEach(page => page.classList.toggle('record-print-empty', !printed.includes(page)));
        printed.forEach((page, index) => {
            const number = page.querySelector('[data-page-number]');
            number.dataset.screenText = number.textContent;
            number.textContent = (index + 1) + ' of ' + printed.length;
        });
        if (!filledOnly) return;
        for (const row of canvas.querySelectorAll('tr[data-sheet-lines]')) {
            row.classList.toggle('record-print-empty', !Array.from(row.querySelectorAll('[data-line]')).some(writtenIn));
        }
    }

    function preparePrintValues() {
        clearPrintValues();
        if (sheet) prepareSheetPages();
        if (!form) {
            if (sheet) fitSheetPages();
            return;
        }
        const displayedControls = form.querySelectorAll('#production-date, [data-field]:not([type="hidden"]):not(.sheet-choice-value)');
        for (const control of displayedControls) {
            if (control.disabled || control.dataset.conditionHidden === 'true') continue;
            const cell = control.closest('[data-field-cell], .record-detail-field');
            if (!cell) continue;
            let text = control.tagName === 'SELECT' && control.value
                ? control.selectedOptions[0]?.textContent ?? control.value
                : control.value;
            if (sheet && control.id === 'production-date') text = printedDate(text);
            const value = document.createElement('span');
            value.className = 'record-print-value';
            value.textContent = text;
            cell.append(value);
        }
        for (const body of form.querySelectorAll('tbody[data-legacy-line]')) {
            const rows = Array.from(body.rows);
            const emptyRows = rows.filter(row => !Array.from(
                row.querySelectorAll('[data-field]:not([type="hidden"]):not([data-calculated])')
            ).some(control => !control.disabled && control.dataset.conditionHidden !== 'true' && control.value.trim()));
            if (emptyRows.length === rows.length) emptyRows.shift();
            emptyRows.forEach(row => row.classList.add('record-print-empty'));
        }
        canvas.classList.add('has-print-values');
        if (sheet) fitSheetPages();
    }

    window.addEventListener('beforeprint', preparePrintValues);
    window.addEventListener('afterprint', clearPrintValues);
    document.getElementById('print-document')?.addEventListener('click', () => window.print());
    document.getElementById('entry-mode')?.addEventListener('click',event=>{
        const active=wrapper.classList.toggle('simple-entry');event.currentTarget.textContent=active?'Spreadsheet view':'Simplified entry';event.currentTarget.setAttribute('aria-pressed',String(active));
        if (isFullscreen()) fitWorksheet();
    });
    // Start a wide sheet near the page width on a desktop; touch screens pan it.
    if (sheet && !touchDevice && window.innerWidth >= 768) {
        const ratio = availableWidth() / canvas.offsetWidth;
        if (ratio > 0 && ratio < 1) {
            zoom = Math.max(.7, ratio);
            canvas.style.zoom = String(zoom);
            updateZoomLabel();
        }
    }
    if(!form)return;

    const submitForm=document.getElementById('submit-record'),recovery=document.getElementById('draft-recovery');
    const named=name=>form.elements.namedItem(name);
    const id=()=>named('id').value;
    const version=()=>Number(named('version').value);
    const base=(document.body.dataset.site||'').replace(/\/$/,'');
    const localPrefix='ppms:draft:'+form.dataset.user+':'+named('form_version_id').value+':';
    let storageKey=localPrefix+(version()===0?'new':id()),dirty=false,timer=null,saving=null,blocked=false,nativeSubmit=false,officialSubmit=false,leaving=false,pendingRequest=null,needsCsrfRefresh=false;
    const tokenInput=()=>Array.from(form.querySelectorAll('input[type="hidden"]')).find(el=>!['id','version','form_version_id','operation_id','record_json'].includes(el.name));
    let localRecoveryFailed=false,statusMessage=status.textContent,statusError=false;
    const renderStatus=()=>{
        const warning=localRecoveryFailed?'Local recovery is unavailable. Keep this page open until the server confirms your changes.':'';
        status.textContent=[statusMessage,warning].filter(Boolean).join(' ');status.classList.toggle('text-danger',statusError||localRecoveryFailed);
    };
    const notify=(message,error=false)=>{statusMessage=message;statusError=error;renderStatus();};
    const tableBody=key=>Array.from(form.querySelectorAll('[data-table-rows]')).find(e=>e.dataset.tableRows===key);
    function normalizeValue(value){return typeof value==='boolean'?(value?'1':'0'):String(value??'');}
    function conditionalVisibility(){
        const header={};form.querySelectorAll('[name^="header["][data-field]').forEach(input=>header[input.dataset.field]=valueOf(input));
        const update=(cell,values)=>{
            const f=fields.get(cell.dataset.fieldCell);if(!f?.visible_when)return;
            const c=f.visible_when,equal=normalizeValue(values[c.field])===normalizeValue(c.value),show=c.operator==='eq'?equal:!equal;
            cell.classList.toggle('condition-hidden',!show);cell.setAttribute('aria-hidden',String(!show));
            cell.querySelectorAll('[data-field]').forEach(input=>{input.dataset.conditionHidden=show?'false':'true';if(input.tomselect){if(show)input.tomselect.enable();else input.tomselect.disable();}else input.disabled=!show;});
        };
        form.querySelectorAll('[data-header-field]').forEach(cell=>update(cell,header));
        form.querySelectorAll('[data-record-row]').forEach(row=>{const values={...header};row.querySelectorAll('[data-field]').forEach(input=>values[input.dataset.field]=valueOf(input));row.querySelectorAll('[data-field-cell]').forEach(cell=>update(cell,values));});
        for (const lines of sheetGrid.values()) lines.forEach(cells => {
            const values = {...header};
            lineControls(cells).forEach(input => { values[input.dataset.field] = valueOf(input); });
            cells.forEach(cell => update(cell, values));
        });
    }
    function reindex(){
        if(sheet)return;
        let number=0;
        tables.forEach(table=>{
            const body=tableBody(table.key);if(!body)return;
            Array.from(body.rows).forEach((row,index)=>{
                const rowNumber=row.querySelector('.row-no');
                if(rowNumber&&!body.dataset.legacyLine)rowNumber.textContent=String(++number);
                row.querySelectorAll('[data-field]').forEach(input=>{const prefix=table.key==='main'?'rows':'tables['+table.key+']';input.name=prefix+'['+index+']['+input.dataset.field+']';});
            });
            const rowCount=body.closest('[data-document-table]').querySelector('[data-row-count]');
            if (rowCount) rowCount.textContent = body.rows.length + (body.rows.length === 1 ? ' row' : ' rows');
        });
    }
    const rowTemplate=body=>body.closest('[data-document-table]').querySelector('template[data-row-template]').content.firstElementChild;
    function rowsAvailable(body){
        const tableLimit=Number(body.closest('[data-document-table]').dataset.maxRows);
        return Math.min(500-form.querySelectorAll('[data-record-row]').length,tableLimit-body.rows.length);
    }
    function appendRows(body,count){
        const template=rowTemplate(body);
        const rows=Array.from({length:count},()=>template.cloneNode(true));
        body.append(...rows);
        reindex();
        return rows;
    }
    function addRow(key,values=null){
        const body=tableBody(key);
        if(rowsAvailable(body)<1){notify('This document has reached its row limit.',true);return;}
        const [row]=appendRows(body,1);
        if(values)row.querySelectorAll('[data-field]').forEach(input=>setValue(input,values[input.dataset.field]));
        enhance(row);conditionalVisibility();return row;
    }
    function setValue(input,value){
        value=normalizeValue(value);
        if(input.tagName==='SELECT'&&value&&!Array.from(input.options).some(o=>o.value===value)){
            const label = offline?.lookup(input, '', value)[0]?.label ?? value;
            input.add(new Option(label,value,true,true));input.tomselect?.addOption({value,label,text:label});
        }
        if(input.tomselect)input.tomselect.setValue(value,true);else input.value=value;
        if(input.classList.contains('sheet-choice-value'))showChoice(input);
        markBlank(input);
    }
    // The printed checkboxes of one choice share a single hidden field.
    function showChoice(select) {
        for (const box of form.querySelectorAll('[data-choice-name="' + CSS.escape(select.name) + '"]')) {
            box.checked = box.value === select.value;
        }
    }
    function sheetRows(table) {
        const lines = sheetGrid.get(table.key).map(cells => Object.fromEntries(lineControls(cells).map(input => [
            input.dataset.field, input.dataset.conditionHidden === 'true' ? null : valueOf(input),
        ])));
        const written = line => Object.entries(line).some(([key, value]) => !fields.get(key)?.formula && normalizeValue(value).trim() !== '');
        // Position is the printed line number, so only the unused tail is left off.
        while (lines.length && !written(lines[lines.length - 1])) lines.pop();
        return lines;
    }
    function collect(){
        const payload={id:id(),form_version_id:Number(named('form_version_id').value),version:version(),production_date:named('production_date').value,operation_id:named('operation_id').value,header:{},tables:{}};
        form.querySelectorAll('[name^="header["][data-field]').forEach(input=>payload.header[input.dataset.field]=input.dataset.conditionHidden==='true'?null:valueOf(input));
        tables.forEach(table=>{
            if(sheet){payload.tables[table.key]=sheetRows(table);return;}
            const body=tableBody(table.key),line=body?.dataset.legacyLine;
            const values=Array.from(body?.rows||[],row=>Object.fromEntries(Array.from(row.querySelectorAll('[data-field]'), input=>[
                input.dataset.field,input.dataset.conditionHidden==='true'?null:valueOf(input)
            ])));
            payload.tables[table.key]=line?values.filter(row=>Object.entries(row).some(([key,value])=>
                key!==line&&!fields.get(key)?.formula&&normalizeValue(value).trim()!==''
            )):values;
        });
        return payload;
    }
    const comparable=values=>Object.fromEntries(Object.entries(values||{}).filter(([key])=>!fields.get(key)?.formula).map(([key,value])=>[key,normalizeValue(value)]));
    const snapshot=payload=>JSON.stringify({production_date:payload.production_date,header:comparable(payload.header),tables:Object.fromEntries(Object.entries(payload.tables||{}).map(([key,rows])=>[key,rows.map(comparable)]))});
    function persist(){
        try{
            const saved={saved_at:new Date().toISOString(),data:collect()};
            if(pendingRequest){
                const pending=pendingRequest.payload;
                // With no newer edits, retain the exact operation once. Only the
                // editor's unused operation ID may differ from the pending payload.
                if(JSON.stringify({...saved.data,operation_id:pending.operation_id})===JSON.stringify(pending)){
                    saved.data=pending;saved.pending_request=true;
                }else saved.pending_request=pending;
            }
            localStorage.setItem(storageKey,JSON.stringify(saved));
            localRecoveryFailed=false;renderStatus();return true;
        }catch{localRecoveryFailed=true;notify('',true);return false;}
    }
    function pendingFrom(saved){
        const payload=saved?.pending_request===true?saved.data:saved?.pending_request;
        if(!payload||payload.id!==saved.data?.id||String(payload.form_version_id)!==named('form_version_id').value
            ||!Number.isInteger(payload.version)||payload.version<0||typeof payload.operation_id!=='string'
            ||!/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(payload.operation_id))return null;
        try{return {payload,snapshot:snapshot(payload),attempted:true};}catch{return null;}
    }
    form.addEventListener('change', event => {
        const box = event.target.closest('[data-choice]');
        if (!box) return;
        const select = form.elements.namedItem(box.dataset.choiceName);
        select.value = box.checked ? box.value : '';
        showChoice(select);
    });
    form.addEventListener('input', event => {
        if (event.target.id !== 'production-date') return;
        form.querySelectorAll('[data-date-mirror]').forEach(mirror => { mirror.textContent = printedDate(event.target.value); });
    });
    function markDirty(){
        if(leaving)return;
        dirty=true;conditionalVisibility();clearTimeout(timer);
        if (offline) {
            timer = setTimeout(() => saveOffline(), 500);
            return;
        }
        persist();
        if(!blocked){notify('Draft changed · saving shortly');timer=setTimeout(()=>saveAutomatically(),3000);}
    }
    form.addEventListener('input',markDirty);form.addEventListener('change',markDirty);
    form.addEventListener('click',event=>{
        const add=event.target.closest('[data-add-row]');if(add){const row=addRow(add.dataset.addRow);if(row){row.querySelector('[data-field]:not([readonly])')?.focus();markDirty();}}
        const remove=event.target.closest('.remove-row');if(remove){remove.closest('tr').querySelectorAll('select').forEach(s=>s.tomselect?.destroy());remove.closest('tr').remove();reindex();markDirty();}
    });
    function spreadsheetValue(control,value){
        const field=fields.get(control?.dataset.field);
        if(!field||control.disabled||control.readOnly||control.dataset.lookup||field.visible_when){
            throw new Error('Use the form controls for calculated, conditional, or lookup columns.');
        }
        const trimmed=value.trim();
        if(trimmed==='')return '';
        if(field.type==='text'){
            if(/[\r\n\t]/.test(value))throw new Error('Use one line per text cell.');
            if(Array.from(value).length>2000)throw new Error('Text cells can contain up to 2,000 characters.');
            return value;
        }
        if(field.type==='number'||field.type==='decimal'){
            const format=field.type==='number'?/^-?(?:0|[1-9]\d{0,11})(?:\.0{1,6})?$/:/^-?(?:0|[1-9]\d{0,11})(?:\.\d{1,6})?$/;
            if(!format.test(trimmed))throw new Error('Use '+(field.type==='number'?'whole numbers':'numbers with up to six decimal places')+' without commas or units.');
            return trimmed;
        }
        if(field.type==='boolean'){
            if(/^(yes|true|1)$/i.test(trimmed))return '1';
            if(/^(no|false|0)$/i.test(trimmed))return '0';
            throw new Error('Use Yes or No.');
        }
        if(field.type==='select'){
            if(Array.from(control.options).some(option=>!option.disabled&&option.value===value))return value;
            throw new Error('Use a value from the dropdown.');
        }
        const date='\\d{4}-\\d{2}-\\d{2}',time='(?:[01]\\d|2[0-3]):[0-5]\\d(?::[0-5]\\d)?';
        const format=new RegExp('^'+(field.type==='date'?date:field.type==='time'?time:date+'[T ]'+time)+'$');
        const probe=document.createElement('input');
        probe.type=control.type;
        probe.value=trimmed.replace(' ','T');
        if(!format.test(trimmed)||!probe.value)throw new Error('Use YYYY-MM-DD for dates and 24-hour HH:MM for times.');
        return probe.value;
    }
    function pasteSheet(event) {
        const cell = event.target.closest('[data-table][data-line]');
        const text = event.clipboardData?.getData('text/plain');
        const gridStatus = form.querySelector('[data-sheet-status]');
        if (!cell || !gridStatus || !text || !/[\t\r\n]/.test(text)) return;
        event.preventDefault();
        function report(message, error = false) {
            gridStatus.textContent = message;
            gridStatus.classList.toggle('text-danger', error);
        }
        const lines = sheetGrid.get(cell.dataset.table);
        // Pasted columns follow the printed order, which is the field order of the table.
        const columns = tables.find(table => table.key === cell.dataset.table).columns.filter(field => !field.formula).map(field => field.key);
        let planned;
        try {
            const rows = PPMS.parseClipboardTable(text);
            const start = Number(cell.dataset.line) - 1;
            const column = columns.indexOf(cell.dataset.fieldCell);
            if (column + rows[0].length > columns.length) throw new Error('The copied range is wider than the remaining columns.');
            if (start + rows.length > lines.length) throw new Error('The copied range exceeds this form’s row limit.');
            planned = rows.flatMap((row, rowOffset) => row.map((value, columnOffset) => {
                const key = columns[column + columnOffset];
                const control = lineControls(lines[start + rowOffset]).find(input => input.dataset.field === key);
                try {
                    return {control, value:spreadsheetValue(control, value)};
                } catch (error) {
                    throw new Error('Line ' + (start + rowOffset + 1) + ' · ' + fields.get(key).label + '. ' + error.message);
                }
            }));
        } catch (error) {
            report('Paste cancelled. ' + error.message, true);
            return;
        }
        planned.forEach(({control, value}) => setValue(control, value));
        markDirty();
        report('Pasted ' + planned.length + ' ' + (planned.length === 1 ? 'cell' : 'cells') + '. Review the values before submitting.');
    }
    form.addEventListener('paste',event=>{
        if(sheet){pasteSheet(event);return;}
        const cell=event.target.closest('td[data-field-cell]');
        const body=cell?.closest('tbody[data-table-rows]');
        const gridStatus=body?.closest('[data-document-table]').querySelector('[data-grid-status]');
        const text=event.clipboardData?.getData('text/plain');
        if(!gridStatus||!text||!/[\t\r\n]/.test(text))return;
        event.preventDefault();
        function report(message,error=false){
            gridStatus.textContent=message;
            gridStatus.classList.toggle('text-danger',error);
        }
        let planned,missing;
        try {
            const rows=PPMS.parseClipboardTable(text);
            const start=cell.parentElement.sectionRowIndex;
            const column=cell.cellIndex;
            const lastCell=cell.parentElement.cells[column+rows[0].length-1];
            if(!lastCell?.matches('td[data-field-cell]'))throw new Error('The copied range is wider than the remaining columns.');
            missing=Math.max(0,start+rows.length-body.rows.length);
            if(missing>0&&(body.dataset.legacyLine||missing>rowsAvailable(body)))throw new Error('The copied range exceeds this form’s row limit.');
            const template=missing?rowTemplate(body):null;
            // Validate every destination before adding rows or replacing values.
            planned=rows.map((row,rowOffset)=>row.map((value,columnOffset)=>{
                const rowIndex=start+rowOffset,cellIndex=column+columnOffset;
                const target=(body.rows[rowIndex]??template).cells[cellIndex];
                try{
                    return {rowIndex,cellIndex,value:spreadsheetValue(target.querySelector('[data-field]'),value)};
                }catch(error){
                    throw new Error('Row '+(rowIndex+1)+' · '+target.dataset.label+'. '+error.message);
                }
            }));
        } catch(error) {
            report('Paste cancelled. '+error.message,true);
            return;
        }
        const added=missing?appendRows(body,missing):[];
        for(const {rowIndex,cellIndex,value} of planned.flat()){
            setValue(body.rows[rowIndex].cells[cellIndex].querySelector('[data-field]'),value);
        }
        for(const row of added)enhance(row);
        markDirty();
        const count=planned.length*planned[0].length;
        report('Pasted '+count+' '+(count===1?'cell':'cells')+'. Review the values before submitting.');
    });
    form.addEventListener('keydown',event=>{
        if(event.key!=='Enter'||event.defaultPrevented||event.isComposing||event.ctrlKey||event.metaKey||event.altKey
            ||!event.target.matches('input[data-field]')||event.target.closest('.ts-control'))return;
        event.preventDefault();
        const line=sheet?event.target.closest('[data-table][data-line]'):null;
        if(line){
            const lines=sheetGrid.get(line.dataset.table),offset=event.shiftKey?-1:1;
            for(let index=line.dataset.line-1+offset;index>=0&&index<lines.length;index+=offset){
                const input=lineControls(lines[index]).find(control=>control.dataset.field===line.dataset.fieldCell);
                if(input&&!input.disabled&&!input.readOnly){input.focus();break;}
            }
            return;
        }
        const cell=event.target.closest('td[data-field-cell]');
        const table=cell?.closest('tbody[data-table-rows]');
        if(table?.closest('[data-entry-grid]')&&!wrapper.classList.contains('simple-entry')){
            const offset=event.shiftKey?-1:1;
            for(let index=cell.parentElement.sectionRowIndex+offset;index>=0&&index<table.rows.length;index+=offset){
                const input=table.rows[index].cells[cell.cellIndex]?.querySelector('[data-field]:not([readonly]):not(:disabled)');
                if(input?.getClientRects().length){input.focus();break;}
            }
            return;
        }
        const controls=Array.from(form.querySelectorAll('input[data-field]:not([readonly]):not(:disabled),select[data-field]:not(:disabled):not(.sheet-choice-value)')).filter(el=>el.getClientRects().length);
        controls[controls.indexOf(event.target)+1]?.focus();
    });
    function restoreValues(data){
        named('production_date').value=data.production_date||'';
        form.querySelectorAll('[name^="header["][data-field]').forEach(input=>setValue(input,data.header?.[input.dataset.field]));
        tables.forEach(table=>{
            const values=data.tables?.[table.key]||(table.key==='main'?data.rows:[])||[];
            if(sheet){
                sheetGrid.get(table.key).forEach((cells,index)=>lineControls(cells).forEach(input=>setValue(input,values[index]?.[input.dataset.field])));
                return;
            }
            const body=tableBody(table.key),line=body.dataset.legacyLine;
            if(line){
                const byLine=new Map(values.map((row,index)=>[Number(row[line]??index+1),row]));
                Array.from(body.rows).forEach((row,index)=>row.querySelectorAll('[data-field]').forEach(input=>{
                    if(input.dataset.field!==line)setValue(input,byLine.get(index+1)?.[input.dataset.field]);
                }));
                return;
            }
            body.querySelectorAll('select').forEach(s=>s.tomselect?.destroy());body.replaceChildren();
            values.forEach(row=>addRow(table.key,row));
        });
        form.querySelectorAll('[data-date-mirror]').forEach(mirror=>{mirror.textContent=printedDate(named('production_date').value);});
        reindex();conditionalVisibility();
    }

    let localWrites = Promise.resolve();
    function saveOffline(queue = false){
        clearTimeout(timer);
        conditionalVisibility();
        const data = collect();
        if (!data.production_date) {
            notify('Choose a production date to save the draft.', true);
            return Promise.resolve(false);
        }
        const current = snapshot(data);
        const saved = localWrites.then(() => offline.save(data, queue)).then(() => {
            dirty = snapshot(collect()) !== current;
            notify(queue ? 'Queued for submission.' : 'Saved on this device.');
            return true;
        }, error => {
            notify(error.message || 'This browser could not save the offline draft.', true);
            return false;
        });
        localWrites = saved;
        return saved;
    }
    if (offline) {
        named('id').value = offline.id;
        named('operation_id').value = offline.initial?.operation_id ?? uuid();
        enhance(form);
        if (offline.initial) {
            restoreValues(offline.initial);
        } else {
            named('production_date').value = offline.today;
            form.querySelectorAll('[data-date-mirror]').forEach(mirror => { mirror.textContent = printedDate(offline.today); });
            form.querySelectorAll('[name^="header["][data-field]').forEach(input => {
                const token = fields.get(input.dataset.field)?.default;
                if (token === '$today') setValue(input, offline.today);
                if (token === '$now') setValue(input, offline.now);
            });
        }
        reindex();conditionalVisibility();
        notify('Offline worksheet. Changes save on this device.');
        form.addEventListener('submit', event => { event.preventDefault(); if (!leaving) saveOffline(); });
        submitForm.addEventListener('submit', async event => {
            event.preventDefault();
            if (leaving) return;
            leaving = true;
            form.inert = submitForm.inert = true;
            if (await saveOffline(true)) offline.close();
            else {
                leaving = false;
                form.inert = submitForm.inert = false;
            }
        });
        wrapper.querySelector('.record-back').addEventListener('click', async event => {
            event.preventDefault();
            if (leaving) return;
            leaving = true;
            form.inert = submitForm.inert = true;
            if (dirty && !(await saveOffline())) {
                leaving = false;
                form.inert = submitForm.inert = false;
                return;
            }
            await localWrites;
            offline.close();
        });
        window.addEventListener('beforeunload', event => { if (dirty) event.preventDefault(); });
        return;
    }

    function updatePreview(preview){
        if(!preview)return;if(preview.error){notify('Draft saved · '+preview.error,true);return;}
        form.querySelectorAll('[name^="header["][data-calculated]').forEach(input=>setValue(input,preview.header?.[input.dataset.field]));
        const counters={};(preview.rows||[]).forEach(values=>{
            const key=values._table||'main',body=tableBody(key),line=body?.dataset.legacyLine,index=counters[key]||0;
            counters[key]=index+1;
            const row=body?.rows[line?Number(values[line])-1:index];
            const controls=sheet?lineControls(sheetGrid.get(key)?.[index]??[]):Array.from(row?.querySelectorAll('[data-field]')??[]);
            controls.filter(input=>input.dataset.calculated).forEach(input=>setValue(input,values[input.dataset.field]));
        });
        document.querySelectorAll('[data-summary]').forEach(el=>{
            let value=preview.summary?.[el.dataset.summary];
            // A paper cell has no room for six decimal places of zeros.
            if(sheet&&/^-?\d+\.\d+$/.test(value??''))value=value.replace(/\.?0+$/,'');
            el.textContent=value??'—';
        });
        conditionalVisibility();
    }
    function updateCsrf(csrf){
        if(!csrf?.name||!csrf?.hash)return false;const prior=tokenInput();if(prior){const old=prior.name;document.querySelectorAll('input[type="hidden"]').forEach(input=>{if(input.name===old){input.name=csrf.name;input.value=csrf.hash;}});}
        return !!prior;
    }
    async function refreshCsrf(){
        const response=await fetch(base+'/production/draft-token',{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',Accept:'application/json'}});
        const body=await response.json().catch(()=>null);
        if(response.redirected||!response.ok||!updateCsrf(body?.csrf)){
            if(response.redirected||[401,403].includes(response.status))blocked=true;
            throw new Error(blocked?'Your session or access changed. Sign in again before saving.':'Could not refresh the save token. Retry when the connection is available.');
        }
        needsCsrfRefresh=false;
    }
    function saveAutomatically(){
        if(saving)return saving;if(blocked||!dirty)return Promise.resolve(!blocked);
        clearTimeout(timer);const current=collect();
        if(!current.production_date){notify('Choose a production date to save the draft.',true);return Promise.resolve(false);}
        if(!pendingRequest){current.operation_id=uuid();pendingRequest={payload:current,snapshot:snapshot(current)};}
        // Retain the exact operation before sending it, including a tab/browser crash.
        const request=pendingRequest;persist();notify('Saving draft…');
        saving=(async()=>{
            try{
                // An unknown outcome may already have committed and rotated the token.
                // Retry its exact operation before saving any newer input.
                if(needsCsrfRefresh||request.attempted)await refreshCsrf();
                request.attempted=true;let response,body;
                for(let attempt=0;attempt<2;attempt++){
                    const data=new URLSearchParams({record_json:JSON.stringify(request.payload)}),csrf=tokenInput();if(csrf)data.set(csrf.name,csrf.value);
                    needsCsrfRefresh=true;
                    response=await fetch(form.action,{method:'POST',credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',Accept:'application/json','Content-Type':'application/x-www-form-urlencoded'},body:data});
                    body=await response.json().catch(()=>null);needsCsrfRefresh=!updateCsrf(body?.csrf);
                    // Another tab can rotate the session token. Refresh once, retaining
                    // the same operation ID, without bypassing authorization checks.
                    if(response.status===403&&attempt===0){await refreshCsrf();continue;}
                    break;
                }
                const result=body?.data||body;
                if(response.redirected||!response.ok||!result?.id||!result?.version){
                    if([400,413,422].includes(response.status))pendingRequest=null;
                    if(response.redirected||[401,403,409].includes(response.status))blocked=true;
                    throw new Error(body?.message||body?.error||'The server could not save this draft.');
                }
                if(result.id!==request.payload.id||id()!==request.payload.id){blocked=true;throw new Error('The save response belongs to another draft. Reload before continuing.');}
                const loadedVersion=version();
                named('version').value=String(Math.max(loadedVersion,Number(result.version)));named('operation_id').value=uuid();submitForm.elements.namedItem('version').value=String(version());submitForm.querySelector('button').disabled=false;
                // A restored receipt may precede the server version loaded on this page.
                // Keep that version and save the explicitly restored edits against it.
                pendingRequest=null;dirty=Number(result.version)<loadedVersion||snapshot(collect())!==request.snapshot;
                if(!dirty){localRecoveryFailed=false;try{localStorage.removeItem(storageKey);}catch{}notify('Draft saved · '+new Date().toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'}));updatePreview(result.preview);}
                else persist();
                if(storageKey.endsWith(':new')){const old=storageKey;storageKey=localPrefix+id();try{localStorage.removeItem(old);}catch{}if(dirty)persist();history.replaceState(null,'',base+'/production/record/'+encodeURIComponent(id()));}
                if(dirty&&!blocked)timer=setTimeout(()=>saveAutomatically(),1200);
                return true;
            }catch(error){
                const stored=persist();
                const message=blocked?(stored?'Saving paused. Reload the latest server version and compare your local draft. ':'Saving paused. Compare the latest server version in another tab. '):(stored?'Draft kept on this device. ':'Save not confirmed. ');
                notify(message+error.message,true);return false;
            }
            finally{saving=null;}
        })();
        return saving;
    }
    form.addEventListener('submit',async event=>{
        if(nativeSubmit)return;event.preventDefault();clearTimeout(timer);
        if(saving&&!(await saving))return;
        if(blocked){notify('Resolve the server conflict before saving this draft.',true);return;}
        if(pendingRequest&&!(await saveAutomatically()))return;
        try{await refreshCsrf();}catch(error){persist();notify(error.message,true);return;}
        if(saving&&!(await saving))return;
        if(blocked||pendingRequest){notify('Wait for the pending save to finish before saving again.',true);return;}
        clearTimeout(timer);
        const payload=collect();payload.operation_id=uuid();pendingRequest={payload,snapshot:snapshot(payload),attempted:true};
        // Keep the editor and exact in-memory operation available if recovery
        // storage cannot protect this navigation against an unknown outcome.
        if(!persist()){dirty=true;await saveAutomatically();return;}
        const input=document.createElement('input');input.type='hidden';input.name='record_json';input.value=JSON.stringify(payload);form.append(input);
        const csrf=tokenInput();Array.from(form.elements).forEach(element=>{if(element.name&&element!==input&&element!==csrf)element.disabled=true;});
        nativeSubmit=true;leaving=true;form.submit();
    });
    submitForm.addEventListener('submit',async event=>{
        if(officialSubmit)return;event.preventDefault();clearTimeout(timer);
        if(saving&&!(await saving))return;
        for(let attempt=0;dirty&&attempt<3;attempt++){if(!(await saveAutomatically()))return;}
        if(dirty){notify('Finish editing and wait for the draft to save before submitting.',true);return;}
        if(blocked||version()<1){notify('Save this draft before submitting.',true);return;}
        if(!confirm('Submit this saved record as official production data?'))return;
        try{await refreshCsrf();}catch(error){persist();notify(error.message,true);return;}
        if(saving||dirty||blocked){notify('Finish editing and wait for the draft to save before submitting.',true);return;}
        clearTimeout(timer);
        submitForm.elements.namedItem('version').value=String(version());officialSubmit=true;leaving=true;
        // The original submit event is still being dispatched on the synchronous path.
        // requestSubmit() re-enters that dispatch and can be ignored by the browser.
        HTMLFormElement.prototype.submit.call(submitForm);
    });
    let saved=null;
    try{
        saved=JSON.parse(localStorage.getItem(storageKey)||'null');
        // A native first save redirects before this page can move the new-draft key.
        if(!saved&&version()>0){
            const oldKey=localPrefix+'new',prior=JSON.parse(localStorage.getItem(oldKey)||'null');
            if(prior?.data?.id===id()){saved=prior;localStorage.setItem(storageKey,JSON.stringify(prior));localStorage.removeItem(oldKey);}
        }
    }catch{}
    let staleLocal=false;
    if(saved?.data&&String(saved.data.form_version_id)===named('form_version_id').value&&(version()===0||saved.data.id===id())){
        const pending=pendingFrom(saved),confirmed=version()>0&&(!pending||pending.payload.version<version());
        if((!pending||confirmed)&&snapshot(saved.data)===snapshot(collect())){try{localStorage.removeItem(storageKey);}catch{}saved=null;}
        else{
            staleLocal=Number(saved.data.version)<version();recovery.classList.remove('d-none');
            recovery.querySelector('span').textContent=(staleLocal?'The server has a newer draft. Compare your unsynced changes before restoring. ':'A local draft is available. ')+new Date(saved.saved_at).toLocaleString();
            const details=document.createElement('details'),heading=document.createElement('summary'),list=document.createElement('dl');heading.textContent='Compare local and current values';details.append(heading,list);recovery.append(details);
            const current=collect();let count=0;
            const compare=(local,server,prefix)=>Object.keys({...local,...server}).forEach(key=>{
                if(count>=100||fields.get(key)?.formula||normalizeValue(local?.[key])===normalizeValue(server?.[key]))return;
                const term=document.createElement('dt'),description=document.createElement('dd');term.textContent=prefix+(fields.get(key)?.label||key);description.textContent='Local: '+normalizeValue(local?.[key])+' · Current: '+normalizeValue(server?.[key]);list.append(term,description);count++;
            });
            compare(saved.data.header,current.header,'Header · ');
            tables.forEach(table=>{const local=saved.data.tables?.[table.key]||[],server=current.tables?.[table.key]||[];for(let i=0;i<Math.max(local.length,server.length);i++)compare(local[i]||{},server[i]||{},(table.label||table.key)+' · Row '+(i+1)+' · ');});
        }
    }
    recovery.querySelector('[data-restore-draft]').addEventListener('click',()=>{
        if(!saved?.data)return;
        if(saving){notify('Wait for the current save to finish before restoring a local draft.',true);return;}
        if(version()>0&&saved.data.id!==id()){notify('This page now contains another saved draft. Open the original draft before restoring its local values.',true);return;}
        if(staleLocal&&!confirm('Replace the current entry form with your local values? Review the differences first. The next save will still check for newer server changes.'))return;
        const data=saved.data;
        if(version()===0){named('id').value=data.id;named('version').value=String(data.version||0);submitForm.action=base+'/production/submit/'+encodeURIComponent(data.id);}
        pendingRequest=pendingFrom(saved);
        restoreValues(data);recovery.classList.add('d-none');markDirty();
    });
    recovery.querySelector('[data-discard-draft]').addEventListener('click',()=>{try{localStorage.removeItem(storageKey);}catch{}saved=null;recovery.classList.add('d-none');});
    window.addEventListener('beforeunload',event=>{if(dirty&&!leaving){persist();event.preventDefault();event.returnValue='';}});
    // USB/keyboard scanners enter codes into searchable lot controls. Camera scanning is optional.
    form.querySelectorAll('select[data-lookup="lots"]').forEach(select=>{
        if(!('BarcodeDetector' in window)||!navigator.mediaDevices?.getUserMedia)return;
        const button=document.createElement('button');button.type='button';button.className='btn btn-sm btn-outline-secondary mt-1';button.textContent='Scan QR';button.setAttribute('aria-label','Scan '+select.getAttribute('aria-label'));
        select.after(button);button.addEventListener('click',async()=>{
            const dialog=document.createElement('dialog'),video=document.createElement('video'),close=document.createElement('button');video.autoplay=true;video.playsInline=true;video.style.maxWidth='min(90vw,480px)';close.type='button';close.textContent='Close scanner';close.className='btn btn-secondary d-block mt-2';dialog.append(video,close);document.body.append(dialog);dialog.showModal();let stream,active=true;
            const stop=()=>{active=false;stream?.getTracks().forEach(t=>t.stop());dialog.remove();};close.addEventListener('click',stop);dialog.addEventListener('cancel',stop);
            try{stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:'environment'}});video.srcObject=stream;await video.play();const detector=new BarcodeDetector({formats:['qr_code','code_128','ean_13']});
                const scan=async()=>{if(!active)return;const codes=await detector.detect(video);if(codes.length){const raw=codes[0].rawValue;stop();if(select.tomselect){select.tomselect.focus();select.tomselect.setTextboxValue(raw);select.tomselect.load(raw);}else{setValue(select,raw);markDirty();}}else requestAnimationFrame(scan);};scan().catch(error=>{stop();notify(error.message,true);});
            }catch(error){stop();notify('Camera unavailable. Enter or scan the lot code into the search field.',true);}
        });
    });
    reindex();conditionalVisibility();
    form.inert = submitForm.inert = false;
    form.dataset.documentReady = 'true';
}
document.addEventListener('DOMContentLoaded', () => {
    if (!document.body.hasAttribute('data-offline-worksheet')) initializeDocument();
});
document.addEventListener('ppms:offline-document', event => initializeDocument(event.detail), {once:true});
