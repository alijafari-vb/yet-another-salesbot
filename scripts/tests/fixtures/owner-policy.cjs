const assert = require('node:assert/strict');
const { expect } = require('playwright/test');
const { randomUUID } = require('node:crypto');
const installed = require('./installed-storefront.cjs');

// The publication belongs to the source account on alpha, never to the slot customer.
module.exports = async function ownerPolicy({ browser, owner, buyer, origin, alternateOrigin, key, snapshot, id, login }) {
    const source = origin + '/api/storefront.php?channel=alpha';
    const target = origin + '/api/storefront.php?channel=slot';
    const read = { route: 'owner/localPolicy', context: {}, phase: 'read' };
    const brand = async (client, api) => {
        const response = await client.get(api + '&view=brand');
        assert.equal(response.status(), 200);
        return { view: response.headers()['x-store-view'], obj: (await response.json()).obj };
    };
    const before = snapshot();
    const account = await brand(owner.request, source);
    const customer = await brand(buyer.request, target);
    const headers = { Origin: origin, 'X-Store-View': account.view };
    const buyerHeaders = { Origin: origin, 'X-Store-View': customer.view };
    const send = async (data, expected = 200, custom = headers) => {
        const res = await owner.request.post(source + '&workspace=1', { headers: custom, data });
        assert.equal(res.status(), expected, 'owner workspace ' + data.phase);
        assert.match(res.headers()['cache-control'], /no-store/);
        return (await res.json()).obj;
    };
    const checkApp = async (pwa, navigate) => {
        assert.equal(await pwa(() => matchMedia('(display-mode: standalone)').matches), true);
        const result = await pwa(async ({ source, login, read }) => {
            const auth = await fetch(source + '&session=login', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(login),
            });
            const brand = await fetch(source + '&view=brand');
            const view = brand.headers.get('X-Store-View');
            const response = await fetch(source + '&workspace=1', {
                method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Store-View': view },
                body: JSON.stringify(read),
            });
            return [auth.status, brand.status, response.status, (await response.json()).obj?.inputs?.set3_card?.value];
        }, { source, login, read });
        assert.deepEqual(result, [200, 200, 200, 'off']);
        await navigate(origin + '/app/storefront.php?channel=alpha&ui=design&section=account');
        const entry = () => !!document.querySelector('[data-go="localPolicy"]');
        await expect.poll(() => pwa(entry), { timeout: 15000 }).toBe(true);
        await pwa(() => document.querySelector('[data-go="localPolicy"]').click());
        await expect.poll(() => pwa(() => document.querySelector('[name=set3_card]')?.value)).toBe('off');
        assert.equal(await pwa(() => matchMedia('(display-mode: standalone)').matches), true);
        await pwa(() => {
            document.querySelector('[name=set3_card]').value = 'inherit';
            document.querySelector('[data-intent=preview3]').click();
        });
        await expect.poll(() => pwa(() => !!document.querySelector('[data-confirm]'))).toBe(true);
        await pwa(() => {
            document.querySelector('[data-edit]').click();
            document.querySelector('[data-intent=back]').click();
        });
        await expect.poll(() => pwa(entry)).toBe(true);
    };
    assert.deepEqual(account.obj.workspace, [read.route, 'owner/creditHub']);
    const creditRead = { ...read, route: 'owner/creditHub' };
    const credit = await send(creditRead);
    assert.equal(credit.layout, 'v32');
    assert.match(credit.values.t8, /تومان/);
    await send({ ...creditRead, phase: 'commit' }, 400);
    assert.equal((await buyer.request.post(target + '&workspace=1', { headers: buyerHeaders, data: creditRead })).status(), 403);
    assert.equal(customer.obj.workspace, undefined);
    assert.equal((await buyer.request.post(target + '&workspace=1', { headers: buyerHeaders, data: read })).status(), 403);
    await send(read, 403, { Origin: origin });
    await send(read, 401, buyerHeaders);
    await send({ ...read, route: 'owner/bank' }, 403);
    await send({ ...read, context: { tenant: 22 } }, 400);
    const model = await send(read);
    assert.equal(model.layout, 'v32');
    assert.equal(model.inputs.set3_card.value, 'inherit');
    const review = (version, value) => ({ ...read, phase: 'review', slot: 'n59', intent: 'preview3',
        reference: randomUUID(), id: version, values: { set3_card: value } });
    const commit = async data => {
        const preview = await send(data);
        assert.ok(preview.token && preview.summary.length);
        return { ...read, phase: 'commit', token: preview.token, reference: data.reference };
    };
    await owner.goto(origin + '/app/storefront.php?channel=alpha&ui=design&section=account');
    const creditLink = owner.locator('[data-go="creditHub"]');
    await creditLink.click({timeout:8000});
    await expect(owner.locator('#workspace3 h1')).toHaveText('اعتبار نمایندگی');
    await expect(owner.locator('#workspace3')).toContainText('پیش‌پرداخت');
    await expect(owner.locator('#workspace3 [data-intent=wcNew]')).not.toBeVisible();
    if (process.env.YASB_WEB_CREDIT_SCREEN) await owner.locator('#workspace3').screenshot({path:process.env.YASB_WEB_CREDIT_SCREEN});
    await owner.locator('#workspace3 [data-intent=back]').click();
    await owner.locator('[data-go="localPolicy"]').click({timeout:8000});
    const screen = owner.locator('#workspace3');
    const field = screen.locator('[name=set3_card]');
    await expect(field).toHaveValue('inherit');
    await expect(screen.locator('[data-intent=bank]')).not.toBeVisible();
    if (process.env.YASB_WEB_POLICY_SCREEN) await screen.screenshot({path:process.env.YASB_WEB_POLICY_SCREEN});
    await field.selectOption('off');
    await screen.locator('[data-intent=preview3]').click();
    await expect(screen.locator('[data-confirm]')).toBeVisible();
    await screen.locator('[data-edit]').click();
    await screen.locator('[data-intent=back]').click();
    await expect(owner.locator('[data-go="localPolicy"]')).toBeVisible();
    const proposal = review(model.actions.n59.id, 'off');
    await send({ ...proposal, values: { set3_card: 'on' } }, 400);
    await send({ ...proposal, values: { ...proposal.values, limit3: 1 } }, 400);
    const request = await commit(proposal);
    assert.equal((await send(read)).inputs.set3_card.value, 'inherit');
    const draft = await buyer.request.post(target, { headers: buyerHeaders, data: {
        offer: 'standard', requestReference: randomUUID(),
    } });
    assert.equal(draft.status(), 200);
    const { draftId } = (await draft.json()).obj;
    await send({ ...request, reference: randomUUID() }, 409);
    await send(request);
    await send(request);
    const disabled = await send(read);
    assert.equal(disabled.inputs.set3_card.value, 'off');
    assert.notEqual(disabled.actions.n59.id, proposal.id);
    await send(review(proposal.id, 'inherit'), 409);
    const denied = await buyer.request.post(target, { headers: buyerHeaders, data: { draftId } });
    assert.equal(denied.status(), 409);
    assert.equal((await denied.json()).obj.reason, 'payment_unavailable');
    assert.equal((await buyer.request.get(target + '&invoiceId=' + id)).status(), 200);
    await installed(browser, origin + '/app/storefront.php?channel=alpha', checkApp, true);
    const restore = await commit(review(disabled.actions.n59.id, 'inherit'));
    const admin = await browser.newPage({ ignoreHTTPSErrors: true });
    try {
        await admin.route('**/*', route => new URL(route.request().url()).origin === alternateOrigin
            ? route.continue({ headers: { ...route.request().headers(), 'X-Fixture-Admin': key } }) : route.abort());
        await admin.goto(alternateOrigin + '/panel/shopsettings.php');
        const member = admin.locator('.seller-membership-form').filter({ hasText: login.username.toLowerCase() });
        const change = async operation => {
            const revision = member.locator('[name=revision]');
            const prior = Number(await revision.inputValue());
            await member.locator('[name=operation]').selectOption(operation);
            await member.getByLabel('دلیل تغییر').fill('آزمون اختیار مالک');
            await member.getByRole('button', { name: 'ثبت تغییر عضویت' }).click();
            await expect(revision).toHaveValue(String(prior + 1));
        };
        await change('suspend');
        assert.equal((await brand(owner.request, source)).obj.workspace, undefined);
        await send(read, 403);
        await send(creditRead, 403);
        await send(restore, 403);
        await change('resume');
    } finally {
        await admin.close();
    }
    const resumed = await send(read);
    assert.equal(resumed.inputs.set3_card.value, 'off');
    await send(restore, 409); // A challenge from before revocation must not revive on resume.
    await send(await commit(review(resumed.actions.n59.id, 'inherit')));
    await send(request, 409);
    assert.equal((await send(read)).inputs.set3_card.value, 'inherit');
    assert.deepEqual(snapshot(), before);
    console.log('Owner policy passed: source account, PWA, stale version, pending invoice, suspension and replay.');
};
