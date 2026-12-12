'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const Ajv2020 = require('ajv/dist/2020');
const { chromium } = require('playwright');

const root = join(__dirname, '../..');
const endpoint = '/api/miniapp.php';
const actions = ['countries', 'categories', 'time_ranges', 'services', 'transactions', 'pending_payments'];
const read = file => JSON.parse(readFileSync(file, 'utf8'));

function validate(validator, value, label) {
    assert.ok(validator(value), label + ': ' + JSON.stringify(validator.errors));
}

function checkDocument(captures) {
    const document = read(join(root, 'contracts/legacy/miniapp-catalog-account.openapi.json'));
    assert.equal(require('ajv/package.json').version, '8.18.0');
    // The OpenAPI document structure is checked separately against the official meta-schema.
    const ajv = new Ajv2020({ strictSchema: false, strictTypes: false, validateFormats: false });
    assert.equal(document.openapi, '3.1.0');
    assert.deepEqual(Object.keys(document.paths), [endpoint]);
    assert.deepEqual(Object.keys(document.paths[endpoint]), ['get']);
    const get = document.paths[endpoint].get;
    assert.deepEqual(get.security, [{ miniappBearer: [] }]);
    const bearer = document.components.securitySchemes.miniappBearer;
    assert.equal(bearer.type, 'http');
    assert.equal(bearer.scheme, 'bearer');
    assert.deepEqual(get.parameters.find(parameter => parameter.name === 'actions').schema.enum, actions);
    const actionContracts = get['x-action-contracts'];
    assert.deepEqual(Object.keys(actionContracts), actions);

    const compile = schema => ajv.compile({
        $schema: 'https://json-schema.org/draft/2020-12/schema',
        components: document.components,
        ...schema,
    });
    const schemas = Object.fromEntries(actions.map(action => [action, compile(actionContracts[action].responseSchema)]));
    const statuses = Object.fromEntries(Object.entries(get.responses).map(([http, response]) =>
        [http, compile(response.content['application/json'].schema)]));

    for (const [http, response] of Object.entries(get.responses)) {
        const media = response.content['application/json'];
        for (const [example, { value }] of Object.entries(media.examples)) {
            validate(statuses[http], value, http + '/' + example);
            if (schemas[example]) validate(schemas[example], value, example);
        }
    }

    for (const [index, capture] of captures.entries()) {
        assert.ok(Object.keys(capture).length >= 50, 'Complete PHP fixture export');
        assert.deepEqual(capture, captures[0], 'Raw responses, status and represented headers match other engines/versions');
        for (const [name, response] of Object.entries(capture)) {
            assert.equal(response.contentType, 'application/json; charset=utf-8');
            assert.equal(response.cacheControl, get.responses[response.http].headers['Cache-Control'].schema.const);
            const body = JSON.parse(response.body);
            validate(statuses[response.http], body, index + '/' + name + '/HTTP ' + response.http);
            if (response.http === 200) {
                validate(schemas[response.query.actions.trim()], body, index + '/' + name);
            }
        }
    }

    const success = (data) => ({ status: true, msg: 'Successful', obj: data });
    const fixture = captures[0];
    assert.equal(fixture['pending-fault'].http, 503);
    assert.deepEqual(JSON.parse(fixture['pending-fault'].body),
        get.responses[503].content['application/json'].examples.pending_payments_unavailable.value);
    assert.equal(fixture['pending-empty-owner'].http, 200);
    assert.equal(fixture['pending-empty-owner'].body, '{"status":true,"msg":"Successful","obj":{"pending":[]}}');
    const pending = JSON.parse(fixture.pending_payments.body).obj.pending;
    const service = JSON.parse(fixture.services.body).obj[0];
    const transactions = JSON.parse(fixture.transactions.body).obj;
    const largeAmount = fixture['transactions-large-value'].body;
    assert.match(largeAmount, /"amount":9007199254740993,/);
    assert.equal(Number.isSafeInteger(JSON.parse(largeAmount).obj.items[0].amount), false);
    const overCap = Array.from({ length: 31 }, () => pending[0]);
    const adverse = [
        ['countries', JSON.parse(fixture.categories.body)],
        ['time_ranges', success([{ id: 21, name: 'fixture', day: 0 }])],
        ['services', success([{ ...service, price: { amount_minor: '1200', currency: 'IRR' } }])],
        ['services', success([{ ...service, internal_note: 'fixture' }])],
        ['transactions', success({ ...transactions, total: '2' })],
        ['transactions', success({ ...transactions, items: [{ ...transactions.items[0], id_user: 'fixture' }] })],
        ['pending_payments', success({ pending: overCap })],
        ['pending_payments', success({ pending: [{ ...pending[0], expires_at: 4 }] })],
        ['pending_payments', success({ pending: [{ ...pending[1], read_only: 0 }] })],
    ];
    for (const [name, body] of adverse) {
        assert.equal(schemas[name](body), false, 'Reject invalid ' + name + ' response');
    }
    assert.equal(statuses[403]({ status: false, msg: 'fixture', obj: { diagnostic: 'sample' } }), false);
    return { schemas, count: captures.length * Object.keys(fixture).length, negatives: adverse.length + 1 };
}

async function checkBrowser(capture, schemas) {
    const origin = 'http://127.0.0.1:48035';
    const token = 'rel035-transport-fixture';
    const sequence = [
        ['countries', {}, 'countries'],
        ['categories', { country_id: 'grid' }, 'categories'],
        ['time_ranges', { country_id: 'grid' }, 'time_ranges'],
        ['services', { country_id: 'grid', category_id: '17', time_range_day: '60' }, 'services'],
        ['transactions', { page: '1', limit: '10', days: '30' }, 'transactions'],
        ['pending_payments', {}, 'pending_payments'],
        ['pending_payments', {}, 'pending-empty-owner'],
        ['pending_payments', {}, 'pending-fault'],
        ['categories', { country_id: 'absent', id_panel: 'grid' }, 'categories-unknown-panel'],
        ['transactions', {}, 'transactions-fault'],
        ['countries', {}, 'membership-left'],
    ];
    const assets = new Map(['api.js', 'state.js', 'telegram.js'].map(file =>
        ['/assets/' + file, readFileSync(join(root, 'app/assets/v1.3.5', file), 'utf8')]));
    const browser = await chromium.launch({
        headless: true,
        ...(process.env.CHROMIUM_BIN ? { executablePath: process.env.CHROMIUM_BIN } : {}),
    });
    try {
        const page = await browser.newPage({ serviceWorkers: 'block' });
        const sent = [];
        const unexpected = [];
        await page.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.origin === origin && url.pathname === '/') {
                await route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>REL-035 fixture</title>' });
            } else if (url.origin === origin && assets.has(url.pathname)) {
                await route.fulfill({ contentType: 'text/javascript', body: assets.get(url.pathname) });
            } else if (url.origin === origin && url.pathname === endpoint) {
                const expected = sequence[sent.length];
                const entry = expected && capture[expected[2]];
                sent.push({
                    method: request.method(), query: [...url.searchParams], body: request.postData(),
                    auth: request.headers().authorization, accept: request.headers().accept,
                });
                await route.fulfill(entry ? {
                    status: entry.http, contentType: entry.contentType,
                    headers: { 'cache-control': entry.cacheControl }, body: entry.body,
                } : { status: 500, body: 'Unexpected dispatcher call' });
            } else {
                unexpected.push(url.origin + url.pathname);
                await route.abort();
            }
        });
        await page.goto(origin);
        const results = await page.evaluate(async ({ calls, token }) => {
            const [api, state] = await Promise.all([import('/assets/api.js'), import('/assets/state.js')]);
            state.setToken(token);
            const results = [];
            for (const [action, params] of calls) {
                try {
                    const value = await api.call(action, { params });
                    results.push({ ok: true, value });
                } catch (error) {
                    results.push({ ok: false, status: error.status, code: error.code, message: error.message, value: error.data });
                }
            }
            return results;
        }, { calls: sequence, token });

        assert.deepEqual(unexpected, [], 'Browser requests stay within the local fixture');
        assert.deepEqual(sent, sequence.map(([action, params]) => ({
            method: 'GET', query: Object.entries({ actions: action, ...params }), body: null,
            auth: 'Bearer ' + token, accept: 'application/json',
        })));
        for (const [index, [action, , scenario]] of sequence.entries()) {
            const entry = capture[scenario];
            const body = JSON.parse(entry.body);
            const result = results[index];
            if (entry.http === 200) {
                assert.deepEqual(result, { ok: true, value: body }, scenario);
                validate(schemas[action], result.value, 'browser/' + scenario);
            } else {
                assert.deepEqual(result, {
                    ok: false, status: entry.http, code: scenario === 'membership-left' ? 'FORCE_JOIN' : null,
                    message: body.msg, value: body,
                }, scenario);
            }
        }
        console.log('REL-035 Chromium ' + browser.version() + ': ' + sent.length + ' exact GETs, bearer, parameters and response envelopes passed.');
    } finally {
        await browser.close();
    }
}

async function main() {
    const exports = process.argv.slice(2);
    assert.ok(exports.length > 0, 'Usage: node scripts/tests/rel-035-miniapp-read-contract.cjs CAPTURE.json [MORE_CAPTURE.json ...]');
    const captures = exports.map(read);
    const { schemas, count, negatives } = checkDocument(captures);
    console.log('REL-035 response schema checks: ' + count + ' captured responses and ' + negatives + ' invalid payloads passed.');
    await checkBrowser(captures[0], schemas);
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
