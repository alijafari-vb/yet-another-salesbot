const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const url = process.env.YASB_PROTOTYPE_URL || 'http://127.0.0.1:3000/docs/recovery/prototype/';

async function main() {
  const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN || undefined });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('response', (response) => {
      if (response.status() >= 400 && !response.url().endsWith('/favicon.ico')) errors.push(response.url());
    });
    await page.goto(url);
    await page.locator('h1', { hasText: 'نسترن رضایی' }).waitFor();
    assert.match(await page.locator('main dl').innerText(), /۴۶۰٬۰۰۰/);
    if (process.env.YASB_SCREENSHOTS) await page.screenshot({ path: process.env.YASB_SCREENSHOTS + '/person-desktop.png' });

    await page.getByRole('button', { name: 'ثبت فروش دستی' }).click();
    await page.getByLabel('مبلغ توافق‌شده به تومان').fill('140000');
    await page.getByRole('button', { name: 'ثبت سفارش' }).click();
    assert.match(await page.locator('main dl').innerText(), /۶۰۰٬۰۰۰/);
    const openReceipt = () => page.getByRole('button', { name: 'ثبت دریافت', exact: true }).click();
    await openReceipt();
    await page.getByLabel('سفارش', { exact: true }).selectOption('YS-1042');
    assert.match(await page.locator('#receipt-balance').innerText(), /۲۸۰٬۰۰۰/);
    await page.getByLabel('مبلغ به تومان', { exact: true }).fill('281000');
    assert.equal(await page.locator('#receipt-result').innerText(), '—');
    await page.getByRole('dialog').getByRole('button', { name: 'ثبت دریافت', exact: true }).click();
    assert.match(await page.getByRole('alert').innerText(), /حداکثر برابر مانده/);
    await page.getByLabel('مبلغ به تومان', { exact: true }).fill('80000');
    assert.match(await page.locator('#receipt-result').innerText(), /۲۰۰٬۰۰۰/);
    if (process.env.YASB_SCREENSHOTS) {
      await page.getByRole('dialog').screenshot({ path: process.env.YASB_SCREENSHOTS + '/receipt-preview.png' });
    }
    await page.getByRole('dialog').getByRole('button', { name: 'ثبت دریافت', exact: true }).click();
    assert.match(await page.locator('main dl').innerText(), /۵۲۰٬۰۰۰/);
    assert.match(await page.locator('main dl').innerText(), /۱٬۰۰۰٬۰۰۰/);
    await page.getByRole('button', { name: 'ابطال دریافت' }).click();
    await page.getByRole('button', { name: 'تأیید ابطال' }).click();
    assert.match(await page.locator('main dl').innerText(), /۶۰۰٬۰۰۰/);
    assert.match(await page.locator('.activity').innerText(), /ابطال دریافت/);

    await page.getByRole('link', { name: /اشتراک خانوادگی/ }).click();
    await page.getByRole('button', { name: 'بررسی تمدید' }).click();
    await page.keyboard.press('Escape');
    assert.equal(await page.getByRole('dialog').isVisible(), false);
    await page.getByRole('button', { name: 'بررسی تمدید' }).click();
    await page.getByRole('button', { name: 'ثبت درخواست آزمایشی' }).click();
    assert.match(await page.locator('main').innerText(), /۲۸ آذر ۱۴۰۵/);
    await page.getByRole('link', { name: 'صف پیگیری' }).click();
    await page.getByLabel('وضعیت', { exact: true }).selectOption('info');
    assert.equal(await page.locator('.queue-row:visible').count(), 2);

    for (const width of [320, 390, 768]) {
      await page.setViewportSize({ width, height: 844 });
      for (const route of ['person', 'subscription', 'queue', 'checkout']) {
        await page.goto(url + '#' + route);
        await page.locator('a[aria-current="page"][href="#' + route + '"]').waitFor();
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true, route + ' at ' + width);
        assert.equal(await page.locator('html').getAttribute('dir'), 'rtl');
      }
    }

    await page.setViewportSize({ width: 390, height: 844 });
    await page.getByRole('radio', { name: 'کارت به کارت' }).check();
    if (process.env.YASB_SCREENSHOTS) await page.screenshot({ path: process.env.YASB_SCREENSHOTS + '/checkout-mobile.png' });
    await page.getByRole('button', { name: 'ادامه پرداخت آزمایشی' }).click();
    await page.getByRole('heading', { name: 'در انتظار تأیید پرداخت' }).waitFor();
    assert.match(await page.locator('main').innerText(), /در انتظار بررسی دریافت/);
    await page.getByRole('button', { name: 'پیگیری همین سفارش' }).click();
    assert.match(await page.getByRole('status').innerText(), /YS-1041/);
    assert.deepEqual(errors, []);
    console.log('PASS: manual sale, partial receipt and reversal, renewal, queue filtering, checkout continuity, RTL and viewports');
  } finally {
    await browser.close();
  }
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
