import { crc32, deflateSync } from 'node:zlib';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import worker from '../../../gateway/worker.staging.mjs';

const { port, invoice, invoiceText, cardsKey, key, limitedKey, owner, customer, wrongBot } = JSON.parse(readFileSync(0, 'utf8'));
assert(Number.isInteger(port) && port > 0 && port < 65536);
const env = {
    GATEWAY_CHANNELS: JSON.stringify({ primary: {}, seller: { webhookSecret: "seller-fixture", botToken: "124:fixture" } }),
    ENABLE_TELEGRAM_UPDATES: '1',
    GATEWAY_PEER: 'stage-peer', GATEWAY_KEY: key, CORE_GATEWAY_PASSWORD: 'b'.repeat(64),
    CORE_GATEWAY_URL: 'https://core.fixture.invalid/api/checkout-gateway.php',
    STAGING_TESTER_IDS: '[420001,420002]',
};
const limited = { ...env, GATEWAY_PEER: 'limited-peer', GATEWAY_KEY: limitedKey };

// Only replace the transport. The actual staging handler signs the request and PHP validates it.
const transport = globalThis.fetch;
let downloads = 0;
const replies = [];
globalThis.fetch = (url, options) => {
    if (url === 'https://api.telegram.org/bot124:fixture/getFile') {
        downloads++;
        assert.equal(JSON.parse(options.body).file_id, 'fixture-large');
        return Response.json({ ok: true, result: { file_path: 'photos/receipt.png' } });
    }
    if (url === 'https://api.telegram.org/file/bot124:fixture/photos/receipt.png') {
        return new Response(Buffer.from(photo, 'base64'));
    }
    if (url === 'https://api.telegram.org/bot124:fixture/sendMessage') {
        replies.push(JSON.parse(options.body));
        return Response.json({ ok: true });
    }
    assert.equal(url.href, env.CORE_GATEWAY_URL);
    assert.equal(options.redirect, 'manual');
    return transport('http://127.0.0.1:' + port + url.pathname, {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: options.body,
        redirect: 'error', signal: options.signal,
    });
};
async function call(proof, username, expected, config = env) {
    const read = username === undefined;
    const url = 'https://edge.fixture.invalid/api/checkout-draft.php?channel=seller&' + (read ? 'view=brand' : 'support=direct');
    const result = await worker.fetch(new Request(url, {
        method: read ? 'GET' : 'POST',
        headers: { 'X-Telegram-Init-Data': proof, 'Content-Type': 'application/json' },
        body: read ? undefined : JSON.stringify({ username }),
    }), config);
    assert.equal(result.status, expected);
    assert.equal(result.headers.get('cache-control'), 'no-store');
    return (await result.json()).obj;
}
const cards = { ...env, GATEWAY_PEER: 'cards-peer', GATEWAY_KEY: cardsKey };
async function card(proof, action, body, expected = 200, config = cards) {
    const response = await worker.fetch(new Request('https://edge.fixture.invalid/api/checkout-draft.php?channel=seller&card=' + action, {
        method: 'POST', headers: { 'X-Telegram-Init-Data': proof, 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    }), config);
    assert.equal(response.status, expected, action + ' returned ' + response.status);
    assert.equal(response.headers.get('cache-control'), 'no-store');
    return (await response.json()).obj;
}

if (invoice === null) {
    const guide = proof => worker.fetch(new Request('https://edge.fixture.invalid/api/checkout-draft.php?channel=seller&view=guide', {
        headers: { 'X-Telegram-Init-Data': proof },
    }), env);
    const guideResponse = await guide(customer);
    assert.equal(guideResponse.status, 200);
    assert.equal(guideResponse.headers.get('cache-control'), 'no-store');
    assert.deepEqual((await guideResponse.json()).obj, { enabled: true, items: [] });
    assert.equal((await guide(wrongBot)).status, 401);
    const brand = await call(owner, undefined, 200, cards);
    assert.equal(brand.gatewaySupport, false);
    assert.equal(brand.gatewayCards, true);
    assert.equal(brand.pendingReceipts, 0);
    assert.equal((await call(customer, undefined, 200, cards)).pendingReceipts, undefined);
    await card(owner, 'inbox', {}, 404, env);
    await card(customer, 'inbox', {}, 403);
    await card(wrongBot, 'inbox', {}, 401);
    const initial = { card: '4111111111111111', holder: 'نام آزمایشی' };
    await card(owner, 'register', { ...initial, holder: '   ' }, 409);
    await card(owner, 'register', { ...initial, holder: 'نام\nمقصد دیگر' }, 409);
    assert.equal((await card(owner, 'inbox', {})).last4, '');
    await card(customer, 'register', initial, 403);
    await card(owner, 'register', { ...initial, card: '1111111111111111' }, 409);
    await card(owner, 'register', initial);
    await card(owner, 'register', initial);
    const workspace = async (proof, body, expected=200, config=cards) => {
        const response = await worker.fetch(new Request('https://edge.fixture.invalid/api/checkout-draft.php?channel=seller&workspace=1', {
            method:'POST', headers:{'X-Telegram-Init-Data':proof,'Content-Type':'application/json'},
            body:JSON.stringify(body),
        }),config);
        assert.equal(response.status,expected,'workspace ' + body.phase);
        assert.equal(response.headers.get('cache-control'),'no-store');
        return (await response.json()).obj;
    };
    const nativeOwner = ['owner/manage','owner/settings','owner/inbox','owner/receipt','owner/receiptDesk'];
    // A buyer draft already exists for this shop, so the owner gets the customer-management routes too.
    const customers = ['owner/people','owner/customer','owner/caseSubs','owner/caseMoney','owner/broadcast'];
    const tabs = ['owner/manage','owner/settings','owner/orders','owner/ownerView'];
    assert.deepEqual(brand.workspace,['owner/creditHub',...tabs,'owner/setup','owner/inbox','owner/receipt','owner/receiptDesk',
        ...customers,'owner/report','owner/expense','owner/agencyFund','owner/fundStatus']);
    assert.deepEqual((await call(owner,undefined,200,cards)).workspace,[
        'owner/bank','owner/localPolicy','owner/creditHub',...tabs,'owner/setup','owner/inbox','owner/receipt','owner/receiptDesk',
        ...customers,'owner/report','owner/expense','owner/agencyFund','owner/fundStatus',
    ]);
    assert.equal((await call(customer,undefined,200,cards)).workspace,undefined);
    const read = {route:'owner/bank',context:{},phase:'read'};
    await workspace(customer,read,403);
    await workspace(wrongBot,read,401);
    await workspace(owner,read,404,env);
    await workspace(owner,{...read,context:{tenant:23}},400);
    const credit = { ...read, route:'owner/creditHub' };
    await workspace(customer,credit,403);
    assert.match((await workspace(owner,credit)).values.t9,/تومان/);
    const policy = { ...read, route:'owner/localPolicy' };
    await workspace(customer,policy,403);
    const local = await workspace(owner,policy);
    assert.equal(local.inputs.set3_card.value,'inherit');
    const change = async (version, mode) => {
        const payload = {...policy,phase:'review',intent:'preview3',slot:'n59',reference:crypto.randomUUID(),
            id:version,values:{set3_card:mode}};
        const preview = await workspace(owner,payload);
        return {...policy,phase:'commit',reference:payload.reference,token:preview.token};
    };
    const stop = await change(local.actions.n59.id,'off');
    await workspace(customer,stop,403);
    const closed = await workspace(owner,stop);
    assert.equal(closed.inputs.set3_card.value,'off');
    assert.equal((await workspace(owner,stop)).actions.n59.id,closed.actions.n59.id);
    const resume = await change(closed.actions.n59.id,'inherit');
    assert.equal((await workspace(owner,resume)).inputs.set3_card.value,'inherit');
    await workspace(owner,stop,409);
    const model = await workspace(owner,read);
    assert.equal(model.layout,'v32');
    assert.equal(model.inputs.holder.value,initial.holder);
    assert(!JSON.stringify(model).includes(initial.card));
    const review = {...read,phase:'review',reference:crypto.randomUUID(),intent:'verify',slot:'n16',
        values:{cardNo:'5555555555554444',holder:initial.holder}};
    await workspace(owner,{...review,values:{...review.values,mins:90}},400);
    await workspace(owner,{...review,values:{...review.values,cardNo:'invalid'}},409);
    const commit = {...read,phase:'commit',reference:review.reference,token:(await workspace(owner,review)).token};
    await workspace(owner,{...commit,reference:crypto.randomUUID()},409);
    await workspace(customer,commit,403);
    const command = (await workspace(owner,commit)).verificationCommand;
    assert(command && (await workspace(owner,commit)).verificationCommand===command);
    const replacement = { ...initial, card: '5555555555554444' };
    await card(owner, 'register', replacement, 409);
    await card(owner, 'rotate', replacement, 404, env);
    await card(customer, 'rotate', replacement, 403);
    assert.match((await card(owner, 'rotate', replacement)).command, /^\/verifycard [0-9a-f]{32}$/);
    await workspace(owner,commit,409);
    await card(owner, 'register', { ...initial, holder: 'نام دیگر' }, 409);
    assert.equal((await card(owner, 'inbox', {})).holder, initial.holder);
    assert.equal((await card(owner, 'inbox', {})).last4, '1111');
    console.log('Initial card and independent staging permissions passed.');
    process.exit(0);
}

// A complete uncompressed RGB PNG exceeds both the old envelope and webhook limits.
function sampleImage() {
    const int = n => { const out = Buffer.alloc(4); out.writeUInt32BE(n); return out; };
    const chunk = (kind, data) => {
        const payload = Buffer.concat([Buffer.from(kind), data]);
        return Buffer.concat([int(data.length), payload, int(crc32(payload))]);
    };
    const size = 512;
    return Buffer.concat([Buffer.from('89504e470d0a1a0a', 'hex'),
        chunk('IHDR', Buffer.concat([int(size), int(size), Buffer.from([8, 2, 0, 0, 0])])),
        chunk('IDAT', deflateSync(Buffer.alloc((size * 3 + 1) * size), { level: 0 })),
        chunk('IEND', Buffer.alloc(0))]).toString('base64');
}
const photo = sampleImage();
assert(photo.length > 1000000);
await card(customer, 'upload', { invoice, photo: 'invalid' }, 409);
await card(owner, 'upload', { invoice, photo }, 409);
await card(customer, 'upload', { invoice, photo }, 404, env);
await card(customer, 'upload', { invoice, photo });
await card(customer, 'upload', { invoice, photo });
const inbox = await card(owner, 'inbox', {});
assert.equal(inbox.items.length, 1);
const first = { receipt: inbox.items[0].receipt };
assert.equal(inbox.items[0].invoice, invoice);
const workspace = async (proof, payload, expected=200) => {
    const reply = await worker.fetch(new Request('https://edge.fixture.invalid/api/checkout-draft.php?channel=seller&workspace=1', {
        method:'POST', headers:{'X-Telegram-Init-Data':proof,'Content-Type':'application/json'},
        body:JSON.stringify(payload),
    }),cards);
    assert.equal(reply.status,expected,payload.route+' '+payload.phase);
    assert.match(reply.headers.get('Cache-Control'),/no-store/);
    return (await reply.json()).obj;
};
const queue = {route:'owner/inbox',context:{},phase:'read'};
const desk = {route:'owner/receipt',context:{id:first.receipt},phase:'read'};
const reference = '50c1d57d-1a1b-4bf1-9ae3-5fbd99b96061';
assert.equal((await workspace(owner,queue)).repeat.n13[0].actions.n13.id,first.receipt);
assert.equal((await workspace(owner,{...queue,intent:'inb3',id:2,slot:'n10',values:{}})).receiptEmpty,true);
await workspace(customer,desk,403);
assert.equal((await workspace(owner,desk)).receiptEvidence.photo,photo);
await workspace(owner,{...desk,phase:'review',intent:'approve3',slot:'n46',reference,values:{ref:'12345678',checked:false}},400);
const hold = await workspace(owner,{...desk,phase:'review',intent:'hold3',slot:'n49',values:{},reference});
const holdCommit = {...desk,phase:'commit',reference,token:hold.token};
assert.equal((await workspace(owner,holdCommit)).message,'در صف تطبیق قرار گرفت');
assert.equal((await workspace(owner,desk)).values.t10,'در حال تطبیق');
const reason = await workspace(owner,{...desk,phase:'review',intent:'reason3',slot:'n8',reference,
    values:{denial3:'unreadable'},dialog:'owner/deny3',source:{intent:'deny3',slot:'n48'}});
const rejection = {...desk,phase:'commit',reference,token:reason.token};
assert.equal((await workspace(owner,rejection)).message,'درخواست اصلاح ثبت شد');
assert.equal((await workspace(owner,desk)).receiptEvidence.reason,'تصویر ناخواناست');
assert.equal((await workspace(owner,desk)).receiptEvidence.photo,null);
await card(customer, 'photo', first, 403);
await card(customer, 'reject', first, 403);
await card(owner, 'reject', first);
await card(owner, 'photo', first, 409);

async function chat(id = 420002, patch = {}, config = cards, updateId = 700001) {
    const chat = { type: 'private', id };
    const message = {
        chat, from: { id, is_bot: false }, message_id: 23, date: 1700000000,
        reply_to_message: { chat, from: { id: 124, is_bot: true }, text: invoiceText },
        photo: [{ width: 40, height: 40, file_id: 'small' }, { width: 512, height: 512, file_id: 'fixture-large' }],
        ...patch,
    };
    const response = await worker.fetch(new Request('https://edge.fixture.invalid/webhook?channel=seller', {
        method: 'POST', headers: { 'X-Telegram-Bot-Api-Secret-Token': 'seller-fixture' },
        body: JSON.stringify({ message, update_id: updateId }),
    }), config);
    assert.equal(response.status, 200);
}
await chat(420003);
await chat(420001);
await chat(420002, { reply_to_message: null });
await chat(420002, { forward_origin: {} });
await chat(420002, {}, env);
assert.equal(downloads, 0);
await chat();
await chat();
assert.equal(downloads, 1);
assert.equal(replies.length, 1);
assert.equal(replies[0].chat_id, 420002);
assert.match(replies[0].text, /در انتظار بررسی/);
const received = { receipt: (await card(owner, 'inbox', {})).items[0].receipt };
assert((await card(owner, 'photo', received)).photo === photo);
await card(owner, 'reject', received);
await chat();
assert.equal(downloads, 1);
assert.equal((await card(owner, 'inbox', {})).items.length, 0);
await chat(420002, {}, cards, 700002);
assert.equal(downloads, 2);
const replacement = (await card(owner, 'inbox', {})).items[0];
assert.notEqual(first.receipt, replacement.receipt);
const approval = { receipt: replacement.receipt, amount: '89000', tracking: '12345678' };
const replacementDesk = {...desk,context:{id:replacement.receipt}};
await workspace(owner,{...rejection,context:replacementDesk.context},409);
await card(customer, 'approve', approval, 403);
await card(owner, 'approve', { ...approval, ...first }, 409);
await card(owner, 'approve', { ...approval, amount: '88000' }, 409);
assert.equal((await card(owner, 'inbox', {})).items.length, 1);
const reviewed=await workspace(owner,{...replacementDesk,phase:'review',intent:'approve3',slot:'n46',reference,
    values:{ref:'۱۲۳۴۵۶۷۸',checked:true}});
const approved={...replacementDesk,phase:'commit',reference,token:reviewed.token};
assert.equal((await workspace(owner,approved)).message,'واریز تأیید شد');
assert.equal((await workspace(owner,approved)).message,'واریز تأیید شد');
assert.equal((await workspace(owner,replacementDesk)).receiptEvidence.reference,'12345678');
await card(owner, 'approve', approval);
await card(owner, 'photo', { receipt: replacement.receipt }, 409);
assert.equal((await card(owner, 'inbox', {})).items.length, 0);

const settings = await call(owner, undefined, 200);
assert.equal(settings.gatewaySupport, true);
assert.equal(settings.pendingReceipts, undefined);
assert.equal((await call(owner, undefined, 200, limited)).gatewaySupport, false);
const buyer = await call(customer, undefined, 200);
assert.equal(buyer.gatewaySupport, undefined);
assert.equal(buyer.handoff, false);
await call(owner, '@DisabledFixture', 404, limited);
await call(customer, '@CustomerFixture', 403);
await call(wrongBot, '@WrongFixture', 401);
await call(owner, '@bad', 409);
assert.equal((await call(customer, undefined, 200)).directSupport, '');
assert.equal((await call(owner, '@WorkerFixture', 200)).username, 'WorkerFixture');
assert.equal((await call(customer, undefined, 200)).directSupport, 'WorkerFixture');
await call(owner, '', 200);
assert.equal((await call(customer, undefined, 200)).directSupport, '');
