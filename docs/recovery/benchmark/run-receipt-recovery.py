"""Rehearse receipt recovery from a paused synthetic snapshot on disposable loopback schemas."""

import argparse
import json
import os
from pathlib import Path
import secrets
import tempfile

from receipt_recovery import CATALOG, FIXTURE, ROLLBACK, rehearse_snapshot
from run import SYSTEM_SCHEMAS, archive_checkout, ci_run, mysql, run, schema


def recover(repo, candidate, rollback):
    if set(mysql("SHOW DATABASES").splitlines()) - SYSTEM_SCHEMAS:
        raise RuntimeError("Use a disposable loopback database with only system schemas")
    prefix = f"yasb_receipt_rehearsal_{secrets.token_hex(4)}"
    source_db, restored_db, rollback_db = (f"{prefix}_{role}" for role in ("source", "restored", "rollback"))

    with tempfile.TemporaryDirectory(prefix="yasb-receipts-") as temporary, \
            schema(source_db), schema(restored_db), schema(rollback_db):
        work = Path(temporary)
        current, previous = work / "candidate", work / "rollback"
        archive_checkout(repo, candidate, current, "src", "jdf.php", FIXTURE, CATALOG)
        archive_checkout(repo, rollback, previous, "src", "jdf.php")
        return {"candidate": candidate, "rollback": rollback, "ci_run": ci_run(),
                **rehearse_snapshot(current, previous, source_db, restored_db, rollback_db)}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True, type=Path)
    parser.add_argument("--candidate", default="HEAD")
    parser.add_argument("--rollback", default=ROLLBACK)
    args = parser.parse_args()
    if "MYSQL_PWD" not in os.environ:
        parser.error("MYSQL_PWD is required for the disposable database")
    repo = args.repo.resolve()
    command = ["git", "-C", str(repo), "rev-parse", "--verify", "--end-of-options"]
    candidate = run([*command, args.candidate + "^{commit}"]).strip()
    rollback = run([*command, args.rollback + "^{commit}"]).strip()
    print(json.dumps(recover(repo, candidate, rollback), indent=2))
