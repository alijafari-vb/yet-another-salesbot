"""Rehearse an upgrade, snapshot restore and code rollback with a late payment."""

import argparse
import hmac
import json
import os
from pathlib import Path
import runpy
import secrets
import subprocess
import tempfile
import time
from urllib.parse import urlencode

from receipt_recovery import CATALOG, FIXTURE, fingerprint, fixture, write_snapshot
from run import SYSTEM_SCHEMAS, mysql, mysql_command, run, schema


BASELINE = "131bf89eff3b46ab5a309f75b8859a204b28abc0"
PREFLIGHT = runpy.run_path(str(Path(__file__).with_name("run-release-preflight.py")))
LATE_SELLER = 923
LATE_CUSTOMER = 420003
LATE_INVOICE = "cc" * 16
LATE_PAYMENT = "fixture-after-migration"
LATE_AMOUNT = 60000
CHECKOUT = "/api/checkout-draft.php"
STOREFRONT_DEFAULTS = ("brand_logo", "brand_mark", "brand_name", "miniapp_short_name")


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def snapshot(database, path, catalog):
    with path.open("w+b") as output:
        size, digest = write_snapshot(database, output)
    return {"bytes": size, "sha256": digest, "catalog": fingerprint(database, catalog)}


def compare_snapshot(database, path, catalog, expected):
    actual = snapshot(database, path, catalog)
    require(actual["sha256"] == expected["sha256"] and actual["catalog"] == expected["catalog"],
            f"Snapshot mismatch in {database}: expected {expected}, got {actual}")


def restore(database, path, comparison, catalog, expected):
    require(not mysql(f"USE {database}; SHOW TABLES"), "Restore destination must be empty")
    started = time.monotonic()
    with path.open("rb") as source:
        subprocess.run([*mysql_command(), database], stdin=source, check=True, timeout=60)
    elapsed_ms = round((time.monotonic() - started) * 1000, 3)
    compare_snapshot(database, comparison, catalog, expected)
    return elapsed_ms


def storefront_defaults(database):
    names = ",".join(f"'{setting}'" for setting in STOREFRONT_DEFAULTS)
    return mysql(f"""SELECT Namevalue, LENGTH(value) FROM {database}.shopSetting
                     WHERE Namevalue IN ({names}) ORDER BY Namevalue""").splitlines()


def expected_defaults_snapshot(database, path, comparison, catalog, before, expected_path):
    with schema(database):
        restore(database, path, comparison, catalog, before)
        require(not storefront_defaults(database), "The baseline must exercise all four missing storefront defaults")
        values = ",".join(f"('{setting}','')" for setting in STOREFRONT_DEFAULTS)
        mysql(f"INSERT INTO {database}.shopSetting (Namevalue,value) VALUES {values}")
        return snapshot(database, expected_path, catalog)


def seed(root, database):
    PREFLIGHT["release_cli"](root, PREFLIGHT["fixture_environment"](database))
    mysql(f"""USE {database};
        INSERT INTO user (id,username,Balance,agent) VALUES ('101','fixture',{PREFLIGHT['FIXTURE_BALANCE']},'f');
        INSERT INTO rialit_webhook_event (event_id,event_type,order_id,token,payload)
            VALUES ('{PREFLIGHT['FIXTURE_WEBHOOK']}','payment.paid','alpha-fixture','FixtureToken','{{}}');
        UPDATE shopSetting SET value='#13579b' WHERE Namevalue='brand_accent';
        INSERT INTO checkout_draft
            (tenant_id,customer_id,request_reference,operation_key,final_price,created_at,expires_at)
            VALUES ({LATE_SELLER},'{LATE_CUSTOMER}','r902-late-purchase','getconfigafterpay|fixture',{LATE_AMOUNT},4102443000,4102444800);
        INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX('{LATE_INVOICE}'),LAST_INSERT_ID(),4102443000);
        INSERT INTO checkout_seller_delivery (invoice_id,state) VALUES (UNHEX('{LATE_INVOICE}'),'awaiting_payment')
    """)
    PREFLIGHT["seed_checkout"](database)
    PREFLIGHT["finance_fixture"](root, database, seed=True)
    return fixture(root / FIXTURE, root, database, "seed-installed")


def verify_checkout(address, root, channels, state):
    original = PREFLIGHT["verify_restored_checkout"](address, root, channels)
    query = urlencode({"channel": "late", "invoiceId": LATE_INVOICE})
    for customer, expected in ((LATE_CUSTOMER, 200), (LATE_CUSTOMER + 1, 404)):
        proof = PREFLIGHT["checkout_proof"](channels["late"], customer)
        code, headers, body = PREFLIGHT["get_response"](address, root, CHECKOUT, query=query, proof=proof)
        require(code == expected and "no-store" in headers.get("Cache-Control", ""),
                "The late invoice owner boundary changed")
        if expected == 200:
            order = json.loads(body)["obj"]
            require(order["invoiceId"] == LATE_INVOICE and order["status"] == state
                    and order["finalPrice"] == LATE_AMOUNT, "The late invoice state or amount changed")
    return original


def verified_payment(address, root, channel):
    body = json.dumps({"invoiceId": LATE_INVOICE, "paymentId": LATE_PAYMENT,
                       "amountToman": LATE_AMOUNT}, separators=(",", ":")).encode()
    signature = hmac.digest(bytes.fromhex(channel["paymentSigningKey"]),
                            b"yasb.checkout.payment.v1\nlate\n" + body, "sha256").hex()
    query = urlencode({"channel": "late", "event": "payment"})
    for _ in range(2):
        code, _, raw = PREFLIGHT["get_response"](address, root, CHECKOUT, query=query, body=body,
                                                payment_signature=signature)
        require(code == 200 and json.loads(raw)["obj"] == {"invoiceId": LATE_INVOICE, "status": "ready_for_delivery"},
                "The late verified payment was not accepted or replayed safely")


def payment_projection(database, expected):
    raw = mysql(f"""SELECT COUNT(*), COALESCE(SUM(amount_toman),0)
                    FROM {database}.checkout_seller_payment WHERE tenant_id = {LATE_SELLER}""")
    count, total = map(int, raw.split("\t"))
    require((count, total) == (expected, expected * LATE_AMOUNT), "The late payment was lost or counted twice")
    if expected:
        invoice = mysql(f"""SELECT LOWER(HEX(invoice_id)) FROM {database}.checkout_seller_payment
                             WHERE tenant_id = {LATE_SELLER} AND payment_id = '{LATE_PAYMENT}'""")
        require(invoice == LATE_INVOICE, "The late payment changed invoice ownership")
    return {"count": count, "amount_toman": total}


def receipt_projection(root, database):
    return fixture(root / FIXTURE, root, database, "measure")


def late_receipt(root, database, generation):
    result = fixture(root / FIXTURE, root, database, "after-restore", generation)
    environment = PREFLIGHT["fixture_environment"](database)
    paused = run(["php", "scripts/manual-sales.php", "receipts-pause"], cwd=root, env=environment).strip()
    require(paused == "MANUAL RECEIPTS PAUSED", "The receipt writer was not stopped before a snapshot")
    require(result["replay_effects"] == 1, "The late receipt did not apply exactly once")
    return receipt_projection(root, database)


def reconcile(root, database):
    PREFLIGHT["verify_upgrade_data"](database)
    require(mysql(f"SELECT value FROM {database}.shopSetting WHERE Namevalue='brand_accent'") == "#13579b",
            "The existing storefront customization changed")
    return {
        "wallet_toman": PREFLIGHT["FIXTURE_BALANCE"],
        "preserved_webhook": "pending",
        "manual_receipt": receipt_projection(root, database),
        "seller_finance": PREFLIGHT["finance_fixture"](root, database),
        "late_payment": payment_projection(database, 1),
    }


def rehearse(repo, baseline, candidate, executable, unpack_candidate=None):
    require(baseline != candidate, "Use distinct baseline and candidate commits")
    require(not (set(mysql("SHOW DATABASES").splitlines()) - SYSTEM_SCHEMAS),
            "Use a disposable loopback database with only system schemas")
    prefix = "yasb_receipt_rehearsal_r902_" + secrets.token_hex(4)
    source, replay, rollback = (f"{prefix}_{name}" for name in ("source", "replay", "rollback"))
    channels = PREFLIGHT["checkout_channels"]()
    channels["late"] = {"sellerId": LATE_SELLER, "botToken": f"{LATE_SELLER}:{secrets.token_hex(24)}",
                        "paymentSigningKey": secrets.token_hex(32),
                        "offers": {"fixture": {"target": "fixture", "finalPrice": LATE_AMOUNT}}}
    environment = PREFLIGHT["fixture_environment"](source)
    fpm = PREFLIGHT["fpm_application"]
    with (tempfile.TemporaryDirectory(prefix="yasb-r902-") as directory,
          schema(source), schema(replay), schema(rollback)):
        work = Path(directory)
        previous, current = work / "baseline", work / "candidate"
        PREFLIGHT["archive"](repo, baseline, previous)
        if unpack_candidate is None:
            PREFLIGHT["archive"](repo, candidate, current)
        else:
            unpack_candidate(current)
        catalog = (current / CATALOG).read_text()
        comparison = work / "compare.sql"
        with schema(f"{prefix}_clean"):
            clean_env = PREFLIGHT["fixture_environment"](f"{prefix}_clean")
            PREFLIGHT["release_cli"](current, clean_env)
            require(storefront_defaults(f"{prefix}_clean") == [f"{name}\t0" for name in STOREFRONT_DEFAULTS],
                    "The clean install must include the same storefront defaults as an upgrade")
            clean = snapshot(f"{prefix}_clean", work / "clean.sql", catalog)
            run(["php", "table.php"], cwd=current, env=clean_env)
            compare_snapshot(f"{prefix}_clean", comparison, catalog, clean)

        initial = seed(previous, source)
        with fpm(work, previous, environment, executable, channels) as address:
            verify_checkout(address, previous, channels, "awaiting_payment")
        payment_projection(source, 0)
        before_path, after_path = work / "before.sql", work / "after.sql"
        before = snapshot(source, before_path, catalog)
        replay_import_ms = restore(replay, before_path, comparison, catalog, before)
        expected_migration = expected_defaults_snapshot(f"{prefix}_expected", before_path, comparison, catalog,
                                                        before, work / "expected.sql")

        run(["php", "table.php"], cwd=current, env=environment)
        compare_snapshot(source, comparison, catalog, expected_migration)
        run(["php", "table.php"], cwd=current, env=environment)
        compare_snapshot(source, comparison, catalog, expected_migration)
        with fpm(work, current, environment, executable, channels) as address:
            migrated_web = PREFLIGHT["verify_panel_profile"](address, current)
            verify_checkout(address, current, channels, "awaiting_payment")
            verified_payment(address, current, channels["late"])
            verify_checkout(address, current, channels, "ready_for_delivery")
        late_receipt(current, source, initial["discarded_fixture_generation"])
        migrated = reconcile(current, source)
        after = snapshot(source, after_path, catalog)
        require(before["sha256"] != after["sha256"], "The late writes must distinguish the two snapshots")
        if unpack_candidate is not None:
            with fpm(work, current, environment, executable, channels) as address:
                restarted = PREFLIGHT["verify_panel_profile"](address, current)
                verify_checkout(address, current, channels, "ready_for_delivery")
                verified_payment(address, current, channels["late"])
            require(restarted == migrated_web, "The candidate did not recover its panel after restart")
            compare_snapshot(source, comparison, catalog, after)
        rollback_import_ms = restore(rollback, after_path, comparison, catalog, after)

        with fpm(work, previous, PREFLIGHT["fixture_environment"](rollback), executable, channels) as address:
            rollback_web = PREFLIGHT["verify_panel_profile"](address, previous)
            verify_checkout(address, previous, channels, "ready_for_delivery")
            verified_payment(address, previous, channels["late"])
        require(reconcile(previous, rollback) == migrated, "Code rollback changed the latest financial projection")
        compare_snapshot(rollback, comparison, catalog, after)

        with fpm(work, previous, PREFLIGHT["fixture_environment"](replay), executable, channels) as address:
            verify_checkout(address, previous, channels, "awaiting_payment")
            payment_projection(replay, 0)
            verified_payment(address, previous, channels["late"])
            verify_checkout(address, previous, channels, "ready_for_delivery")
        late_receipt(previous, replay, initial["discarded_fixture_generation"])
        require(reconcile(previous, replay) == migrated, "Replay from the earlier snapshot did not recover the late writes")
        compare_snapshot(source, comparison, catalog, after)

    return {
        "baseline": baseline, "candidate": candidate, "database": mysql("SELECT VERSION()"),
        "php": run(["php", "-r", "echo PHP_VERSION;"]),
        "snapshots": {"before_migration": before, "migrated_before_writes": expected_migration,
                      "after_late_writes": after},
        "restore_ms": {"pre_migration_copy": replay_import_ms, "latest_rollback_copy": rollback_import_ms},
        "migration_added_empty_defaults_only": list(STOREFRONT_DEFAULTS),
        "clean_and_upgrade_installer_replay_equal": True,
        "both_restores_snapshot_equal": True,
        "rollback_replay_snapshot_equal": True, "early_snapshot_replay_projection_equal": True,
        "web": {"migrated": migrated_web, "rollback": rollback_web},
        "before_late_writes": {"late_payment_count": 0, "manual_receipt": initial["projection"]},
        "after_late_writes": migrated,
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True, type=Path)
    parser.add_argument("--baseline", default=BASELINE)
    parser.add_argument("--candidate", default="HEAD")
    parser.add_argument("--php-fpm", default="php-fpm8.3")
    args = parser.parse_args()
    if not os.environ.get("MYSQL_PWD"):
        parser.error("MYSQL_PWD is required for the disposable database")
    if os.getuid() == 0:
        parser.error("Run the PHP-FPM fixture as an unprivileged user")
    repo = args.repo.resolve()
    git = ["git", "-C", str(repo), "rev-parse", "--verify", "--end-of-options"]
    baseline = run([*git, args.baseline + "^{commit}"]).strip()
    candidate = run([*git, args.candidate + "^{commit}"]).strip()
    print(json.dumps(rehearse(repo, baseline, candidate, args.php_fpm), indent=2))
