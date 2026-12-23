"""R0-09 on a dedicated, initially empty MariaDB instance on loopback."""
import argparse
import contextlib
import hashlib
import http.client
import json
import math
import os
from pathlib import Path
import re
import shutil
import socket
import statistics
import subprocess
import tarfile
import tempfile
import time

HERE = Path(__file__).resolve().parent
REVISIONS = {
    "v1": "ff3021e9abbb77e5bd1625eeb3b529cc548f6d47",
    "integration": "53c7f4944fa4738a99709d09b28d9794f3d0b33c",
}
SYSTEM_SCHEMAS = {"information_schema", "mysql", "performance_schema", "sys"}
CORE_DB = "faoxima_core_054_v1_acceptance"
WEBHOOK_DB = "yasb_recovery_bench_webhook"
CORE = "scripts/tests/core-054-v1-acceptance.php"
STATEMENT_COUNTERS = ("Com_select", "Com_insert", "Com_update", "Com_delete", "Com_replace")


def run(command, **kwargs):
    return subprocess.run(command, check=True, text=True, capture_output=True, timeout=120, **kwargs).stdout


def ci_run():
    if os.environ.get("GITHUB_ACTIONS") != "true":
        return None
    return {"id": os.environ["GITHUB_RUN_ID"], "attempt": os.environ["GITHUB_RUN_ATTEMPT"]}


def mysql_command():
    client = shutil.which("mariadb") or "mysql"
    return [client, "--host=127.0.0.1", "--batch", "--skip-column-names", "--user=root"]


def mysql(statement):
    return run([*mysql_command(), "-e", statement]).strip()


def fixture_db_host():
    host = os.environ.get("YASB_PREFLIGHT_DB_HOST", "127.0.0.1")
    if host not in ("127.0.0.1", "localhost"):
        raise ValueError("Use a disposable local database or Unix socket")
    return host


def archive_checkout(repo, revision, target, *paths):
    with tempfile.TemporaryFile() as output:
        subprocess.run(["git", "-C", str(repo), "archive", revision, *paths], stdout=output, check=True, timeout=30)
        output.seek(0)
        with tarfile.open(fileobj=output, mode="r:") as content:
            content.extractall(target, filter="data")


@contextlib.contextmanager
def schema(name):
    mysql(f"CREATE DATABASE {name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
    try:
        yield
    finally:
        mysql(f"DROP DATABASE {name}")


def prepare_core(root):
    path = root / CORE
    source = path.read_text()
    replacements = {
        "    require_once __DIR__ . '/core-050-paid-credential-boundaries.php';":
            "    require_once getenv('YASB_BENCH_PROBE');\n    require_once __DIR__ . '/core-050-paid-credential-boundaries.php';",
        "$confirmed = Confirmation::recordPaid($pdo, $pdo, $buy);":
            "$confirmed = recoveryBenchPhase($pdo, 'verified_payment', fn () => Confirmation::recordPaid($pdo, $pdo, $buy));",
        "$result = core054Dispatch($pdo, $buy);":
            "$result = recoveryBenchPhase($pdo, 'purchase_uncertain', fn () => core054Dispatch($pdo, $buy));",
        "$replay = Confirmation::recordPaid($pdo, $pdo, $buy);":
            "$replay = recoveryBenchPhase($pdo, 'payment_replay', fn () => Confirmation::recordPaid($pdo, $pdo, $buy));",
        "$lease = Recovery::recover($pdo, $buy);":
            "$lease = recoveryBenchPhase($pdo, 'recovery_claim', fn () => Recovery::recover($pdo, $buy));",
        "$result = core054Dispatch($pdo, $buy, $lease['token']);":
            "$result = recoveryBenchPhase($pdo, 'recovery_delivery', fn () => core054Dispatch($pdo, $buy, $lease['token']));",
        "$result = core054Dispatch($pdo, $renew);":
            "$result = recoveryBenchPhase($pdo, 'renewal_delivery', fn () => core054Dispatch($pdo, $renew));",
    }
    for old, new in replacements.items():
        if source.count(old) != 1:
            raise RuntimeError(f"Unexpected CORE-054 source at {old}")
        source = source.replace(old, new)
    path.write_text(source)


def core_sample(root):
    with schema(CORE_DB):
        env = dict(os.environ, FAOXIMA_TEST_DB_USER="root",
                   FAOXIMA_TEST_DB_PASSWORD=os.environ["MYSQL_PWD"],
                   FAOXIMA_TEST_DSN=f"mysql:host=127.0.0.1;dbname={CORE_DB};charset=utf8mb4",
                   YASB_BENCH_PROBE=str(HERE / "probe.php"))
        output = run(["php", CORE], cwd=root, env=env)
        rows = [json.loads(line[6:]) for line in output.splitlines() if line.startswith("BENCH ")]
        if len(rows) != 6 or "with one exact-ID GET." not in output:
            raise RuntimeError(f"Incomplete CORE-054 benchmark: {output}")
        return rows


def prepare_config(root):
    path = root / "config.php"
    content = path.read_text()
    variables = {"dbname": "YASB_BENCH_SCHEMA", "usernamedb": "YASB_BENCH_USER",
                 "passworddb": "MYSQL_PWD", "dbhost": "YASB_BENCH_DB_HOST"}
    for var, env in variables.items():
        content, count = re.subn(rf"^\${var}\s*= '';", f"${var} = (string) getenv('{env}');", content, flags=re.MULTILINE)
        if count != 1:
            raise RuntimeError(f"Unexpected blank legacy config for {var}")
    path.write_text(content)


def summary(samples):
    ordered = sorted(samples)
    return {"p50": round(statistics.median(ordered), 3),
            "p95": round(ordered[math.ceil(0.95 * len(ordered)) - 1], 3),
            "min": round(ordered[0], 3), "max": round(ordered[-1], 3)}


def phase_comparison(roots, count):
    results = {name: {} for name in roots}
    for i in range(count + 1):
        for name in (roots if i % 2 == 0 else reversed(roots)):
            for row in core_sample(roots[name]):
                if i:
                    samples = results[name].setdefault(row["phase"], {"ms": [], "sql": []})
                    for key in samples:
                        samples[key].append(row[key])
    return {name: {phase: {key: summary(values) for key, values in measures.items()}
                   for phase, measures in phases.items()} for name, phases in results.items()}


def statement_count():
    quoted = ",".join(f"'{counter}'" for counter in STATEMENT_COUNTERS)
    return sum(int(line.split("\t")[1]) for line in
               mysql(f"SHOW GLOBAL STATUS WHERE Variable_name IN ({quoted})").splitlines())


def request(port, method, event=None):
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    body = json.dumps(event) if event else None
    started = time.perf_counter_ns()
    try:
        connection.request(method, "/payment/rialit.php", body, {"Content-Type": "application/json"})
        response = connection.getresponse()
        return response.status, response.read(), (time.perf_counter_ns() - started) / 1e6
    finally:
        connection.close()


def webhook_sample(root, stack, count, dependencies):
    env = dict(os.environ, YASB_BENCH_CHECKOUT=str(root), YASB_BENCH_STACK=stack,
               YASB_BENCH_DEPENDENCIES=str(dependencies), YASB_BENCH_SCHEMA=WEBHOOK_DB,
               YASB_BENCH_USER="root", YASB_BENCH_DB_HOST="127.0.0.1")
    if stack == "laravel":
        application = root / ".yasb-laravel-bootstrap"
        for path in ("bootstrap/cache", "storage/logs", "storage/framework/cache", "storage/framework/sessions",
                     "storage/framework/views"):
            (application / path).mkdir(parents=True, exist_ok=True)
        (application / "composer.json").write_text('{"autoload":{"psr-4":{"App\\\\":"app/"}}}')
    with schema(WEBHOOK_DB):
        setup_started = time.perf_counter_ns()
        run(["php", "table.php"], cwd=root, env=env)
        setup_ms = (time.perf_counter_ns() - setup_started) / 1e6
        mysql(f"USE {WEBHOOK_DB}; DELETE FROM PaySetting WHERE NamePay IN ('rialit_trusted_ips','rialit_trusted_proxies'); "
              "INSERT INTO PaySetting (NamePay, ValuePay) VALUES "
              "('rialit_trusted_ips','127.0.0.1'),('rialit_trusted_proxies','')")
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        command = ["php", "-S", f"127.0.0.1:{port}", "-t", str(root)]
        if stack != "native":
            command.append(str(HERE / "bridge.php"))
        with tempfile.TemporaryFile(mode="w+") as log:
            server = subprocess.Popen(command, cwd=root, env=env, stdout=log, stderr=log)
            try:
                for _ in range(100):
                    if server.poll() is not None:
                        raise RuntimeError("Webhook server stopped during startup")
                    try:
                        with socket.create_connection(("127.0.0.1", port), timeout=.1):
                            break
                    except OSError:
                        time.sleep(.025)
                status, body, _ = request(port, "GET")
                if status != 405:
                    raise RuntimeError(f"{stack} method guard returned {status}: {body[:160]!r}")
                outcomes = {"accept_ms": [], "replay_ms": [], "accept_sql": [], "replay_sql": []}
                for i in range(count + 1):
                    event = {"type": "payment.paid", "event_id": f"bench-{i}",
                             "data": {"id": f"Fixture{i}", "order_id": f"bench-order-{i}"}}
                    for leg in ("accept", "replay"):
                        begin = statement_count()
                        status, body, elapsed = request(port, "POST", event)
                        statements = statement_count() - begin
                        if (status, body.strip()) != (200, b"ok"):
                            raise RuntimeError(f"{stack} callback returned {status}: {body[:100]!r}")
                        if i:
                            outcomes[f"{leg}_ms"].append(elapsed)
                            outcomes[f"{leg}_sql"].append(statements)
                queued = mysql(f"SELECT event_id,order_id,token FROM {WEBHOOK_DB}.rialit_webhook_event "
                               "WHERE state='pending' AND event_type='payment.paid' ORDER BY id")
                expected = "\n".join(f"bench-{i}\tbench-order-{i}\tFixture{i}" for i in range(count + 1))
                if queued != expected:
                    raise RuntimeError("Webhook replay produced a missing, mismatched or duplicate queue row")
                status_file = Path(f"/proc/{server.pid}/status").read_text()
                peak_kib = int(re.search(r"^VmHWM:\s+(\d+)", status_file, re.MULTILINE)[1])
                return {key: summary(values) for key, values in outcomes.items()} | {
                    "rss_peak_kib": peak_kib, "legacy_schema_setup_ms": round(setup_ms, 3),
                }
            except Exception as error:
                log.seek(0)
                app_logs = []
                for path in (root / "error_log", root / "payment" / "error_log",
                             root / ".yasb-laravel-bootstrap" / "storage" / "logs" / "laravel.log"):
                    if path.exists():
                        app_logs.append(path.read_text(errors="replace")[-2000:])
                raise RuntimeError(f"{error}\n{log.read()[-2000:]}\n" + "\n".join(app_logs)) from error
            finally:
                server.terminate()
                server.wait(timeout=10)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, required=True)
    parser.add_argument("--samples", type=int, default=20)
    parser.add_argument("--dependencies", type=Path)
    args = parser.parse_args()
    if args.samples < 1:
        parser.error("--samples must be positive")
    databases = set(mysql("SHOW DATABASES").splitlines())
    if databases - SYSTEM_SCHEMAS:
        raise RuntimeError("Use a dedicated MariaDB containing only the system schemas")

    with tempfile.TemporaryDirectory(prefix="yasb-r009-") as directory:
        local = Path(directory)
        roots = {}
        for name, revision in REVISIONS.items():
            root = local / name
            root.mkdir()
            archive = local / "tree.tar"
            run(["git", "-c", f"safe.directory={args.repo}", "-C", str(args.repo),
                 "archive", "-o", str(archive), revision])
            with tarfile.open(archive, "r") as stream:
                stream.extractall(root, filter="data")
            prepare_core(root)
            prepare_config(root)
            roots[name] = root
        results = {"samples_per_case": args.samples, "revisions": REVISIONS,
                   "core": phase_comparison(roots, args.samples)}
        versions = {name: ["native"] for name in roots}
        if args.dependencies:
            versions["integration"] += ["slim", "laravel"]
        results["webhook"] = {name: {stack: webhook_sample(root, stack, args.samples, args.dependencies)
                                      for stack in versions[name]} for name, root in roots.items()}
        if args.dependencies:
            results["dependency_lock_sha256"] = {
                name: hashlib.sha256((args.dependencies / name / "composer.lock").read_bytes()).hexdigest()
                for name in ("slim", "laravel")
            }
        print(json.dumps(results, indent=2))


if __name__ == "__main__":
    main()
