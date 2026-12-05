const {defineConfig,devices}=require('@playwright/test');
module.exports=defineConfig({
    testDir:'./tests/browser',
    workers:1,
    timeout:60000,
    expect:{timeout:12000},
    retries:0,
    // On GitHub, failures also appear as annotations that name the test on the run page.
    reporter:[['list'],['html',{open:'never'}],...(process.env.CI?[['github']]:[])],
    use:{baseURL:'http://localhost:8080',...devices['Desktop Chrome'],trace:'retain-on-failure',screenshot:'only-on-failure'},
    webServer:{command:'php spark serve --host localhost --port 8080',url:'http://localhost:8080/login',timeout:45000,reuseExistingServer:false,stdout:'pipe',stderr:'pipe'}
});
