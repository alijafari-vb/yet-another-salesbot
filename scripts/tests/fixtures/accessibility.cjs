const assert = require('node:assert/strict');
const { mkdirSync, writeFileSync } = require('node:fs');
const { join } = require('node:path');

const output = process.env.YASB_A11Y_OUTPUT;
const widths = [320, 390, 768, 1440];
const themes = ['light', 'dark'];

function accessibilitySuite(name) {
    if (!output) return null;
    const axe = require('axe-core');
    const cases = [];
    mkdirSync(output, { recursive: true });
    const report = () => writeFileSync(join(output, `${name}.json`), JSON.stringify({ axe: axe.version, cases }, null, 2));

    return {
        async scan(page, state, theme, { screenshot = [390, 1440].includes(page.viewportSize().width) } = {}) {
            await page.evaluate(() => document.fonts.ready.then(() => undefined));
            await page.evaluate(() => Promise.allSettled(document.getAnimations()
                .filter(animation => Number.isFinite(animation.effect?.getComputedTiming().endTime))
                .map(animation => animation.finished)).then(() => undefined));
            await page.evaluate(axe.source);
            const result = await page.evaluate(async () => {
                const { violations, incomplete } = await window.axe.run({ runOnly: {
                    type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'],
                } });
                const summarize = findings => findings.map(({ id, impact, nodes }) => ({ id, impact,
                    nodes: nodes.map(({ target, any }) => ({ target,
                        ...(id === 'color-contrast' && any[0]?.data?.contrastRatio != null ? { contrast: any[0].data } : {}),
                    })),
                }));
                return {
                    rtl: document.documentElement.lang === 'fa' && document.documentElement.dir === 'rtl',
                    overflow: Math.max(0, document.documentElement.scrollWidth - innerWidth),
                    violations: summarize(violations), review: summarize(incomplete),
                };
            });
            const { width } = page.viewportSize();
            cases.push({ state, width, theme, ...result });
            report();
            if (screenshot) await page.screenshot({ path: join(output, `${name}-${state}-${theme}-${width}.png`), animations: 'disabled' });
        },
        finish() {
            assert.ok(cases.length > 0);
            const failed = cases.filter(result => !result.rtl || result.overflow || result.violations.length);
            console.log(`${name}: ${cases.length} accessibility states, ${failed.length} with failures.`);
            if (process.env.YASB_A11Y_OBSERVE !== '1') {
                assert.deepEqual(failed.map(({ state, width, theme, violations, overflow }) =>
                    ({ state, width, theme, rules: violations.map(rule => rule.id), overflow })), []);
            }
        },
    };
}

module.exports = { accessibilitySuite, themes, widths };
