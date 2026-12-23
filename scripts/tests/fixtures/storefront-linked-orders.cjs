const assert = require('node:assert/strict');
const { randomUUID, createHmac } = require('node:crypto');

module.exports = function linkedOrders({ device, endpoint, origin, shop, tgApi, deliver, provider }) {
    const web = (data, query = '') => device.request.post(endpoint + query, { headers: { Origin: origin }, data });
    const bot = (data, query = '') => tgApi('alpha', query, { method: 'POST', data });
    const issue = async (send, renewalOf) => {
        const quote = await send({ requestReference: randomUUID(), offer: 'standard', renewalOf });
        assert.equal(quote.status(), 200);
        const issued = await send({ draftId: (await quote.json()).obj.draftId });
        assert.equal(issued.status(), 200);
        return (await issued.json()).obj.invoiceId;
    };
    const settle = async (invoiceId, amountToman) => {
        const body = JSON.stringify({ invoiceId, paymentId: randomUUID(), amountToman });
        const signature = createHmac('sha256', Buffer.from(shop.paymentSigningKey, 'hex'))
            .update(`yasb.checkout.payment.v1\nalpha\n${body}`).digest('hex');
        const pay = () => device.request.post(origin + '/api/checkout-draft.php?channel=alpha&event=payment', {
            headers: { 'Content-Type': 'application/json', 'X-Checkout-Payment-Signature': signature }, data: body,
        });
        assert.equal((await (await pay()).json()).obj.status, 'ready_for_delivery');
        deliver(invoiceId);
        assert.equal((await (await pay()).json()).obj.status, 'delivered');
    };
    const crm = async (report = 'funnel', until = Math.floor(Date.now() / 1000)) => {
        const result = await device.request.get(origin + '/api/checkout-draft.php?channel=alpha&export=seller-' + report + '&from=1&until='
            + until + '&asOf=' + until, { headers: { Authorization: 'Bearer ' + shop.reportKey } });
        assert.equal(result.status(), 200);
        return (await result.json()).obj;
    };
    const renew = async (send, source) => {
        const before = provider().accounts[source];
        const id = await issue(send, source);
        await settle(id, 45000);
        const after = provider().accounts[source];
        assert.equal(after.id, before.id);
        assert.equal(after.expire, before.expire + 30 * 86400);
        assert.equal(after.data_limit, before.data_limit);
        return id;
    };
    return { web, bot, issue, settle, crm, renew };
};

// Compare both customer APIs with the provider and the original, separate accounts.
module.exports.owner = async function owner(read) {
    const view = async name => {
        const response = await read('view=' + name);
        assert.equal(response.status(), 200);
        return (await response.json()).obj;
    };
    const services = await view('subscriptions');
    const history = await view('loyalty-history');
    assert.equal(services.next, null);
    assert.equal(history.next, null);
    return {
        services: services.items.map(({ invoice_id, used_bytes, remaining_bytes, expires_at }) =>
            [invoice_id, used_bytes, remaining_bytes, expires_at]).sort(),
        rewards: history.items.map(row => [row.invoiceId, row.earned, row.reversed]).sort(),
        balance: Number((await view('loyalty')).balancePoints),
    };
};

module.exports.expected = function expected(before, accounts, service, invoice, points) {
    const live = accounts[service];
    const services = before.services.filter(([id]) => id !== service);
    services.push([service, live.used_traffic, live.data_limit - live.used_traffic, live.expire]);
    return {
        services: services.sort(),
        rewards: [...before.rewards, [invoice, String(points), '0']].sort(),
        balance: before.balance + points,
    };
};

module.exports.checkLedger = function checkLedger(before, after, ids, retail, wholesale) {
    const credit = state => state.credit.find(row => Number(row.tenant_id) === 21);
    assert.deepEqual(after.wallet, before.wallet);
    assert.equal(Number(credit(after).reserved_toman), 0);
    assert.equal(Number(credit(after).outstanding_toman) - Number(credit(before).outstanding_toman), ids.length * wholesale);
    for (const table of ['payment', 'hold', 'delivery']) {
        const added = id => row => row['HEX(invoice_id)'].toLowerCase() === id;
        assert.deepEqual(after[table].filter(row => !ids.some(id => added(id)(row))), before[table]);
        for (const id of ids) {
            const rows = after[table].filter(added(id));
            assert.equal(rows.length, 1);
            if (table !== 'delivery') {
                assert.equal(Number(rows[0].tenant_id), 21);
                assert.equal(Number(rows[0].amount_toman), table === 'hold' ? wholesale : retail);
            }
            if (table !== 'payment') assert.equal(rows[0].state, table === 'hold' ? 'captured' : 'delivered');
        }
    }
};
