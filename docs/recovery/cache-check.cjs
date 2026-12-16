const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const path = 'app/assets/v1.3.5/state.js';
const moduleText = (ref) => execFileSync('git', ['show', ref + ':' + path], { encoding: 'utf8' });
const appText = (ref) => execFileSync('git', ['show', ref + ':app/assets/v1.3.5/app.js'], { encoding: 'utf8' });

(async () => {
  assert.match(appText('982cf236'), /state\.js\?v=0\.0\.52/);
  assert.match(appText('ff3021e9'), /state\.js\?v=0\.0\.52/);
  const browser = await chromium.launch({ executablePath: '/usr/bin/chromium' });
  try {
    for (const [ref, expected] of [['982cf236', false], ['ff3021e9', true]]) {
      const page = await browser.newPage();
      await page.route('http://127.0.0.1:43359/**', (route) => {
        if (route.request().url().endsWith('state.js?v=0.0.52')) {
          return route.fulfill({ contentType: 'text/javascript', body: moduleText(ref) });
        }
        if (route.request().url().endsWith('test.js')) {
          return route.fulfill({ contentType: 'text/javascript', body: "import { getSession } from './state.js?v=0.0.52'; export const loaded = typeof getSession === 'function';" });
        }
        return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Asset compatibility fixture</title>' });
      });
      await page.goto('http://127.0.0.1:43359/');
      const outcome = await page.evaluate(async () => {
        try {
          return { loaded: (await import('/test.js')).loaded };
        } catch (error) {
          return { loaded: false, error: error.message };
        }
      });
      assert.equal(outcome.loaded, expected);
      if (!expected) assert.match(outcome.error, /does not provide an export named 'getSession'/);
      console.log(ref, outcome);
      await page.close();
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
