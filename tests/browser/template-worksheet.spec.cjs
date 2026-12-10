const {randomUUID}=require('node:crypto');
const {test,expect}=require('./fixtures.cjs');
const {openProductionChooser}=require('./helpers.cjs');

async function loginAdmin(page) {
    const password=process.env.PPMS_BROWSER_PASSWORD;
    if(!password)throw new Error('PPMS_BROWSER_PASSWORD must be configured for the disposable test accounts.');
    await page.goto('/login');
    await page.locator('#email').fill('admin@example.test');
    await page.locator('#password').fill(password);
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    await expect(page.getByRole('heading',{name:'Production dashboard'})).toBeVisible();
}

test('a new worksheet accepts Excel headings and publishes their field definitions',async({page})=>{
    const errors=[];
    page.on('pageerror',error=>errors.push(error.message));
    page.on('dialog',dialog=>dialog.accept());
    await loginAdmin(page);

    await page.goto('/configuration?create=1');
    const suffix=randomUUID().slice(0,8);
    const title='2026 Worksheet '+suffix;
    await page.locator('#template-title').fill(title);
    await page.locator('#template-document').fill('SHEET-'+suffix);
    await expect(page.locator('#template-key')).toHaveValue('form_2026_worksheet_'+suffix);
    const department=page.locator('#template-department');
    await department.evaluate(select=>{
        const value=Array.from(select.options).find(option=>option.value&&!option.disabled).value;
        if(select.tomselect)select.tomselect.setValue(value);
        else {
            select.value=value;
            select.dispatchEvent(new Event('change',{bubbles:true}));
        }
    });
    await page.getByRole('tab',{name:'Design worksheet',exact:true}).click();

    const production=page.locator('.template-worksheet-section').filter({
        has:page.getByRole('heading',{name:'Production rows',exact:true}),
    });
    const documentFields=page.locator('.template-worksheet-section').filter({
        has:page.getByRole('heading',{name:'Document fields',exact:true}),
    });
    await documentFields.getByText('Paste headings from Excel',{exact:true}).click();
    await documentFields.getByLabel('Headings',{exact:true}).fill('Shift\nSite');
    await documentFields.getByRole('button',{name:'Add headings',exact:true}).click();
    await expect(documentFields.getByLabel('Field name, Document fields, row 2',{exact:true})).toHaveValue('Site');
    await production.getByText('Paste headings from Excel',{exact:true}).click();
    await production.getByLabel('Headings',{exact:true}).fill('Lot\tWeight\r\nA\t5');
    await production.getByRole('button',{name:'Add headings',exact:true}).click();
    await expect(page.locator('#builder-sheet-status')).toContainText('one row or one column');
    await expect(production.locator('[data-worksheet-name]')).toHaveCount(0);
    await production.getByLabel('Headings',{exact:true}).fill('"Lot ""reference"""\tWeight\r\n');
    await production.getByRole('button',{name:'Add headings',exact:true}).click();
    await expect(production.getByLabel('Field name, Production rows, row 1',{exact:true})).toHaveValue('Lot "reference"');
    await production.getByLabel('Field name, Production rows, row 2',{exact:true}).fill('Net weight');
    await production.getByLabel('Data type, Production rows, row 2',{exact:true}).selectOption('decimal');
    await production.getByLabel('Required, Production rows, row 2',{exact:true}).check();

    await page.getByRole('button',{name:'Save draft template',exact:true}).click();
    await expect(page.getByText('Template draft saved. Continue editing or publish when ready.',{exact:true})).toBeVisible();
    await expect(production.getByLabel('Field name, Production rows, row 2',{exact:true})).toHaveValue('Net weight');
    await page.getByRole('tab',{name:'Review & publish',exact:true}).click();
    await expect(page.locator('#template-review-fields')).toHaveText('4');
    await expect(page.locator('#template-review-tables')).toHaveText('1');
    await expect(page.locator('#builder-pane-review #builder-preview')).toContainText('Net weight');
    await expect(page.locator('#builder-preview input, #builder-preview button')).toHaveCount(0);
    await page.getByRole('button',{name:'Publish revision',exact:true}).click();
    await expect(page.getByText('New immutable template revision published.',{exact:true})).toBeVisible();
    await page.getByRole('link',{name:'Production',exact:true}).click();
    await openProductionChooser(page);
    await page.getByRole('link',{name:new RegExp(title)}).click();
    await expect(page.getByRole('columnheader',{name:'Lot "reference"',exact:true})).toBeVisible();
    await expect(page.getByRole('columnheader',{name:'Net weight *',exact:true})).toBeVisible();
    await expect(page.locator('[name="rows[0][field_4]"]')).toHaveAttribute('data-required','true');
    expect(errors).toEqual([]);
});

test('long labels fit narrow builder panes and wide tables fit the print copy', async ({page})=>{
    await page.setViewportSize({width:320,height:640});
    await loginAdmin(page);
    await page.goto('/configuration?create=1');
    await page.getByText('Advanced configuration',{exact:true}).click();
    const label = 'W'.repeat(118);
    const columns = Array.from({length:12}, (_, index)=>({key:'field_'+index,label,type:'decimal',width:700}));
    await page.locator('#schema-json').fill(JSON.stringify({
        header:[{key:'some_header', label, type:'text'}],
        columns,
        tables:[{key:'additional', label, columns:[{key:'another', label:'Column', type:'text'}]}],
        summary:[{key:'sum', label, op:'SUM', table:'main', column:'field_0'}]
    }));
    await page.getByRole('button',{name:'Apply advanced changes',exact:true}).click();
    await page.getByText('Advanced configuration',{exact:true}).click();
    for (const name of ['Field settings','Calculations','Review & publish']) {
        await page.getByRole('tab',{name,exact:true}).click();
        expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(321);
    }
    expect(await page.locator('#builder-preview .table-responsive').first().evaluate(element=>
        element.scrollWidth > element.clientWidth)).toBe(true);

    await page.evaluate(()=>{
        const frameWindow = Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype,'contentWindow');
        Object.defineProperty(HTMLIFrameElement.prototype,'contentWindow',{...frameWindow,get() {
            const view = frameWindow.get.call(this);
            if (view && this.title === 'Form print preview') view.print = ()=>{ this.dataset.printReady = '1'; };
            return view;
        }});
    });
    await page.getByRole('button',{name:'Print preview',exact:true}).click();
    const frame = page.locator('iframe[title="Form print preview"]');
    await expect(frame).toHaveAttribute('data-print-ready','1');
    expect(await frame.evaluate(element=>
        element.contentDocument.documentElement.scrollWidth <= element.clientWidth + 1)).toBe(true);
});
