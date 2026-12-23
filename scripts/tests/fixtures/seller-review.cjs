const assert = require('node:assert/strict');
const { randomBytes } = require('node:crypto');
const exec = require('node:util').promisify(require('node:child_process').execFile);

module.exports = async function reviewRace(php, cwd, env) {
    const reviewers = ['review-one', 'review-two'];
    const run = async (...args) => (await exec(php, ['scripts/tests/fixtures/seller-review.php', ...args], {
        cwd, env: { ...env, YASB_SELLER_REVIEWERS: JSON.stringify(reviewers) },
    })).stdout;
    const token = () => randomBytes(16).toString('hex');
    await run('setup');
    for (const [first, second] of [['approve', 'reject'], ['approve', 'withdraw'], ['withdraw', 'reject'], ['reject', 'reject'], ['withdraw', 'withdraw'], ['approve', 'approve']]) {
        const owner = token();
        await run('fund', owner, '2500');
        const apply = token();
        const refs = await Promise.all(['0', '1'].map(id => run('apply', owner, '', id, apply)));
        assert.match(refs[0], /^[A-F0-9]{32}$/);
        assert.equal(refs[0], refs[1]);
        const ref = refs[0];
        await run('unauthorized', owner, ref);
        await run('verify', owner, ref, 'pending');
        const decide = token();
        const results = await Promise.all([first, second].map((action, i) => run(action, owner, ref, String(i), decide)));
        const winner = results.indexOf('ok');
        assert.notEqual(winner, -1);
        if (first !== second) assert.equal(results[1 - winner], 'conflict');
        const action = [first, second][winner];
        const expected = { approve: 'approved', reject: 'rejected', withdraw: 'withdrawn' }[action];
        // Retry after a lost response. Either repeat the result or refuse the stale transition.
        await run(action, owner, ref, String(winner));
        await run('verify', owner, ref, expected);
    }
    const short = token();
    await run('fund', short, '1199');
    assert.equal(await run('apply', short), 'conflict');
    await run('verify', short, '', 'empty');
    console.log('Seller review: concurrent applications and decisions, single debit/refund, withdrawal, approval and insufficient funds passed.');
};
