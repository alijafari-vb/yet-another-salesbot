#!/bin/bash
set -euo pipefail
umask 077
work=$(mktemp -d /dev/shm/yasb-upgrade.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
cat > "$work/migrate.py" <<'YASB_MIGRATION'
"""Retain verified private 1.3.5 -> 2.7 staging session. Never export SQL, rows or digests."""
import gzip
import hashlib
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import signal
import shutil
import subprocess as sp
import sys
import tarfile
import tempfile
import time

SOURCE = 'yasb135-db'
SOURCE_APP = 'yasb135-app'
SOURCE_REBECCA = 'yasb135-rebecca'
REF = 'fdf4eb3785790c59f45ed2717248847bc8994185'
PACKAGE = '2fa9ab7d0564b19b958e7b3a4d797d25d047c97f1511354d609695b1f61f1896'
PREFIX = 'yasb-2.7-rc1'
MYSQL = 'docker.io/library/mysql:8.0.46'
PHP = 'localhost/yasb-legacy-php:8.3'
M = 1024 * 1024
SCOPED = ('user', 'invoice', 'Payment_report', 'wallet_ledger', 'sale_ledger', 'payment_fulfillment', 'marzban_panel', 'product', 'manualsell')
REQUIRED = {'user': {'id', 'Balance'}, 'invoice': {'id_invoice', 'id_user', 'username', 'Service_location', 'price_product', 'Volume', 'Service_time', 'Status'}, 'Payment_report': {'id', 'id_order', 'id_user', 'price', 'payment_Status'}}
TOKEN = re.compile(r'^[A-Za-z0-9_]+$')
created = []
stage = 'PREFLIGHT'


def require(ok):
    if not ok:
        raise ValueError('invariant failed')


def status(name):
    # Fixed enums only. Do not include exceptions, paths, data or credentials.
    print('YASB_STATUS ' + name, flush=True)


def run(*args, data=None, limit=120, env=None, cwd=None, check=True, stdout=sp.PIPE):
    return sp.run(args, input=data, stdin=sp.DEVNULL if data is None else None, stdout=stdout,
                  stderr=sp.PIPE, check=check, timeout=limit, env=env, cwd=cwd)


def docker(*args, **kw):
    return run('docker', *args, **kw)


def inspect(name, fmt):
    return docker('inspect', '-f', fmt, name).stdout.decode().strip()


def dbcmd(name, admin=False):
    var = 'MYSQL_ROOT_PASSWORD' if admin else 'MYSQL_PASSWORD'
    user = 'root' if admin else 'lab'
    return ['docker','exec','-i',name,'sh','-ec',
            'MYSQL_PWD="$'+var+'" exec mysql --binary-mode --local-infile=0 --batch --skip-column-names -u'+user+' yasb']


def sql(name, statement, admin=False):
    return run(*dbcmd(name, admin), data=statement.encode(), limit=180).stdout.strip()


def wait_for(test, seconds=100):
    for _ in range(seconds):
        if test():
            return
        time.sleep(1)
    raise ValueError('timeout')


def source_guard():
    for name in (SOURCE, SOURCE_APP, SOURCE_REBECCA):
        require(inspect(name, '{{ index .Config.Labels "yasb.lab" }}') == 'offline-135')
        require(inspect(name, '{{.State.Running}}') == 'true')
    require(inspect(SOURCE, '{{.HostConfig.NetworkMode}}') == 'none')
    require(inspect(SOURCE_REBECCA, '{{.HostConfig.NetworkMode}}') == 'none')
    require(docker('exec', SOURCE_APP,'sh','-ec','ls /sys/class/net').stdout.strip() == b'lo')
    require(sql(SOURCE, 'SELECT @@event_scheduler;') == b'DISABLED')
    require(sql(SOURCE, 'SELECT VERSION();').startswith(b'8.0.46'))
    require(sql(SOURCE, 'SELECT CURRENT_USER();') == b'lab@%')
    grants = sql(SOURCE, 'SHOW GRANTS FOR CURRENT_USER();').splitlines()
    require(len(grants) == 2 and any(b'GRANT SELECT ON `yasb`.*' in x for x in grants)
            and any(b'GRANT USAGE ON *.*' in x for x in grants) and not any(b'WITH GRANT OPTION' in x for x in grants))


def columns(name, tables):
    result = {}
    for table in tables:
        require(TOKEN.fullmatch(table))
        values = sql(name, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='yasb' AND BINARY TABLE_NAME='"+table+"' ORDER BY ORDINAL_POSITION;").decode().splitlines()
        require(all(TOKEN.fullmatch(v) for v in values))
        if values:
            result[table] = values
    return result


def hash_query(name, query):
    # Keep outputs in a private pipe; only digest comparisons occur locally.
    with sp.Popen(dbcmd(name), stdin=sp.PIPE, stdout=sp.PIPE, stderr=sp.DEVNULL) as reader:
        reader.stdin.write(query.encode())
        reader.stdin.close()
        h = hashlib.sha256()
        while data := reader.stdout.read(M):
            h.update(data)
        reader.stdout.close()
        require(reader.wait(timeout=180) == 0)
        return h.digest()


def primary_keys(name, tables):
    result = {}
    for table in tables:
        require(TOKEN.fullmatch(table))
        keys = sql(name, "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA='yasb' AND BINARY TABLE_NAME='"+table+"' AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION;").decode().splitlines()
        require(all(TOKEN.fullmatch(key) for key in keys))
        result[table] = keys
    return result


def projections(name, source_catalog, ordering):
    values = {}
    current = columns(name, source_catalog)
    for table, fields in source_catalog.items():
        require(set(fields) <= set(current.get(table, ())))
        # Prefer the source primary key; tables without one use every legacy column.
        cols = ','.join('`'+f+'`' for f in fields)
        order = ','.join('CAST(`'+f+'` AS BINARY)' for f in (ordering[table] or fields))
        values[table] = hash_query(name, 'SELECT '+cols+' FROM `'+table+'` ORDER BY '+order+';')
    return values


def schema_digest(name):
    return hash_query(name, "SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='yasb' ORDER BY TABLE_NAME,ORDINAL_POSITION;")


def public_package(work):
    env = dict(os.environ, GIT_TERMINAL_PROMPT='0', GIT_CONFIG_GLOBAL='/dev/null', GIT_CONFIG_SYSTEM='/dev/null', HOME=str(work))
    repo = work/'repo'
    repo.mkdir()
    run('git','init','-q',str(repo),env=env)
    run('git','-C',str(repo),'-c','credential.helper=','-c','core.hooksPath=/dev/null','fetch','--no-tags','--depth=1','https://github.com/alijafari-vb/yet-another-salesbot.git',REF,limit=120,env=env)
    require(run('git','-C',str(repo),'rev-parse','FETCH_HEAD',env=env).stdout.strip() == REF.encode())
    raw, pack = work/'candidate.tar', work/'candidate.tar.gz'
    run('git','-C',str(repo),'archive','--format=tar','--prefix='+PREFIX+'/','-o',str(raw),REF,env=env)
    with pack.open('xb') as f:
        run('gzip','-n','-9','-c',str(raw),stdout=f,limit=90)
    with pack.open('rb') as f:
        require(hashlib.file_digest(f,'sha256').hexdigest() == PACKAGE)
    raw.unlink()
    shutil.rmtree(repo)
    return pack


def pack_app(path, target, password):
    seen = set()
    total = 0
    with tarfile.open(path,'r:gz') as package, tarfile.open(target,'w') as out:
        require(package.pax_headers.get('comment') == REF)
        for entry in package:
            p = PurePosixPath(entry.name)
            require(not p.is_absolute() and p.parts and p.parts[0] == PREFIX and '..' not in p.parts)
            require(entry.isdir() or (entry.isfile() and not entry.issparse()))
            if entry.isdir():
                continue
            name = str(p.relative_to(PREFIX))
            require(name not in seen and '.env' not in p.parts and '.git' not in p.parts)
            seen.add(name)
            total += entry.size
            require(total < 240*M and len(seen) < 40000)
            f = package.extractfile(entry)
            if name == 'config.php':
                import io
                config = f.read().decode()
                for key, value in {'dbname':'yasb','usernamedb':'lab','passworddb':password,'dbhost':'127.0.0.1','domainhosts':'localhost','APIKEY':'0:offline','usernamebot':'offline_bot','adminnumber':'0'}.items():
                    config, n = re.subn(r'(?m)^\$'+key+r"\s*=\s*'';", '$'+key+" = '"+value+"';",config)
                    require(n == 1)
                content = config.encode()
                f = io.BytesIO(content)
                size = len(content)
            else:
                size = entry.size
            info = tarfile.TarInfo(name)
            info.size = size
            info.mode = 0o600
            out.addfile(info, f)
        require({'config.php','table.php','panel/login.php','vendor/autoload.php','version'} <= seen)


def create(name, nonce, *args):
    require(docker('container','inspect',name,check=False).returncode == 1)
    cid = docker('run','--pull=never','-d','--name',name,'--log-driver=none','--pids-limit=170',
                 '--security-opt=no-new-privileges','--label','yasb.lab=offline-27-test','--label','yasb.run='+nonce,*args).stdout.decode().strip()
    require(re.fullmatch(r'[a-f0-9]{64}',cid))
    created.append(cid)
    return cid


def copy_db(target):
    # Read-only native MySQL dump from the already-restored baseline; no files outside either isolated lab.
    cmd = ['docker','exec',SOURCE,'sh','-ec','MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump -uroot --single-transaction --skip-lock-tables --no-tablespaces --set-gtid-purged=OFF --column-statistics=0 --routines --events --triggers --hex-blob yasb']
    with sp.Popen(cmd,stdout=sp.PIPE,stderr=sp.DEVNULL) as src:
        result = sp.run(dbcmd(target),stdin=src.stdout,stdout=sp.DEVNULL,stderr=sp.DEVNULL,timeout=420)
        src.stdout.close()
        require(src.wait(timeout=60)==0 and result.returncode==0)


def main():
    global stage
    require(os.geteuid()==0 and not os.getenv('DOCKER_HOST') and not os.getenv('DOCKER_CONTEXT'))
    require(shutil.which('git') and shutil.which('docker'))
    require(run('stat','-f','-c','%T','/dev/shm').stdout.strip()==b'tmpfs')
    require(shutil.disk_usage('/dev/shm').free > 512*M)
    mem = re.search(r'(?m)^MemAvailable:\s+(\d+) kB', Path('/proc/meminfo').read_text())
    require(mem is not None and int(mem.group(1))*1024 > 2400*M)
    source_guard()
    nonce = secrets.token_hex(4)
    db, app = 'yasb27-test-db', 'yasb27-test-app'
    for name in (db, app):
        require(docker('container','inspect',name,check=False).returncode == 1)
    root_pwd, lab_pwd = secrets.token_hex(24), secrets.token_hex(24)
    with tempfile.TemporaryDirectory(dir='/dev/shm') as tmp:
        work=Path(tmp)
        stage='PACKAGE'
        pack=public_package(work)
        pack_app(pack,work/'app.tar',lab_pwd)
        status('MYSQL_CLASS_MIGRATION_PACKAGE_VERIFIED')
        stage='BASELINE_PROJECTIONS'
        source_catalog=columns(SOURCE,SCOPED)
        require(all(required <= set(source_catalog.get(table,())) for table,required in REQUIRED.items()))
        ordering=primary_keys(SOURCE,source_catalog)
        before=projections(SOURCE,source_catalog,ordering)
        stage='CLONE_DATABASE'
        create(db,nonce,'--network=none','--memory=1536m','--tmpfs=/var/lib/mysql:rw,size=1050m',
               '-e','MYSQL_ROOT_PASSWORD='+root_pwd,'-e','MYSQL_DATABASE=yasb','-e','MYSQL_USER=lab','-e','MYSQL_PASSWORD='+lab_pwd,'-e','MYSQL_INITDB_SKIP_TZINFO=1',MYSQL,
               '--event-scheduler=DISABLED','--local-infile=0','--skip-log-bin','--mysqlx=OFF','--innodb-buffer-pool-size=96M','--max-connections=24','--bind-address=127.0.0.1','--collation-server=utf8mb4_unicode_ci')
        wait_for(lambda: docker('exec',db,'sh','-ec','MYSQL_PWD="$MYSQL_PASSWORD" mysql -h127.0.0.1 -ulab yasb -e "SELECT 1"',check=False,limit=10).returncode==0,75)
        require(inspect(db,'{{.HostConfig.NetworkMode}}')=='none' and sql(db,'SELECT @@event_scheduler;')==b'DISABLED' and sql(db,'SELECT VERSION();').startswith(b'8.0.46'))
        copy_db(db)
        require(projections(db,source_catalog,ordering)==before)
        status('MYSQL_CLASS_MIGRATION_CLONE_MATCH')
        stage='CANDIDATE_BOOTSTRAP'
        create(app,nonce,'--network=container:'+db,'--memory=650m','--read-only','--cap-drop=ALL','--user=10001:10001','--tmpfs=/app:rw,size=300m,mode=1777','--tmpfs=/tmp:rw,size=64m,mode=1777',PHP,'sleep','infinity')
        require(docker('exec',app,'sh','-ec','ls /sys/class/net').stdout.strip()==b'lo')
        with (work/'app.tar').open('rb') as src:
            sp.run(['docker','exec','-i',app,'tar','--no-same-owner','-xf','-','-C','/app'],stdin=src,stdout=sp.DEVNULL,stderr=sp.DEVNULL,check=True,timeout=120)
        stage='CANDIDATE_INSTALLER'
        docker('exec',app,'php','/app/table.php',limit=320)
        require(projections(db,source_catalog,ordering)==before)
        require(sql(db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='yasb' AND TABLE_NAME='invoice' AND COLUMN_NAME='pricing_snapshot';")==b'1')
        after=schema_digest(db)
        status('MYSQL_CLASS_DIRECT_UPGRADE_OK')
        stage='INSTALLER_REPLAY'
        docker('exec',app,'php','/app/table.php',limit=320)
        require(projections(db,source_catalog,ordering)==before and schema_digest(db)==after)
        status('MYSQL_CLASS_MIGRATION_REPLAY_OK')
        stage='CANDIDATE_LOGIN'
        sql(db,"REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'lab'@'%'; GRANT SELECT ON yasb.* TO 'lab'@'%';",True)
        docker('exec','-d',app,'php','-d','display_errors=0','-S','127.0.0.1:8080','-t','/app')
        wait_for(lambda: docker('exec',app,'sh','-ec','curl -fsS --max-time 5 http://127.0.0.1:8080/panel/login.php | grep -q loginUsername',check=False,limit=10).returncode==0,15)
        status('MYSQL_CLASS_TARGET_LOGIN_OK')
        stage='BASELINE_PRESERVATION'
        source_guard()
        require(projections(SOURCE,source_catalog,ordering)==before)
        status('MYSQL_CLASS_BASELINE_UNCHANGED')
        status('MYSQL_CLASS_TARGET_RETAINED')


def interrupted(signum, frame):
    raise InterruptedError('operator interrupted')


if __name__=='__main__':
    signal.signal(signal.SIGTERM, interrupted)
    signal.signal(signal.SIGINT, interrupted)
    os.umask(0o077)
    rc=0
    try:
        main()
    except Exception:
        status('LAB_STOP_MIGRATION_'+stage)
        rc=1
    finally:
        if rc:
            for cid in reversed(created):
                docker('rm','-f','-v',cid,check=False)
    status('TASK_FAILED' if rc else 'TASK_OK')
    sys.exit(rc)
YASB_MIGRATION
python3 -I "$work/migrate.py"
