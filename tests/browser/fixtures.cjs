// Every browser test signs in from the same address, so a quick runner passes the sign-in
// limit (10 a minute per address) and later tests are held on the sign-in page. Give each
// test a fresh allowance. The limit itself is unchanged and still applies within a test.
const fs = require('node:fs');
const path = require('node:path');
const playwright = require('@playwright/test');

const cache = path.join(__dirname, '..', '..', 'writable', 'cache');

function resetSignInLimit() {
    if (!fs.existsSync(cache)) return;
    for (const name of fs.readdirSync(cache)) {
        if (/^throttler_ppm-(api-)?login-/.test(name)) fs.rmSync(path.join(cache, name), {force: true});
    }
}

const test = playwright.test.extend({
    signInAllowance: [async ({}, use) => {
        resetSignInLimit();
        await use();
    }, {auto: true}],
});

module.exports = {...playwright, test};
