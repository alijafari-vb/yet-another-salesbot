"""Batch guard tests using real disposable Git repositories."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

GUARD = Path(__file__).with_name("verify_scope.py").resolve()
POLICY = "docs/coordination/dispatch.json"
MANIFEST = "docs/coordination/batches/BATCH-001.json"
BRANCH = "coordination/a5/BATCH-001"

class BatchTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.git("init", "-q")
        self.git("config", "user.email", "fixture@example.invalid")
        self.git("config", "user.name", "Fixture")
        self.tasks = []
        for i, tid in enumerate(("CORE-002", "REL-002"), 1):
            task = {"id":tid, "role":f"A{i}", "branch":f"agent/a{i}/{tid}", "state":"ready",
                    "kind":"stabilization", "changes":[{"path":f"src/{tid}.php", "status":"M"},
                    {"path":f"docs/coordination/handoffs/{tid}.md","status":"A"}],
                    "card":f"docs/coordination/tasks/{tid}.md", "depends_on_artifacts":["decision.md"]}
            self.tasks.append(task)
            self.write(task["card"], "task")
            self.write(f"src/{tid}.php", "old")
        self.write("decision.md", "approved")
        self.policy()
        self.base = self.commit("base")

    def tearDown(self):
        self.temp.cleanup()

    def git(self, *args, data=None):
        return subprocess.check_output(["git", *args], cwd=self.root, input=data,
                                       stderr=subprocess.DEVNULL).decode().strip()

    def write(self, name, content):
        p = self.root / name
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(content, encoding="utf-8")

    def policy(self):
        self.write(POLICY, json.dumps({"version":2, "target":"integration/next", "tasks":self.tasks}))

    def commit(self, msg):
        self.git("add", "-A")
        self.git("commit", "-qm", msg)
        return self.git("rev-parse", "HEAD")

    def checkout(self, sha):
        self.git("checkout", "--detach", "-q", sha)

    def members(self, extra=False, duplicate=False):
        result = []
        for i, task in enumerate(self.tasks, 1):
            self.checkout(self.base)
            for change in task["changes"]:
                self.write(change["path"], "reviewed " + task["id"])
            if extra and i == 1:
                self.write("unexpected.txt", "bad")
            h = self.commit("member " + task["id"])
            result.append({"task_id":task["id"], "pr":1 if duplicate else i, "review_base":self.base, "head":h})
        return result

    def batch(self, members, target=None, mutate=None, wrong_parent=False, extra=False):
        target = target or self.base
        self.checkout(target)
        for member in members:
            task = next(t for t in self.tasks if t["id"] == member["task_id"])
            for c in task["changes"]:
                self.git("checkout", member["head"], "--", c["path"])
        if mutate:
            self.write(mutate, "not reviewed")
        if extra:
            self.write("extra.txt", "bad")
        self.write(MANIFEST, json.dumps({"version":1,"batch_id":"BATCH-001","base":target,"members":members}))
        self.git("add", "-A")
        tree = self.git("write-tree")
        parents = [target] + [m["head"] for m in members]
        if wrong_parent:
            parents = parents[:-1]
        args = ["commit-tree", tree]
        for parent in parents:
            args.extend(["-p", parent])
        return self.git(*args, data=b"batch\n")

    def check(self, h, target=None, ok=True, branch=BRANCH):
        p = subprocess.run([sys.executable,str(GUARD),target or self.base,h,branch],
                           cwd=self.root,capture_output=True,text=True)
        self.assertEqual(p.returncode == 0, ok, p.stdout + p.stderr)

    def test_exact_batch(self):
        self.check(self.batch(self.members()))

    def test_disjoint_stale_members(self):
        ms = self.members()
        self.checkout(self.base)
        self.write("unrelated.txt","new")
        target = self.commit("target advanced")
        self.check(self.batch(ms,target),target)

    def test_changed_reviewed_blob(self):
        self.check(self.batch(self.members(),mutate="src/CORE-002.php"),ok=False)

    def test_extra_batch_file(self):
        self.check(self.batch(self.members(),extra=True),ok=False)

    def test_extra_member_file(self):
        self.check(self.batch(self.members(extra=True)),ok=False)

    def test_missing_parent(self):
        self.check(self.batch(self.members(),wrong_parent=True),ok=False)

    def test_duplicate_pr(self):
        self.check(self.batch(self.members(duplicate=True)),ok=False)

    def test_target_overlap(self):
        ms = self.members()
        self.checkout(self.base)
        self.write("src/CORE-002.php","target changed")
        target=self.commit("overlap")
        self.check(self.batch(ms,target),target,False)

    def test_dependency_changed(self):
        ms=self.members()
        self.checkout(self.base)
        self.write("decision.md","changed")
        target=self.commit("policy prerequisite changed")
        self.check(self.batch(ms,target),target,False)

    def test_retired_member(self):
        ms=self.members()
        self.checkout(self.base)
        self.tasks[0]["state"]="retired"
        self.policy()
        target=self.commit("retire")
        self.check(self.batch(ms,target),target,False)

    def test_wrong_branch(self):
        self.check(self.batch(self.members()),ok=False,branch="agent/a1/CORE-002")

if __name__ == "__main__":
    unittest.main()
