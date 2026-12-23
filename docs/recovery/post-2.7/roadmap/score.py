#!/usr/bin/env python3
"""YASB #309. Offline, standard library. Run score.py --check before handoff."""
import argparse
import csv
import hashlib
import re
from collections import Counter
from decimal import Decimal
from pathlib import Path

ROOT = Path(__file__).resolve().parent
VERSION = "1.4"
BASE = "https://github.com/alijafari-vb/yet-another-salesbot/"
AREAS = [
    ("معماری و داده", 16), ("فروش و چرخهٔ اشتراک", 15),
    ("پرداخت و دفتر", 13), ("نمایندگی و مصرف", 13),
    ("تجربهٔ کاربر", 12), ("وب، تلگرام و Worker", 9),
    ("اتصال پنل‌ها و سازگاری", 7), ("امنیت، کارایی و تاب‌آوری", 7),
    ("مدیریت، CRM، پشتیبانی و گزارش", 4), ("نصب، مهاجرت و انتشار", 4)]
CORE = {f"{g}{i:02}" for g, n in zip("ABCDEF", (10,7,9,9,5,11)) for i in range(1,n+1)}
EXTRA = set("M01 M02 AUTO-CLEANUP POLICY UX01 OPS01 SUP01 COVERAGE".split())
TAGS = ({f"U{i}" for i in range(1,20)} | {f"BUG-{i:04}" for i in range(1,8)} |
        {f"{g}-{i:02}" for g,n in (("WEB",10),("ADM",3),("SEL",2),("OPS",1)) for i in range(1,n+1)})
STATES = ("PASS","OPEN","FAIL","BLOCKED","RECHECK")


def require(ok, why):
    if not ok:
        raise ValueError(why)


def read(name, columns):
    with (ROOT / (name + ".tsv")).open(encoding="utf-8", newline="") as file:
        reader = csv.DictReader(file, delimiter="\t")
        require(reader.fieldnames == columns.split(), name + " header")
        rows = list(reader)
        for i, row in enumerate(rows, 2):
            require(None not in row and all(v and v == v.strip() for v in row.values()),
                    f"{name}:{i} invalid or missing field")
        return rows


def load():
    return (read("scope", "id title phase area value risk dependency extent needs trace final_test"),
            read("checks", "id units state proof acceptance"),
            read("evidence", "key sha environment url"))


def divide(total, scores):
    """Integer largest remainder allocation, ties by stable ID."""
    divisor = sum(scores.values())
    require(scores and divisor > 0, "empty weight group")
    out = {k: total * v // divisor for k, v in scores.items()}
    ranked = sorted(scores, key=lambda k: (-(total*scores[k] % divisor), k))
    for k in ranked[:total - sum(out.values())]:
        out[k] += 1
    require(all(v > 0 for v in out.values()) and sum(out.values()) == total, "invalid weights")
    return out


def tokens(value):
    return set() if value == "-" else set(value.split(","))


def compute(rows, checks, evidence):
    parents = {r["id"]:r for r in rows}
    require(len(rows) == 59 and set(parents) == CORE | EXTRA, "bad scope IDs")
    proof = {e["key"]:e for e in evidence}
    require(len(proof) == len(evidence), "duplicate evidence")
    for key, e in proof.items():
        require(key != "-" and re.fullmatch("[a-f0-9]{40}", e["sha"]) and
                e["sha"] != "0"*40 and e["environment"] != "-" and
                e["url"].startswith(BASE) and len(e["url"]) > len(BASE), "bad evidence " + key)
    tags, raw = set(), {}
    pending = {}
    for k, row in parents.items():
        require(row["phase"] in {f"P{i}" for i in range(6)} and 1 <= int(row["area"]) <= 10, k)
        v,r,d,e = [int(row[f]) for f in ("value","risk","dependency","extent")]
        require(all(1 <= i <= 5 for i in (v,r,d,e)), "rating " + k)
        raw[k] = (4*v + 3*r + 2*d) * e
        tags |= tokens(row["trace"])
        pending[k] = tokens(row["needs"])
    require(TAGS <= tags, "unmapped tags " + str(TAGS-tags))
    done = set()
    while pending:
        ready = {k for k, deps in pending.items() if deps <= done}
        require(ready, "cycle or unknown prerequisite: " + str(pending))
        done.update(ready)
        for key in ready:
            del pending[key]
    sub = {k:{} for k in parents}
    seen = set()
    for c in checks:
        cid = c["id"]
        k, _, n = cid.partition(".")
        require(k in parents and re.fullmatch(r"[0-9]{2}", n) and cid not in sub[k], cid)
        require(c["acceptance"] not in seen and len(c["acceptance"]) > 8, "duplicate/empty " + cid)
        seen.add(c["acceptance"])
        require(c["units"] in ("1","2","3") and c["state"] in STATES, cid)
        if c["state"] in ("PASS","FAIL","BLOCKED") or c["proof"] != "-":
            require(c["proof"] in proof, "missing proof " + cid)
        sub[k][cid] = int(c["units"])
    weights = {}
    for idx, (_, points) in enumerate(AREAS, 1):
        ids = {k:v for k,v in raw.items() if int(parents[k]["area"]) == idx}
        for k, portion in divide(points*100, ids).items():
            weights.update(divide(portion, sub[k]))
    require(sum(weights.values()) == 10000 and len(weights)==len(checks), "total")
    return weights


def pct(bp):
    return f"{bp//100}.{bp%100:02}"


def ratio(a,b):
    return f"{Decimal(a)*100/b:.2f}"


def releases(checks, proof, versions):
    ids = {c['id'] for c in checks}
    used = set()
    for i, v in enumerate(versions, 1):
        vid = v["id"]
        require(vid == f"STG-{i:02}" and v["status"] in
                ("PLANNED","READY","RETEST","HOLD","ACCEPTED"), vid)
        chosen = set()
        for term in v["includes"].split(","):
            group = {k for k in ids if k == term or k.split(".")[0] == term}
            require(group and not group.intersection(used | chosen), "invalid version scope " + term)
            chosen.update(group)
        used.update(chosen)
        cs = [c for c in checks if c["id"] in chosen]
        ref = v["proof"]
        if ref != "-" or v["status"] in ("RETEST","ACCEPTED"):
            require(ref in proof and proof[ref]["environment"]=="staging", "missing staging evidence")
        if v["status"] in ("READY", "ACCEPTED"):
            require(all(c["state"]=="PASS" for c in cs), "incomplete version")
        yield v, cs
    require(used == ids, "unassigned checks")


# Deployment cadence is independent of the frozen product scope and weights.
PACKAGES = ((1,), (2, 3, 4), (5, 6), (7, 8, 9), (10, 11, 12))


def packages(groups, proof, batches):
    require(len(groups) == 12 and len(batches) == len(PACKAGES), "missing package or stage")
    for i, (indices, batch) in enumerate(zip(PACKAGES, batches), 1):
        ids = [f"STG-{n:02}" for n in indices]
        key, status, ref = batch["id"], batch["status"], batch["proof"]
        require(key == f"PKG-{i:02}" and batch["stages"].split(",") == ids, "package partition " + key)
        require(status in ("PLANNED", "READY", "RETEST", "HOLD", "ACCEPTED"), key)
        stages = [groups[n-1] for n in indices]
        require([v["id"] for v, _ in stages] == ids, "stage order")
        cs = [c for _, items in stages for c in items]
        if ref != "-" or status in ("RETEST", "ACCEPTED"):
            require(ref in proof and proof[ref]["environment"] == "staging", "package evidence " + key)
        if status in ("READY", "ACCEPTED"):
            require(all(c["state"] == "PASS" for c in cs), "unfinished package " + key)
        if status == "ACCEPTED":
            require(all(v["status"] == "ACCEPTED" and v["proof"] in proof and
                        proof[v["proof"]]["sha"] == proof[ref]["sha"] for v, _ in stages),
                    "all stages must be accepted on the same candidate " + key)
        yield batch, cs


def render(rows, checks, evidence, weights):
    versions = read("versions","id title includes gate status proof")
    baseline = {r["id"]:int(r["earned_bp"]) for r in read("baseline","id earned_bp")}
    require(set(baseline) == set(weights) and all(baseline[k] in (0,v) for k,v in weights.items()), "invalid baseline")
    proof = {e["key"]:e for e in evidence}
    def items(keys):
        return [c for c in checks if c["id"].split(".")[0] in keys]
    def points(cs):
        return sum(weights[c["id"]] for c in cs)
    def earned(cs):
        return points([c for c in cs if c["state"]=="PASS"])
    def state(cs):
        labels = {c["state"] for c in cs}
        for key, title in [("FAIL","رد"),("BLOCKED","مانع"),("RECHECK","بازآزمون")]:
            if key in labels:
                return title
        if labels=={"PASS"}:
            return "کامل"
        return "بخشی" if "PASS" in labels else "باز"
    score = earned(checks)
    batches = read("batches", "id title stages gate status proof")
    digest = hashlib.sha256((VERSION + "\n" +
            str([(b["id"],b["title"],b["stages"],b["gate"]) for b in batches]) + "\n" + "\n".join(str(sorted(x.items())) for x in rows) + "\n" + str(sorted(baseline.items())) + "\n" +
            str([(v["id"],v["title"],v["includes"],v["gate"]) for v in versions]) + "\n" +
            "\n".join(sorted(f"{c['id']}:{c['units']}:{weights[c['id']]}:{c['acceptance']}" for c in checks))).encode()).hexdigest()
    stats = Counter(c["state"] for c in checks)
    summary = f"YASB v{VERSION} | {pct(score)}% / {pct(10000-score)}% | {stats['PASS']}/{len(checks)}"
    out = ["# پیشرفت وزنی کل YASB", "", f"**{pct(score)}٪ احراز شده · {pct(10000-score)}٪ باقی‌مانده تا اثبات کامل**",
           "", "`"+summary+"`", "", "[راهنمای وزن‌ها و ترتیب اجرا](README.md) · [شواهد](evidence.tsv) · [داده‌ها](checks.tsv) · [مرجع UI و قراردادهای محصول](../../UI-UX/README.md)",
           "", f"نسخهٔ مدل {VERSION} · اثرانگشت دامنه و وزن‌ها `{digest}`",
           "", "این جدول از داده‌ها ساخته می‌شود. نتیجهٔ فنی هر معیار فقط در محدودهٔ شاهدش اعتبار دارد. وضعیت انتشار از این عدد مستقل است.",
           "", "## تفکیک ۱۰۰ واحد محصول", "", "| حوزه | وزن | کسب‌شده | مانده | تحقق حوزه |", "|---|---:|---:|---:|---:|"]
    def section(title, cs):
        a,b = earned(cs), points(cs)
        out.append(f"| {title} | {pct(b)} | {pct(a)} | {pct(b-a)} | {ratio(a,b)}٪ |")
    base = sum(baseline.values())
    gain = earned([c for c in checks if not baseline[c["id"]]])
    lost = base + gain - score
    groups = list(releases(checks, proof, versions))
    overview = ["", "## پنج بستهٔ ارتقای staging", "",
                "هر معیار یک‌بار شمرده می‌شود. وزن و کسب برحسب واحد از ۱۰۰ است. وضعیت نصب با گزارش همان نامزد ثبت می‌شود. [سیاست اجرا](README.md)",
                "", "| بسته | مرحله‌ها | وزن | کسب | پیشرفت فنی | نصب بسته | آزمون عبور |",
                "|---|---|---:|---:|---:|---|---|"]
    for batch, cs in packages(groups, proof, batches):
        ref = batch["proof"]
        stage_range = batch["stages"].replace(",", "، ")
        status = batch["status"]
        if ref in proof:
            status = f"[{status}]({proof[ref]['url']})"
        overview.append(f"| {batch['id']} · {batch['title']} | {stage_range} | {pct(points(cs))} | {pct(earned(cs))} | {ratio(earned(cs),points(cs))}٪ | {status} | {batch['gate']} |")
    out[12:12] = ["",f"پوشش اولیه {pct(base)}٪ · کسب تازه {pct(gain)} واحد · پس‌رفت {pct(lost)} واحد · پیشرفت خالص نسبت به کار باز مبنا {ratio(score-base,10000-base)}٪",
                  *overview, "", "## دوازده مرحلهٔ فنی", "",
                  "وزن و کسب از ۱۰۰ واحد کل محاسبه می‌شوند. درصد هر نسخه فقط پیشرفت فنی همان بخش است. پذیرش نصب در ستون جدا ثبت می‌شود.",
                  "", "| شناسه | خروجی | وزن | کسب | پیشرفت | نصب | آزمون تعیین‌کننده |",
                  "|---|---|---:|---:|---:|---|---|"]
    pos = out.index("## تفکیک ۱۰۰ واحد محصول")
    for v,cs in groups:
        status = v["status"]
        if v["proof"] in proof:
            status = f"[{status}]({proof[v['proof']]['url']})"
        out.insert(pos, f"| {v['id']} | {v['title']} | {pct(points(cs))} | {pct(earned(cs))} | {ratio(earned(cs),points(cs))}٪ | {status} | {v['gate']} |")
        pos += 1
    out.insert(pos,"")
    for i,(title, _) in enumerate(AREAS,1):
        section(title,items({r["id"] for r in rows if int(r["area"])==i}))
    section("کل", checks)
    out.extend(["","## همان امتیاز به تفکیک بستهٔ مسئول", "", "| بسته | وزن | کسب‌شده | مانده | تحقق بسته |","|---|---:|---:|---:|---:|"])
    for i in range(6):
        section(f"P{i}",items({r["id"] for r in rows if r["phase"]==f"P{i}"}))
    out.extend(["", "## پوشش", "", "| مجموعه | کامل | بخشی | باز | رد | مانع | بازآزمون |", "|---|---:|---:|---:|---:|---:|---:|"])
    for keys in (CORE,EXTRA):
        count=Counter(state(items({k})) for k in keys)
        out.append("| "+str(len(keys))+" | "+" | ".join(str(count[x]) for x in ("کامل","بخشی","باز","رد","مانع","بازآزمون"))+" |")
    out.extend(["","| وضعیت معیار | تعداد | وزن |","|---|---:|---:|"])
    for key in STATES:
        out.append(f"| {key} | {stats[key]} | {pct(points([c for c in checks if c['state']==key]))} |")
    out.extend(["","## سهم شواهد از امتیاز محقق‌شده","","| محیط ثبت‌شده | امتیاز |","|---|---:|"])
    for env in sorted({e["environment"] for e in evidence}):
        pts = earned([c for c in checks if c["proof"] in proof and proof[c["proof"]]["environment"]==env])
        if pts:
            out.append(f"| {env} | {pct(pts)} |")
    out.extend(["","## صف ۵۹ تعهد", "", "اولین معیار باز در هر ردیف با تقدم شکست و بازآزمایی. برای ترتیب بین ردیف‌ها راهنمای اجرا را ببینید.",
                "", "| شناسه و موضوع | فاز | وزن | کسب | وضعیت | اولین کسری |","|---|---|---:|---:|---|---|"])
    for row in rows:
        k=row["id"]
        cs=items({k})
        todo=next((c for label in ("FAIL","RECHECK","OPEN","BLOCKED") for c in cs if c["state"]==label),None)
        gap=todo["id"]+" "+todo["acceptance"] if todo else "کنترل رگرسیون"
        out.append(f"| [{k}](#{k.lower()}) {row['title']} | {row['phase']} | {pct(points(cs))} | {pct(earned(cs))} | {state(cs)} | {gap} |")
    out.extend(["","## جزئیات معیارها", "", "شناسهٔ شاهد به گزارش نسخه‌دار متصل است. SHA و محیط در جدول شواهد قرار دارند. خروجی باز همان اقدام قابل آزمون بعدی است."])
    for row in rows:
        k=row["id"]
        out.extend(["", "### "+k,"",f"**{row['title']}** · {row['phase']} · پیش‌نیازهای مرتبط `{row['needs']}` · ارجاع `{row['trace']}`",
                    "",row["final_test"],"", "| معیار | وزن | وضعیت | نتیجهٔ لازم | شاهد |","|---|---:|---|---|---|"])
        for c in items({k}):
            ref = c["proof"]
            link = f"[{ref}]({proof[ref]['url']})" if ref in proof else "—"
            out.append(f"| {c['id']} | {pct(weights[c['id']])} | {c['state']} | {c['acceptance']} | {link} |")
    return "\n".join(out)+"\n", summary, digest

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--check", action="store_true", help="fail on drift")
    args = parser.parse_args()
    data = load()
    weights = compute(*data)
    report, summary, digest = render(*data, weights)
    table = "id\tweight_bp\tearned_bp\n" + "".join(
        f"{c['id']}\t{weights[c['id']]}\t{weights[c['id']] if c['state']=='PASS' else 0}\n"
        for c in data[1])
    import execution
    rows, checks, evidence = data
    proof = {item["key"]: item for item in evidence}
    groups = list(releases(checks, proof, read("versions", "id title includes gate status proof")))
    plan = list(packages(groups, proof, read("batches", "id title stages gate status proof")))
    lead, board = execution.dashboard(groups, checks, weights, proof,
        read("steps", "id step state proof task"), plan, {r["id"]:r["needs"] for r in rows})
    report = report.replace("# پیشرفت وزنی کل YASB", "# پیشرفت وزنی کل YASB\n\n" + lead, 1)
    print(summary)
    print(lead)
    for name, result in (("REPORT.md",report), ("weights.tsv",table), ("EXECUTION.md",board)):
        path = ROOT/name
        if args.check:
            require(path.read_text(encoding="utf-8")==result, "stale " + name)
        else:
            path.write_text(result, encoding="utf-8")
    if args.check:
        require((ROOT/"scope.sha256").read_text().strip()==digest, "scope changed: version and rebase")
        for path in (ROOT/"README.md", ROOT.parent.parent/"CURRENT-STATE.md"):
            require(summary in path.read_text(encoding="utf-8"), "update " + path.name)


if __name__ == "__main__":
    main()
