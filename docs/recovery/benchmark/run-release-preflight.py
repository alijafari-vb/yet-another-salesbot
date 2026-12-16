"""Exercise clean install, upgrade and installer replay on a disposable loopback database."""

import argparse
import contextlib
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import tarfile
import tempfile
import time

from run import SYSTEM_SCHEMAS, mysql, prepare_config, run, schema


BASELINE = "982cf2369627f01ce38d8914611f33ec9371f25e"
FIXTURE_BALANCE = 432100
LOGIN_TITLE = "ورود به پنل مدیریت"


def archive(repo, revision, target):
    with tempfile.TemporaryFile() as output:
        subprocess.run(["git", "-C", str(repo), "archive", revision], stdout=output, check=True, timeout=30)
        output.seek(0)
        with tarfile.open(fileobj=output, mode="r:") as content:
            content.extractall(target, filter="data")
    prepare_config(target)


def fixture_environment(database):
    return dict(os.environ, YASB_BENCH_SCHEMA=database, YASB_BENCH_USER="root", YASB_BENCH_DB_HOST="127.0.0.1")


def release_cli(root, environment):
    run(["php", "table.php"], cwd=root, env=environment)
    for action in ("install", "people-install", "receipts-install"):
        run(["php", "scripts/manual-sales.php", action], cwd=root, env=environment)
    status = run(["php", "scripts/manual-sales.php", "receipts-status"], cwd=root, env=environment).strip()
    if status != "MANUAL RECEIPTS PAUSED":
        raise RuntimeError(f"Expected a paused receipt writer after fixture install, got {status!r}")
    audit = json.loads(run(["php", "scripts/manual-sales.php", "receipts-check-all"], cwd=root, env=environment))
    if audit["checked"] != 0 or audit["blocked_total"] != 0:
        raise RuntimeError("The empty fixture receipt ledger did not pass its readiness audit")
    return json.loads(run(["php", "scripts/release-evidence.php"], cwd=root, env=environment))


def fpm_login(work, root, environment, executable):
    address = work / "php-fpm.sock"
    config = work / "php-fpm.conf"
    sessions = work / "sessions"
    error_log = work / "php-fpm.log"
    sessions.mkdir(exist_ok=True)
    config.write_text(f"""[global]
error_log = {error_log}
[preflight]
listen = {address}
listen.mode = 0600
pm = static
pm.max_children = 1
clear_env = yes
env[MYSQL_PWD] = $MYSQL_PWD
env[YASB_BENCH_SCHEMA] = $YASB_BENCH_SCHEMA
env[YASB_BENCH_USER] = $YASB_BENCH_USER
env[YASB_BENCH_DB_HOST] = $YASB_BENCH_DB_HOST
php_admin_value[session.save_path] = {sessions}
""")
    with tempfile.TemporaryFile(mode="w+") as log:
        process = subprocess.Popen([executable, "-F", "-y", str(config), "-d", "expose_php=1"], cwd=root,
                                   env=environment, stdout=log, stderr=log)
        try:
            for _ in range(100):
                if process.poll() is not None:
                    log.seek(0)
                    details = error_log.read_text() if error_log.is_file() else log.read()
                    raise RuntimeError("PHP-FPM exited: " + details[-1500:])
                if address.is_socket():
                    break
                time.sleep(0.05)
            else:
                raise RuntimeError("PHP-FPM socket did not start")

            route = "/panel/login.php"
            response = run(["cgi-fcgi", "-bind", "-connect", str(address)], cwd=root, env={
                "PATH": os.environ["PATH"], "SCRIPT_FILENAME": str(root) + route, "DOCUMENT_ROOT": str(root),
                "SCRIPT_NAME": route, "REQUEST_URI": route, "REQUEST_METHOD": "GET", "QUERY_STRING": "",
                "REMOTE_ADDR": "127.0.0.1", "SERVER_NAME": "localhost", "SERVER_PORT": "80",
                "SERVER_PROTOCOL": "HTTP/1.1", "GATEWAY_INTERFACE": "CGI/1.1",
            })
            headers, _, body = response.partition("\n\n")
            status = re.search(r"^Status: (\d{3})\b", headers, re.MULTILINE | re.IGNORECASE)
            version = re.search(r"^X-Powered-By: PHP/([^\s]+)", headers, re.MULTILINE | re.IGNORECASE)
            if (status and status[1] != "200") or LOGIN_TITLE not in body or not version:
                raise RuntimeError("Panel login did not return 200 and render through PHP-FPM")
            return {"route": route, "status": 200, "php": version[1]}
        finally:
            if process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait()
            address.unlink(missing_ok=True)


def preflight(repo, baseline, candidate, fpm):
    if set(mysql("SHOW DATABASES").splitlines()) - SYSTEM_SCHEMAS:
        raise RuntimeError("Use a disposable loopback database with only system schemas")
    suffix = secrets.token_hex(4)
    clean_db, upgrade_db = f"yasb_clean_{suffix}", f"yasb_upgrade_{suffix}"
    with tempfile.TemporaryDirectory(prefix="yasb-release-") as temporary, schema(clean_db), schema(upgrade_db):
        work = Path(temporary)
        old, new = work / "baseline", work / "candidate"
        archive(repo, baseline, old)
        archive(repo, candidate, new)

        upgrade_env = fixture_environment(upgrade_db)
        run(["php", "table.php"], cwd=old, env=upgrade_env)
        mysql(f"USE {upgrade_db}; INSERT INTO user (id,username,Balance,agent) VALUES ('101','fixture',{FIXTURE_BALANCE},'f')")
        evidence = {}
        for path, environment in (("clean", fixture_environment(clean_db)), ("upgrade", upgrade_env), ("replay", upgrade_env)):
            report = release_cli(new, environment)
            report["web"] = fpm_login(work, new, environment, fpm)
            if report["php"]["version"] != report["web"]["php"]:
                raise RuntimeError(f"PHP CLI and FPM versions differed after {path}")
            if path != "clean" and report["database"] != evidence["clean"]["database"]:
                raise RuntimeError(f"Database catalog differed after {path}")
            if path != "clean" and mysql(f"USE {upgrade_db}; SELECT Balance FROM user WHERE id='101'") != str(FIXTURE_BALANCE):
                raise RuntimeError(f"Wallet balance changed after {path}")
            evidence[path] = report
        return {"baseline": baseline, "candidate": candidate, "fixture_wallet_balance": FIXTURE_BALANCE, "paths": evidence}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True, type=Path)
    parser.add_argument("--candidate", default="HEAD")
    parser.add_argument("--baseline", default=BASELINE)
    parser.add_argument("--php-fpm", default="php-fpm8.3")
    args = parser.parse_args()
    if os.getuid() == 0:
        parser.error("Run the PHP-FPM fixture as an unprivileged user")
    if "MYSQL_PWD" not in os.environ:
        parser.error("MYSQL_PWD is required for the disposable database")
    repo = args.repo.resolve()
    prefix = ["git", "-C", str(repo), "rev-parse", "--verify", "--end-of-options"]
    baseline = run([*prefix, args.baseline + "^{commit}"]).strip()
    candidate = run([*prefix, args.candidate + "^{commit}"]).strip()
    print(json.dumps(preflight(repo, baseline, candidate, args.php_fpm), indent=2))
