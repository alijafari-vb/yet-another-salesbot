'use strict';

const assert = require('node:assert/strict');
const {expect} = require('@playwright/test');

async function dailyJourney(page, origin, {alice, bob, order}) {
    const people = origin + '/panel/manual_sales_people.php';
    const search = page.getByRole('searchbox', {name: 'نام یا شناسهٔ شخص'});
    const writes = [];
    const observe = request => {
        if (request.method() !== 'GET') writes.push(request.method());
    };
    page.on('request', observe);
    try {
        await page.goto(people);
        await search.fill('هم‌نام');
        await page.getByRole('button', {name: /^وضعیت مانده/}).press('Enter');
        await page.getByRole('option', {name: 'دارای بدهی فعال', exact: true}).click();
        await page.getByRole('button', {name: 'نمایش اشخاص'}).press('Enter');
        const directory = page.getByRole('table', {name: 'فهرست اشخاص'});
        await expect(directory.getByRole('row').filter({hasText: bob})).toContainText('دارای بدهی فعال');
        await expect(directory.getByRole('link')).toHaveCount(1);
        await directory.getByRole('link').press('Enter');
        await expect(page.getByRole('heading', {name: 'پروندهٔ شخص', level: 1})).toBeFocused();
        await expect(page.getByText('۳۶٬۸۹۳٬۴۸۸٬۱۴۷٬۴۱۹٬۱۰۳٬۲۳۰', {exact: true}).first()).toBeVisible();

        await page.getByRole('link', {name: 'سفارش ' + order}).press('Enter');
        await page.getByRole('link', {name: 'مشاهدهٔ سفارش و سوابق مالی'}).press('Enter');
        await expect(page.locator('#order-title')).toBeFocused();
        await expect(page.getByRole('heading', {name: 'تسویه نیازمند بررسی'})).toBeVisible();
        const bindings = page.getByRole('region', {name: 'اتصال اشتراک و بدهکار تاریخی'});
        await expect(bindings.locator('a[href*="person=' + alice + '"]')).toBeVisible();
        await expect(bindings.locator('a[href*="person=' + bob + '"]')).toBeVisible();
        await page.getByRole('link', {name: 'سوابق مالی سفارش', exact: true}).press('Enter');
        await expect(page.locator('#financial-history')).toBeFocused();
        await page.getByRole('link', {name: 'بازگشت به پروندهٔ شخص'}).press('Enter');
        await expect(page.getByRole('heading', {name: 'بدهکار تاریخی سفارش', level: 1})).toBeFocused();
        assert.equal(new URL(page.url()).searchParams.get('order'), order);

        // A direct order visit has no directory context. The dossier path preserves it.
        await page.goto(people + '?person=' + bob + '&status=debtor&q=' + encodeURIComponent('هم‌نام'));
        await page.getByRole('link', {name: 'فهرست اشخاص', exact: true}).press('Enter');
        await expect(search).toHaveValue('هم‌نام');
        await expect(page.locator('#directory-status')).toHaveValue('debtor');
        await page.getByRole('link', {name: 'پاک کردن فیلترها'}).press('Enter');
        await expect(search).toHaveValue('');
        assert.deepEqual(writes, [], 'Directory, dossier and history navigation must use reads only');
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Directory stays within the viewport');
    } finally {
        page.off('request', observe);
    }
}

module.exports = {dailyJourney};
