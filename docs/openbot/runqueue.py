"""Local work ledger. Manager only: claim, block, candidate, unblock, pause, resume.
Does not certify official roadmap acceptance, execute agents, or sandbox them.
"""
import argparse
import json
import sqlite3
import subprocess
from pathlib import Path
import desk


def operate(db, args, order, checks):
    db.execute("CREATE TABLE IF NOT EXISTS work (id TEXT PRIMARY KEY, state TEXT NOT NULL, note TEXT NOT NULL)")
    db.execute("CREATE TABLE IF NOT EXISTS control (id INTEGER PRIMARY KEY CHECK(id=1), paused INTEGER NOT NULL)")
    db.execute("INSERT OR IGNORE INTO control VALUES(1,0)")
    # Only open criteria may hold local state; a newly reopened official
    # criterion should be eligible again after its prior state was retired.
    for (i,) in db.execute("SELECT id FROM work").fetchall():
        if i not in order:
            db.execute("DELETE FROM work WHERE id=?", (i,))
    state = dict((i, (s, n)) for i, s, n in db.execute("SELECT id,state,note FROM work"))
    active = next((i for i in order if state.get(i, ("", ""))[0] == "ACTIVE"), None)
    ready = [i for i in order if i not in state]
    paused = bool(db.execute("SELECT paused FROM control WHERE id=1").fetchone()[0])
    action = args.action
    if action in ("pause", "resume"):
        paused = action == "pause"
        db.execute("UPDATE control SET paused=? WHERE id=1", (int(paused),))
    elif action == "claim":
        if paused:
            return {"state": "PAUSED"}
        if active:
            return {"state": "ACTIVE", "resume": True, "card": desk.card(active)}
        if ready:
            i = ready[0]
            db.execute("INSERT INTO work VALUES(?, 'ACTIVE', '')", (i,))
            return {"state": "ACTIVE", "resume": False, "card": desk.card(i)}
        return {"state": "NO_READY", "remaining": len(order)}
    elif action in ("block", "candidate", "unblock"):
        i = args.id
        if i not in checks or i not in order:
            raise ValueError("criterion is unknown or officially closed")
        if action == "unblock":
            if state.get(i, ("", ""))[0] not in ("BLOCKED", "LOCAL_CANDIDATE"):
                raise ValueError("criterion is not blocked or a candidate")
            db.execute("DELETE FROM work WHERE id=?", (i,))
        else:
            if active != i:
                raise ValueError("only the active criterion may be recorded")
            if not args.note.strip():
                raise ValueError("provide blocker or exact commit and local test/review evidence paths")
            db.execute("UPDATE work SET state=?,note=? WHERE id=?",
                       ("BLOCKED" if action == "block" else "LOCAL_CANDIDATE", args.note, i))
    state = [{"id": i, "state": s, "note": n} for i, s, n in
             db.execute("SELECT id,state,note FROM work") if i in order]
    occupied = {r["id"] for r in state}
    return {"paused": paused, "work": state, "ready_next": [i for i in order if i not in occupied][:3],
            "ready_count": len([i for i in order if i not in occupied]), "official_remaining": len(order)}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["status", "claim", "block", "candidate", "unblock", "pause", "resume"])
    parser.add_argument("id", nargs="?", default="")
    parser.add_argument("note", nargs="?", default="")
    args = parser.parse_args()
    root = desk.HERE.parent.parent
    common = subprocess.check_output(["git", "rev-parse", "--git-common-dir"], cwd=root,
                                     text=True).strip()
    folder = (root / common / "openbot").resolve()
    folder.mkdir(parents=True, exist_ok=True)
    order, checks = desk.queue()
    with sqlite3.connect(folder / "queue.sqlite3", timeout=10) as db:
        db.execute("BEGIN IMMEDIATE")
        result = operate(db, args, order, checks)
    print(json.dumps(result, ensure_ascii=False))


if __name__ == "__main__":
    import sys
    sys.stdout.reconfigure(encoding="utf-8")
    main()
