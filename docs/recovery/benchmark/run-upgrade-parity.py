"""Compare an in-place checkout and finance upgrade with the preceding release."""

import argparse
import json
import os
from pathlib import Path
import runpy
import secrets
import subprocess
import tempfile

from receipt_recovery import FIXTURE, fixture
from run import SYSTEM_SCHEMAS, archive_checkout, mysql, run, schema


BASELINE = "131bf89eff3b46ab5a309f75b8859a204b28abc0"
PRIMARY = "scripts/tests/fixtures/primary-checkout.php"
PREFLIGHT = runpy.run_path(str(Path(__file__).with_name("run-release-preflight.py")))


def checked_run(command, **kwargs):
    try:
        return run(command, **kwargs)
    except subprocess.CalledProcessError as error:
        raise RuntimeError(f"Parity fixture exited {error.returncode}: {error.stderr.strip()[-3000:]}") from error


def checkout(repo, work, fixture_path, baseline, candidate=None):
    work.mkdir()
    before = work / "before"
    archive_checkout(repo, baseline, before)
    args = ["php", str(fixture_path), str(before)]
    if candidate is not None:
        after = work / "after"
        archive_checkout(repo, candidate, after)
        args.append(str(after))

    evidence = work / "result.json"
    database = "yasb_primary_" + secrets.token_hex(4)
    with schema(database):
        environment = dict(PREFLIGHT["fixture_environment"](database), YASB_PRIMARY_FIXTURE_DB=database,
                           FAOXIMA_TEST_DB_USER="root", FAOXIMA_TEST_DB_PASSWORD=os.environ["MYSQL_PWD"],
                           YASB_PRIMARY_PARITY_RESULT=str(evidence))
        checked_run(args, env=environment)
    result = json.loads(evidence.read_text())
    if result["cutover"] != (candidate is not None):
        raise RuntimeError("The primary checkout did not run through the requested cutover")
    return result["projection"]


def finance(repo, work, baseline, candidate=None):
    work.mkdir()
    before = work / "before"
    PREFLIGHT["archive"](repo, baseline, before)
    database = "yasb_receipt_rehearsal_" + secrets.token_hex(4)
    with schema(database):
        environment = PREFLIGHT["fixture_environment"](database)
        PREFLIGHT["release_cli"](before, environment)
        seed = fixture(before / FIXTURE, before, database, "seed-installed")
        PREFLIGHT["seed_checkout"](database)
        original_balances = PREFLIGHT["finance_fixture"](before, database, seed=True)

        current = before
        if candidate is not None:
            current = work / "after"
            PREFLIGHT["archive"](repo, candidate, current)
            checked_run(["php", "table.php"], cwd=current, env=environment)

        persisted_receipts = fixture(current / FIXTURE, current, database, "measure")
        if persisted_receipts != seed["projection"]:
            raise RuntimeError("The original manual receipt projections changed")
        continued_receipts = fixture(current / FIXTURE, current, database, "after-restore",
                                     seed["discarded_fixture_generation"])
        balances = PREFLIGHT["finance_fixture"](current, database)
        for seller, original in original_balances.items():
            if balances[seller] != dict(original, receiptReplay="replayed"):
                raise RuntimeError(f"The existing refund or ledger changed for {seller}")
        return {"manual_receipts": continued_receipts, "seller_finance": balances}


def compare(repo, baseline, candidate):
    if baseline == candidate:
        raise RuntimeError("Use distinct baseline and candidate commits")
    if set(mysql("SHOW DATABASES").splitlines()) - SYSTEM_SCHEMAS:
        raise RuntimeError("Use a disposable loopback database with only system schemas")
    with tempfile.TemporaryDirectory(prefix="yasb-upgrade-parity-") as directory:
        work = Path(directory)
        fixture_path = work / PRIMARY
        archive_checkout(repo, candidate, work, PRIMARY)
        checkout_control = checkout(repo, work / "checkout-control", fixture_path, baseline)
        checkout_upgrade = checkout(repo, work / "checkout-upgrade", fixture_path, baseline, candidate)
        if checkout_upgrade != checkout_control:
            raise RuntimeError("Checkout outcomes differ after upgrading an already paid invoice")

        finance_control = finance(repo, work / "finance-control", baseline)
        finance_upgrade = finance(repo, work / "finance-upgrade", baseline, candidate)
        if finance_upgrade != finance_control:
            raise RuntimeError("Manual receipts or seller financial outcomes differ after the upgrade")

    return {"baseline": baseline, "candidate": candidate, "database": mysql("SELECT VERSION()"),
            "php": run(["php", "-r", "echo PHP_VERSION;"]), "checkout": checkout_upgrade, **finance_upgrade}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True, type=Path)
    parser.add_argument("--baseline", default=BASELINE)
    parser.add_argument("--candidate", default="HEAD")
    args = parser.parse_args()
    if not os.environ.get("MYSQL_PWD"):
        parser.error("MYSQL_PWD is required for the disposable database")
    repo = args.repo.resolve()
    git = ["git", "-C", str(repo), "rev-parse", "--verify", "--end-of-options"]
    baseline = run([*git, args.baseline + "^{commit}"]).strip()
    candidate = run([*git, args.candidate + "^{commit}"]).strip()
    print(json.dumps(compare(repo, baseline, candidate), indent=2))
