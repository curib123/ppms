import { deriveKey, newSalt, openVault, seal, unseal, encodeBytes, decodeBytes } from './offline-vault.js?ppms-offline';

const root = new URL('../', import.meta.url);
const el = id => document.getElementById(id);
const validId = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;
const formatter = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit',
});
const plantDateTime = () => formatter.format(new Date()).replace(' ', 'T');
let vault;
let workspace;
let syncing = false;
let editing = false;
let checkingSignIn = false;

class SignInRequired extends Error {}

function message(text, error = false) {
    const notice = el('offline-message');
    el('offline-status').textContent = text;
    notice.classList.toggle('alert-info', !error);
    notice.classList.toggle('alert-warning', error);
}

function showProblem(error) {
    if (error instanceof SignInRequired) el('offline-sign-in').hidden = false;
    message(error.message, true);
}

function bindForm(id, action) {
    el(id).addEventListener('submit', async event => {
        event.preventDefault();
        const button = event.currentTarget.querySelector('button');
        if (button.disabled) return;
        button.disabled = true;
        try { await action(); }
        catch (error) { showProblem(error); }
        finally { button.disabled = false; }
    });
}

async function request(path, options = {}) {
    let response;
    try {
        response = await fetch(new URL(path, root), {
            ...options, credentials: 'same-origin', redirect: 'manual', cache: 'no-store', signal: AbortSignal.timeout(10000),
            headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
        });
    } catch {
        throw new Error('PPMS is unreachable. Saved records remain on this device.');
    }
    if (response.type === 'opaqueredirect' || response.status === 401) {
        const account = workspace ? ' as ' + workspace.pack.name : '';
        throw new SignInRequired('Sign in to PPMS' + account + ' in the new tab, then return here. Saved records stay on this device.');
    }
    const answer = await response.json().catch(() => null);
    if (!response.ok || !answer) {
        const error = new Error(answer?.message || 'PPMS is unavailable. Your local records are still on this device.');
        error.status = response.status;
        throw error;
    }
    return answer;
}

async function onlineAccess(expected = null) {
    let access;
    try {
        access = await request('production/offline-access');
    } catch (error) {
        if (error.status === 403) {
            const account = expected ? ' as ' + expected.name : ' with an account that has Offline Production access';
            throw new SignInRequired('This PPMS account cannot use Offline Production. Sign out in the new tab and sign in' + account + '.');
        }
        throw error;
    }
    if (expected && access.owner !== expected.owner) {
        throw new SignInRequired('This workspace belongs to ' + expected.name
            + '. Sign out of the other PPMS account in the new tab, then sign in as ' + expected.name + '.');
    }
    el('offline-sign-in').hidden = true;
    return access;
}

function checkPack(pack, owner) {
    if (!/^[0-9a-f]{64}$/.test(pack.owner) || (owner && owner !== pack.owner) || !Array.isArray(pack.forms)
        || !pack.lookups || !Number.isFinite(pack.preparedAt)) {
        throw new Error('The assigned forms belong to another account or could not be read.');
    }
    return pack;
}

async function revealAccounts() {
    const accounts = await vault.workspaces();
    el('offline-account').replaceChildren(...accounts.map(account => new Option(account.name, account.owner)));
    el('offline-unlock').hidden = accounts.length === 0;
    el('offline-setup').open = accounts.length === 0;
    el('offline-access').hidden = false;
}

async function openWorkspace(metadata, key, pack) {
    const diskEntries = await vault.entries(metadata.owner);
    const entries = await Promise.all(diskEntries.map(row => unseal(key, metadata.owner + ':' + row.id, row.payload)));
    workspace = {metadata, key, pack, entries: new Map(entries.map(entry => [entry.record.id, entry]))};
    el('offline-access').hidden = true;
    el('offline-workspace').hidden = false;
    render();
}

async function prepare() {
    const input = el('new-offline-passphrase');
    const passphrase = input.value;
    try {
        if (passphrase.length < 12 || passphrase !== el('confirm-offline-passphrase').value) {
            throw new Error('Enter the same offline passphrase in both fields.');
        }
        message('Downloading assigned forms.');
        await onlineAccess();
        const pack = checkPack(await request('production/offline-pack'));
        if (await vault.workspace(pack.owner)) throw new Error('Unlock the saved workspace to refresh its assigned forms.');
        const salt = newSalt();
        const key = await deriveKey(passphrase, salt);
        const payload = await seal(key, pack.owner, pack);
        const metadata = {owner: pack.owner, name: pack.name, salt, payload};
        await vault.saveWorkspace(metadata);
        await openWorkspace(metadata, key, pack);
        navigator.storage?.persist?.().catch(() => {});
        message(pack.forms.length ? 'This device is ready for offline production.' : 'No production forms are assigned to this account.');
    } finally {
        el('offline-prepare').reset();
    }
}

async function unlock() {
    const input = el('unlock-passphrase');
    const passphrase = input.value;
    input.value = '';
    const metadata = await vault.workspace(el('offline-account').value);
    const key = await deriveKey(passphrase, metadata.salt);
    let pack;
    try { pack = checkPack(await unseal(key, metadata.owner, metadata.payload), metadata.owner); }
    catch { throw new Error('The offline passphrase was incorrect or the workspace was unreadable.'); }
    await openWorkspace(metadata, key, pack);
    message('Workspace unlocked.');
    if (navigator.onLine) sync();
}

function render() {
    if (!workspace) return;
    const {pack, entries} = workspace;
    const choices = el('offline-form');
    const selected = choices.value;
    choices.replaceChildren(...pack.forms.map(form => new Option(form.label, form.id)));
    if (pack.forms.some(form => String(form.id) === selected)) choices.value = selected;
    el('offline-owner').textContent = pack.name;
    el('offline-validity').textContent = 'Forms downloaded '
        + new Date(pack.preparedAt).toLocaleString('en-PH', {timeZone: 'Asia/Manila'})
        + ' (Manila). Refresh when PPMS is available for the latest forms and lots.';
    el('offline-new').querySelector('button').disabled = !pack.forms.length;
    el('offline-sync').disabled = syncing || ![...entries.values()].some(entry => entry.status === 'queued');
    el('offline-lock').disabled = syncing;
    const labels = {draft: 'Saved here', queued: 'Waiting to upload', attention: 'Needs attention', submitted: 'Accepted by PPMS'};
    const list = el('offline-records');
    list.replaceChildren();
    if (!entries.size) {
        const empty = document.createElement('li');
        empty.className = 'list-group-item';
        empty.textContent = 'No offline records yet.';
        list.append(empty);
    }
    for (const entry of [...entries.values()].sort((a, b) => b.updatedAt - a.updatedAt)) {
        const row = document.createElement('li');
        row.className = 'list-group-item d-flex flex-wrap align-items-center justify-content-between gap-2';
        const label = document.createElement('div');
        const title = document.createElement('strong');
        title.textContent = entry.label;
        const detail = document.createElement('div');
        detail.textContent = [entry.record.production_date, labels[entry.status], entry.error].filter(Boolean).join(' · ');
        label.append(title, detail);
        const actions = document.createElement('div');
        actions.className = 'd-flex flex-wrap gap-2';
        const form = pack.forms.find(item => item.id === entry.record.form_version_id);
        if (form && ['draft', 'attention'].includes(entry.status)) {
            actions.append(actionButton('Edit record', () => openEditor(form, entry)));
        }
        if (entry.status === 'submitted') {
            const view = document.createElement('a');
            view.className = 'btn btn-sm btn-outline-primary';
            view.href = new URL('production/record/' + entry.record.id, root);
            view.textContent = 'Open online';
            actions.append(view, actionButton('Resend after restore', async () => {
                await persistEntry({...entry, status: 'queued'});
                render();
                if (navigator.onLine) sync();
            }));
        }
        if (entry.status !== 'queued') actions.append(actionButton('Discard local copy', async () => {
            if (!confirm('Discard this record from this browser?')) return;
            await vault.removeEntry(pack.owner, entry.record.id);
            entries.delete(entry.record.id);
            render();
        }));
        row.append(label, actions);
        list.append(row);
    }
}

function actionButton(label, action) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-sm btn-outline-secondary';
    button.textContent = label;
    button.addEventListener('click', async () => {
        button.disabled = true;
        try { await action(); }
        catch (error) { message(error.message, true); }
        finally { button.disabled = false; }
    });
    return button;
}

async function persistEntry(entry) {
    const {key, pack, entries} = workspace;
    const id = entry.record.id;
    const payload = await seal(key, pack.owner + ':' + id, entry);
    await vault.saveEntry({owner: pack.owner, id, payload});
    entries.set(id, entry);
}

function openEditor(form, entry = null) {
    if (editing) return;
    const id = entry?.record.id ?? crypto.randomUUID();
    const lookups = workspace.pack.lookups;
    const frame = document.createElement('iframe');
    frame.title = form.label;
    frame.className = 'w-100 border-0';
    frame.style.height = 'max(480px, calc(100dvh - 180px))';
    frame.allowFullscreen = true;
    const editor = el('offline-editor');
    editing = true;
    el('offline-workspace').hidden = true;
    editor.hidden = false;
    frame.addEventListener('load', () => {
        const doc = frame.contentDocument;
        const documentHost = doc?.getElementById('offline-document');
        if (!documentHost) {
            frame.remove();
            editing = false;
            editor.hidden = true;
            el('offline-workspace').hidden = false;
            message('The cached worksheet could not load. Reopen this workspace while online.', true);
            return;
        }
        documentHost.innerHTML = form.html;
        documentHost.querySelectorAll('form').forEach(element => { element.action = 'about:blank'; });
        const now = plantDateTime();
        doc.dispatchEvent(new CustomEvent('ppms:offline-document', {detail: {
            id, initial: entry?.record, now, today: now.slice(0, 10),
            lookup: (select, query, value) => {
                const options = lookups[select.dataset.lookup] ?? [];
                if (value) return options.filter(option => option.value === value);
                const term = query.trim().toLowerCase();
                const material = select.dataset.materialId;
                const date = plantDateTime().slice(0, 10);
                return options.filter(option => (!material || option.materialId === material)
                    && (!option.expiresOn || option.expiresOn >= date) && option.label.toLowerCase().includes(term)).slice(0, 100);
            },
            save: async (record, queued) => {
                if (JSON.stringify(record).length > 2000000) throw new Error('This record is too large to upload to PPMS.');
                if (queued) record.operation_id = crypto.randomUUID();
                await persistEntry({record, label: form.label, updatedAt: Date.now(), status: queued ? 'queued' : 'draft',
                    submit_operation_id: queued ? crypto.randomUUID() : null});
            },
            close: () => {
                frame.remove();
                editing = false;
                editor.hidden = true;
                el('offline-workspace').hidden = false;
                render();
                if (navigator.onLine) sync();
            },
        }}));
        const back = doc.querySelector('.record-back');
        back.textContent = 'Offline records';
        back.setAttribute('aria-label', 'Back to offline records');
    }, {once: true});
    frame.src = new URL('offline-worksheet.html', root);
    editor.append(frame);
}

async function sync(manual = false) {
    if (!workspace || syncing) return;
    const {pack, entries} = workspace;
    const outbound = [...entries.values()].filter(entry => entry.status === 'queued').sort((a, b) => a.updatedAt - b.updatedAt);
    if (!outbound.length) return;
    syncing = true;
    render();
    let accepted = 0;
    let attention = 0;
    try {
        for (const entry of outbound) {
            const access = await onlineAccess(pack);
            const payload = {owner: pack.owner, record: entry.record, submit_operation_id: entry.submit_operation_id};
            try {
                const answer = await request('production/offline-replay', {
                    method: 'POST', body: new URLSearchParams({[access.csrf.name]: access.csrf.hash, entry: JSON.stringify(payload)}),
                });
                if (answer.record?.id !== entry.record.id || answer.record.status !== 'submitted') {
                    throw new Error('The upload could not be confirmed. Retry to check its status.');
                }
                await persistEntry({...entry, status: 'submitted', error: null});
                accepted++;
            } catch (error) {
                if (![409, 422].includes(error.status)) throw error;
                await persistEntry({...entry, status: 'attention', error: error.message});
                attention++;
            }
        }
        message(accepted + ' accepted by PPMS. ' + attention + ' need attention.', attention > 0);
    } catch (error) {
        if (error instanceof SignInRequired || manual || accepted > 0 || attention > 0) showProblem(error);
    } finally {
        syncing = false;
        render();
    }
}

async function refresh() {
    const old = workspace;
    await onlineAccess(old.pack);
    const pack = checkPack(await request('production/offline-pack'), old.pack.owner);
    const payload = await seal(old.key, pack.owner, pack);
    await vault.saveWorkspace({...old.metadata, payload});
    old.pack = pack;
    render();
    message('Assigned forms and reference lists refreshed.');
}

async function downloadRecovery() {
    const {metadata, key, pack, entries} = workspace;
    const encrypted = await seal(key, pack.owner + ':recovery-v1', [...entries.values()]);
    const file = {version: 1, owner: pack.owner, salt: encodeBytes(metadata.salt),
        iv: encodeBytes(encrypted.iv), bytes: encodeBytes(encrypted.bytes)};
    const url = URL.createObjectURL(new Blob([JSON.stringify(file)], {type: 'application/json'}));
    const link = document.createElement('a');
    link.href = url;
    link.download = 'PPMS-offline-records-' + plantDateTime().slice(0, 10) + '.json';
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

async function importRecovery() {
    const input = el('offline-file-passphrase');
    try {
        const file = el('offline-file').files[0];
        if (!file || file.size > 64000000) throw new Error('Choose a recovery file smaller than 64 MB.');
        const source = JSON.parse(await file.text());
        if (source.version !== 1 || source.owner !== workspace.pack.owner) {
            throw new Error('This recovery file belongs to a different PPMS account or format.');
        }
        const key = await deriveKey(input.value, decodeBytes(source.salt));
        let saved;
        try {
            saved = await unseal(key, source.owner + ':recovery-v1',
                {iv: decodeBytes(source.iv), bytes: decodeBytes(source.bytes)});
        } catch {
            throw new Error('The recovery passphrase was incorrect or the file was unreadable.');
        }
        if (!Array.isArray(saved) || saved.some(entry => !validId.test(entry.record?.id)
            || entry.record.version !== 0 || !Number.isInteger(entry.record.form_version_id)
            || !['draft', 'queued', 'attention', 'submitted'].includes(entry.status)
            || (entry.status !== 'draft' && !validId.test(entry.submit_operation_id)))) {
            throw new Error('The recovery file contains an invalid record.');
        }
        let restored = 0;
        for (const entry of saved) {
            if (workspace.entries.has(entry.record.id)) continue;
            await persistEntry(entry);
            restored++;
        }
        render();
        message(restored + ' records restored. Existing local records were kept.');
    } finally {
        el('offline-import').reset();
    }
}

async function resumeOnlineWork() {
    if (!navigator.onLine || checkingSignIn || syncing) return;
    if (workspace && [...workspace.entries.values()].some(entry => entry.status === 'queued')) {
        await sync();
        return;
    }

    const signingIn = !el('offline-sign-in').hidden;
    checkingSignIn = true;
    try {
        await onlineAccess(workspace?.pack);
        if (signingIn) {
            message(workspace ? 'Signed in to PPMS.' : 'Signed in to PPMS. Download your assigned forms to prepare this device.');
        }
    } catch (error) {
        if (error instanceof SignInRequired) showProblem(error);
    } finally {
        checkingSignIn = false;
    }
}

async function start() {
    if (!isSecureContext || !navigator.serviceWorker || !navigator.locks || !crypto.subtle) {
        message('Offline production needs a supported browser on HTTPS or localhost.', true);
        return;
    }
    let registration = await navigator.serviceWorker.getRegistration(root);
    registration ??= await navigator.serviceWorker.register(new URL('offline-worker.js', root));
    if (navigator.onLine) registration.update().catch(() => {});
    await navigator.serviceWorker.ready;
    await navigator.locks.request('ppms-offline-production', {ifAvailable: true}, async lock => {
        if (!lock) {
            message('Offline production is already open in another tab. Close that tab and reopen this page.', true);
            return;
        }
        vault = await openVault();
        await revealAccounts();
        message('Unlock a saved workspace or prepare this device while signed in.');
        bindForm('offline-prepare', prepare);
        bindForm('offline-unlock', unlock);
        bindForm('offline-import', importRecovery);
        bindForm('offline-new', () => {
            const form = workspace.pack.forms.find(item => String(item.id) === el('offline-form').value);
            if (form) openEditor(form);
        });
        el('offline-sync').addEventListener('click', () => sync(true));
        el('offline-refresh').addEventListener('click', () => refresh().catch(showProblem));
        el('offline-export').addEventListener('click', () => downloadRecovery().catch(error => message(error.message, true)));
        el('offline-lock').addEventListener('click', async () => {
            if (syncing) return;
            workspace = null;
            el('offline-workspace').hidden = true;
            el('offline-records').replaceChildren();
            await revealAccounts();
            message('Workspace locked.');
        });
        window.addEventListener('online', resumeOnlineWork);
        window.addEventListener('focus', resumeOnlineWork);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) resumeOnlineWork();
        });
        setInterval(() => { if (navigator.onLine) sync(); }, 30000);
        resumeOnlineWork();
        // Keep a single tab in charge of the encrypted records while this page is open.
        await new Promise(resolve => window.addEventListener('pagehide', resolve, {once: true}));
    });
}

window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
start().catch(error => message('Offline production could not start. ' + error.message, true));
