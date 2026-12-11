const encoder = new TextEncoder();
const decoder = new TextDecoder();
const random = size => crypto.getRandomValues(new Uint8Array(size));

export const newSalt = () => random(16);

export async function deriveKey(passphrase, salt) {
    const material = await crypto.subtle.importKey('raw', encoder.encode(passphrase), 'PBKDF2', false, ['deriveKey']);
    return crypto.subtle.deriveKey(
        {name: 'PBKDF2', salt, iterations: 600000, hash: 'SHA-256'}, material,
        {name: 'AES-GCM', length: 256}, false, ['encrypt', 'decrypt'],
    );
}

export async function seal(key, binding, data) {
    const iv = random(12);
    const bytes = await crypto.subtle.encrypt(
        {name: 'AES-GCM', iv, additionalData: encoder.encode(binding)}, key, encoder.encode(JSON.stringify(data)),
    );
    return {iv, bytes};
}

export async function unseal(key, binding, envelope) {
    const bytes = await crypto.subtle.decrypt(
        {name: 'AES-GCM', iv: envelope.iv, additionalData: encoder.encode(binding)}, key, envelope.bytes,
    );
    return JSON.parse(decoder.decode(bytes));
}

export function openVault() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open('ppms-offline-production', 1);
        request.onupgradeneeded = () => {
            request.result.createObjectStore('workspaces', {keyPath: 'owner'});
            const entries = request.result.createObjectStore('entries', {keyPath: ['owner', 'id']});
            entries.createIndex('owner', 'owner');
        };
        request.onerror = () => reject(request.error);
        request.onblocked = () => reject(new Error('Close the other PPMS offline tabs and try again.'));
        request.onsuccess = () => {
            const db = request.result;
            db.onversionchange = () => db.close();
            const perform = (store, mode, action) => new Promise((done, fail) => {
                const transaction = db.transaction(store, mode);
                const result = action(transaction.objectStore(store));
                transaction.oncomplete = () => done(result.result);
                transaction.onabort = () => fail(transaction.error ?? result.error);
            });
            resolve({
                workspaces: () => perform('workspaces', 'readonly', store => store.getAll()),
                workspace: owner => perform('workspaces', 'readonly', store => store.get(owner)),
                saveWorkspace: metadata => perform('workspaces', 'readwrite', store => store.put(metadata)),
                entries: owner => perform('entries', 'readonly', store => store.index('owner').getAll(owner)),
                saveEntry: entry => perform('entries', 'readwrite', store => store.put(entry)),
                removeEntry: (owner, id) => perform('entries', 'readwrite', store => store.delete([owner, id])),
            });
        };
    });
}

export function encodeBytes(data) {
    const bytes = new Uint8Array(data);
    let text = '';
    for (let at = 0; at < bytes.length; at += 8192) text += String.fromCharCode(...bytes.subarray(at, at + 8192));
    return btoa(text);
}

export const decodeBytes = data => Uint8Array.from(atob(data), byte => byte.charCodeAt(0));
