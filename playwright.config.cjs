const {defineConfig,devices}=require('@playwright/test');
const engine=process.env.PPMS_BROWSER_ENGINE||'chromium';
const profile={chromium:'Desktop Chrome',firefox:'Desktop Firefox',webkit:'Desktop Safari'}[engine];
if(!profile)throw new Error('Unsupported PPMS_BROWSER_ENGINE.');
module.exports=defineConfig({
    testDir:'./tests/browser',
    workers:1,
    timeout:60000,
    expect:{timeout:12000},
    retries:0,
    reporter:[['list'],['html',{open:'never'}]],
    use:{baseURL:'http://localhost:8080',...devices[profile],browserName:engine,trace:'retain-on-failure',screenshot:'only-on-failure'},
    webServer:{command:'php spark serve --host localhost --port 8080',url:'http://localhost:8080/login',timeout:45000,reuseExistingServer:false,stdout:'pipe',stderr:'pipe'}
});
