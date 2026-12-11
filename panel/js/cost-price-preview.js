(() => {
    'use strict';

    const preview = document.querySelector('[data-cost-price-preview]');
    if (!preview || typeof BigInt !== 'function') return;

    const fields = Object.fromEntries([...preview.querySelectorAll('[data-cost-field]')].map(field => [field.dataset.costField, field]));
    const results = [...preview.querySelectorAll('[data-cost-result]')];
    const summary = preview.querySelector('[data-cost-summary]');
    const error = preview.querySelector('[data-cost-error]');
    const status = preview.querySelector('[data-cost-status]');
    const hint = preview.querySelector('[data-cost-rate-hint]');
    const number = new Intl.NumberFormat('fa-IR');
    const hundredths = new Intl.NumberFormat('fa-IR', { minimumIntegerDigits: 2, useGrouping: false });
    const limit = BigInt(preview.dataset.maxToman);
    const markupCap = BigInt(preview.dataset.maxMarkup);
    const marginCap = BigInt(preview.dataset.maxMargin);
    const rateScale = 10000n;
    let invalidField;

    function read(field, maxDigits) {
        const input = fields[field].value;
        if (!input || input.length > maxDigits || /[^0-9۰-۹٠-٩]/.test(input)) {
            throw new RangeError(field);
        }
        return BigInt(input.replace(/[۰-۹٠-٩]/g, digit => digit.charCodeAt(0) - (digit >= '۰' ? 0x06f0 : 0x0660)));
    }

    function money(field) {
        const value = read(field, preview.dataset.maxToman.length);
        if (value > limit) throw new RangeError(field);
        return value;
    }

    function calculate() {
        const cost = money('cost');
        const overhead = money('overhead');
        const mode = fields.mode.value;
        if (mode !== 'markup' && mode !== 'margin') throw new RangeError('mode');
        const rate = read('rate', 6);
        if (rate > (mode === 'markup' ? markupCap : marginCap)) throw new RangeError('rate');
        const increment = money('increment');
        if (increment === 0n) throw new RangeError('increment');
        const total = cost + overhead;

        const numerator = total * (mode === 'markup' ? rateScale + rate : rateScale);
        const divisor = increment * (mode === 'markup' ? rateScale : rateScale - rate);
        const price = ((numerator + divisor - 1n) / divisor) * increment;
        if (price > limit) throw new RangeError('range');
        const difference = price - total;
        const marginBp = price === 0n ? null : (2n * rateScale * difference + price) / (2n * price);
        return { total_toman: total, price_toman: price, difference_toman: difference, achieved_margin_bp: marginBp };
    }

    function percent(bp) {
        if (bp === null) return 'تعریف‌نشده';
        const fraction = bp % 100n;
        const decimals = fraction === 0n ? '' : '٫' + hundredths.format(fraction);
        return number.format(bp / 100n) + decimals + '٪';
    }

    function clearError() {
        if (invalidField) {
            invalidField.removeAttribute('aria-invalid');
            invalidField.removeAttribute('aria-errormessage');
            invalidField = null;
        }
        error.textContent = '';
    }

    function updateHint() {
        const mode = fields.mode.value;
        if (mode === 'markup') {
            hint.textContent = 'از ۰ تا ' + number.format(markupCap) + ' واحد پایه از کل هزینه. هر ۱۰۰ واحد پایه برابر با ۱٪ است.';
        } else if (mode === 'margin') {
            hint.textContent = 'از ۰ تا ' + number.format(marginCap) + ' واحد پایه از قیمت فروش. هر ۱۰۰ واحد پایه برابر با ۱٪ است.';
        } else {
            hint.textContent = 'هر ۱۰۰ واحد پایه برابر با ۱٪ است.';
        }
    }

    function confirm() {
        clearError();
        status.textContent = '';
        try {
            const values = calculate();
            for (const result of results) {
                const key = result.dataset.costResult;
                const value = values[key];
                result.textContent = key === 'achieved_margin_bp' ? percent(value) : number.format(value);
            }
            summary.hidden = false;
            const marginLabel = percent(values.achieved_margin_bp);
            status.textContent = 'قیمت پیشنهادی ' + number.format(values.price_toman) + ' تومان. حاشیهٔ ناخالص ' + marginLabel + '.';
        } catch (problem) {
            if (!(problem instanceof RangeError)) throw problem;
            summary.hidden = true;
            const messages = {
                cost: 'هزینهٔ مستقیم را به تومانِ صحیح و در محدودهٔ مجاز وارد کنید.',
                overhead: 'سربار را به تومانِ صحیح و در محدودهٔ مجاز وارد کنید.',
                mode: 'مبنای محاسبه را انتخاب کنید.',
                rate: 'نرخ را به واحد پایه و در محدودهٔ مبنای انتخابی وارد کنید.',
                increment: 'گام گرد کردن را به تومانِ صحیح، مثبت و در محدودهٔ مجاز وارد کنید.',
                range: 'قیمت محاسبه‌شده از محدودهٔ قابل نمایش بیشتر است. هزینه، نرخ یا گام را کم کنید.',
            };
            error.textContent = messages[problem.message];
            invalidField = fields[problem.message];
            if (invalidField) {
                invalidField.setAttribute('aria-invalid', 'true');
                invalidField.setAttribute('aria-errormessage', error.id);
                invalidField.focus();
            }
        }
    }

    preview.addEventListener('input', () => {
        if (!summary.hidden) {
            summary.hidden = true;
            status.textContent = 'برای دیدن نتیجهٔ جدید، پیش‌نمایش را دوباره محاسبه کنید.';
        }
        clearError();
        updateHint();
    });
    preview.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing && event.target.matches('input[data-cost-field]')) {
            event.preventDefault();
            confirm();
        }
    });
    preview.querySelector('[data-cost-confirm]').addEventListener('click', confirm);
    preview.querySelector('fieldset').disabled = false;
    preview.querySelector('[data-cost-unavailable]').hidden = true;
})();
