const {test,expect}=require('./fixtures.cjs');
const {openProductionChooser}=require('./helpers.cjs');
const {randomUUID}=require('node:crypto');
const password=process.env.PPMS_BROWSER_PASSWORD;

async function openDraft(page,pauseBeforeEditing=false) {
    if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable test users.');
    await page.goto('/login');
    await page.locator('#email').fill('operator@example.test');
    await page.locator('#password').fill(password);
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    await page.getByRole('link',{name:'Production',exact:true}).click();
    await openProductionChooser(page);
    await page.getByRole('link',{name:'Browser receipt',exact:false}).click();
    await expect(page.locator('#record-form')).toHaveAttribute('data-document-ready', 'true');
    // Pause before editing. The margin covers the entire test deadline, so a slow
    // runner cannot advance past the target between the two browser calls.
    if(pauseBeforeEditing)await page.clock.pauseAt(await page.evaluate(()=>Date.now()+60000));
    await page.locator('[name="rows[0][qty]"]').fill('1');
    await page.locator('[name="rows[0][code]"]').fill('AUTOSAVE-'+randomUUID());
}
const saveResponse=response=>new URL(response.url()).pathname==='/production/save'&&response.request().method()==='POST';
const payload=request=>JSON.parse(new URLSearchParams(request.postData()).get('record_json'));
const storedDraft=(page,id)=>page.evaluate(recordId=>Object.keys(localStorage).filter(key=>key.startsWith('ppms:draft:')).map(key=>JSON.parse(localStorage.getItem(key))).find(entry=>entry?.data?.id===recordId)||null,id);

test('autosave recovers from real validation rejection with corrected input and a refreshed token',async({page})=>{
    await openDraft(page);
    const csrf=()=>page.locator('#record-form input[type="hidden"]').evaluateAll(inputs=>inputs.find(input=>!['id','version','form_version_id','operation_id','record_json'].includes(input.name)).value);
    const before=await csrf();
    const rejected=page.waitForResponse(response=>saveResponse(response)&&response.status()===422);
    // Exercise the real controller rejection without changing production validation.
    await page.locator('[name="header[remarks]"]').evaluate(input=>{
        input.value='x'.repeat(2000001);
        input.dispatchEvent(new Event('input',{bubbles:true}));
    });
    const first=await rejected;
    const error=await first.json();
    expect(error.message).toBe('Invalid or oversized draft.');
    expect(error.csrf.hash).not.toBe(before);
    await expect.poll(csrf).toBe(error.csrf.hash);
    await expect(page.locator('#draft-status')).toContainText('Invalid or oversized draft.');
    const firstOperation=payload(first.request()).operation_id;
    const saved=page.waitForResponse(response=>saveResponse(response)&&response.status()===200);
    await page.locator('[name="header[remarks]"]').fill('Corrected after validation rejection');
    const second=await saved;
    const corrected=payload(second.request());
    expect(corrected.operation_id).not.toBe(firstOperation);
    expect(corrected.header.remarks).toBe('Corrected after validation rejection');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('1');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await page.reload();
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Corrected after validation rejection');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('1');
});

test('autosave reconciles a committed response lost in transit before saving newer edits',async({page})=>{
    await openDraft(page);
    const attempts=[];let committed;
    await page.route('**/production/save',async route=>{
        attempts.push(payload(route.request()));
        if(attempts.length===1){
            const response=await route.fetch();
            committed={status:response.status(),body:await response.json()};
            // The database commit and token rotation happened, but the browser sees
            // a network failure. Retrying must not create a second draft/version.
            await route.abort('failed');
        }else await route.continue();
    });
    await page.locator('[name="header[remarks]"]').fill('First committed value');
    await expect(page.locator('#draft-status')).toContainText('Draft kept on this device.');
    expect(committed.status).toBe(200);
    expect(committed.body.version).toBe(1);
    await page.locator('[name="header[remarks]"]').fill('Newer edit after lost response');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('2');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    expect(attempts).toHaveLength(3);
    expect(attempts[1]).toEqual(attempts[0]);
    expect(attempts[2].operation_id).not.toBe(attempts[0].operation_id);
    expect(attempts[2].id).toBe(attempts[0].id);
    expect(attempts[2].version).toBe(1);
    expect(attempts[2].header.remarks).toBe('Newer edit after lost response');
    await page.reload();
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Newer edit after lost response');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('2');
});

test('autosave restores the exact pending operation after reload before saving newer local edits',async({page})=>{
    page.on('dialog',dialog=>dialog.accept());
    await page.clock.install();
    const attempts=[];let committed;
    await page.route('**/production/save',async route=>{
        attempts.push(payload(route.request()));
        if(attempts.length===1){
            const response=await route.fetch();committed=await response.json();
            await route.abort('failed');
        }else await route.continue();
    });
    await openDraft(page);
    await page.locator('[name="header[remarks]"]').fill('Committed before reload');
    await expect(page.locator('#draft-status')).toContainText('Draft kept on this device.');
    expect(committed.version).toBe(1);
    await page.clock.pauseAt(await page.evaluate(()=>Date.now()+60000));
    await page.locator('[name="header[remarks]"]').fill('Newer unsynced value survives reload');
    const local=await storedDraft(page,committed.id);
    expect(local.pending_request).toEqual(attempts[0]);
    expect(local.data.header.remarks).toBe('Newer unsynced value survives reload');
    await page.reload();
    await expect(page.locator('#draft-recovery')).toBeVisible();
    await page.getByRole('button',{name:'Restore draft',exact:true}).click();
    await page.clock.resume();
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('2');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    expect(attempts).toHaveLength(3);
    expect(attempts[1]).toEqual(attempts[0]);
    expect(attempts[2].id).toBe(committed.id);
    expect(attempts[2].operation_id).not.toBe(attempts[0].operation_id);
    expect(attempts[2].version).toBe(1);
    expect(attempts[2].header.remarks).toBe('Newer unsynced value survives reload');
    await expect(page).toHaveURL(new RegExp('/production/record/'+committed.id+'$'));
    expect(await storedDraft(page,committed.id)).toBeNull();
    await page.reload();
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Newer unsynced value survives reload');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('2');
});

test('restoring an older pending receipt retains the newer loaded server version',async({page})=>{
    page.on('dialog',dialog=>dialog.accept());
    const attempts=[];let committed;
    await page.route('**/production/save',async route=>{
        attempts.push(payload(route.request()));
        if(attempts.length===1){
            const response=await route.fetch();committed=await response.json();
            await route.abort('failed');
        }else await route.continue();
    });
    await openDraft(page);
    await page.locator('[name="header[remarks]"]').fill('Local observation to restore');
    await expect(page.locator('#draft-status')).toContainText('Draft kept on this device.');
    // Simulate a subsequent save from another page before reopening this record.
    const token=await page.request.get('/production/draft-token');
    const {csrf}=await token.json();
    const newer={...attempts[0],version:1,operation_id:randomUUID(),header:{...attempts[0].header,remarks:'Newer server observation'}};
    const response=await page.request.post('/production/save',{
        headers:{'X-Requested-With':'XMLHttpRequest',Accept:'application/json'},
        form:{[csrf.name]:csrf.hash,record_json:JSON.stringify(newer)}
    });
    expect(response.status()).toBe(200);expect((await response.json()).version).toBe(2);
    await page.goto('/production/record/'+committed.id);
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('2');
    await expect(page.locator('#draft-recovery')).toContainText('The server has a newer draft');
    await page.getByRole('button',{name:'Restore draft',exact:true}).click();
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('3');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    expect(attempts).toHaveLength(3);
    expect(attempts[1]).toEqual(attempts[0]);
    expect(attempts[2].version).toBe(2);
    expect(attempts[2].header.remarks).toBe('Local observation to restore');
    expect(await storedDraft(page,committed.id)).toBeNull();
    await page.reload();
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Local observation to restore');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('3');
});

test('manual draft save survives a lost committed response and restores without duplication',async({page})=>{
    page.on('dialog',dialog=>dialog.accept());
    await page.clock.install();
    const attempts=[];
    await page.route('**/production/save',async route=>{
        attempts.push(payload(route.request()));
        if(attempts.length===1){
            expect(route.request().headers()['x-requested-with']).toBeUndefined();
            const committed=await route.fetch();expect(committed.ok()).toBeTruthy();
            // A proxy can fail after the native POST and its redirect have committed.
            await route.fulfill({status:503,contentType:'text/html',body:'Save response unavailable'});
        }else await route.continue();
    });
    await openDraft(page,true);
    const newRecordUrl=page.url(),id=await page.locator('#record-form [name="id"]').inputValue();
    await page.locator('[name="header[remarks]"]').fill('Native save recovered after reload');
    await page.getByRole('button',{name:'Save draft',exact:true}).click();
    await expect(page.getByText('Save response unavailable',{exact:true})).toBeVisible();
    const recovery=await storedDraft(page,id);
    expect(recovery.pending_request).toBe(true);
    expect(recovery.data).toEqual(attempts[0]);
    await page.goto(newRecordUrl);
    await expect(page.locator('#draft-recovery')).toBeVisible();
    await page.getByRole('button',{name:'Restore draft',exact:true}).click();
    await page.clock.resume();
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('1');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    expect(attempts).toHaveLength(2);expect(attempts[1]).toEqual(attempts[0]);
    expect(await storedDraft(page,id)).toBeNull();
    await page.reload();
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Native save recovered after reload');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('1');
});

test('local recovery cannot replace an in-flight or already saved different draft',async({page})=>{
    page.on('dialog',dialog=>dialog.accept());await page.clock.install();
    const attempts=[];let releaseSecond;
    const secondGate=new Promise(resolve=>{releaseSecond=resolve;});
    await page.route('**/production/save',async route=>{
        attempts.push(payload(route.request()));
        if(attempts.length===1){await route.fetch();await route.abort('failed');}
        else if(attempts.length===2){await secondGate;await route.continue();}
        else await route.continue();
    });
    await openDraft(page);
    await page.locator('[name="header[remarks]"]').fill('Original local draft A');
    await expect(page.locator('#draft-status')).toContainText('Draft kept on this device.');
    await page.reload();
    await expect(page.locator('#draft-recovery')).toBeVisible();
    await page.clock.pauseAt(await page.evaluate(()=>Date.now()+60000));
    const secondId=await page.locator('#record-form [name="id"]').inputValue();
    expect(secondId).not.toBe(attempts[0].id);
    await page.locator('[name="rows[0][qty]"]').fill('1');
    await page.locator('[name="rows[0][code]"]').fill('RECOVERY-B-'+randomUUID());
    await page.locator('[name="header[remarks]"]').fill('Separate draft B');
    await page.clock.resume();
    await expect.poll(()=>attempts.length).toBe(2);
    try{
        await page.getByRole('button',{name:'Restore draft',exact:true}).click();
        await expect(page.locator('#draft-status')).toContainText('Wait for the current save');
        await expect(page.locator('#record-form [name="id"]')).toHaveValue(secondId);
        await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Separate draft B');
    }finally{releaseSecond();}
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('1');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await page.getByRole('button',{name:'Restore draft',exact:true}).click();
    await expect(page.locator('#draft-status')).toContainText('another saved draft');
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Separate draft B');
    expect(attempts).toHaveLength(2);
    await page.reload();
    await expect(page.locator('#record-form [name="id"]')).toHaveValue(secondId);
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Separate draft B');
});

test('storage failure keeps manual saves in the editor and preserves exact in-memory retries',async({page})=>{
    page.on('dialog',dialog=>dialog.accept());
    await page.clock.install();await openDraft(page,true);
    await page.evaluate(()=>{
        window.rejectDraftStorage=true;
        const write=Storage.prototype.setItem;
        Storage.prototype.setItem=function(key,value){
            if(window.rejectDraftStorage&&String(key).startsWith('ppms:draft:'))throw new DOMException('Test quota exhausted','QuotaExceededError');
            return write.call(this,key,value);
        };
    });
    const attempts=[];let committed,releaseFirst;
    const firstGate=new Promise(resolve=>{releaseFirst=resolve;});
    await page.route('**/production/save',async route=>{
        attempts.push(payload(route.request()));
        if(attempts.length===1){
            // Native navigation must fall back to AJAX when recovery cannot be stored.
            expect(route.request().headers()['x-requested-with']).toBe('XMLHttpRequest');
            const response=await route.fetch();expect(response.ok()).toBeTruthy();committed=await response.json();
            await firstGate;await route.abort('failed');
        }else await route.continue();
    });
    await page.locator('[name="header[remarks]"]').fill('Commit while local storage is unavailable');
    await expect(page.locator('#draft-status')).toContainText('Local recovery is unavailable');
    const draftUrl=page.url();
    try{
        await page.getByRole('button',{name:'Save draft',exact:true}).click();
        await expect.poll(()=>committed?.version).toBe(1);
        await expect(page.locator('#draft-status')).toContainText('Saving draft');
        await expect(page.locator('#draft-status')).toContainText('Keep this page open');
        await expect(page).toHaveURL(draftUrl);
    }finally{releaseFirst();}
    await expect(page.locator('#draft-status')).not.toContainText('Saving draft');
    await expect(page.locator('#draft-status')).toContainText('Local recovery is unavailable');
    await expect(page.locator('#draft-status')).not.toContainText('Draft kept on this device');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('0');
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Commit while local storage is unavailable');
    await page.evaluate(()=>{window.rejectDraftStorage=false;});
    await page.locator('[name="header[remarks]"]').fill('Newer edit after storage becomes available');
    await page.clock.resume();
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('2');
    await expect(page.locator('#draft-status')).toContainText('Draft saved');
    await expect(page.locator('#draft-status')).not.toContainText('Local recovery is unavailable');
    expect(attempts).toHaveLength(3);expect(attempts[1]).toEqual(attempts[0]);
    expect(attempts[2].id).toBe(committed.id);expect(attempts[2].version).toBe(1);
    expect(attempts[2].operation_id).not.toBe(attempts[0].operation_id);
    expect(attempts[2].header.remarks).toBe('Newer edit after storage becomes available');
    expect(await storedDraft(page,committed.id)).toBeNull();
    await page.reload();
    await expect(page.locator('[name="header[remarks]"]')).toHaveValue('Newer edit after storage becomes available');
    await expect(page.locator('#record-form [name="version"]')).toHaveValue('2');
});

test('manual save and official submission refresh a token rotated by another session request',async({page})=>{
    page.on('dialog',dialog=>dialog.accept());
    await page.clock.install();await openDraft(page,true);
    const rotateToken=async()=>{
        const current=await page.request.get('/production/draft-token',{headers:{Accept:'application/json'}});
        expect(current.ok()).toBeTruthy();
        const {csrf}=await current.json();
        // A separate request in the same browser session rotates the token while
        // the open document retains its old one, as another editing tab would.
        const rejected=await page.request.post('/production/save',{
            headers:{'X-Requested-With':'XMLHttpRequest',Accept:'application/json'},
            form:{[csrf.name]:csrf.hash,record_json:'{}'}
        });
        expect(rejected.status()).toBe(422);
        expect((await rejected.json()).csrf.hash).not.toBe(csrf.hash);
    };
    await rotateToken();
    await page.getByRole('button',{name:'Save draft',exact:true}).click();
    await expect(page.getByText('Draft saved.',{exact:true})).toBeVisible();
    const id=await page.locator('#record-form [name="id"]').inputValue();
    await expect.poll(()=>storedDraft(page,id)).toBeNull();
    await page.clock.resume();
    await rotateToken();
    await page.getByRole('button',{name:'Submit saved record',exact:true}).click();
    await expect(page.getByText('Submitted. Production data is official.',{exact:true})).toBeVisible();
});
