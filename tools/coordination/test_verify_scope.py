"""Isolated git-fixture tests for trusted-base scope policy."""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

GUARD = Path(__file__).with_name("verify_scope.py").resolve()
TASK = "docs/coordination/decisions/CORE-001.md"
CARD = "docs/coordination/tasks/CORE-001.md"
DEP = "docs/coordination/handoffs/CORE-000.md"
POLICY = "docs/coordination/dispatch.json"
BRANCH = "agent/a1/CORE-001"

class ScopeTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.git("init", "-q")
        self.git("config", "user.email", "test@example.invalid")
        self.git("config", "user.name", "Scope fixture")
        self.data = {"version":2, "target":"integration/next", "tasks":[{
            "id":"CORE-001", "role":"A1", "branch":BRANCH, "state":"ready",
            "kind":"adr_proposal_only", "changes":[{"path":TASK,"status":"A"}],
            "depends_on_artifacts":[DEP], "card":CARD}]}
        self.write(POLICY, json.dumps(self.data))
        self.write(CARD, "task")
        self.write(DEP, "audit")
        self.base = self.commit("base")

    def tearDown(self):
        self.temp.cleanup()

    def git(self, *args):
        return subprocess.check_output(["git", *args], cwd=self.root, stderr=subprocess.DEVNULL).decode().strip()

    def write(self, name, content):
        p = self.root / name
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(content, encoding="utf-8")

    def commit(self, msg):
        self.git("add", "-A")
        self.git("commit", "-qm", msg)
        return self.git("rev-parse", "HEAD")

    def check(self, head, branch=BRANCH, ok=True, base=None):
        p = subprocess.run([sys.executable, str(GUARD), base or self.base, head, branch],
                           cwd=self.root, capture_output=True, text=True)
        self.assertEqual(p.returncode == 0, ok, p.stdout + p.stderr)

    def test_allowed(self):
        self.write(TASK, "proposal")
        self.check(self.commit("allowed"))

    def test_wrong_role(self):
        self.write(TASK, "proposal")
        self.check(self.commit("wrong"), "agent/a2/CORE-001", False)

    def test_extra_product(self):
        self.write(TASK, "proposal")
        self.write("src/change.php", "x")
        self.check(self.commit("extra"), ok=False)

    def test_policy_self_grant(self):
        self.write(TASK, "proposal")
        self.data["tasks"][0]["changes"].append({"path":"src/x.php","status":"A"})
        self.write(POLICY, json.dumps(self.data))
        self.write("src/x.php", "x")
        self.check(self.commit("self grant"), ok=False)

    def test_symlink(self):
        p = self.root / TASK
        p.parent.mkdir(parents=True, exist_ok=True)
        p.symlink_to("/tmp/nonexistent")
        self.check(self.commit("symlink"), ok=False)

    def test_stale(self):
        self.write(TASK, "proposal")
        old_head = self.commit("old")
        self.git("checkout", "--detach", self.base)
        self.write("other.md", "update")
        new_base = self.commit("base changed")
        self.check(old_head, ok=False, base=new_base)

    def test_missing_dependency(self):
        (self.root / DEP).unlink()
        base = self.commit("remove dependency")
        self.write(TASK, "proposal")
        self.check(self.commit("missing dependency"), ok=False, base=base)

    def test_existing_proposal_edit(self):
        self.write(TASK, "old")
        base = self.commit("delivered")
        self.write(TASK, "new")
        self.check(self.commit("edit"), ok=False, base=base)

    def test_governance_allowed(self):
        self.data["tasks"][0]["state"] = "retired"
        self.write(POLICY, json.dumps(self.data))
        self.check(self.commit("governance"), "coordination/a5/SETUP-002")

    def test_governance_no_workflow_or_source(self):
        self.write(".github/workflows/test.yml", "x")
        self.check(self.commit("workflow"), "coordination/a5/SETUP-002", False)

    def test_governance_invalid_candidate(self):
        self.data["tasks"][0]["role"] = "A5"
        self.write(POLICY, json.dumps(self.data))
        self.check(self.commit("invalid policy"), "coordination/a5/SETUP-002", False)

if __name__ == "__main__":
    unittest.main()
