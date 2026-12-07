// Shared helpers for the browser acceptance specs. They sign in through the real sign-in page, call the
// real REST API with a bearer token and drive the same Tom Select pickers people use.
const {expect}=require('@playwright/test');
const {randomUUID}=require('node:crypto');
const password=process.env.PPMS_BROWSER_PASSWORD;

/** Today in the plant's time zone (Asia/Manila), moved by a number of days. */
function plantDate(offsetDays=0){
    const parts=Object.fromEntries(new Intl.DateTimeFormat('en',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()).map(part=>[part.type,part.value]));
    return new Date(Date.UTC(Number(parts.year),Number(parts.month)-1,Number(parts.day)+offsetDays)).toISOString().slice(0,10);
}

async function signIn(page,email){
    if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be set for disposable test users.');
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Production dashboard'})).toBeVisible();
}

/** A bearer-token session. `get`/`post` demand success; `raw` returns the response whatever its status. */
async function apiAs(request,email){
    const login=await request.post('/api/v1/auth/login',{data:{email,password}});
    expect(login.ok(),await login.text()).toBeTruthy();
    const headers={Authorization:'Bearer '+(await login.json()).data.access_token};
    const data=async response=>(await response.json()).data;
    return {
        headers,
        me:async()=>data(await request.get('/api/v1/auth/me',{headers})),
        get:async(path,params)=>{const response=await request.get(path,{headers,params});expect(response.ok(),await response.text()).toBeTruthy();return data(response);},
        post:async(path,body)=>{const response=await request.post(path,{headers,data:body});expect(response.ok(),await response.text()).toBeTruthy();return data(response);},
        raw:{get:(path,params)=>request.get(path,{headers,params}),post:(path,body)=>request.post(path,{headers,data:body})},
    };
}

async function formVersion(api,key){
    const template=(await api.get('/api/v1/templates')).find(item=>item.template_key===key);
    expect(template,'The browser fixture form '+key+' is missing. Run php spark ppm:browser-fixture.').toBeTruthy();
    return Number(template.id);
}

/** Saves and submits a production record; returns the submitted record. */
async function submitRecord(api,form,rows,header={}){
    const id=randomUUID();
    const draft=await api.post('/api/v1/records',{id,operation_id:randomUUID(),form_version_id:form,production_date:plantDate(),header,rows});
    return api.post(`/api/v1/records/${id}/submit`,{operation_id:randomUUID(),version:draft.version});
}

/** Tries to use a lot in a production record and returns the response of the step that decided. */
async function useLot(api,form,lot,quantity='1',outputCode='USE-'+randomUUID().slice(0,8).toUpperCase()){
    const id=randomUUID();
    const draft=await api.raw.post('/api/v1/records',{id,operation_id:randomUUID(),form_version_id:form,production_date:plantDate(),header:{},rows:[{source:lot,qty:quantity,code:outputCode}]});
    if(!draft.ok())return draft;
    return api.raw.post(`/api/v1/records/${id}/submit`,{operation_id:randomUUID(),version:(await draft.json()).data.version});
}

async function findLot(api,code){
    const found=await api.get('/api/v1/traceability/search',{code});
    expect(found,'Lot '+code+' was not found.').toHaveLength(1);
    return found[0];
}

/** Receives a new lot of the QA browser material and returns its id and code. */
async function receiveLot(api,form,quantity='10'){
    const code='BQA-'+randomUUID().slice(0,8).toUpperCase();
    await submitRecord(api,form,[{qty:quantity,code}]);
    return {code,id:(await findLot(api,code)).id};
}

/** Picks a value in a Tom Select remote lookup inside `scope`. */
async function selectReference(scope,name,term){
    const native=scope.locator(`select[name="${name}"]`);
    const wrapper=native.locator('..').locator('.ts-wrapper');
    await wrapper.locator('.ts-control').click();
    await wrapper.locator('.ts-control input:not(.items-placeholder), .ts-dropdown input.dropdown-input').first().fill(term);
    await wrapper.locator('.ts-dropdown .option:visible').filter({hasText:term}).first().click();
    await expect(native).not.toHaveValue('');
}

/** Searches a server-side grid and waits for the filtered result. */
async function searchGrid(page,gridId,term){
    const search=page.locator(`#${gridId}_wrapper input[type="search"]`);
    await search.fill(term);
    return page.locator(`#${gridId} tbody tr`).filter({hasText:term});
}

module.exports={password,plantDate,signIn,apiAs,formVersion,submitRecord,useLot,findLot,receiveLot,selectReference,searchGrid};
