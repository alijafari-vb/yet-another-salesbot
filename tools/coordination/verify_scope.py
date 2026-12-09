"""Trusted target scope verifier. Execute the BASE copy with no write privileges."""
import json
import re
import subprocess
import sys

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
            mode = git("--literal-pathspecs", "ls-tree", "-z", head, "--", path).split(b" ", 1)[0]
            require(mode == b"100644" or mode == b"100755", "Only regular files")
    return result

def exists(ref, path):
    return subprocess.run(["git", "cat-file", "-e", ref + ":" + path], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0

def governance_allowed(path):
    return path in {"AGENTS.md", "docs/coordination/README.md", "docs/coordination/ADMISSION.md",
                    "docs/coordination/dispatch.json", "docs/coordination/registry.json",
                    "docs/coordination/decisions/README.md"} or bool(re.fullmatch(
                    r"docs/coordination/(?:tasks/[A-Z]+-[0-9]{3}(?:-[A-Z0-9]+)?|roles/A[1-5]|prompts/(?:A[1-5]|CONTINUE|BOOTSTRAP)|decisions/accepted/[A-Z0-9-]+)\.md", path))

# Batch admission: preserve reviewed commit content; do not infer review authority from JSON.
# A5 checks actual source PR, exact head, CI, review evidence and owner authorization separately.

def ancestor(a, b):
    return subprocess.run(["git", "merge-base", "--is-ancestor", a, b], check=False).returncode == 0

def revision(value):
    return isinstance(value, str) and re.fullmatch(r"[0-9a-f]{40}", value) is not None

def tree_entry(ref, path):
    return git("--literal-pathspecs", "ls-tree", "-z", ref, "--", path)

def verify_member(base, old_base, head, task):
    require(revision(old_base) and revision(head), "Bad member revision")
    require(ancestor(old_base, base) and ancestor(old_base, head), "Member review base not common ancestor")
    previous = validate_policy(json.loads(git("show", old_base + ":docs/coordination/dispatch.json")))
    matches = [t for t in previous["tasks"] if t["id"] == task["id"]]
    require(matches == [task] and task["state"] == "ready", "Member policy changed or not ready")
    for path in [task["card"]] + task["depends_on_artifacts"]:
        entry = tree_entry(base, path)
        require(bool(entry) and entry == tree_entry(old_base, path), "Missing or changed member dependency/card")
    expected = {c["path"]: c["status"] for c in task["changes"]}
    require(changed(old_base, head) == expected, "Member exact scope mismatch")
    for path in expected:
        require(tree_entry(old_base, path) == tree_entry(base, path), "Member path changed on target")
    if task["kind"] == "adr_proposal_only":
        require(all(tree_entry(head, p).startswith(b"100644 ") for p in expected), "ADR must be non-executable")
    return expected

def verify_batch(base, head, branch, data):
    batch_id = branch.rsplit("/", 1)[1]
    manifest_path = "docs/coordination/batches/" + batch_id + ".json"
    require(tree_entry(head, manifest_path).startswith(b"100644 "), "Missing regular batch manifest")
    manifest = json.loads(git("show", head + ":" + manifest_path))
    require(isinstance(manifest, dict) and set(manifest) == {"version", "batch_id", "base", "members"}, "Invalid batch manifest")
    require(manifest["version"] == 1 and manifest["batch_id"] == batch_id and manifest["base"] == base, "Batch base or ID mismatch")
    members = manifest["members"]
    require(isinstance(members, list) and 2 <= len(members) <= 4, "Batch must contain 2–4 tasks")
    expected = {manifest_path: "A"}
    parents = [base]
    ids, prs = set(), set()
    for member in members:
        require(isinstance(member, dict) and set(member) == {"task_id", "pr", "review_base", "head"}, "Invalid batch member")
        tid, pr, old_base, source = member["task_id"], member["pr"], member["review_base"], member["head"]
        require(isinstance(tid, str) and tid not in ids, "Duplicate batch task")
        require(type(pr) is int and pr > 0 and pr not in prs, "Invalid or duplicate PR")
        require(revision(source) and source not in parents, "Duplicate or invalid member head")
        matches = [t for t in data["tasks"] if t["id"] == tid and t["state"] == "ready"]
        require(len(matches) == 1, "Unknown or inactive member task")
        paths = verify_member(base, old_base, source, matches[0])
        require(not set(paths).intersection(expected), "Overlapping batch scopes")
        for path in paths:
            require(tree_entry(source, path) == tree_entry(head, path), "Batch changed reviewed file: " + path)
        expected.update(paths)
        ids.add(tid)
        prs.add(pr)
        parents.append(source)
    require(git("rev-list", "--parents", "-n", "1", head).decode().split() == [head] + parents,
            "Batch parents must be current target followed by exact reviewed member heads")
    require(changed(base, head) == expected, "Batch contains missing or extra changes")
    print("Batch scope passed:", batch_id, "members:", ", ".join(sorted(ids)))

def verify(base, head, branch):
    require(all(re.fullmatch(r"[0-9a-f]{40}", x) for x in (base, head)), "Invalid revision")
    data = validate_policy(json.loads(git("show", base + ":docs/coordination/dispatch.json")))
    if re.fullmatch(r"coordination/a5/BATCH-[0-9]{3,6}", branch):
        require(ancestor(base, head), "Stale batch base")
        verify_batch(base, head, branch, data)
        return
    if re.fullmatch(r"coordination/a5/[A-Z]+-[0-9]{3}", branch):
        require(ancestor(base, head), "Stale governance base")
        diff = changed(base, head)
        require(bool(diff), "Empty diff")
        require(all(s in ("A", "M") and governance_allowed(p) for p,s in diff.items()), "Governance scope violation")
        candidate = validate_policy(json.loads(git("show", head + ":docs/coordination/dispatch.json")))
        for task in candidate["tasks"]:
            if task["state"] == "ready":
                require(exists(head, task["card"]), "Missing ready task card")
        print("Governance scope passed; owner authorization and manual policy review still required")
        return
    require(ancestor(base, head), "Stale individual base; eligible reviewed heads may use batch admission")
    diff = changed(base, head)
    require(bool(diff), "Empty diff")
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
