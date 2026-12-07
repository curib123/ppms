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
    await page.goto('/administration#account-editor');
    await expect(page.getByRole('heading',{name:'People & master data',exact:true})).toBeVisible();
    await page.locator('#account-username').fill(accountName);await page.locator('#account-email').fill(accountEmail);await page.locator('#account-password').fill(password);
    await page.getByLabel('Production personnel',{exact:true}).uncheck();await page.getByLabel('Auditor',{exact:true}).check();
    await page.getByRole('button',{name:'Create account',exact:true}).click();
    await expect(page.locator('.alert[role="status"]')).toContainText('Account created.');
    await expect(page.locator('#account-username')).toHaveValue(accountName);
    await page.locator('#people-grid_wrapper input[type="search"]').fill(accountName);
    await expect(page.locator('#people-grid tbody')).toContainText(accountName);
    await expect(page.locator('#people-grid tbody')).toContainText('Active');
    const masterGrid=await page.request.get('/administration/master/materials/grid');
    expect(masterGrid.ok(),await masterGrid.text()).toBeTruthy();
    expect((await masterGrid.json()).recordsTotal).toBeGreaterThan(0);
    const accountId=new URL(page.url()).searchParams.get('user');expect(accountId).toBeTruthy();
    await page.locator('input[type="checkbox"][name="enabled"]').uncheck();await page.locator('#account-reason').fill('Browser acceptance suspension.');
    await page.getByRole('button',{name:'Save account',exact:true}).click();
    await expect(page.locator('.alert[role="status"]')).toContainText('Account and department access updated.');
    await page.locator('#people-grid_wrapper input[type="search"]').fill(accountName);
    await expect(page.locator('#people-grid tbody')).toContainText('Disabled');
    const suspended=await request.post('/api/v1/auth/login',{data:{email:accountEmail,password}});expect(suspended.status()).toBe(401);
    await page.goto('/administration?user='+me.id);
    await page.getByLabel('Administrator',{exact:true}).uncheck();await page.getByLabel('Quality officer',{exact:true}).check();
    await page.locator('#account-reason').fill('Check self-lockout safeguard.');
    await page.getByRole('button',{name:'Save account',exact:true}).click();
    await expect(page.getByRole('alert')).toContainText('Keep your own administrator access.');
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
    // Warehouse personnel work assigned corrective actions, so the quality page is theirs; an auditor's is not.
    await signIn(password);
    await expect(page.getByRole('link',{name:'Quality assurance',exact:true})).toBeVisible();
    const protectedPage=await page.goto('/quality');
    expect(protectedPage.headers()['cache-control']).toContain('no-store');
    await update({password:changedPassword});
    // The old cookie is still in this browser; the next protected request must revoke it.
    await page.goto('/quality');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('alert')).toContainText('Your account changed. Please sign in again.');
    const oldPassword=await request.post('/api/v1/auth/login',{data:{email:account.email,password}});
    expect(oldPassword.status()).toBe(401);
    await signIn(changedPassword);
    await expect(page.getByRole('link',{name:'Quality assurance',exact:true})).toBeVisible();

    await update({groups:['auditor']});
    await page.goto('/quality');
    await expect(page).toHaveURL(/\/login$/);
    await signIn(changedPassword);
    await expect(page.getByRole('link',{name:'Quality assurance',exact:true})).toHaveCount(0);
    expect((await page.request.get('/quality')).status()).toBe(403);

    await update({enabled:false});
    await page.goto('/reports');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('button',{name:'Sign in',exact:true})).toBeVisible();
    const suspendedLogin=await request.post('/api/v1/auth/login',{data:{email:account.email,password:changedPassword}});
    expect(suspendedLogin.status()).toBe(401);
});
