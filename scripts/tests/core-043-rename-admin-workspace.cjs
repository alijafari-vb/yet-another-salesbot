'use strict';

const assert = require('node:assert/strict');
const {chromium} = require('playwright');

const [origin, fixtureKey] = process.argv.slice(2);
assert.match(origin ?? '', /^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/);
assert.match(fixtureKey ?? '', /^[a-f0-9]{32}$/);
const route = id => origin + '/panel/manual_subscription_rename.php?subscription=' + id;
const first = '1111111111111111';
const uncertain = '2222222222222222';
const race = '3333333333333333';

async function state(page, expected) {
    await page.locator(`main[data-rename-state="${expected}"]`).waitFor();
    assert.equal(await page.locator('html').getAttribute('dir'), 'rtl');
    assert.doesNotMatch(await page.content(), /links\.invalid|fixture-only/);
}

async function login(browser, role, width) {
    const page = await browser.newPage({viewport: {width, height: 800}});
    await page.route('**/*', request => new URL(request.request().url()).origin === origin ? request.continue() : request.abort());
    const response = await page.request.get(origin + '/panel/fixture-login.php?role=' + role);
    assert.equal(response.status(), 204);
    return page;
}

async function preview(page, id, name) {
    const person = 'aaaaaaaaaaaaaaaa';
    await page.goto(route(id) + '&from_person=' + person);
    await state(page, 'ready');
    assert.equal(await page.getByRole('link', {name: 'بازگشت به جزئیات اشتراک'}).getAttribute('href'),
        'manual_sales.php?tab=subscriptions&subscription=' + id + '&from_person=' + person);
    const field = page.getByRole('textbox', {name: 'نام جدید'});
    await field.fill(name);
    await field.press('Enter');
    await state(page, 'preview');
    assert.equal(new URL(page.url()).searchParams.get('from_person'), person);
    assert.ok(await page.locator('#rename-heading').evaluate(node => node === document.activeElement));
    assert.equal(await page.locator('dd').last().innerText(), name);
    return page.locator('input[name=intent]').inputValue();
}

async function main() {
    const browser = await chromium.launch({
        executablePath: process.env.CORE043_CHROMIUM || undefined,
        args: ['--no-sandbox'],
    });
    try {
        const anonymous = await browser.newContext();
        assert.equal((await anonymous.request.get(route(first), {maxRedirects: 0})).status(), 303);
        await anonymous.close();
        const support = await login(browser, 'support', 390);
        assert.equal((await support.goto(route(first))).status(), 403);
        await support.close();

        const page = await login(browser, 'admin', 320);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(route(first));
        assert.equal((await page.request.post(route(first), {form: {_action: 'preview', new_name: 'web_new'}})).status(), 403);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'RTL page fits a 320 px viewport');
        const intent = await preview(page, first, 'web_new');
        const csrf = await page.locator('input[name=_csrf]').inputValue();
        const another = await login(browser, 'another', 1280);
        await another.goto(route(first));
        const otherCsrf = await another.locator('input[name=_csrf]').inputValue();
        const stolen = await another.request.post(route(first), {form: {_action: 'confirm', _csrf: otherCsrf, intent}, maxRedirects: 0});
        assert.equal(stolen.status(), 303);
        await another.close();
        const wrongTarget = await page.request.post(route(uncertain), {form: {_action: 'confirm', _csrf: csrf, intent}, maxRedirects: 0});
        assert.equal(wrongTarget.status(), 303);
        await page.getByRole('button', {name: 'تأیید تغییر نام'}).press('Enter');
        await state(page, 'confirmed');
        assert.equal(await page.locator('dd').first().innerText(), 'web_new');
        const duplicate = await page.request.post(route(first), {form: {_action: 'confirm', _csrf: csrf, intent}, maxRedirects: 0});
        assert.equal(duplicate.status(), 303);
        await page.reload();
        await state(page, 'confirmed');

        await page.setViewportSize({width: 768, height: 900});
        await preview(page, uncertain, 'uncertain_new');
        await page.getByRole('button', {name: 'تأیید تغییر نام'}).click();
        await state(page, 'review');
        assert.equal(await page.getByRole('button', {name: 'تأیید تغییر نام'}).count(), 0);
        await page.getByRole('button', {name: 'بررسی وضعیت در پنل'}).press('Enter');
        await state(page, 'confirmed');
        assert.equal(await page.locator('dd').first().innerText(), 'uncertain_new');

        await page.setViewportSize({width: 1280, height: 900});
        await preview(page, race, 'race_new');
        await page.getByRole('button', {name: 'تأیید تغییر نام'}).click();
        await state(page, 'review');
        await page.getByRole('button', {name: 'بررسی وضعیت در پنل'}).click();
        await state(page, 'review');
        assert.equal(await page.locator('dd').first().innerText(), 'race_old');
        assert.deepEqual(errors, []);
        const finish = await page.request.post(origin + '/fixture-finish', {headers: {'X-Fixture-Key': fixtureKey}});
        assert.equal(finish.status(), 204);
        console.log('CORE-043 Playwright passed admin isolation, CSRF, RTL keyboard, stale/replayed intents, uncertain recovery and external rename race.');
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
