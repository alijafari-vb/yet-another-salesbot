"""Check readiness rejection paths against the generated installation and recovery reports."""

from copy import deepcopy
import json
from pathlib import Path
import runpy
import sys


summarize = runpy.run_path(str(Path(__file__).with_name("report-alpha-readiness.py")))["summarize"]
root = Path(sys.argv[1])
installation = json.loads((root / "yasb-release-preflight.json").read_text())
recovery = json.loads((root / "yasb-receipt-recovery.json").read_text())
candidate = installation["candidate"]
provenance = installation.get("ci_run")

report = summarize(candidate, installation, recovery, provenance, require_installed=True, require_rebecca=True)
if report["decision"] != "hold" or any(reported["target"] != "pending" for reported in report["gates"].values()):
    raise RuntimeError("Synthetic evidence must leave the target gates pending")


def rejects(install, restore, expected):
    try:
        summarize(candidate, install, restore, provenance, require_installed=True, require_rebecca=True)
    except ValueError as error:
        if expected in str(error):
            return
        raise
    raise RuntimeError(f"Expected rejection for {expected}")


rejects(installation, recovery | {"candidate": "d" * 40}, "candidate SHA")
rejects(installation, recovery | {"ci_run": {"id": "1", "attempt": "9"}}, "CI run and attempt")
incorrect = deepcopy(installation)
incorrect["paths"]["upgrade"]["web"]["status"] = 503
rejects(incorrect, recovery, "Panel health or runtime mismatch")
incorrect = deepcopy(installation)
incorrect["paths"]["clean"]["web"]["rebecca_profile"]["https_session"] = False
rejects(incorrect, recovery, "pinned Rebecca HTTPS panel profile")
incorrect = deepcopy(recovery)
incorrect["installed_paths"]["rollback"]["web"]["rebecca_profile"]["anonymous_redirect"] = 200
rejects(installation, incorrect, "Recovered catalog, panel, wallet or webhook disagrees")
incorrect = deepcopy(recovery)
incorrect["candidate_recovery"]["replay_effects"] = 2
rejects(installation, incorrect, "apply the new receipt once")
incorrect = deepcopy(recovery)
incorrect["candidate_recovery"]["after"]["person_outstanding"] += 1
rejects(installation, incorrect, "outstanding balances disagree")
incorrect = deepcopy(recovery)
incorrect["restored_snapshot_sha256"]["rollback"] = "0" * 64
rejects(installation, incorrect, "exact full installation snapshot")
incorrect = deepcopy(recovery)
incorrect["installed_paths"]["restored"]["pending_webhooks"] = 0
rejects(installation, incorrect, "webhook disagrees with installation evidence")
rejects(installation, recovery | {"post_snapshot_form_rejected": False}, "discarded post-snapshot state")
print("Alpha readiness enforced HOLD and rejected mismatched release, full-snapshot, Rebecca profile, panel, replay and balance evidence.")
