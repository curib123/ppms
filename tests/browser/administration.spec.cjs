const {test,expect}=require('./fixtures.cjs');
const {randomUUID}=require('node:crypto');
const password=process.env.PPMS_BROWSER_PASSWORD;

test('account administration creates, suspends and protects accounts',async({page,request})=>{
    if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable accounts.');
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    page.on('dialog',dialog=>dialog.accept());
    const tokenFor=async(email)=>{
        const response=await request.post('/api/v1/auth/login',{data:{email,password}});
        expect(response.ok(),await response.text()).toBeTruthy();
        return {Authorization:'Bearer '+(await response.json()).data.access_token};
    };
    const adminHeaders=await tokenFor('admin@example.test');
    const operatorHeaders=await tokenFor('operator@example.test');
    const me=(await (await request.get('/api/v1/auth/me',{headers:adminHeaders})).json()).data;

    await page.goto('/login');await page.locator('#email').fill('admin@example.test');await page.locator('#password').fill(password);
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    const accountName='ui_auditor_'+randomUUID().slice(0,8);const accountEmail=accountName+'@example.test';
    await page.goto('/administration');
    await expect(page.getByRole('heading',{name:'People & master data',exact:true})).toBeVisible();
    await page.getByRole('link',{name:'Add person',exact:true}).click();
    await expect(page.getByRole('dialog',{name:'Add person'})).toBeVisible();
    await page.locator('#account-username').fill(accountName);await page.locator('#account-email').fill(accountEmail);await page.locator('#account-password').fill(password);
    await page.getByLabel('Production personnel',{exact:true}).uncheck();await page.getByLabel('Auditor',{exact:true}).check();
    await page.getByRole('button',{name:'Create account',exact:true}).click();
    await expect(page.locator('.alert[role="status"]')).toContainText('Account created.');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page).toHaveURL(/\/administration$/);
    await page.locator('#people-grid_wrapper input[type="search"]').fill(accountName);
    await expect(page.locator('#people-grid tbody')).toContainText(accountName);
    await expect(page.locator('#people-grid tbody')).toContainText('Active');
    const masterGrid=await page.request.get('/administration/master/materials/grid');
    expect(masterGrid.ok(),await masterGrid.text()).toBeTruthy();
    expect((await masterGrid.json()).recordsTotal).toBeGreaterThan(0);
    await page.getByRole('row').filter({hasText:accountName}).getByRole('link',{name:'Edit account'}).click();
    await expect(page.getByRole('dialog',{name:'Edit '+accountName})).toBeVisible();
    await expect(page.locator('#account-username')).toHaveValue(accountName);
    await page.locator('input[type="checkbox"][name="enabled"]').uncheck();await page.locator('#account-reason').fill('Browser acceptance suspension.');
    await page.getByRole('button',{name:'Save account',exact:true}).click();
    await expect(page.locator('.alert[role="status"]')).toContainText('Account and department access updated.');
    await expect(page.locator('#people-grid_wrapper input[type="search"]')).toHaveValue(accountName);
    await expect(page.locator('#people-grid tbody')).toContainText('Disabled');
    const editedAccount = page.getByRole('row').filter({hasText:accountName}).getByRole('link',{name:'Edit account'});
    await expect(editedAccount).toBeFocused();
    // Keep a user's later focus choice when the list response arrives slowly.
    const previousEdit = await editedAccount.elementHandle();
    await editedAccount.click();
    await page.locator('#account-reason').fill('Preserve focus while refreshing the list.');
    let releaseRefresh;
    const refreshGate = new Promise(resolve => { releaseRefresh = resolve; });
    const holdRefresh = async route => { await refreshGate; await route.continue(); };
    await page.route('**/administration/users/grid?**', holdRefresh);
    try {
        await page.getByRole('button',{name:'Save account',exact:true}).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await page.getByLabel('Account state',{exact:true}).focus();
        releaseRefresh();
        await expect.poll(() => previousEdit.evaluate(element => element.isConnected)).toBe(false);
        await expect(page.getByLabel('Account state',{exact:true})).toBeFocused();
    } finally {
        releaseRefresh();
        await page.unroute('**/administration/users/grid?**', holdRefresh);
    }
    const suspended=await request.post('/api/v1/auth/login',{data:{email:accountEmail,password}});expect(suspended.status()).toBe(401);
    await page.goto('/administration?user='+me.id);
    await page.getByLabel('Administrator',{exact:true}).uncheck();await page.getByLabel('Quality officer',{exact:true}).check();
    await page.locator('#account-reason').fill('Check self-lockout safeguard.');
    await page.getByRole('button',{name:'Save account',exact:true}).click();
    await expect(page.getByRole('alert')).toContainText('Keep your own administrator access.');
    await page.getByRole('button',{name:'Reload form'}).click();
    await expect(page.getByLabel('Administrator',{exact:true})).toBeChecked();
    expect((await request.get('/api/v1/administration',{headers:operatorHeaders})).status()).toBe(403);
    expect(errors).toEqual([]);
});

test('account changes revoke existing browser sessions and suspended accounts lose access',async({page,request})=>{
    if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable accounts.');
    const adminLogin=await request.post('/api/v1/auth/login',{data:{email:'admin@example.test',password}});
    expect(adminLogin.ok(),await adminLogin.text()).toBeTruthy();
    const headers={Authorization:'Bearer '+(await adminLogin.json()).data.access_token};
    const suffix=randomUUID().slice(0,8);
    const account={username:'session_'+suffix,email:'session_'+suffix+'@example.test',password,groups:['warehouse'],department_ids:[],enabled:true};
    const created=await request.post('/api/v1/administration/users',{headers,data:account});
    expect(created.ok(),await created.text()).toBeTruthy();
    let {id,version}=(await created.json()).data;
    const changedPassword='Changed-session-test-'+suffix+'!2026';
    const signIn=async(secret)=>{
        await page.goto('/login');
        await page.locator('#email').fill(account.email);await page.locator('#password').fill(secret);
        await page.getByRole('button',{name:'Sign in',exact:true}).click();
        await expect(page.getByRole('heading',{name:'Production dashboard',exact:true})).toBeVisible();
    };
    const update=async(changes)=>{
        const response=await request.post('/api/v1/administration/users/'+id,{headers,data:{...account,password:'',version,reason:'Browser session revocation acceptance.',...changes}});
        expect(response.ok(),await response.text()).toBeTruthy();
        version=(await response.json()).data.version;
        Object.assign(account,changes);
    };
    // A warehouse account cannot open forms and configuration; a document controller can.
    await signIn(password);
    const protectedPage=await page.goto('/reports');
    expect(protectedPage.headers()['cache-control']).toContain('no-store');
    await update({password:changedPassword});
    // The old cookie is still in this browser; the next protected request must revoke it.
    await page.goto('/reports');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('alert')).toContainText('Your account changed. Please sign in again.');
    const oldPassword=await request.post('/api/v1/auth/login',{data:{email:account.email,password}});
    expect(oldPassword.status()).toBe(401);
    await signIn(changedPassword);
    await expect(page.getByRole('link',{name:'Forms & configuration',exact:true})).toHaveCount(0);
    expect((await page.request.get('/configuration')).status()).toBe(403);

    await update({groups:['document_controller']});
    await page.goto('/configuration');
    await expect(page).toHaveURL(/\/login$/);
    await signIn(changedPassword);
    await expect(page.getByRole('link',{name:'Forms & configuration',exact:true})).toBeVisible();

    await update({enabled:false});
    await page.goto('/reports');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('button',{name:'Sign in',exact:true})).toBeVisible();
    const suspendedLogin=await request.post('/api/v1/auth/login',{data:{email:account.email,password:changedPassword}});
    expect(suspendedLogin.status()).toBe(401);
});
