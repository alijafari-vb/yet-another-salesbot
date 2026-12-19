"""Measure Rialit ingress and worker against a loopback gateway and an empty disposable MariaDB."""

import argparse
import contextlib
import http.client
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tarfile
import tempfile
import time

from run import SYSTEM_SCHEMAS, mysql, prepare_config, run, schema, summary
from rialit_incident import exercise_incident


FIXTURE = Path(__file__).resolve().parent / "rialit-paid"
DATABASE = "yasb_bench_rialit_paid"


def assert_ingress(port, method, body, expected, headers=None):
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    request_headers = {"Content-Type": "application/json"} | (headers or {})
    try:
        connection.request(method, "/payment/rialit.php", body, request_headers)
        response = connection.getresponse()
        actual = response.status, response.read().strip()
        if actual != expected or response.getheader("Cache-Control") != "no-store, max-age=0":
            raise RuntimeError(f"Webhook contract changed: expected {expected}, got {actual[0]} {actual[1][:120]!r}")
    finally:
        connection.close()


def assert_ingress_contract(port):
    event = json.dumps({"type": "webhook.test", "event_id": "fixture-health"})
    assert_ingress(port, "GET", None, (405, b"method not allowed"))
    assert_ingress(port, "POST", "{", (400, b"invalid body"))
    assert_ingress(port, "POST", event, (400, b"event mismatch"), {"X-Rialit-Event": "payment.paid"})
    assert_ingress(port, "POST", event, (200, b"ok"))
    try:
        mysql(f"USE {DATABASE}; UPDATE PaySetting SET ValuePay='192.0.2.10' WHERE NamePay='rialit_trusted_ips'")
        assert_ingress(port, "POST", event, (403, b"forbidden"))
    finally:
        mysql(f"USE {DATABASE}; UPDATE PaySetting SET ValuePay='127.0.0.1' WHERE NamePay='rialit_trusted_ips'")


@contextlib.contextmanager
def php_server(root, log_file, env, server_args):
    with socket.socket() as reservation:
        reservation.bind(("127.0.0.1", 0))
        port = reservation.getsockname()[1]
    command = ["php", *server_args(port)]
    with log_file.open("w") as log:
        process = subprocess.Popen(command, cwd=root, env=env, stdout=log, stderr=log)
        try:
            for _ in range(100):
                if process.poll() is not None:
                    break
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=.1):
                        break
                except OSError:
                    time.sleep(.025)
            else:
                raise RuntimeError(f"PHP fixture server did not start on {port}")
            if process.poll() is not None:
                raise RuntimeError(f"PHP fixture server stopped: {log_file.read_text()[-1600:]}")
            yield port
        finally:
            process.terminate()
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait()


def measure(repo, revision, count, backlog=False, incident_audit=None):
    if set(mysql("SHOW DATABASES").splitlines()) - SYSTEM_SCHEMAS:
        raise RuntimeError("Use a dedicated MariaDB containing only the system schemas")

    with tempfile.TemporaryDirectory(prefix="yasb-rialit-paid-") as directory, schema(DATABASE):
        work = Path(directory)
        root = work / "checkout"
        archive = work / "checkout.tar"
        run(["git", "-c", f"safe.directory={repo}", "-C", str(repo), "archive", "-o", str(archive), revision])
        with tarfile.open(archive, "r") as stream:
            stream.extractall(root, filter="data")
        prepare_config(root)
        fixtures = root / "docs/recovery/benchmark/rialit-paid" if incident_audit else FIXTURE
        for file in ("worker.php", "gateway.php", "ingress-profile.php"):
            shutil.copyfile(fixtures / file, root / file)
        env = dict(os.environ, YASB_BENCH_SCHEMA=DATABASE, YASB_BENCH_USER="root",
                   YASB_BENCH_DB_HOST="127.0.0.1", NO_PROXY="127.0.0.1", no_proxy="127.0.0.1",
                   YASB_BENCH_INGRESS_COUNTER=str(work / "ingress-counter"))

        with php_server(root, work / "gateway.log", env,
                        lambda port: ["-S", f"127.0.0.1:{port}", "gateway.php"]) as gateway_port:
            constants = root / "src/Core/Bootstrap/constants.php"
            source = constants.read_text()
            upstream = "const RIALIT_API_BASE_URL = 'https://api.rialit.io/api/v1';"
            if source.count(upstream) != 1:
                raise RuntimeError("Unexpected Rialit API base in the fixture checkout")
            constants.write_text(source.replace(upstream,
                f"const RIALIT_API_BASE_URL = 'http://127.0.0.1:{gateway_port}/api/v1';"))
            run(["php", "table.php"], cwd=root, env=env)
            mysql(f"USE {DATABASE}; "
                  "DELETE FROM PaySetting WHERE NamePay IN "
                  "('rialit_trusted_ips','rialit_trusted_proxies','apirialit','chashbackrialit'); "
                  "INSERT INTO PaySetting (NamePay,ValuePay) VALUES "
                  "('rialit_trusted_ips','127.0.0.1'),('rialit_trusted_proxies',''),"
                  "('apirialit','test-fixture'),('chashbackrialit','0'); "
                  "INSERT INTO user (id,username,Balance,agent) VALUES ('101','fixture',0,'f'); "
                  "UPDATE setting SET Channel_Report='';")
            with php_server(root, work / "ingress.log", env,
                            lambda port: ["-d", f"auto_prepend_file={root / 'ingress-profile.php'}",
                                          "-S", f"127.0.0.1:{port}", "-t", str(root)]) as ingress_port:
                assert_ingress_contract(ingress_port)
                env["YASB_BENCH_INGRESS_PORT"] = str(ingress_port)
                if incident_audit:
                    def enqueue():
                        payload = json.dumps({"event_id": "incident-fixture-event", "type": "payment.paid",
                                              "data": {"id": "Fixture1", "order_id": "bench-order-1"}})
                        assert_ingress(ingress_port, "POST", payload, (200, b"ok"))

                    return exercise_incident(root, work, env, DATABASE, incident_audit, revision, enqueue)
                try:
                    arguments = ["--backlog"] if backlog else [str(count)]
                    output = run(["php", "-d", "display_errors=stderr", "worker.php", *arguments], cwd=root, env=env)
                except subprocess.CalledProcessError as error:
                    raise RuntimeError(error.stdout[-2000:] + error.stderr[-2000:] + (work / "ingress.log").read_text()[-1400:]) from error

        samples = [json.loads(line) for line in output.splitlines()]
        environment = {"revision": revision, "php": run(["php", "-r", "echo PHP_VERSION;"]), "database": mysql("SELECT VERSION()")}
        if backlog:
            return environment | {"backlog": samples}
        if len(samples) != count:
            raise RuntimeError(f"Expected {count} measured runs after warmup, got {len(samples)}")
        return {
            **environment,
            "samples": count,
            "phases": {phase: {kind: summary([item[phase][kind] for item in samples]) for kind in ("ms", "sql")}
                       for phase in samples[0]},
        }


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, required=True)
    parser.add_argument("--ref", default="HEAD")
    parser.add_argument("--samples", type=int, default=20)
    parser.add_argument("--backlog", action="store_true", help="exercise a full worker batch and a persistent quota block")
    parser.add_argument("--incident-audit", type=Path, help="Exercise staged alerts and write a new JSONL audit file")
    args = parser.parse_args()
    if args.samples < 1:
        parser.error("--samples must be positive")
    if args.backlog and args.incident_audit:
        parser.error("--backlog and --incident-audit are separate rehearsals")
    repo = args.repo.resolve()
    revision = run(["git", "-c", f"safe.directory={repo}", "-C", str(repo), "rev-parse",
                    "--verify", "--end-of-options", args.ref + "^{commit}"]).strip()
    print(json.dumps(measure(repo, revision, args.samples, args.backlog, args.incident_audit), indent=2))
