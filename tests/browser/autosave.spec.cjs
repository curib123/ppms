const {test,expect}=require('@playwright/test');
const {randomUUID}=require('node:crypto');
const password=process.env.PPMS_BROWSER_PASSWORD;

async function openDraft(page) {
    if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable test users.');
    await page.goto('/login');
    await page.locator('#email').fill('operator@example.test');
    await page.locator('#password').fill(password);
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    await page.getByRole('link',{name:'Production',exact:true}).click();
    await page.getByRole('link',{name:'Browser receipt',exact:false}).click();
    await page.locator('[name="rows[0][qty]"]').fill('1');
    await page.locator('[name="rows[0][code]"]').fill('AUTOSAVE-'+randomUUID());
}
const saveResponse=response=>new URL(response.url()).pathname==='/production/save'&&response.request().method()==='POST';
const payload=request=>JSON.parse(new URLSearchParams(request.postData()).get('record_json'));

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

test('manual save and official submission refresh a token rotated by another session request',async({page})=>{
    page.on('dialog',dialog=>dialog.accept());
    await openDraft(page);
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
    await rotateToken();
    await page.getByRole('button',{name:'Submit saved record',exact:true}).click();
    await expect(page.getByText('Submitted. Production data is official.',{exact:true})).toBeVisible();
});
