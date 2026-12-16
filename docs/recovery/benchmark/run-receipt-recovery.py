"""Rehearse receipt recovery from a paused synthetic snapshot on disposable loopback schemas."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import tempfile
import time

from run import SYSTEM_SCHEMAS, archive_checkout, ci_run, mysql, mysql_command, run, schema


ROLLBACK = "419668245d1c1019a155a1026cf236e32578ea2d"
FIXTURE = "docs/recovery/spike/receipt-restore-fixture.php"
CATALOG = "docs/recovery/schema/catalog.sql"


def fixture(path, root, database, action, previous_generation=""):
    environment = dict(os.environ, YASB_REHEARSAL_ROOT=str(root), YASB_REHEARSAL_OLD_GENERATION=previous_generation,
                       FAOXIMA_TEST_DSN=f"mysql:host=127.0.0.1;dbname={database};charset=utf8mb4",
                       FAOXIMA_TEST_DB_USER="root", FAOXIMA_TEST_DB_PASSWORD=os.environ["MYSQL_PWD"])
    return json.loads(run(["php", str(path), action], cwd=root, env=environment))


def fingerprint(database, catalog):
    rows = mysql(f"USE {database};\n{catalog}").splitlines()
    if not rows:
        raise RuntimeError("The receipt schema catalog was empty")
    return {"rows": len(rows), "sha256": hashlib.sha256("\n".join(rows).encode()).hexdigest()}


def recover(repo, candidate, rollback):
    if set(mysql("SHOW DATABASES").splitlines()) - SYSTEM_SCHEMAS:
        raise RuntimeError("Use a disposable loopback database with only system schemas")
    prefix = f"yasb_receipt_rehearsal_{secrets.token_hex(4)}"
    source_db, restored_db, rollback_db = (f"{prefix}_{role}" for role in ("source", "restored", "rollback"))

    with tempfile.TemporaryDirectory(prefix="yasb-receipts-") as temporary, \
            schema(source_db), schema(restored_db), schema(rollback_db), tempfile.TemporaryFile() as dump:
        work = Path(temporary)
        current, previous = work / "candidate", work / "rollback"
        archive_checkout(repo, candidate, current, "src", "jdf.php", FIXTURE, CATALOG)
        archive_checkout(repo, rollback, previous, "src", "jdf.php")
        catalog = (current / CATALOG).read_text()
        path = current / FIXTURE
        seed = fixture(path, current, source_db, "seed")
        if seed["projection"] != {"paused": True, "order_booked": 780000, "order_revision": 3, "collected": 300000,
                                   "order_outstanding": 480000, "person_outstanding": 535000}:
            raise RuntimeError("The frozen source does not match the known receipt balances")
        expected_schema = fingerprint(source_db, catalog)

        dump_client = shutil.which("mariadb-dump")
        dump_command = [dump_client or "mysqldump", "--host=127.0.0.1", "--user=root", "--single-transaction",
                        "--skip-lock-tables", "--no-tablespaces", "--hex-blob", "--triggers", "--routines", "--events"]
        if not dump_client:
            dump_command.extend(["--column-statistics=0", "--set-gtid-purged=OFF"])
        subprocess.run([*dump_command, source_db], stdout=dump, check=True, timeout=60)
        dump_bytes = dump.tell()
        if not dump_bytes:
            raise RuntimeError("The database dump was empty")

        generation = seed["discarded_fixture_generation"]
        mutated = fixture(path, current, source_db, "after-restore", generation)
        timings = {}
        for role, database in (("rollback", rollback_db), ("restored", restored_db)):
            dump.seek(0)
            started = time.monotonic()
            subprocess.run([*mysql_command(), database], stdin=dump, check=True, timeout=60)
            timings[role] = round((time.monotonic() - started) * 1000, 3)
            if fingerprint(database, catalog) != expected_schema:
                raise RuntimeError(f"The database catalog changed on the {role} path")

        older_projection = fixture(path, previous, rollback_db, "measure")
        restored = fixture(path, current, restored_db, "after-restore", generation)
        if older_projection != seed["projection"] or restored["snapshot"] != seed["projection"]:
            raise RuntimeError("The rollback code and restored candidate must both see the frozen balances")
        if mutated != restored or mutated["after"] == seed["projection"]:
            raise RuntimeError("The source mutation must be absent from the snapshot and reproducible after restore")

        return {"candidate": candidate, "rollback": rollback, "ci_run": ci_run(), "database": mysql("SELECT VERSION()"),
                "catalog": expected_schema, "snapshot_bytes": dump_bytes, "import_ms": timings,
                "rollback_projection": older_projection, "candidate_recovery": restored}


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
