"""Private, offline 1.3.5 rehearsal. Run as root on a dedicated Ubuntu 24.04 staging host.
Only --fixture accepts a repository. --restore expects a tar stream of the two
backup files and optional Rebecca executable. Never pass a production config.
No SQL, log output, secrets or production files go to Actions.
"""
import argparse
import gzip
import hashlib
import io
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import shutil
import stat
import subprocess as sp
import sys
import tarfile
import tempfile
import time
import urllib.request

BASE = "982cf2369627f01ce38d8914611f33ec9371f25e"
CONFIG = "6793240cc90a38636aeaaab84007640d2a3cea80a40ae6d89dc9d26e6d787994"
MYSQL = "docker.io/library/mysql:8.0.46"
IMAGE = "localhost/yasb-legacy-php:8.3"
M = 1024 * 1024
NAMES = ("yasb135-db", "yasb135-app", "yasb135-rebecca")
DB, APP, REBECCA = NAMES
built = []
stage = "preflight"
engine = "podman"


def require(ok, message):
    if not ok:
        raise ValueError(message)


def step(name):
    global stage
    stage = name
    print(name, flush=True)


def run(*args, data=None, check=True, verbose=False, limit=180, file=None):
    return sp.run(list(args), input=data, stdin=sp.DEVNULL if data is None else None,
                  stdout=file or (None if verbose else sp.PIPE),
                  stderr=None if verbose else sp.PIPE, timeout=limit, check=check)


def pod(*args, **kw):
    return run(engine, *args, **kw)


def inside(name, *args, **kw):
    return pod("exec", "-i", name, *args, **kw)


def create(name, *args):
    cid = pod("run", "-d", "--name", name, "--log-driver=none",
              "--pids-limit=170", "--security-opt=no-new-privileges",
              "--label", "yasb.lab=offline-135", *args).stdout.decode().strip()
    require(re.fullmatch("[a-f0-9]{64}", cid), "unexpected container id")
    built.append(cid)


def wait_for(probe, message, seconds=100):
    for _ in range(seconds):
        if probe():
            return
        time.sleep(1)
    raise ValueError(message)


def receive(stream, dest):
    # No extractall, links, special files, unbounded sizes or caller-supplied paths.
    allowed = {"db.sql.gz": 160*M, "code-private.tar.gz": 96*M, "exe": 240*M}
    with tarfile.open(fileobj=stream, mode="r|") as archive:
        for member in archive:
            require(member.name in allowed and member.isfile() and not member.issparse()
                    and 0 < member.size <= allowed.pop(member.name), "invalid input archive")
            with (dest/member.name).open("xb") as f:
                shutil.copyfileobj(archive.extractfile(member), f)
    require(not (set(allowed) - {"exe"}), "incomplete input")


def pack_code(path, target, template, password):
    cfg = template
    for name, value in {"dbname":"yasb", "usernamedb":"lab", "passworddb":password,
                        "dbhost":"127.0.0.1", "domainhosts":"localhost",
                        "APIKEY":"0:offline", "usernamebot":"offline_bot",
                        "adminnumber":"0"}.items():
        cfg, count = re.subn(r"(?m)^\$"+name+r"\s*=\s*'';", "$"+name+" = '"+value+"';", cfg)
        require(count == 1, "template drift")
    total = 0
    names = set()
    with tarfile.open(path, "r:gz") as src, tarfile.open(target,"w") as out:
        for m in src:
            p = PurePosixPath(m.name)
            require(not p.is_absolute() and ".." not in p.parts, "unsafe source path")
            if not m.isfile() or not p.parts or p.name == ".env" or str(p) == "config.php":
                continue
            if p.parts[0] in {"installer",".git",".sessions","logs",".locks","backups"}:
                continue
            total += m.size
            require(total < 240*M and len(names) < 40000 and str(p) not in names and not m.issparse(),
                    "source size or path error")
            names.add(str(p))
            f = src.extractfile(m)
            if str(p) == "version":
                require(m.size < 64 and f.read().strip() == b"1.3.5", "wrong bot version")
                f = io.BytesIO(b"1.3.5\n")
            info = tarfile.TarInfo(str(p))
            info.size = 6 if str(p) == "version" else m.size
            info.mode = 0o600
            out.addfile(info, f)
        require({"version","panel/login.php","table.php","botapi.php","src/bootstrap.php"} <= names,
                "missing files")
        config = tarfile.TarInfo("config.php")
        config.size = len(cfg.encode())
        config.mode = 0o600
        out.addfile(config, io.BytesIO(cfg.encode()))


def sql(data, admin=False):
    user = "root" if admin else "lab"
    variable = "MYSQL_ROOT_PASSWORD" if admin else "MYSQL_PASSWORD"
    return inside(DB, "sh", "-ec",
                  'export MYSQL_PWD="$'+variable+'"; exec mysql --no-defaults --socket=/tmp/lab.sock --binary-mode --local-infile=0 --batch --skip-column-names "$@"',
                  "sql", "-u"+user, "yasb",
                  data=data, limit=360).stdout.strip()


def check_large_dump(path):
    size = 0
    with gzip.open(path) as stream:
        while chunk := stream.read(M):
            size += len(chunk)
            require(size <= 360*M, "database exceeds RAM budget")
    require(size > 0, "empty database")


def load_dump(path):
    # Pass decompressed data through a pipe, never the command line.
    check_large_dump(path)
    with sp.Popen(["gzip", "-dc", str(path)], stdout=sp.PIPE, stderr=sp.DEVNULL) as reader:
        result = sp.run([engine,"exec","-i",DB,"sh","-ec",
                         'export MYSQL_PWD="$MYSQL_PASSWORD"; exec mysql --no-defaults --socket=/tmp/lab.sock --binary-mode --local-infile=0 -ulab yasb'],
                        stdin=reader.stdout, stdout=sp.DEVNULL, stderr=sp.PIPE, timeout=420)
        reader.stdout.close()
        require(reader.wait()==0 and result.returncode==0, "database import failed")


def build(tmp):
    # Only public distribution packages are downloaded. Build context is empty of owner data.
    work = tmp/"build"
    work.mkdir()
    (work/"Dockerfile").write_text("""FROM docker.io/library/ubuntu:24.04
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends php8.3-cli php8.3-mysql php8.3-mbstring php8.3-curl php8.3-xml php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath curl ca-certificates tar && rm -rf /var/lib/apt/lists/*
""")
    pod("build","-t",IMAGE,"-f",str(work/"Dockerfile"),str(work),limit=900,verbose=True)
    pod("pull",MYSQL,limit=600,verbose=True)


def health():
    return inside(APP,"sh","-ec",
                  'curl -fsS --max-time 5 http://127.0.0.1:8080/panel/login.php | grep -q loginUsername',
                  check=False).returncode == 0


def start_lab(tmp, fixture):
    password_root, password_lab = secrets.token_hex(24), secrets.token_hex(24)
    step("source-validation")
    if fixture:
        template = run("git","show",BASE+":config.php").stdout
        run("git","archive","--format=tar.gz","-o",str(tmp/"code-private.tar.gz"),BASE)
    else:
        with urllib.request.urlopen("https://raw.githubusercontent.com/alijafari-vb/yet-another-salesbot/"
                                    +BASE+"/config.php", timeout=30) as reply:
            template = reply.read(32768)
    require(hashlib.sha256(template).hexdigest() == CONFIG, "config template hash mismatch")
    if not fixture:
        receive(sys.stdin.buffer, tmp)
    pack_code(tmp/"code-private.tar.gz", tmp/"app.tar", template.decode(), password_lab)
    step("mysql-start")
    create(DB,"--network=none","--memory=1536m","--user=mysql","--cap-drop=ALL",
           "--tmpfs=/var/lib/mysql:rw,size=1050m,mode=1777","--entrypoint=/bin/bash",
           "-e","MYSQL_ROOT_PASSWORD="+password_root,"-e","MYSQL_PASSWORD="+password_lab,
           MYSQL,"-c","exec sleep infinity")
    step("mysql-initialize")
    opts = ["mysqld","--no-defaults","--datadir=/var/lib/mysql/lab","--socket=/tmp/lab.sock",
            "--pid-file=/tmp/lab.pid","--event-scheduler=DISABLED","--local-infile=0",
            "--secure-file-priv=NULL","--skip-log-bin","--mysqlx=OFF","--innodb-buffer-pool-size=96M",
            "--max-connections=24","--bind-address=127.0.0.1","--collation-server=utf8mb4_unicode_ci"]
    inside(DB,"mkdir","-m","700","/var/lib/mysql/lab")
    inside(DB,*opts,"--initialize-insecure")
    step("mysql-local-socket")
    inside(DB,*opts,"--daemonize","--log-error=/tmp/mysql.log")
    step("create-lab-schema")
    commands = ("ALTER USER 'root'@'localhost' IDENTIFIED BY '"+password_root+"';"
                "CREATE DATABASE yasb CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
                "CREATE USER 'lab'@'%' IDENTIFIED BY '"+password_lab+"';"
                "GRANT ALL ON yasb.* TO 'lab'@'%';")
    inside(DB,"mysql","--no-defaults","--socket=/tmp/lab.sock","-uroot",data=commands.encode())
    step("mysql-check")
    require(sql(b"SELECT @@event_scheduler;") == b"DISABLED", "scheduler active")
    require(sql(b"SELECT VERSION();").startswith(b"8.0.46"), "incorrect MySQL version")
    step("MYSQL_8046_OK")
    if not fixture:
        step("import-private-copy")
        load_dump(tmp/"db.sql.gz")
    step("php-start")
    create(APP,"--network=container:"+DB, "--memory=650m","--read-only","--cap-drop=ALL",
           "--user=10001:10001","--tmpfs=/app:rw,size=300m,mode=1777","--tmpfs=/tmp:rw,size=64m,mode=1777",
           IMAGE,"sleep","infinity")
    require(inside(APP,"sh","-ec",'ls /sys/class/net').stdout.strip() == b'lo', "external interface present")
    with (tmp/"app.tar").open("rb") as f:
        sp.run([engine,"exec","-i",APP,"tar","--no-same-owner","-xf","-","-C","/app"],
               stdin=f,check=True,stdout=sp.DEVNULL,stderr=sp.PIPE,timeout=120)
    inside(APP,"php","-r",'require "/app/config.php"; exit($pdo instanceof PDO && $connect instanceof mysqli ? 0 : 1);')
    if fixture:
        step("install-synthetic-fixture")
        inside(APP,"php","/app/table.php",limit=300)
        step("round-trip-synthetic-dump")
        with gzip.open(tmp/"db.sql.gz","wb") as target:
            target.write(inside(DB,"sh","-ec",
                'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --no-defaults --socket=/tmp/lab.sock -ulab --no-tablespaces --set-gtid-purged=OFF yasb').stdout)
        sql(b"DROP DATABASE yasb; CREATE DATABASE yasb CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;",True)
        load_dump(tmp/"db.sql.gz")
    # Do not run installer or scheduled jobs on restored data. Make the web user's DB read-only.
    count = sql(b"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='yasb' AND lower(table_name) IN ('invoice','admin','user','payment_report');")
    require(count==b"4","wrong schema")
    sql(b"REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'lab'@'%'; GRANT SELECT ON yasb.* TO 'lab'@'%';", True)
    step("SCHEMA_OK")
    pod("exec","-d",APP,"php","-d","display_errors=0","-S","127.0.0.1:8080","-t","/app")
    wait_for(health, "login form not available",15)
    step("LEGACY_LOGIN_OK")
    if (tmp/"exe").is_file():
        step("rebecca-fresh-sqlite")
        create(REBECCA, "--network=none", "--memory=480m","--read-only","--cap-drop=ALL",
               "--user=10002:10002","--tmpfs=/tmp:rw,exec,size=300m,mode=1777",
               "--tmpfs=/var/lib/rebecca:rw,size=80m,mode=1777", "-e","HOME=/tmp",
               "-e","UVICORN_HOST=127.0.0.1","-e","UVICORN_PORT=8000",
               "-e","REBECCA_APP_DIR=/tmp","-e","REBECCA_DATA_DIR=/var/lib/rebecca",
               "-e","SQLALCHEMY_DATABASE_URL=sqlite:////var/lib/rebecca/lab.sqlite3",
               IMAGE,"sleep","infinity")
        with (tmp/"exe").open("rb") as f:
            sp.run([engine,"exec","-i",REBECCA,"sh","-ec","cat >/tmp/rebecca-server && chmod 700 /tmp/rebecca-server"],
                   stdin=f,check=True,timeout=90,stderr=sp.PIPE)
        pod("exec","-d",REBECCA,"sh","-ec","cd /tmp; exec ./rebecca-server >/tmp/start.log 2>&1")
        wait_for(lambda: inside(REBECCA,"curl","-sS","--max-time","3","-o","/dev/null",
                 "http://127.0.0.1:8000/",check=False).returncode==0,"Rebecca did not answer",35)
        step("REBECCA_HTTP_OK")
    elif not fixture:
        step("REBECCA_BINARY_MISSING")
    step("FIXTURE_OK" if fixture else "ISOLATED_COPY_OK")


def main():
    parser = argparse.ArgumentParser()
    group=parser.add_mutually_exclusive_group(required=True)
    group.add_argument("--fixture",action="store_true")
    group.add_argument("--restore",action="store_true")
    args=parser.parse_args()
    require(os.geteuid()==0, "needs dedicated host root")
    require(shutil.which(engine), "install podman")
    for name in NAMES:
        require(pod("container","exists",name,check=False).returncode==1, "existing lab preserved")
    require(run("stat","-f","-c","%T","/dev/shm").stdout.strip()==b"tmpfs","need tmpfs")
    require(shutil.disk_usage("/dev/shm").free > 840*M,"insufficient temporary memory")
    require(shutil.disk_usage("/var/lib").free > 6*1024*M,"insufficient disk")
    os.umask(0o077)
    success=False
    try:
        with tempfile.TemporaryDirectory(dir="/dev/shm") as tmp:
            build(Path(tmp))
            start_lab(Path(tmp),args.fixture)
            success=True
    finally:
        if args.fixture or not success:
            for cid in reversed(built):
                pod("rm","-f","-v",cid,check=False)


if __name__=="__main__":
    try:
        main()
    except Exception as e:
        if isinstance(e,sp.CalledProcessError) and sys.argv[1:]==["--fixture"] and e.stderr:
            # Synthetic diagnostics only. Redact even this temporary account password.
            print(re.sub(r"[a-f0-9]{32,}", "[redacted]", e.stderr.decode(errors="replace")[-1400:]))
        print("LAB_STOP",stage,str(e) if isinstance(e,ValueError) else type(e).__name__,file=sys.stderr)
        sys.exit(1)
