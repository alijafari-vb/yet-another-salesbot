"""Shared recovery assertions for disposable synthetic receipt databases."""

import hashlib
import json
import os
import re
import shutil
import subprocess
import tempfile
import time

from run import fixture_db_host, mysql, mysql_command, run


ROLLBACK = "419668245d1c1019a155a1026cf236e32578ea2d"
FIXTURE = "docs/recovery/spike/receipt-restore-fixture.php"
CATALOG = "docs/recovery/schema/catalog.sql"
MYSQL_COLUMN_CHARSET = re.compile(
    rb"^(  `(?:[^`\r\n]|``)+` [a-z]+(?:\((?:[^'()\r\n]|'(?:[^'\\\r\n]|\\.|'')*')*\))?)"
    rb" CHARACTER SET utf8mb4(?= COLLATE utf8mb4_[a-z0-9_]+\b)"
)


def fixture(path, root, database, action, previous_generation="", post_snapshot_generation=""):
    environment = dict(os.environ, YASB_REHEARSAL_ROOT=str(root), YASB_REHEARSAL_OLD_GENERATION=previous_generation,
                       YASB_REHEARSAL_POST_SNAPSHOT_GENERATION=post_snapshot_generation,
                       FAOXIMA_TEST_DSN=f"mysql:host={fixture_db_host()};dbname={database};charset=utf8mb4",
                       FAOXIMA_TEST_DB_USER="root", FAOXIMA_TEST_DB_PASSWORD=os.environ["MYSQL_PWD"])
    return json.loads(run(["php", str(path), action], cwd=root, env=environment))


def fingerprint(database, catalog):
    rows = mysql(f"USE {database};\n{catalog}").splitlines()
    if not rows:
        raise RuntimeError("The receipt schema catalog was empty")
    return {"rows": len(rows), "sha256": hashlib.sha256("\n".join(rows).encode()).hexdigest()}


def snapshot_fingerprint(output, mysql_dump):
    digest = hashlib.sha256()
    for line in output:
        # MySQL can print the charset implied by the same column collation after import.
        if mysql_dump and line.startswith(b"  `"):
            line = MYSQL_COLUMN_CHARSET.sub(rb"\1", line, count=1)
        digest.update(line)
    return digest.hexdigest()


def write_snapshot(database, output):
    dump_client = shutil.which("mariadb-dump")
    command = [dump_client or "mysqldump", "--host=127.0.0.1", "--user=root", "--single-transaction",
               "--skip-lock-tables", "--no-tablespaces", "--hex-blob", "--triggers", "--routines", "--events",
               "--skip-comments", "--skip-dump-date", "--order-by-primary"]
    if not dump_client:
        command.extend(["--column-statistics=0", "--set-gtid-purged=OFF"])
    subprocess.run([*command, database], stdout=output, check=True, timeout=60)
    size = output.tell()
    if not size:
        raise RuntimeError("The database dump was empty")
    output.seek(0)
    digest = snapshot_fingerprint(output, mysql_dump=dump_client is None)
    output.seek(0)
    return size, digest


def rehearse_snapshot(current, previous, source_db, restored_db, rollback_db, seed_action="seed"):
    path = current / FIXTURE
    catalog = (current / CATALOG).read_text()
    seed = fixture(path, current, source_db, seed_action)
    if seed["projection"] != {"paused": True, "order_booked": 780000, "order_revision": 3, "collected": 300000,
                              "order_outstanding": 480000, "person_outstanding": 535000}:
        raise RuntimeError("The frozen source does not match the known receipt balances")
    expected_schema = fingerprint(source_db, catalog)

    with tempfile.TemporaryFile() as dump:
        dump_bytes, snapshot_sha = write_snapshot(source_db, dump)
        generation = seed["discarded_fixture_generation"]
        mutated = fixture(path, current, source_db, "after-restore", generation)
        post_snapshot_generation = mysql(f"SELECT generation FROM {source_db}.admin_manual_receipt_control WHERE id=1")
        if not post_snapshot_generation or post_snapshot_generation == generation:
            raise RuntimeError("The source mutation must have issued a distinct receipt generation")

        timings, copies = {}, {}
        for role, database in (("rollback", rollback_db), ("restored", restored_db)):
            dump.seek(0)
            started = time.monotonic()
            subprocess.run([*mysql_command(), database], stdin=dump, check=True, timeout=60)
            timings[role] = round((time.monotonic() - started) * 1000, 3)
            if fingerprint(database, catalog) != expected_schema:
                raise RuntimeError(f"The database catalog changed on the {role} path")
            with tempfile.TemporaryFile() as copy:
                _, copies[role] = write_snapshot(database, copy)
            if copies[role] != snapshot_sha:
                raise RuntimeError(f"The normalized database dump changed on the {role} path")

    older_projection = fixture(path, previous, rollback_db, "measure")
    restored = fixture(path, current, restored_db, "after-restore", generation, post_snapshot_generation)
    if older_projection != seed["projection"] or restored["snapshot"] != seed["projection"]:
        raise RuntimeError("The rollback code and restored candidate must both see the frozen balances")
    if mutated != restored or mutated["after"] == seed["projection"]:
        raise RuntimeError("The source mutation must be absent from the snapshot and reproducible after restore")
    if fixture(path, previous, rollback_db, "measure") != older_projection:
        raise RuntimeError("Writes on the restored candidate changed the read-only rollback copy")

    return {"database": mysql("SELECT VERSION()"), "catalog": expected_schema, "snapshot_bytes": dump_bytes,
            "snapshot_sha256": snapshot_sha, "restored_snapshot_sha256": copies, "import_ms": timings,
            "rollback_projection": older_projection, "candidate_recovery": restored,
            "post_snapshot_form_rejected": True}
