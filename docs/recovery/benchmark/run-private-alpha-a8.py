"""Rehearse the pinned alpha installation or audit receipts on a verified backup copy."""

import argparse
import contextlib
import gzip
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time


CANDIDATE = "3cf2d0ac8db461c70a7766ed362cc9c88b523c52"
ROLLBACK = "419668245d1c1019a155a1026cf236e32578ea2d"
MYSQL_IMAGE = "mysql@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b"
RUNTIME_IMAGE = "ubuntu:24.04@sha256:b70dd3c4c01054b2d52f59986b17a9b070612a0a8eee1bc8a8dde885bd120e18"
PHP_MODULES = Path("/usr/lib/php/20230831")
PYTHON_EXECUTABLE = "/usr/bin/python3.12"
DOCKER = ["docker", "--host=unix:///var/run/docker.sock"]
DOCKER_ENV = {key: value for key, value in os.environ.items()
              if key not in ("DOCKER_HOST", "DOCKER_CONTEXT", "DOCKER_TLS", "DOCKER_TLS_VERIFY", "DOCKER_CERT_PATH")}

SCHEMA_QUERY = """
SELECT JSON_OBJECT(
  'refund_columns', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='cancel_service' AND COLUMN_NAME IN ('requested_at','request_kind','decided_by','decision_reason')),
  'notes', EXISTS(SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='admin_subscription_notes'),
  'manual_sales_tables', (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME IN ('admin_manual_sale','admin_manual_sale_payment','admin_manual_subscription','admin_manual_sale_price')),
  'manual_sales_subscription_id', EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='admin_manual_sale' AND COLUMN_NAME='subscription_id'),
  'checkout_draft', EXISTS(SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='checkout_draft'))
"""


def verify_backup(path):
    checksum = next((match[1] for line in (path.parent / "SHA256SUMS").read_text().splitlines()
                     if (match := re.fullmatch(r"([0-9a-f]{64}) [ *]" + re.escape(path.name), line))), None)
    with path.open("rb") as source:
        if checksum is None or hashlib.file_digest(source, "sha256").hexdigest() != checksum:
            raise RuntimeError("backup_checksum")


def runtime_mounts(system_root):
    # Mount only packaged executables and libraries. Generate PHP configuration in the capsule.
    release = (system_root / "etc/os-release").read_text().splitlines()
    if 'VERSION_ID="24.04"' not in release or "ID=ubuntu" not in release:
        raise RuntimeError("expected_ubuntu_24_04_runtime")
    paths = ("/usr/bin/php8.3", "/usr/sbin/php-fpm8.3", str(PHP_MODULES), PYTHON_EXECUTABLE,
             "/usr/lib/python3.12", f"/usr/lib/{os.uname().machine}-linux-gnu", "/usr/share/zoneinfo")
    mounts = []
    for path in paths:
        source = system_root / path.lstrip("/")
        if not source.exists():
            raise RuntimeError(f"missing_host_runtime:{path}")
        mounts.extend(("--mount", f"type=bind,source={source},target={path},readonly"))
    return mounts


def write_php_ini(path):
    modules = ("mysqlnd", "pdo", "xml", "ctype", "curl", "dom", "fileinfo", "gd", "iconv", "intl",
               "mbstring", "mysqli", "pdo_mysql", "simplexml", "tokenizer", "xmlreader", "xmlwriter", "zip")
    if not all((PHP_MODULES / f"{name}.so").is_file() for name in ("mysqlnd", "pdo", "mysqli", "pdo_mysql")):
        raise RuntimeError("missing_host_mysql_php_modules")
    socket_path = "/var/run/mysqld/mysqld.sock"
    ini = ["display_errors=Off", "log_errors=On", "date.timezone=UTC",
           f"mysqli.default_socket={socket_path}", f"pdo_mysql.default_socket={socket_path}"]
    for name in modules:
        extension = PHP_MODULES / f"{name}.so"
        if extension.is_file():
            ini.append(f"extension={extension}")
    path.write_text("\n".join(ini) + "\n")


def worker(role):
    with tempfile.TemporaryDirectory(prefix="yasb-a8-") as temporary:
        work = Path(temporary)
        root = work / "app"
        with tarfile.open("/input/candidate.tar", "r:") as source:
            source.extractall(root, filter="data")
        benchmark = root / "docs/recovery/benchmark"
        sys.path.insert(0, str(benchmark))
        spec = importlib.util.spec_from_file_location("preflight", benchmark / "run-release-preflight.py")
        preflight = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(preflight)
        spec = importlib.util.spec_from_file_location("provenance", benchmark / "release-provenance.py")
        provenance = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(provenance)

        if role == "rollback_measure":
            root = work / "rollback"
            with tarfile.open("/input/rollback.tar", "r:") as source:
                source.extractall(root, filter="data")
        preflight.prepare_config(root)
        if role in {"clean", "upgrade", "audit", "recovery_setup"}:
            table = root / "table.php"
            prepared = provenance.rebecca_table(table.read_bytes())
            if prepared is None:
                raise RuntimeError("rebecca_webhook_transform")
            table.write_bytes(prepared)
        probe = work / "probe.php"
        if Path("/input/probe.php").is_file():
            shutil.copyfile("/input/probe.php", probe)
        php_ini = work / "php.ini"
        write_php_ini(php_ini)

        # Use the same non-root worker model as Rebecca's app-specific PHP-FPM pool.
        for directory, folders, files in os.walk(work):
            os.chown(directory, 33, 33)
            for name in folders + files:
                os.chown(Path(directory) / name, 33, 33, follow_symlinks=False)
        os.setgroups([])
        os.setgid(33)
        os.setuid(33)

        database = os.environ["YASB_BENCH_SCHEMA"]
        env = preflight.fixture_environment(database)
        account = {"clean": "clean", "rollback_measure": "rollback"}.get(role, "upgrade")
        env.update(YASB_BENCH_DB_HOST="localhost", YASB_BENCH_USER=f"yasb_a8_{account}",
                   PHPRC=str(php_ini), PHP_INI_SCAN_DIR="")

        def cli(*args, accepted=(0,)):
            result = subprocess.run(["php8.3", *args], cwd=root, env=env, text=True, capture_output=True, timeout=300)
            if result.returncode not in accepted:
                sys.stderr.write(result.stdout + result.stderr)
                result.check_returncode()
            return result.stdout

        def evidence():
            result = json.loads(cli("scripts/release-evidence.php"))
            return {"database": result["database"], "php": result["php"]["version"]}

        def audit():
            return json.loads(cli("scripts/manual-sales.php", "receipts-check-all", accepted=(0, 3)))

        probe_actions = {"restored_measure": "measure", "rollback_measure": "measure",
                         "discard_form": "discard-form", "reopen": "reopen"}
        if role in probe_actions:
            return json.loads(cli(str(probe), probe_actions[role]))

        before = evidence() if role == "upgrade" else None
        before_audit = audit() if role == "audit" else None
        cli("table.php")
        for action in ("install", "people-install", "receipts-install"):
            cli("scripts/manual-sales.php", action)
        if role == "recovery_setup":
            return json.loads(cli(str(probe), "freeze"))
        if before_audit is not None:
            after_audit = audit()
            groups = ("eligible_totals", "managed_totals")
            print(json.dumps({"private_receipt_totals": {
                "before": {group: before_audit[group] for group in groups},
                "after": {group: after_audit[group] for group in groups},
            }}), file=sys.stderr)
            fields = ("pages", "checked", "eligible", "managed", "managed_verified", "blocked_total", "blocked_reasons")
            return {"before": {field: before_audit[field] for field in fields},
                    "after": {field: after_audit[field] for field in fields},
                    "totals_match": all(before_audit[group] == after_audit[group] for group in groups)}
        installed = evidence()
        installed["web"] = preflight.fpm_login(work, root, env, "php-fpm8.3")
        if installed["php"] != installed["web"]["php"]:
            raise RuntimeError("php_cli_fpm_version_mismatch")
        if before is not None:
            installed["before_upgrade"] = before
        return installed


def stage(repo, backup, log, system_root=Path("/"), receipt_audit=False, receipt_recovery=False):
    state = {}
    suffix = secrets.token_hex(5)
    prefix = f"yasb-a8-{suffix}"
    database_container = f"{prefix}-mysql"
    socket_volume = f"{prefix}-socket"
    data_volume = f"{prefix}-data"
    clean = f"yasb_clean_{suffix}"
    root_secret, app_secret = secrets.token_hex(32), secrets.token_hex(32)
    log_path = log.name

    def command(args, **kwargs):
        return subprocess.run(args, stdout=subprocess.PIPE, stderr=log, check=True, timeout=600, **kwargs).stdout

    def docker(*args, **kwargs):
        return command([*DOCKER, *args], env=dict(DOCKER_ENV, MYSQL_PWD=root_secret), **kwargs)

    def delete(*args):
        subprocess.run([*DOCKER, *args], env=DOCKER_ENV, stdout=log, stderr=log, timeout=60, check=False)

    def mysql(sql, schema=None):
        options = ["--database", schema] if schema else []
        return docker("exec", "-e", "MYSQL_PWD", database_container, "mysql", "--protocol=SOCKET",
                      "--batch", "--skip-column-names", "--raw", *options, "-e", sql).decode().strip()

    def restore(path=backup):
        if path.suffix != ".gz":
            with path.open("rb") as dump:
                docker("exec", "-i", "-e", "MYSQL_PWD", database_container, "mysql", "--protocol=SOCKET",
                       "--binary-mode=1", "--local-infile=0", stdin=dump)
            return
        with subprocess.Popen(["gzip", "-dc", str(path)], stdout=subprocess.PIPE, stderr=log) as dump:
            try:
                docker("exec", "-i", "-e", "MYSQL_PWD", database_container, "mysql", "--protocol=SOCKET",
                       "--binary-mode=1", "--local-infile=0", stdin=dump.stdout)
            finally:
                dump.stdout.close()
            if dump.wait() != 0:
                raise RuntimeError("backup_decompression")

    def grant(case, schema, privileges="ALL PRIVILEGES"):
        principal = f"'yasb_a8_{case}'@'localhost'"
        mysql(f"CREATE USER {principal} IDENTIFIED BY '{app_secret}'")
        mysql(f"GRANT {privileges} ON `{schema}`.* TO {principal}")

    def run_worker(case, schema, fixture=None):
        environment = dict(DOCKER_ENV, MYSQL_PWD=app_secret, YASB_BENCH_SCHEMA=schema)
        args = ["run", "--rm", "--network", "none", "--env", "MYSQL_PWD", "--env", "YASB_BENCH_SCHEMA",
                *host_runtime,
                "--mount", f"source={socket_volume},target=/var/run/mysqld,readonly",
                "--mount", f"type=bind,source={archive},target=/input/candidate.tar,readonly",
                "--mount", f"type=bind,source={Path(__file__).resolve()},target=/input/runner.py,readonly"]
        if receipt_recovery:
            probe = Path(__file__).with_name("private-a9-receipt-probe.php").resolve()
            args.extend(("--mount", f"type=bind,source={probe},target=/input/probe.php,readonly"))
        if case == "rollback_measure":
            args.extend(("--mount", f"type=bind,source={rollback_archive},target=/input/rollback.tar,readonly"))
        if fixture is not None:
            environment["YASB_A9_FIXTURE"] = json.dumps(fixture)
            args.extend(("--env", "YASB_A9_FIXTURE"))
        return json.loads(command([*DOCKER, *args, RUNTIME_IMAGE, PYTHON_EXECUTABLE, "/input/runner.py", "--worker", case],
                                  env=environment))

    def install(case, schema):
        result = run_worker(case, schema)
        result["schema_checks"] = json.loads(mysql(SCHEMA_QUERY, schema))
        if result["schema_checks"] != {"refund_columns": 4, "notes": 1, "manual_sales_tables": 4,
                                        "manual_sales_subscription_id": 1, "checkout_draft": 1}:
            raise RuntimeError("incomplete_schema")
        return result

    def start_database(label, cleanup):
        nonlocal database_container, data_volume, socket_volume
        database_container, data_volume, socket_volume = (f"{prefix}-{label}-{name}" for name in ("mysql", "data", "socket"))
        for volume in (data_volume, socket_volume):
            docker("volume", "create", volume)
            cleanup.callback(delete, "volume", "rm", volume)
        docker("create", "--name", database_container, "--network", "none",
               "--mount", f"source={data_volume},target=/var/lib/mysql",
               "--mount", f"source={socket_volume},target=/var/run/mysqld",
               "-e", "MYSQL_ROOT_PASSWORD_FILE=/run/a8-password", MYSQL_IMAGE, "--skip-networking",
               "--event-scheduler=DISABLED", "--secure-file-priv=NULL", "--local-infile=OFF", "--skip-log-bin")
        cleanup.callback(delete, "rm", "-f", database_container)
        docker("cp", str(secret_path), f"{database_container}:/run/a8-password")
        docker("start", database_container)
        for _ in range(90):
            try:
                docker("exec", database_container, "sh", "-c", 'test "$(cat /proc/1/comm)" = mysqld')
                mysql("SELECT 1")
                return
            except subprocess.CalledProcessError:
                time.sleep(1)
        raise RuntimeError("mysql_not_ready")

    def grant_definers(schema):
        # A dump can reference definers that do not exist on a fresh instance.
        definers = mysql("SELECT DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() "
                         "UNION SELECT DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() "
                         "UNION SELECT DEFINER FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() "
                         "UNION SELECT DEFINER FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()", schema)
        for definer in definers.splitlines():
            if definer in {"root@localhost", "mysql.sys@localhost", "mysql.session@localhost"}:
                continue
            name, separator, host = definer.rpartition("@")
            if not separator or not re.fullmatch(r"[A-Za-z0-9_-]+", name) or not re.fullmatch(r"[A-Za-z0-9_.:%-]+", host):
                raise RuntimeError("unsupported_snapshot_definer")
            principal = f"'{name}'@'{host}'"
            mysql(f"CREATE USER IF NOT EXISTS {principal} ACCOUNT LOCK")
            # Preserve the read-only rollback login even if a dump refers to it.
            if principal != "'yasb_a8_rollback'@'localhost'":
                mysql(f"GRANT ALL PRIVILEGES ON `{schema}`.* TO {principal}")

    step = None

    def phase(name):
        nonlocal step
        step = name
        print(f"stage={name}", file=log, flush=True)

    try:
        phase("verify_backup")
        verify_backup(backup)
        with tempfile.TemporaryDirectory(prefix="yasb-a8-code-") as directory, contextlib.ExitStack() as cleanup:
            work = Path(directory)
            archive = work / "candidate.tar"
            rollback_archive = work / "rollback.tar"
            phase("pin_candidate")
            with archive.open("wb") as target:
                subprocess.run(["git", "-C", str(repo), "archive", CANDIDATE],
                               stdout=target, stderr=log, timeout=60, check=True)
            if receipt_recovery:
                with rollback_archive.open("wb") as target:
                    subprocess.run(["git", "-C", str(repo), "archive", ROLLBACK],
                                   stdout=target, stderr=log, timeout=60, check=True)

            phase("check_host_php_runtime")
            host_runtime = runtime_mounts(system_root)
            docker("run", "--rm", "--network", "none", *host_runtime, RUNTIME_IMAGE,
                   PYTHON_EXECUTABLE, "-c", "import hashlib, socket, tarfile; import subprocess; "
                   "subprocess.run(['/usr/bin/php8.3', '-n', '-v'], check=True); "
                   "subprocess.run(['/usr/sbin/php-fpm8.3', '-n', '-v'], check=True)")
            phase("start_isolated_mysql")
            secret_path = work / "secret"
            secret_path.touch(mode=0o600)
            secret_path.write_text(root_secret + "\n")
            start_database("source", cleanup)

            phase("restore_fixed_snapshot")
            restore()
            names = mysql("SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME IN ('invoice','user') "
                          "GROUP BY TABLE_SCHEMA HAVING COUNT(*)=2").splitlines()
            if len(names) != 1 or not re.fullmatch(r"[A-Za-z0-9_][A-Za-z0-9_-]{0,63}", names[0]):
                raise RuntimeError("ambiguous_snapshot_schema")
            source = names[0]
            state["snapshot_schema"] = json.loads(mysql(SCHEMA_QUERY, source))
            if not receipt_audit and not receipt_recovery:
                mysql(f"CREATE DATABASE `{clean}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
                grant("clean", clean)
            grant("upgrade", source)
            grant_definers(source)

            if receipt_recovery:
                phase("freeze_recovery_snapshot")
                frozen = run_worker("recovery_setup", source)
                state["real_orders_checked"] = frozen["real_orders"]
                catalog_query = command(["git", "-C", str(repo), "show",
                                         f"{CANDIDATE}:docs/recovery/schema/catalog.sql"]).decode()
                frozen_catalog = hashlib.sha256(mysql(catalog_query, source).encode()).hexdigest()
                snapshot = work / "receipt-snapshot.sql"
                with snapshot.open("wb") as output:
                    subprocess.run([*DOCKER, "exec", "-e", "MYSQL_PWD", database_container, "mysqldump",
                                    "--protocol=SOCKET", "--single-transaction", "--quick", "--skip-lock-tables",
                                    "--no-tablespaces", "--hex-blob", "--set-gtid-purged=OFF", "--triggers",
                                    "--routines", "--events", "--databases", source], stdout=output, stderr=log,
                                   env=dict(DOCKER_ENV, MYSQL_PWD=root_secret), check=True, timeout=600)
                frozen["fixture"].update(run_worker("discard_form", source))

                phase("restore_recovery_snapshot")
                start_database("recovered", cleanup)
                restore(snapshot)
                grant("upgrade", source)
                grant("rollback", source, "SELECT")
                grant_definers(source)
                if hashlib.sha256(mysql(catalog_query, source).encode()).hexdigest() != frozen_catalog:
                    raise RuntimeError("recovered_catalog_differs")
                state["recovered_catalog_matches"] = True

                phase("compare_recovered_and_rollback_balances")
                recovered = run_worker("restored_measure", source)
                rollback = run_worker("rollback_measure", source)
                if recovered != frozen["projection"] or rollback != frozen["projection"]:
                    raise RuntimeError("recovery_balances_differ")
                state["recovered_balances_match"] = True
                state["rollback_balances_match"] = True

                phase("verify_reopened_receipts")
                state["synthetic_order"] = run_worker("reopen", source, frozen["fixture"])
                return {"status": "passed", "candidate": CANDIDATE, "rollback": ROLLBACK,
                        "scope": "a9_private_recovery", **state}

            if receipt_audit:
                phase("audit_receipts")
                audit = install("audit", source)
                status = "blocked" if audit["after"]["blocked_total"] or not audit["totals_match"] else "passed"
                return {"status": status, "candidate": CANDIDATE, "scope": "a9_full_receipt_audit",
                        "receipt_audit": audit, "private_log": Path(log_path).name, "recovery_rollback": "pending"}

            for case, schema in (("clean", clean), ("upgrade", source)):
                phase(case)
                state[case] = install(case, schema)
            state["catalog_equal"] = state["clean"]["database"]["catalog_sha256"] == state["upgrade"]["database"]["catalog_sha256"]
            return {"status": "passed", "candidate": CANDIDATE, "scope": "isolated_rebecca_fpm_profile",
                    "php_runtime": "host_binaries_read_only", "rebecca_domain_tls": "pending", **state}
    except (OSError, RuntimeError, subprocess.SubprocessError, ValueError) as error:
        print(f"{step}: {error}", file=log)
        return {"status": "failed", "candidate": CANDIDATE, "step": step, "error_kind": type(error).__name__,
                "private_log": Path(log_path).name, **state}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path)
    parser.add_argument("--backup", type=Path)
    receipt_mode = parser.add_mutually_exclusive_group()
    receipt_mode.add_argument("--receipt-audit", action="store_true", help="Audit the backup copy before and after the candidate upgrade")
    receipt_mode.add_argument("--receipt-recovery", action="store_true", help="Verify private recovery, rollback balances and reopening")
    parser.add_argument("--worker", choices=("clean", "upgrade", "audit", "recovery_setup", "restored_measure",
                                            "rollback_measure", "discard_form", "reopen"))
    args = parser.parse_args()
    if args.worker:
        print(json.dumps(worker(args.worker)))
        return 0
    if args.repo is None or args.backup is None:
        parser.error("--repo and --backup are required")
    os.umask(0o077)
    backup = args.backup.resolve()
    prefix = "a9-private-" if args.receipt_audit or args.receipt_recovery else "a8-private-"
    with tempfile.NamedTemporaryFile(mode="w+", prefix=prefix, suffix=".log", dir=backup.parent, delete=False) as log:
        result = stage(args.repo.resolve(), backup, log, receipt_audit=args.receipt_audit, receipt_recovery=args.receipt_recovery)
    print(json.dumps(result, ensure_ascii=False))
    return int(result["status"] != "passed")


if __name__ == "__main__":
    sys.exit(main())
