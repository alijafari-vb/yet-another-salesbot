import io
import json
import unittest
from unittest.mock import patch

import scope


class ScopeTests(unittest.TestCase):
    def setUp(self):
        repo = {"full_name": "owner/yasb"}
        self.event = {"action": "synchronize", "before": "a"*40, "pull_request": {
            "draft": True, "number": 310, "head": {"repo": repo, "sha": "b"*40},
            "base": {"repo": repo, "sha": "c"*40}}}
        self.run = {"id": 2, "event": "pull_request", "head_sha": "a"*40,
                    "path": ".github/workflows/regression.yml", "conclusion": "success",
                    "display_title": "Regression PR 310 base " + "c"*40}

    def test_docs_and_evidence(self):
        self.assertEqual(scope.classify(["docs/recovery/CURRENT-STATE.md",
            "docs/recovery/post-2.7/roadmap/checks.tsv", "docs/recovery/evidence/x/ui.png"]), "docs")
        self.assertEqual(scope.classify(["AGENTS.md", "app/assets/css/seller-store.css"]), "ui")

    def test_mixed_and_unknown(self):
        for path in ["table.php", "app/assets/app.js", "scripts/tests/pay.cjs", "a.sql",
                     "docs/benchmark/tool.py", ".github/workflows/regression.yml",
                     "docs/recovery/post-2.7/roadmap/batches.tsv", "docs/some-file.sh",
                     "docs/recovery/post-2.7/roadmap/scope.tsv", "bin/unknown"]:
            self.assertEqual(scope.classify(["README.md", "app/assets/style.css", path]), "full")
        self.assertEqual(scope.classify([]), "full")

    def test_release_and_fork(self):
        self.assertTrue(scope.eligible(self.event))
        for action in ["opened", "ready_for_review", "reopened"]:
            self.assertFalse(scope.eligible(dict(self.event, action=action)))
        self.assertFalse(scope.eligible({}))
        self.event["pull_request"]["draft"] = False
        self.assertFalse(scope.eligible(self.event))
        self.event["pull_request"]["draft"] = True
        self.event["pull_request"]["head"]["repo"] = {"full_name": "fork/yasb"}
        self.assertFalse(scope.eligible(self.event))

    def test_previous_result(self):
        prior = lambda runs: scope.prior_pass(runs, "a"*40, 310, "c"*40)
        self.assertTrue(prior([self.run]))
        for field in ("path", "display_title", "head_sha", "event", "conclusion"):
            self.assertFalse(prior([{**self.run, field: "different"}]))
        for result in (None, "failure", "cancelled", "skipped"):
            self.assertFalse(prior([self.run, dict(self.run, id=3, conclusion=result)]))
        self.assertFalse(prior([]))

    @patch.dict("os.environ", {"GITHUB_API_URL":"https://api.github.com",
                             "GITHUB_REPOSITORY":"owner/yasb", "GH_TOKEN":"fixture"})
    def test_select_with_prior_success(self):
        with patch.object(scope, "git", side_effect=[b"b"*40, b"docs", b"README.md\0"]), \
             patch.object(scope, "urlopen", return_value=io.BytesIO(
                 json.dumps({"workflow_runs": [self.run]}).encode())):
            self.assertEqual(scope.select(self.event), "docs")
        with patch.object(scope, "git", side_effect=[b"b"*40, b"[full-ci] candidate"]):
            self.assertEqual(scope.select(self.event), "full")
