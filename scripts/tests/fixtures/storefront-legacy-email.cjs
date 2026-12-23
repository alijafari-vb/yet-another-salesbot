const assert = require('node:assert/strict');
const { randomInt, randomUUID } = require('node:crypto');
const { once } = require('node:events');
const http = require('node:http');

// Only the old account proof uses this Unix socket. Registration never calls it.
module.exports = async function legacyEmail({ browser, origin, socket }) {
    const challenge = randomUUID();
    const code = String(randomInt(100000, 999999));
    let scope;
    const provider = http.createServer(async (req, res) => {
        let body = '';
        for await (const chunk of req) body += chunk;
        const data = JSON.parse(body);
        if (data.action === 'send') {
            scope = data.scope;
            return res.end(JSON.stringify({ challenge }));
        }
        if (scope !== data.scope || data.challenge !== challenge || data.code !== code) return res.writeHead(401).end();
        scope = null;
        res.end(JSON.stringify({ subject: 'verified-fixture-identity' }));
    });
    const ctx = await browser.newContext({ ignoreHTTPSErrors: true });
    try {
        provider.listen(socket);
        await once(provider, 'listening');
        const url = origin + '/api/storefront.php?channel=alpha&';
        const post = (action, data, headers = {}) => ctx.request.post(url + 'session=' + action,
            { headers: { Origin: origin, ...headers }, data });
        const credentials = { username: 'prior_owner', password: randomUUID() };
        assert.equal((await post('send', { email: 'legacy@example.invalid' })).status(), 200);
        assert.equal((await post('verify', { code: '000000' })).status(), 401);
        assert.equal((await post('migrate', credentials)).status(), 403);
        assert.equal((await post('verify', { code })).status(), 200);
        const view = (await ctx.request.get(url + 'view=brand')).headers()['x-store-view'];
        const id = randomUUID().replaceAll('-', '');
        assert.equal((await ctx.request.post(url + 'tickets=customer', { headers: { Origin: origin },
            data: { id, subject: 'حساب قدیمی', body: 'سابقه' } })).status(), 200);
        assert.equal((await post('migrate', credentials, { 'X-Store-View': view })).status(), 200);
        assert.equal((await post('end', {})).status(), 200);
        assert.equal((await post('login', credentials)).status(), 200);
        assert.equal((await ctx.request.get(url + 'tickets=customer&ticketId=' + id)).status(), 200);
        console.log('Legacy email proof, rejected unverified migration and prior ticket retention passed.');
    } finally {
        provider.close();
        await ctx.close();
    }
};
