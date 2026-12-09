"""Trusted target scope verifier. Execute the BASE copy with no write privileges."""
import json
import re
import subprocess
import sys
from pathlib import PurePosixPath

def git(*args):
    return subprocess.check_output(["git", *args])

def require(condition, message):
    if not condition:
        raise SystemExit(message)

def valid_path(path):
    return isinstance(path, str) and bool(path) and not path.startswith("/") and not any(
        p in ("", ".", "..") for p in path.split("/")
    ) and not any(ord(c) < 32 or ord(c) == 127 for c in path)

def validate_policy(data):
    require(data.get("version") == 2 and data.get("target") == "integration/next", "Unknown policy")
    require(isinstance(data.get("tasks"), list), "Missing task list")
    ids, branches = set(), set()
    for task in data["tasks"]:
        tid, role = task.get("id"), task.get("role")
        require(isinstance(tid, str) and re.fullmatch(r"[A-Z]+-[0-9]{3}(?:-[A-Z0-9]+)?", tid), "Bad task ID")
        require(role in ("A1", "A2", "A3", "A4"), "Bad role")
        branch = task.get("branch")
        require(branch == f"agent/{role.lower()}/{tid}", "Bad branch binding")
        require(tid not in ids and branch not in branches, "Duplicate task")
        ids.add(tid)
        branches.add(branch)
        require(task.get("state") in ("ready", "planned", "blocked", "retired"), "Bad task state")
        changes = task.get("changes")
        require(isinstance(changes, list) and (task["state"] != "ready" or bool(changes)), "Missing scope")
        paths = []
        for item in changes:
            path, status = item.get("path"), item.get("status")
            require(valid_path(path) and status in ("A", "M", "D"), "Bad scope entry")
            require(not path.startswith((".github/", "tools/coordination/", "docs/coordination/")) or
                    (path == f"docs/coordination/decisions/{tid}.md" and status == "A") or
                    (path == f"docs/coordination/handoffs/{tid}.md" and status == "A"),
                    "Agent cannot write coordination control files")
            require(path != "AGENTS.md", "Agent cannot edit governing rules")
            paths.append(path)
        require(len(paths) == len(set(paths)), "Duplicate path")
        if task.get("kind") == "adr_proposal_only":
            require(changes == [{"path": f"docs/coordination/decisions/{tid}.md", "status": "A"}], "ADR must be one new proposal")
        require(isinstance(task.get("depends_on_artifacts"), list) and all(valid_path(p) for p in task["depends_on_artifacts"]), "Bad dependencies")
        require(task.get("card") == f"docs/coordination/tasks/{tid}.md", "Bad card")
    return data

def changed(base, head):
    fields = git("diff", "--name-status", "-z", "--no-renames", base, head).decode("utf-8").split("\0")[:-1]
    require(len(fields) % 2 == 0, "Invalid diff")
    result = {}
    for status, path in zip(fields[::2], fields[1::2]):
        require(valid_path(path) and status in ("A", "M", "D"), "Unsupported path/status")
        require(path not in result, "Duplicate diff path")
        result[path] = status
        if status != "D":
            mode = git("ls-tree", "-z", head, "--", path).split(b" ", 1)[0]
            require(mode == b"100644" or mode == b"100755", "Only regular files")
    return result

def exists(ref, path):
    return subprocess.run(["git", "cat-file", "-e", ref + ":" + path], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0

def governance_allowed(path):
    return path in {"AGENTS.md", "docs/coordination/README.md", "docs/coordination/ADMISSION.md",
                    "docs/coordination/dispatch.json", "docs/coordination/registry.json",
                    "docs/coordination/decisions/README.md"} or bool(re.fullmatch(
                    r"docs/coordination/(?:tasks/[A-Z]+-[0-9]{3}(?:-[A-Z0-9]+)?|roles/A[1-5]|prompts/(?:A[1-5]|CONTINUE|BOOTSTRAP)|decisions/accepted/[A-Z0-9-]+)\.md", path))

def verify(base, head, branch):
    require(all(re.fullmatch(r"[0-9a-f]{40}", x) for x in (base, head)), "Invalid revision")
    require(subprocess.run(["git", "merge-base", "--is-ancestor", base, head]).returncode == 0, "Stale base")
    data = validate_policy(json.loads(git("show", base + ":docs/coordination/dispatch.json")))
    diff = changed(base, head)
    require(bool(diff), "Empty diff")
    if re.fullmatch(r"coordination/a5/[A-Z]+-[0-9]{3}", branch):
        require(all(s in ("A", "M") and governance_allowed(p) for p,s in diff.items()), "Governance scope violation")
        candidate = validate_policy(json.loads(git("show", head + ":docs/coordination/dispatch.json")))
        for task in candidate["tasks"]:
            if task["state"] == "ready":
                require(exists(head, task["card"]), "Missing ready task card")
        print("Governance scope passed; owner authorization and manual policy review still required")
        return
    matches = [t for t in data["tasks"] if t["branch"] == branch and t["state"] == "ready"]
    require(len(matches) == 1, "Task not ready or branch not assigned")
    task = matches[0]
    require(exists(base, task["card"]), "Missing approved task card")
    require(all(exists(base, p) for p in task["depends_on_artifacts"]), "Missing dependency artifact")
    expected = {c["path"]: c["status"] for c in task["changes"]}
    require(diff == expected, "Exact task scope/status mismatch")
    if task["kind"] == "adr_proposal_only":
        require(all(git("ls-tree", "-z", head, "--", p).startswith(b"100644 ") for p in diff), "ADR must be normal non-executable file")
    print("Coordination scope passed:", task["id"])

if __name__ == "__main__":
    require(len(sys.argv) == 4, "usage: verify_scope.py BASE HEAD BRANCH")
    verify(*sys.argv[1:])
