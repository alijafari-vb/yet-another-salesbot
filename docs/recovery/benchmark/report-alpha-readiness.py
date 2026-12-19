"""Join installation and recovery evidence for one synthetic alpha candidate."""

import argparse
import json
from pathlib import Path
import re

from rebecca_profile import REBECCA_PROFILE
from run import ci_run


def require(condition, message):
    if not condition:
        raise ValueError(message)


def fixture_catalog(rows, digest):
    require(type(rows) is int and rows > 0 and re.fullmatch(r"[0-9a-f]{64}", digest), "Invalid catalog evidence")
    return {"rows": rows, "sha256": digest}


def summarize(candidate, installation, recovery, provenance, require_installed=False, require_rebecca=False):
    require(re.fullmatch(r"[0-9a-f]{40}(?:[0-9a-f]{24})?", candidate), "Supply the full candidate SHA")
    require(installation["candidate"] == recovery["candidate"] == candidate, "Evidence must use the exact same candidate SHA")
    origin = installation.get("ci_run")
    require(origin == recovery.get("ci_run") and (provenance is None or origin == provenance),
            "Evidence must come from the same CI run and attempt")

    paths = installation["paths"]
    require(paths.keys() == {"clean", "upgrade", "replay"}, "Installation must include clean, upgrade and replay")
    clean = paths["clean"]
    expected_web = {"route": "/panel/login.php", "status": 200, "php": clean["php"]["version"]}
    profile = clean["web"].get("rebecca_profile")
    if require_rebecca or profile is not None:
        require(profile == REBECCA_PROFILE and profile["https_session"] is True,
                "Installation must verify the pinned Rebecca HTTPS panel profile")
        expected_web["rebecca_profile"] = profile
    for path, evidence in paths.items():
        require(evidence["php"]["sapi"] == "cli" and evidence["web"] == expected_web,
                f"Panel health or runtime mismatch after {path}")
        require(evidence["php"] == clean["php"] and evidence["database"] == clean["database"]
                and evidence["code"] == clean["code"], f"Installation evidence disagrees after {path}")
    database = clean["database"]
    require(database["version"] == recovery["database"], "Installation and recovery database versions disagree")

    snapshot = installation.get("recovery_snapshot_sha256")
    if require_installed or snapshot is not None or "installed_paths" in recovery:
        require(isinstance(snapshot, str) and re.fullmatch(r"[0-9a-f]{64}", snapshot)
                and recovery.get("snapshot_sha256") == snapshot
                and recovery.get("restored_snapshot_sha256") == {"rollback": snapshot, "restored": snapshot},
                "Recovery must restore the exact full installation snapshot on both paths")
        recovered_paths = recovery.get("installed_paths", {})
        require(recovered_paths.keys() == {"rollback", "restored"}, "Both full recovery paths must be verified")
        expected = {"catalog_sha256": database["catalog_sha256"], "web": clean["web"],
                    "wallet_balance": installation["fixture_wallet_balance"], "pending_webhooks": 1}
        require(all(path == expected for path in recovered_paths.values()),
                "Recovered catalog, panel, wallet or webhook disagrees with installation evidence")
        require(recovery.get("post_snapshot_form_rejected") is True,
                "Recovery must reject forms from the discarded post-snapshot state")

    rehearsal = recovery["candidate_recovery"]
    before, after = rehearsal["snapshot"], rehearsal["after"]
    require(before == recovery["rollback_projection"] and before["paused"] is True and after["paused"] is False,
            "The rollback and restored candidate must share the same paused snapshot")
    audit = rehearsal["audit"]
    require(audit["pages"] > 0 and audit["checked"] >= audit["pages"] and audit["managed_verified"] > 0,
            "The recovered receipt ledger must have a complete audit")
    require(audit["blocked_total"] == audit["blocked_reasons"].get("legacy_settlement_without_receipt", 0) > 0,
            "The synthetic legacy receipt discrepancy must remain visible")
    require(rehearsal["paused_write_rejected"] is True and rehearsal["stale_form_rejected"] is True
            and rehearsal["replay_effects"] == 1 and after["order_revision"] == before["order_revision"] + 1,
            "Recovery must reject old writes and apply the new receipt once")
    received = after["collected"] - before["collected"]
    require(received > 0 and before["order_outstanding"] - after["order_outstanding"] == received
            and before["person_outstanding"] - after["person_outstanding"] == received,
            "Restored receipt and outstanding balances disagree")
    return {
        "format": 1,
        "release": "2.0.0-alpha.1",
        "candidate": candidate,
        "ci_run": origin,
        "environment": "synthetic_fixture",
        "decision": "hold",
        "gates": {
            "A8": {
                "fixture": "passed", "target": "pending",
                "installation_baseline": installation["baseline"], "php": clean["php"]["version"], "database": database["version"],
                "catalog": fixture_catalog(database["catalog_rows"], database["catalog_sha256"]),
                "fixture_wallet_balance": installation["fixture_wallet_balance"],
                "panel_http": {path: paths[path]["web"]["status"] for path in ("clean", "upgrade", "replay")},
                **({"rebecca_profile": profile} if profile is not None else {}),
                "required": ["target_runtime_and_code_provenance", "matching_staging_install_and_upgrade"],
            },
            "A9": {
                "fixture": "passed", "target": "pending",
                "rollback_revision": recovery["rollback"],
                "catalog": fixture_catalog(recovery["catalog"]["rows"], recovery["catalog"]["sha256"]),
                "audit_pages": audit["pages"], "blocked_receipts": audit["blocked_total"],
                "collected_before": before["collected"], "collected_after": after["collected"],
                **({"installed_snapshot_sha256": snapshot} if snapshot is not None else {}),
                "required": ["authorized_frozen_snapshot", "target_reconciliation_and_restore"],
            },
            "A10": {"target": "pending", "required": ["A8", "A9", "completed_same_sha_ci", "release_review"]},
        },
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--candidate", required=True)
    parser.add_argument("--installation", required=True, type=Path)
    parser.add_argument("--recovery", required=True, type=Path)
    parser.add_argument("--require-installed-snapshot", action="store_true")
    parser.add_argument("--require-rebecca-profile", action="store_true")
    args = parser.parse_args()
    try:
        report = summarize(args.candidate, json.loads(args.installation.read_text()), json.loads(args.recovery.read_text()),
                           ci_run(), require_installed=args.require_installed_snapshot, require_rebecca=args.require_rebecca_profile)
    except (ValueError, KeyError, TypeError, AttributeError, OSError) as error:
        parser.exit(1, f"Alpha evidence rejected: {error}\n")
    print(json.dumps(report, indent=2))
