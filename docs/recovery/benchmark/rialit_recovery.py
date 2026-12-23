"""Restore the Rialit HTTP service and its database-backed queue after a controlled outage."""

from contextlib import closing
from datetime import datetime, timezone
import http.client
import json
import os
import socket
import subprocess
import time

from receipt_recovery import write_snapshot
from rialit_incident import require
from run import mysql, mysql_command, run, schema


RECOVERY_TARGETS = {"rto_seconds": 60, "rpo_seconds": 30, "unrecovered_events": 0}


def event(number):
    return {"event_id": f"recovery-event-{number}", "type": "payment.paid",
            "data": {"id": f"Fixture{number}", "order_id": f"bench-order-{number}"}}


def queue(database):
    rows = mysql(f"SELECT event_id,order_id,state,attempts FROM {database}.rialit_webhook_event ORDER BY event_id")
    return {key: (order, state, int(attempts)) for key, order, state, attempts in
            (line.split("\t") for line in rows.splitlines())}


def ledger(database):
    rows = mysql(f"USE {database}; SELECT id_order,amount FROM wallet_ledger ORDER BY id_order")
    return [(order, int(amount)) for order, amount in (line.split("\t") for line in rows.splitlines())]


def check_wallet(database, orders):
    expected = [(f"bench-order-{number}", 60000) for number in orders]
    require(ledger(database) == expected, "Wallet ledger has a missing or duplicate credit")
    balance = int(mysql(f"SELECT Balance FROM {database}.user WHERE id='101'"))
    require(balance == sum(value for _, value in expected), "Wallet balance differs from the ledger")
    paid = mysql(f"SELECT id_order FROM {database}.Payment_report WHERE payment_Status='paid' AND direct_payment_done=1 ORDER BY id_order")
    require(paid.splitlines() == [order for order, _ in expected], "Fulfilled payment list differs from the ledger")
    completed = mysql(f"SELECT id_order FROM {database}.payment_fulfillment WHERE state='completed' ORDER BY id_order")
    require(completed.splitlines() == [order for order, _ in expected], "Fulfillment records differ from the ledger")
    return balance


def run_worker(root, env, completed):
    results = json.loads(run(["php", "worker.php", "--operational-recovery"], cwd=root, env=env))
    require(results == {"worker": {"processed": completed, "completed": completed, "retry": 0, "failed": 0, "deferred": 0},
                        "replay": {"processed": 0, "completed": 0, "retry": 0, "failed": 0, "deferred": 0},
                        "notifications": completed}, "Unexpected worker or replay result")
    return results


def probe(root, env, ready, completed):
    report = json.loads(run(["php", "scripts/rialit-queue-health.php"], cwd=root, env=env))
    require(report["status"] == "ok" and report["open"]["ready"]["events"] == ready
            and sum(item["events"] for item in report["open"].values()) == ready
            and report["terminal_last_24h"]["completed"] == completed and report["terminal_last_24h"]["failed"] == 0,
            "Queue health does not match the reconciled state")


def assert_stopped(port):
    try:
        with socket.create_connection(("127.0.0.1", port), timeout=.5):
            pass
    except ConnectionRefusedError:
        return
    raise RuntimeError("The original webhook listener is still accepting connections")


def panel_status(port):
    with closing(http.client.HTTPConnection("127.0.0.1", port, timeout=5)) as client:
        client.request("GET", "/panel/login.php")
        response = client.getresponse()
        body = response.read().decode()
        require(response.status == 200 and "ورود به پنل مدیریت" in body, "The restored panel login did not load")
        return response.status


def rehearse_recovery(work, root, env, database, ingress, deliver, restore_application):
    # Each provider order is already durable when the simulated provider acknowledges a payment.
    values = ",".join(f"('101','bench-order-{n}',UNIX_TIMESTAMP(),60000,'rialit','Unpaid','wallet','Fixture{n}',101)"
                      for n in range(4))
    mysql(f"INSERT INTO {database}.Payment_report (id_user,id_order,time,price,Payment_Method,payment_Status,"
          f"id_invoice,rialit_token,rialit_payer_id) VALUES {values}")
    restored_db = f"{database}_restored"
    snapshot_path = work / "database.sql"
    journal_path = work / "provider-replay.json"
    with snapshot_path.open("w+b") as dump:
        with ingress(root, env) as port:
            deliver(port, event(0))
            run_worker(root, env, 1)
            check_wallet(database, [0])
            for number in (1, 2):
                deliver(port, event(number))
            retained = queue(database)
            probe(root, env, ready=2, completed=1)

            # The source is quiet throughout the dump. Replay material belongs to the provider fixture.
            snapshot_at = datetime.now(timezone.utc).isoformat(timespec="milliseconds")
            snapshot_time = time.monotonic()
            dump_size, digest = write_snapshot(database, dump)
            os.fsync(dump.fileno())
            export_seconds = time.monotonic() - snapshot_time
            require(queue(database) == retained, "Source queue changed during the snapshot")
            time.sleep(1)
            with journal_path.open("xb") as journal:
                journal.write(json.dumps(event(3)).encode())
                journal.flush()
                os.fsync(journal.fileno())
            tail = json.loads(journal_path.read_bytes())
            deliver(port, tail)
            source_end = queue(database)
            require(source_end == retained | {tail["event_id"]: (tail["data"]["order_id"], "pending", 0)},
                    "Expected exactly one accepted event after the snapshot")
            outage_time = time.monotonic()
            outage_at = datetime.now(timezone.utc).isoformat(timespec="milliseconds")

        assert_stopped(port)
        with schema(restored_db):
            start_import = time.monotonic()
            subprocess.run([*mysql_command(), restored_db], stdin=dump, check=True, timeout=60)
            import_seconds = time.monotonic() - start_import
            with (work / "restored.sql").open("w+b") as copied:
                _, restored_digest = write_snapshot(restored_db, copied)
            require(restored_digest == digest, "Restored database differs from its snapshot")
            restored_queue = queue(restored_db)
            missing = set(source_end) - set(restored_queue)
            require(restored_queue == retained and missing == {tail["event_id"]}, "Unexpected pre-replay recovery gap")
            check_wallet(restored_db, [0])

            restored = restore_application()
            recovered_env = dict(env, YASB_BENCH_SCHEMA=restored_db)
            with ingress(restored, recovered_env, port):
                http_status = panel_status(port)
                probe(restored, recovered_env, ready=2, completed=1)
                http_seconds = time.monotonic() - outage_time
                deliver(port, event(0))
                tail = json.loads(journal_path.read_bytes())
                for _ in range(2):
                    deliver(port, tail)
                require(queue(restored_db) == source_end, "Replayed queue does not match the source at the outage")
                worker = run_worker(restored, recovered_env, 3)
                probe(restored, recovered_env, ready=0, completed=4)
                balance = check_wallet(restored_db, range(4))
                final = queue(restored_db)
                require(final == {key: (order, "completed", attempts) for key, (order, _, attempts) in source_end.items()},
                        "The worker did not drain the exact restored set of events")
                recovered_time = time.monotonic()
                recovered_at = datetime.now(timezone.utc).isoformat(timespec="milliseconds")

    require(queue(database) == source_end, "The recovery changed the isolated source queue")
    check_wallet(database, [0])
    measured = {"rto_seconds": round(recovered_time - outage_time, 3), "rpo_seconds": round(outage_time - snapshot_time, 3),
                "unrecovered_events": len(set(source_end) - set(final))}
    require(all(measured[key] <= budget for key, budget in RECOVERY_TARGETS.items()), "Recovery exceeded the staging targets")
    return {**measured, "snapshot_utc": snapshot_at, "outage_utc": outage_at, "healthy_utc": recovered_at,
            "snapshot_bytes": dump_size, "snapshot_sha256": digest, "restored_snapshot_sha256": restored_digest,
            "export_seconds": round(export_seconds, 3), "import_seconds": round(import_seconds, 3),
            "panel_and_probe_seconds": round(http_seconds, 3), "panel_status": http_status, "old_listener_refused": True,
            "retained_queue_events": len(retained), "retained_pending_events": 2, "gap_events_before_replay": len(missing),
            "replayed_events": len(missing), "completed_queue_events": len(final), "remaining_queue_events": 0,
            "wallet_credits": 4, "wallet_balance_toman": balance, "worker": worker}
