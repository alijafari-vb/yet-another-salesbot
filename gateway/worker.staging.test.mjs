import { test } from 'node:test';
import assert from 'node:assert/strict';
import worker from './worker.staging.mjs';

test('unconfigured checkout refuses work without an external call', async () => {
    const response = await worker.fetch(new Request('https://fixture.invalid/api/checkout-draft.php'), {});
    assert.equal(response.status, 503);
    assert.equal(response.headers.get('cache-control'), 'no-store');
    assert.deepEqual(await response.json(), { status: false });
});

test('Telegram endpoints and unrelated routes are absent from staging edge', async () => {
    for (const [path, method] of [['/notify','POST'], ['/webhook','POST'], ['/','GET']]) {
        const response = await worker.fetch(new Request('https://fixture.invalid' + path, {method}), {});
        assert.equal(response.status, 404);
        assert.equal(response.headers.get('cache-control'), 'no-store');
    }
});
