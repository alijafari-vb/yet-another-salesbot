"""Check the #309 documentation index. No network, score changes or product acceptance."""
import argparse
import csv
import re
import subprocess
import sys
from collections import Counter
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
ROAD = HERE.parent / "post-2.7/roadmap"
INDEX = HERE / "audit.tsv"
CLOSED = {"VERIFIED", "MERGED", "RETIRED"}
OPEN = {"TODO", "PARTIAL", "GAP", "RECHECK", "BLOCKED"}
DISCOVERY = re.compile(
    r"(?:panel|app|api|customer|sub|installer|installer/steps|payment|cronbot|"
    r"src/Telegram/Handlers(?:/Gateways)?)/[^/]+\.(?:php|html)"
)


def read_rows(path):
    with path.open(encoding="utf-8", newline="") as stream:
        return list(csv.DictReader(stream, delimiter="\t"))


def items(value):
    return [] if value == "-" else value.split(",")


def validate(rows, tracked, package=None, candidate=None):
    errors = []
    pending = []
    checks = {r["id"] for r in read_rows(ROAD / "checks.tsv")}
    batches = read_rows(ROAD / "batches.tsv")
    stages = {r["id"] for r in read_rows(ROAD / "versions.tsv")}
    by_stage = {s: b["id"] for b in batches for s in items(b["stages"])}
    if set(by_stage) != stages or (package and package not in by_stage.values()):
        errors.append("Unknown stage or package. Check versions.tsv and batches.tsv.")
    if package and not re.fullmatch(r"[a-f0-9]{40}", candidate or ""):
        errors.append("Package review needs --candidate with the full tested Git SHA.")
    architecture = (HERE / "YASB-Architecture-v3.html").read_text(encoding="utf-8")
    routes = set(re.findall(r'href="YASB-Design-v3\.html#([^"]+)"', architecture))
    if not routes or not checks or not rows:
        errors.append("Empty source of truth.")
    required = {p for p in tracked if DISCOVERY.fullmatch(p)}
    if not required:
        errors.append("No product files found. Run in a complete Git checkout.")
    seen_ids, seen_routes, seen_checks, paths = set(), set(), set(), set()
    for pos, row in enumerate(rows, 2):
        fields = "id stage checks state area routes sources acceptance evidence".split()
        if set(row) != set(fields) or not all((row[k] or "").strip() for k in fields):
            errors.append(f"Line {pos}: missing or extra field")
            continue
        key, state, stage = row["id"], row["state"], row["stage"]
        batch = by_stage.get(stage)
        if key in seen_ids or not re.fullmatch(r"[A-Z][A-Z0-9]*-[0-9]+", key):
            errors.append(f"Duplicate or invalid ID at line {pos}: {key}")
        seen_ids.add(key)
        if state not in OPEN | CLOSED or not batch:
            errors.append(f"{key}: invalid state/stage")
        for route in items(row["routes"]):
            if route in seen_routes:
                errors.append(f"{key}: duplicate primary route {route}")
            seen_routes.add(route)
        linked = items(row["checks"])
        seen_checks.update(linked)
        paths.update(items(row["sources"]))
        if not linked and state not in {"GAP", "BLOCKED"}:
            errors.append(f"{key}: assign a criterion or document the open gap")
        evidence = row["evidence"]
        if state in CLOSED and evidence == "-":
            errors.append(f"{key}: closure without evidence")
        if evidence != "-":
            if (not evidence.startswith("docs/recovery/evidence/") or
                    evidence not in tracked or not (ROOT / evidence).is_file()):
                errors.append(f"{key}: missing tracked evidence {evidence}")
            else:
                proof = (ROOT / evidence).read_text(encoding="utf-8")
                matches = [line for line in proof.splitlines()
                           if re.search(rf"(?<![\w-]){re.escape(key)}(?![\w-])", line)]
                if not matches:
                    errors.append(f"{key}: identify the review row in the proof")
                shas = {sha for line in matches for sha in re.findall(r"\b[a-f0-9]{40}\b", line)}
                if state in CLOSED and not shas:
                    errors.append(f"{key}: evidence lacks a tested SHA next to the ID")
                if package and batch and batch <= package and candidate not in shas:
                    errors.append(f"{key}: recheck on requested candidate")
        if package and batch and batch <= package and state not in CLOSED:
            pending.append(key)
    for label, diff in (
        ("Unmapped design routes", routes - seen_routes),
        ("Unknown design routes", seen_routes - routes),
        ("Unmapped criteria", checks - seen_checks),
        ("Unknown criteria", seen_checks - checks),
        ("Unmapped files in monitored directories", required - paths),
        ("Missing recorded source files", paths - tracked),
    ):
        if diff:
            errors.append(label + ": " + ", ".join(sorted(diff)))
    print(f"{len(rows)} groups, {len(routes)} routes, {len(checks)} criteria, "
          f"{len(paths)} files ({len(required)} monitored). "
          f"Review states: {dict(Counter(r.get('state') for r in rows))}")
    if pending:
        errors.append("Pending through " + package + ": " + ", ".join(pending))
    return errors


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--package", help="Require candidate evidence through PKG-01 … PKG-05")
    parser.add_argument("--candidate", help="Full SHA of the candidate being reviewed")
    args = parser.parse_args()
    if args.candidate and not args.package:
        parser.error("--candidate requires --package")
    output = subprocess.check_output(
        ["git", "-C", str(ROOT), "ls-files", "-z", "--cached"]
    )
    tracked = set(output.decode("utf-8").split("\0")) - {""}
    errors = validate(read_rows(INDEX), tracked, args.package, args.candidate)
    untracked = subprocess.check_output(
        ["git", "-C", str(ROOT), "ls-files", "-z", "--others", "--exclude-standard"]
    )
    for path in untracked.decode("utf-8").split("\0"):
        if DISCOVERY.fullmatch(path):
            errors.append(f"Untracked product file: {path}")
    for message in errors:
        print(message, file=sys.stderr)
    if errors:
        return 1
    print("Index checks passed. Human review of product behavior and evidence is still required.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
