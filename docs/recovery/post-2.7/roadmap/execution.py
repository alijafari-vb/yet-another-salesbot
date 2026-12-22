"""Derived execution evidence. Never grants technical acceptance."""
from collections import defaultdict
from decimal import Decimal
from fractions import Fraction


def require(ok, message):
    if not ok:
        raise ValueError(message)


def measure(checks, weights, proof, steps):
    by_id = {c['id']: c for c in checks}
    parts = defaultdict(list)
    for row in steps:
        key = row['id']
        require(key in by_id, 'unknown criterion ' + key)
        group = parts[key]
        require(row['step'] == str(len(group) + 1), 'step order ' + key)
        require(len(row['task']) >= 8 and all(x['task'] != row['task'] for x in group),
                'duplicate or empty task ' + key)
        require((row['state'] == 'DONE' and row['proof'] != '-' and row['proof'] in proof)
                or (row['state'] == 'TODO' and row['proof'] == '-'), 'invalid step evidence ' + key)
        group.append(row)
    credit = {}
    for key, check in by_id.items():
        group = parts.get(key, [])
        require(not group or len(group) >= 2, 'split into verifiable steps ' + key)
        done = sum(x['state'] == 'DONE' for x in group)
        if check['state'] == 'PASS':
            require(done == len(group), 'unfinished steps ' + key)
            credit[key] = Fraction(weights[key])
        elif group and check['state'] != 'FAIL':
            # One equal share is reserved for final acceptance.
            credit[key] = Fraction(weights[key] * done, len(group) + 1)
        else:
            credit[key] = Fraction(0)
    return credit, parts


def percent(points, total=10000):
    points = Fraction(points)
    return f"{Decimal(points.numerator) * 100 / points.denominator / total:.2f}"


def dashboard(groups, checks, weights, proof, steps, packages, needs):
    values, parts = measure(checks, weights, proof, steps)
    stages = {}
    pending = []
    for version, items in groups:
        for term in version['includes'].split(','):
            for c in items:
                k = c['id']
                if term in (k, k.split('.')[0]):
                    stages[k] = version['id']
                    if c['state'] != 'PASS':
                        pending.append(c)
    require(len(stages) == len(checks), 'incomplete schedule')
    first = next((c['id'] for c in pending if c['state'] != 'BLOCKED'), '—')
    accepted = sum(weights[c['id']] for c in checks if c['state'] == 'PASS')
    total = sum(values.values())
    lead = (f"**اجرایی مستند {percent(total)}٪ · تأییدشده {percent(accepted)}٪**"
            f" · [صف {len(pending)} معیار باز و شواهد](EXECUTION.md) · اولین مورد قابل بررسی `{first}`")
    out = ["# صف تکمیل و تحویل بین حساب‌ها", "", lead.replace('[','').replace('](EXECUTION.md)',''),
           "", "[قاعده و ترتیب تحویل](README.md#delivery) · [شروط کامل](checks.tsv) · [گزارش رسمی](REPORT.md)",
           "", "اولویت از ترتیب مرحله و ستون includes می‌آید. شمارهٔ صف موعد نسبی است. پس از تعیین تکلیف ردیف قبلی، مرکز فعال پیش‌نیاز ردیف بعد را بررسی کند. مورد مسدود در آغاز هر نوبت بازبینی شود.",
           "", "اجرایی، حد محافظه‌کارانهٔ مستند است. سهم هر زیرکار برابر وزن معیار تقسیم بر (تعداد زیرکارها + ۱) است. سهم آخر برای پذیرش محفوظ است. صفر یعنی امتیاز مستند ندارد. درصدها قابل جمع نیستند.",
           "", "| بسته | اجرایی | تأییدشده | باز |", "|---|---:|---:|---:|"]
    for batch, items in packages:
        keys = [c['id'] for c in items]
        full = [c['id'] for c in items if c['state'] == 'PASS']
        maximum = sum(weights[k] for k in keys)
        out.append(f"| {batch['id']} | {percent(sum(values[k] for k in keys), maximum)}٪ | "
                   f"{percent(sum(weights[k] for k in full), maximum)}٪ | {len(keys)-len(full)} |")
    out += ["", "## موارد دارای زیرکار", "", "اقدام باز اول هر ردیف را دنبال کنید. اعداد سهم از کل پروژه برحسب واحد درصد است. شرط کامل پایین صفحه ملاک نهایی است.", ""]
    for c in pending:
        k = c['id']
        group = parts.get(k, [])
        if not group:
            continue
        done = sum(x['state']=='DONE' for x in group)
        out.extend([f"### {k} · {stages[k]} · {done}/{len(group)} · {percent(values[k])} از {percent(weights[k])}", ""])
        for x in group:
            ref = proof.get(x['proof'])
            link = f" · [{ref['environment']} · {ref['sha'][:7]}]({ref['url']})" if ref else ''
            out.append(('- [x] ' if ref else '- [ ] ') + x['task'] + link)
        if done == len(group):
            out.append('- [ ] پذیرش کامل و ثبت شاهد نهایی')
        out.append('')
    out += ["## نوبت بازگشت همهٔ موارد باز", "",
            "وابستگی‌ها به قرارداد قابلیت مربوط‌اند. برای موارد فاقد زیرکار، قبل از شروع شرط را خرد کنید.",
            "", "| نوبت | مرحله | معیار | وضعیت | وابستگی | سهم کل | شرط پایان |", "|---:|---|---|---|---|---:|---|"]
    for i, c in enumerate(pending, 1):
        k = c['id']
        label = 'بازگشت' if k in parts else 'بررسی'
        out.append(f"| {i} | {stages[k]} | {k} | {c['state']} · {label} | {needs[k.split('.')[0]]} | "
                   f"{percent(weights[k])} | {c['acceptance'].replace('|', ' / ')} |")
    return lead, '\n'.join(out)+'\n'
