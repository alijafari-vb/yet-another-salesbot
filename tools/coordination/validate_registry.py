import json
from pathlib import Path
p = Path(__file__).resolve().parents[2] / "docs/coordination/registry.json"
d = json.loads(p.read_text(encoding="utf-8"))
tasks = {t["id"]: t for t in d["tasks"]}
assert len(tasks) == len(d["tasks"]) == 30
expected = {f"{g}{i:02}" for g,n in zip("ABCDEF",(10,7,9,9,5,11)) for i in range(1,n+1)}
ids = [f for t in tasks.values() for f in t["feature_ids"]]
assert len(ids) == len(set(ids)) == 51 and set(ids) == expected
assert {f["id"] for f in d["features"]} == expected
for f in d["features"]:
    assert f["id"] in tasks[f["task"]]["feature_ids"] and f["role"] == tasks[f["task"]]["role"]
visited, active = set(), set()
def visit(k):
    assert k in tasks and k not in active
    if k in visited:
        return
    active.add(k)
    for dep in tasks[k]["depends_on"]:
        visit(dep)
    active.remove(k)
    visited.add(k)
for k in tasks:
    visit(k)
print("Registry OK: 30 tasks, 51 unique features, acyclic dependencies")

