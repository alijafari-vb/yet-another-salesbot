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
    const crm = async (report = 'funnel') => {
        const until = Math.floor(Date.now() / 1000);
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
