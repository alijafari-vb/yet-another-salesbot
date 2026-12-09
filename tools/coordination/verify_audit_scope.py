"""Round 0 audit-only scope check. Run the trusted TARGET copy, not PR code."""
import json
import re
import subprocess
import sys

def git(*args):
    return subprocess.check_output(["git", *args])

def fail(message):
    raise SystemExit(message)

if len(sys.argv) != 4:
    fail("usage: verify_audit_scope.py BASE_SHA HEAD_SHA HEAD_REF")
base, head, branch = sys.argv[1:]
if not all(re.fullmatch(r"[0-9a-f]{40}", x) for x in (base, head)):
    fail("Invalid revision")
registry = json.loads(git("show", base + ":docs/coordination/registry.json"))
match = re.fullmatch(r"agent/(a[1-4])/([A-Z]+-000)", branch)
if not match:
    fail("Round 0 accepts only assigned audit task branches")
role, task_id = match.groups()
matches = [t for t in registry["tasks"] if t["id"] == task_id and t["role"].lower() == role]
if len(matches) != 1 or matches[0]["depends_on"]:
    fail("Unknown or blocked task")
allowed = matches[0]["write_paths"]
if allowed != ["docs/coordination/handoffs/" + task_id + ".md"]:
    fail("Unexpected trusted scope")
if subprocess.run(["git", "merge-base", "--is-ancestor", base, head], check=False).returncode:
    fail("Task branch must include current integration HEAD; update and retest")
raw = git("diff", "--name-status", "-z", "--no-renames", base, head).decode("utf-8")
fields = raw.split("\0")[:-1]
if fields != ["A", allowed[0]]:
    fail("Only one NEW assigned audit handoff file is allowed")
print("Round 0 scope passed:", task_id)
