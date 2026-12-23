"""Exercise the provenance CLI against an archive with production-shaped exclusions."""

import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory
import unittest


COMMAND = Path(__file__).with_name("release-provenance.py")
ORIGINAL = b"<?php\n$hookParams = [\n];\nif (!is_array($rxSetHookResp) || empty($rxSetHookResp['ok'])) {\n    exit(1);\n}\nrequire 'next.php';\n"
INITIALIZED = b"<?php\n// Webhook is configured by Rebecca with a secret token.\nrequire 'next.php';\n"


class ProvenanceTest(unittest.TestCase):
    def setUp(self):
        scratch = TemporaryDirectory()
        self.addCleanup(scratch.cleanup)
        root = Path(scratch.name)
        self.repo = root / "git-reference"
        self.snapshot = root / "private-archive"
        self.repo.mkdir()
        self.snapshot.mkdir()
        self.git("init", "-q")
        files = {"table.php": ORIGINAL, "version": b"1.3.5\n", "panel/login.php": b"login",
                 "app/home.js": b"source", "app/index.php": b"mount source", "app/assets/theme.js": b"mount source",
                 "config.php": b"configuration placeholder", "installer/index.php": b"removed by Rebecca"}
        for path, content in files.items():
            self.write(self.repo, path, content)
        self.git("add", ".")
        self.git("-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid", "commit", "-qm", "reference")
        for path, content in files.items():
            self.write(self.snapshot, path, content)

    @staticmethod
    def write(root, path, content):
        dest = root / path
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(content)

    def git(self, *args):
        return subprocess.check_output(["git", "-C", str(self.repo), *args], text=True).strip()

    def report(self, *args):
        result = subprocess.run([sys.executable, str(COMMAND), "--repo", str(self.repo), "--revision", "HEAD",
                                 "--snapshot", str(self.snapshot), *args], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn(str(self.snapshot), result.stdout)
        self.assertNotIn("fixture-secret", result.stdout)
        return json.loads(result.stdout)

    def test_exact_and_rebecca_transformed_table(self):
        report = self.report()
        self.assertEqual(report["reference"], self.git("rev-parse", "HEAD"))
        self.assertEqual(report["status"], "scoped_match")
        self.assertEqual(report["counts"]["identical"], 4)
        self.write(self.snapshot, "table.php", INITIALIZED)
        self.write(self.snapshot, "config.php", b"fixture-secret")
        (self.snapshot / "installer/index.php").unlink()
        self.write(self.snapshot, "app/index.php", b"different mounted bootstrap")
        self.write(self.snapshot, "app/assets/theme.js", b"different mounted asset")
        report = self.report("--details")
        self.assertEqual(report["status"], "scoped_match")
        self.assertEqual(report["paths"]["rebecca_initialized"], ["table.php"])
        self.assertEqual(report["counts"]["identical"], 3)

    def test_unrelated_installer_change_stays_a_difference(self):
        self.write(self.snapshot, "table.php", INITIALIZED.replace(b"next.php", b"other.php"))
        (self.snapshot / "version").unlink()
        self.write(self.snapshot, "private-extra.php", b"fixture-secret")
        report = self.report("--details")
        self.assertEqual(report["status"], "differences_found")
        self.assertEqual(report["paths"]["different"], ["table.php"])
        self.assertEqual(report["paths"]["missing"], ["version"])
        self.assertNotIn("paths", self.report())

    def test_linked_directory_is_outside_comparison(self):
        (self.snapshot / "panel/login.php").unlink()
        (self.snapshot / "panel").rmdir()
        (self.snapshot / "panel").symlink_to(self.repo / "panel", target_is_directory=True)
        report = self.report("--details")
        self.assertEqual(report["status"], "differences_found")
        self.assertEqual(report["paths"]["unsafe"], ["panel/login.php"])


if __name__ == "__main__":
    unittest.main()
