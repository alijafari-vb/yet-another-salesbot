"""Read-only local context and OpenBot argument renderer. Uses only Python's standard library."""
import argparse
import csv
import json
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
REC = HERE.parent / "recovery"
PLAN = REC / "post-2.7" / "roadmap"


def read(path):
    return path.read_text(encoding="utf-8-sig")


def rows(path):
    with path.open(encoding="utf-8-sig", newline="") as stream:
        return list(csv.DictReader(stream, delimiter="\t"))


def need(ok, what):
    if not ok:
        raise ValueError(what)


def queue():
    todo = [line.split("|")[1:8] for line in read(PLAN / "EXECUTION.md").splitlines()
            if re.match(r"^\|\s*\d+\s*\|\s*STG-", line)]
    order = [row[2].strip() for row in todo]
    checks = rows(PLAN / "checks.tsv")
    by_id = {row["id"]: row for row in checks}
    need(len(by_id) == len(checks), "duplicate check")
    need(len(set(order)) == len(order), "duplicate queue")
    need(set(order) == {i for i, row in by_id.items() if row["state"] != "PASS"},
         "roadmap out of sync: verify score.py --check")
    return order, by_id


def card(wanted):
    order, checks = queue()
    need(wanted in checks, "unknown criterion")
    return dict(checks[wanted], position=order.index(wanted)+1 if wanted in order else None,
                remaining=[s["task"] for s in rows(PLAN / "steps.tsv")
                           if s["id"] == wanted and s["state"] != "DONE"],
                audit=[s["id"] for s in rows(REC / "UI-UX" / "audit.tsv")
                       if wanted in s["checks"].split(",")])


def bind(obj, ids):
    if isinstance(obj, dict):
        return {k: bind(v, ids) for k, v in obj.items()}
    if isinstance(obj, list):
        return [bind(s, ids) for s in obj]
    if isinstance(obj, str) and obj.startswith("$"):
        name = obj[1:]
        need(name in ids and isinstance(ids[name], str)
             and re.fullmatch(r"[a-zA-Z0-9._:-]{1,256}", ids[name]), "missing or invalid ID for " + name)
        return ids[name]
    return obj


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("query", help="check | team | next | criterion e.g. A01.06 | channels | 00..07")
    parser.add_argument("--ids", action="store_true", help="read a JSON object of names to local IDs on stdin")
    arg = parser.parse_args()
    manifest = json.loads(read(HERE / "team.json"))
    team = manifest["agents"]
    if arg.query == "team":
        return manifest
    names = [x["name"] for x in team]
    channels = json.loads(read(HERE / "channels.json"))
    objects = {"channels": channels}
    for path in sorted((HERE / "ops").glob("*.json")):
        objects[path.stem] = json.loads(read(path))
    if arg.query == "check":
        order, checks = queue()
        keys = names + [x["name"] for x in channels]
        need(len(keys) == len(set(keys)) == 13, "name collision")
        need(set(objects) == {"channels"} | {"%02d" % i for i in range(8)}, "incomplete manifest")
        bind(objects, {k: "example-"+k for k in keys})
        return dict(agents=len(team), channels=len(channels), workflows=len(objects)-1,
                    checks=len(checks), remaining=len(order), first=order[:3])
    if arg.query == "next":
        return [card(i) for i in queue()[0][:3]]
    if arg.query in objects:
        data = objects[arg.query]
        if arg.ids:
            ids = json.load(sys.stdin)
            need(isinstance(ids, dict) and all(isinstance(s, str) for s in ids.values())
                 and len(set(ids.values())) == len(ids), "invalid or overlapping IDs")
            return bind(data, ids)
        return data
    return card(arg.query)


if __name__ == "__main__":
    try:
        sys.stdout.reconfigure(encoding="utf-8")
        print(json.dumps(main(), ensure_ascii=False, separators=(",", ":")))
    except (ValueError, KeyError, OSError) as exc:
        sys.exit("HOLD: " + str(exc))
