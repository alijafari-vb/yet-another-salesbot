"""Exercise the Rialit queue from PHP and MariaDB through an actual alert delivery."""

import contextlib
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
import os
import secrets
import socket
import subprocess
import threading
import time
from urllib.request import ProxyHandler, build_opener

from run import mysql, run


QUEUE = "YasbRialitQueueNeedsAttention"
PROBE = "YasbRialitQueueProbeUnavailable"
MAX_AGE = 300
OPEN_LIMIT = 90
RESOLVE_LIMIT = 15
HTTP = build_opener(ProxyHandler({}))


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


class Audit:
    def __init__(self, path):
        os.close(os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600))
        self.path = path
        self.incident = secrets.token_hex(8)
        self.start = time.monotonic()
        self.lock = threading.Lock()
        self.records = []

    def record(self, actor, action, **details):
        with self.lock:
            row = {"incident": self.incident, "sequence": len(self.records) + 1,
                   "at_utc": datetime.now(timezone.utc).isoformat(timespec="milliseconds"),
                   "elapsed_seconds": round(time.monotonic() - self.start, 3),
                   "actor": actor, "action": action, **details}
            with self.path.open("a", encoding="utf-8") as file:
                file.write(json.dumps(row, sort_keys=True) + "\n")
                file.flush()
                os.fsync(file.fileno())
            self.records.append(row)
            return row

    def alerts(self):
        with self.lock:
            return [row for row in self.records if row["action"] == "alert_notification"]


@contextlib.contextmanager
def receiver(audit):
    class Receiver(BaseHTTPRequestHandler):
        def do_POST(self):
            if self.path != "/incident":
                self.send_error(404)
                return
            try:
                size = int(self.headers["Content-Length"])
                require(0 < size <= 65536, "Unexpected webhook length")
                payload = json.loads(self.rfile.read(size))
                alerts = [(item["labels"]["alertname"], item["status"], item["fingerprint"])
                          for item in payload["alerts"]]
                require(alerts and all(name in (QUEUE, PROBE) and state in ("firing", "resolved") and fingerprint.isalnum()
                                       for name, state, fingerprint in alerts), "Unexpected alert notification")
            except (KeyError, TypeError, ValueError, RuntimeError):
                self.send_error(400)
                return
            for name, state, fingerprint in alerts:
                audit.record("alertmanager", "alert_notification", alert=name, status=state, fingerprint=fingerprint)
            self.send_response(204)
            self.end_headers()

        def log_message(self, *_):
            pass

    with HTTPServer(("127.0.0.1", 0), Receiver) as server:
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            yield server.server_port
        finally:
            server.shutdown()
            thread.join()


def ports(count):
    with contextlib.ExitStack() as stack:
        reservations = [stack.enter_context(socket.socket()) for _ in range(count)]
        for reservation in reservations:
            reservation.bind(("127.0.0.1", 0))
        return [reservation.getsockname()[1] for reservation in reservations]


def wait_for(predicate, limit, description):
    deadline = time.monotonic() + limit
    while time.monotonic() < deadline:
        result = predicate()
        if result:
            return result
        time.sleep(0.25)
    raise RuntimeError(f"Timed out waiting for {description}")


def get(port, endpoint):
    try:
        with HTTP.open(f"http://127.0.0.1:{port}{endpoint}", timeout=2) as response:
            return response.read()
    except OSError:
        return b""


@contextlib.contextmanager
def process(work, command, port, endpoint, env=None):
    log_path = work / f"{command[0]}.log"
    with log_path.open("w") as log:
        child = subprocess.Popen(command, stdout=log, stderr=log, cwd=work, env=env)
        try:
            wait_for(lambda: get(port, endpoint), 12, command[0])
            yield
        except RuntimeError as error:
            raise RuntimeError(f"{error}\n{log_path.read_text()[-2500:]}") from error
        finally:
            child.terminate()
            try:
                child.wait(timeout=5)
            except subprocess.TimeoutExpired:
                child.kill()
                child.wait()


@contextlib.contextmanager
def monitoring(root, work, collector, audit):
    rules = root / "docs/recovery/monitoring/rialit-queue.rules.yml"
    run(["promtool", "check", "rules", str(rules)])
    run(["promtool", "test", "rules", str(rules.with_name("rialit-queue.test.yml"))], cwd=rules.parent)
    prometheus, agent, exporter = ports(3)
    with receiver(audit) as webhook, contextlib.ExitStack() as stack:
        (work / "alertmanager.yml").write_text(f"""route:
  receiver: staging-audit
  group_by: [alertname]
  group_wait: 0s
  group_interval: 2s
  repeat_interval: 1h
receivers:
  - name: staging-audit
    webhook_configs:
      - url: http://127.0.0.1:{webhook}/incident
        send_resolved: true
""")
        # JSON is also valid YAML and keeps paths and addresses safely quoted.
        (work / "prometheus.yml").write_text(json.dumps({
            "global": {"scrape_interval": "2s", "evaluation_interval": "2s"}, "rule_files": [str(rules)],
            "alerting": {"alertmanagers": [{"static_configs": [{"targets": [f"127.0.0.1:{agent}"]}]}]},
            "scrape_configs": [{"job_name": "yasb-rialit", "static_configs": [{"targets": [f"127.0.0.1:{exporter}"]}]}],
        }))
        stack.enter_context(process(work, ["node_exporter", "--collector.disable-defaults", "--collector.textfile",
                                           f"--collector.textfile.directory={collector}",
                                           f"--web.listen-address=127.0.0.1:{exporter}"], exporter, "/metrics"))
        stack.enter_context(process(work, ["alertmanager", "--cluster.listen-address=", "--config.file=alertmanager.yml",
                                           f"--web.listen-address=127.0.0.1:{agent}"], agent, "/-/ready"))
        stack.enter_context(process(work, ["prometheus", "--config.file=prometheus.yml", "--storage.tsdb.path=tsdb",
                                           f"--web.listen-address=127.0.0.1:{prometheus}"], prometheus, "/-/ready"))
        yield prometheus


def alert(audit, name, status, limit):
    return wait_for(lambda: next((row for row in audit.alerts() if (row["alert"], row["status"]) == (name, status)), None),
                    limit, f"{name} {status} delivery")


def exercise_incident(root, work, env, database, path, candidate, enqueue):
    audit = Audit(path)
    collector = work / "textfile"
    collector.mkdir(mode=0o700)
    metrics = collector / "rialit.prom"
    user = "yasb_r7_" + secrets.token_hex(4)
    password = secrets.token_hex(16)
    account = f"'{user}'@'127.0.0.1'"
    reader = dict(env, YASB_BENCH_USER=user, MYSQL_PWD=password)
    table = f"{database}.rialit_webhook_event"
    command = ["php", "scripts/rialit-queue-health.php", str(MAX_AGE), "--prometheus", str(metrics)]

    def observe(expected):
        result = subprocess.run(command, cwd=root, env=reader, text=True, capture_output=True, timeout=15)
        require(result.returncode == expected, f"Probe returned {result.returncode} instead of {expected}: {result.stderr}")
        return json.loads(result.stdout) if result.stdout else None

    def select_counts():
        return mysql(f"USE {database}; SELECT (SELECT COUNT(*) FROM rialit_webhook_event),"
                     "(SELECT COUNT(*) FROM rialit_webhook_event WHERE state='completed'),"
                     "(SELECT COUNT(*) FROM Payment_report WHERE payment_Status='paid'),"
                     "(SELECT COUNT(*) FROM wallet_ledger), (SELECT COALESCE(SUM(amount),0) FROM wallet_ledger),"
                     "(SELECT Balance FROM user WHERE id='101')").split("\t")

    grant_queue = f"GRANT SELECT ON {table} TO {account}"
    mysql(f"CREATE USER {account} IDENTIFIED BY '{password}'")
    try:
        mysql(f"{grant_queue}; GRANT SELECT ON {database}.Payment_report TO {account}")
        write_probe = subprocess.run(["mariadb", "--host=127.0.0.1", "--user", user, "-e",
                                      f"UPDATE {table} SET attempts=0 WHERE 1=0"], env=reader,
                                     capture_output=True, text=True, timeout=5)
        require(write_probe.returncode != 0 and "1142" in write_probe.stderr, "The observer has write access")
        require(observe(0)["status"] == "ok", "Initial queue is not healthy")
        audit.record("probe", "healthy_baseline", code=0, threshold_seconds=MAX_AGE, write_denied=True)
        with monitoring(root, work, collector, audit) as prometheus:
            def healthy_scrape():
                response = get(prometheus, "/api/v1/query?query=yasb_rialit_queue_attention")
                return response and any(item["value"][1] == "0" for item in json.loads(response)["data"]["result"])

            wait_for(healthy_scrape, 12, "a healthy baseline scrape")
            mysql(f"USE {database}; INSERT INTO Payment_report (id_user,id_order,time,price,Payment_Method,payment_Status,"
                  "id_invoice,rialit_token,rialit_payer_id) VALUES ('101','bench-order-1',UNIX_TIMESTAMP(),60000,"
                  "'rialit','Unpaid','wallet','Fixture1',101)")
            enqueue()
            require(observe(0)["open"]["ready"]["events"] == 1, "A young event should be ready below the threshold")
            mysql(f"UPDATE {table} SET received_at=UNIX_TIMESTAMP()-305 WHERE event_id='incident-fixture-event'")
            attention = observe(3)
            require(attention["reasons"] == ["ready_age"], "Unexpected incident cause")
            aged = audit.record("probe", "queue_threshold_exceeded", code=3, age=attention["open"]["ready"]["oldest_age_seconds"])
            opened = alert(audit, QUEUE, "firing", OPEN_LIMIT)
            audit.record("staging-operator", "acknowledged", alert=QUEUE, fingerprint=opened["fingerprint"])

            snapshot = metrics.read_bytes()
            mysql(f"REVOKE SELECT ON {table} FROM {account}")
            require(observe(1) is None and metrics.read_bytes() == snapshot, "Probe failure replaced the last good sample")
            metrics.rename(work / "last-valid.prom")
            blind = audit.record("probe", "observation_lost", code=1, previous_sample_preserved=True)
            unavailable = alert(audit, PROBE, "firing", OPEN_LIMIT)
            current = json.loads(get(prometheus, "/api/v1/alerts"))["data"]["alerts"]
            firing = {entry["labels"]["alertname"] for entry in current if entry["state"] == "firing"}
            require(firing == {QUEUE, PROBE}, "Loss of observation incorrectly cleared the queue incident")
            audit.record("staging-operator", "acknowledged", alert=PROBE, fingerprint=unavailable["fingerprint"])

            require(select_counts() == ["1", "0", "0", "0", "0", "0"], "Unexpected funds before worker recovery")
            mysql(grant_queue)
            worker = json.loads(run(["php", "worker.php", "--incident-recovery"], cwd=root, env=env))
            enqueue()
            require(worker["worker"]["completed"] == 1 and worker["replay"]["processed"] == 0
                    and worker["notifications"] == 1 and select_counts() == ["1", "1", "1", "1", "60000", "60000"],
                    "Worker recovery did not settle the fixture exactly once")
            audit.record("staging-operator", "worker_replayed", queue_records=1, completed=1, wallet_credits=1,
                         wallet_toman=60000, replay_processed=0, ingress_replayed=True, notifications=1)
            require(observe(0)["terminal_last_24h"]["completed"] == 1, "Queue probe did not see the restored result")
            healthy = audit.record("probe", "healthy_after_recovery", code=0, completed=1)
            closed = alert(audit, QUEUE, "resolved", RESOLVE_LIMIT)
            available = alert(audit, PROBE, "resolved", RESOLVE_LIMIT)
            require(closed["fingerprint"] == opened["fingerprint"] and available["fingerprint"] == unavailable["fingerprint"],
                    "Resolving alerts did not match the firing alerts")
        require(len(audit.alerts()) == 4, "Unexpected duplicate notifications in the incident window")
        audit.record("staging-operator", "reconciled", queue_records=1, completed=1, paid=1, wallet_credits=1, wallet_toman=60000)
        require([json.loads(line) for line in path.read_text().splitlines()] == audit.records, "Durable audit timeline differs")
        return {"candidate": candidate, "database": mysql("SELECT VERSION()"), "php": run(["php", "-r", "echo PHP_VERSION;"]),
                "threshold_seconds": MAX_AGE, "targets_seconds": {"firing": OPEN_LIMIT, "resolved": RESOLVE_LIMIT},
                "notification_seconds": {"queue_firing": round(opened["elapsed_seconds"] - aged["elapsed_seconds"], 3),
                                         "probe_firing": round(unavailable["elapsed_seconds"] - blind["elapsed_seconds"], 3),
                                         "queue_resolved": round(closed["elapsed_seconds"] - healthy["elapsed_seconds"], 3),
                                         "probe_resolved": round(available["elapsed_seconds"] - healthy["elapsed_seconds"], 3)},
                "audit_rows": len(audit.records), "notifications": audit.alerts(), "reconciliation": audit.records[-1]}
    finally:
        mysql(f"DROP USER {account}")
