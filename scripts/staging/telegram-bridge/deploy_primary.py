"""Owner-authorized runtime task for retained real-data staging 2.7.
Never exposes the application or its database to the network. Test provider
credentials remain in RAM outside the app. No production service is touched.
"""
import argparse
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import shutil
import signal
import stat
import subprocess as sp
import sys
import tarfile
import time
from telegram_guard import Guard, Identity, positive, require
from telegram_broker import Broker, Provider, ProviderFailure, PROVIDER_FAILURES
from telegram_bridge import load_private

DB='yasb27-test-db'; APP='yasb27-test-app'; OLD='yasb135-db'
RUNTIME=Path('/run/yasb27-test-telegram')
PIN='SHA256:S2XHMFY3WcUgYcC80KA/Da4uCxwqf2uIfFcMC2cEvRg'
SOURCE_LABEL='offline-135'; TARGET_LABEL='offline-27-test'
REBECCA='yasb27-test-rebecca'
UNITS=('yasb27-test-front.service','yasb27-test-broker.service')
LIMIT=128*1024*1024
CREDENTIAL_COLUMN=re.compile(r'(?:password|passwd|secret|api_?key|api_?token|bot_?token|private_?key|merchant_?id|proxy_.*url|access_?token|refresh_?token)',re.I)
PAY_NAME=re.compile(r'(?:key|token|merchant|password|secret|credential|cardnumber|apikey)',re.I)


def marker(value): print('YASB_STATUS '+value,flush=True)


@contextmanager
def stage(name):
    # Never emit exceptions, inputs, paths, credentials, or data. Fixed call-site
    # categories only, within the root loader's existing marker allowlist.
    require(re.fullmatch(r'[A-Z_]{1,23}',name) is not None)
    try:
        yield
    except Exception as error:
        if isinstance(error,ProviderFailure) and error.category in PROVIDER_FAILURES:
            marker('MYSQL_CLASS_PROVIDER_'+error.category)
        marker('MYSQL_CLASS_STAGE_'+name+'_FAILED')
        raise


def run(*args, data=None, check=True, limit=90, env=None):
    return sp.run(args,input=data,stdin=sp.DEVNULL if data is None else None,stdout=sp.PIPE,stderr=sp.PIPE,timeout=limit,check=check,env=env)


def docker(*args, **kw): return run('docker',*args,**kw)


def inspect(name, query): return docker('inspect','-f',query,name).stdout.decode().strip()


def sql(name, text, root=False):
    user='root' if root else 'lab'; password='MYSQL_ROOT_PASSWORD' if root else 'MYSQL_PASSWORD'
    command='MYSQL_PWD="$'+password+'" exec mysql --default-character-set=utf8mb4 --binary-mode --local-infile=0 --batch --skip-column-names -u'+user+' yasb'
    return docker('exec','-i',name,'sh','-ec',command,data=text.encode(),limit=150).stdout.strip()


def db_readonly(name):
    grants=sql(name,'SHOW GRANTS FOR CURRENT_USER();').splitlines()
    return len(grants)==2 and any(b'GRANT SELECT ON `yasb`.*' in v for v in grants) and any(b'GRANT USAGE ON *.*' in v for v in grants) and not any(b'WITH GRANT OPTION' in v for v in grants)


def guard_target():
    require(os.geteuid()==0 and not os.getenv('DOCKER_HOST') and not os.getenv('DOCKER_CONTEXT'))
    require(run('ssh-keygen','-lf','/etc/ssh/ssh_host_ed25519_key.pub').stdout.decode().split()[1]==PIN)
    for name in (DB,APP):
        require(inspect(name,'{{ index .Config.Labels "yasb.lab" }}')==TARGET_LABEL and inspect(name,'{{.State.Running}}')=='true')
    require(inspect(DB,'{{ index .Config.Labels "yasb.run" }}')==inspect(APP,'{{ index .Config.Labels "yasb.run" }}'))
    require(inspect(DB,'{{.HostConfig.NetworkMode}}')=='none')
    require(docker('exec',APP,'sh','-ec','ls /sys/class/net').stdout.strip()==b'lo')
    require(inspect(OLD,'{{ index .Config.Labels "yasb.lab" }}')==SOURCE_LABEL and inspect(OLD,'{{.HostConfig.NetworkMode}}')=='none')
    for name in (DB,OLD):
        require(sql(name,'SELECT @@event_scheduler;')==b'DISABLED' and db_readonly(name))
    require(sql(DB,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='yasb' AND TABLE_NAME='invoice' AND COLUMN_NAME='pricing_snapshot';")==b'1')
    pid=positive(inspect(DB,'{{.State.Pid}}'))
    app_pid=positive(inspect(APP,'{{.State.Pid}}'))
    ns=os.stat(f'/proc/{pid}/ns/net'); other=os.stat(f'/proc/{app_pid}/ns/net')
    require((ns.st_dev,ns.st_ino)==(other.st_dev,other.st_ino))
    return pid


def parse_admin(config):
    # Only a single literal, configured original primary admin is an eligible fallback.
    candidates=re.findall(rb"(?m)^\s*\$adminnumber\s*=\s*(?:'([1-9][0-9]{0,15})'|\"([1-9][0-9]{0,15})\"|([1-9][0-9]{0,15}))\s*;\s*(?://[^\r\n]*)?$",config)
    require(len(candidates)==1 and len(re.findall(rb'(?m)^\s*\$adminnumber\s*=',config))==1)
    return positive(next(v.decode() for v in candidates[0] if v))


def archive_admin():
    choices=[p for p in Path('/root').glob('yasb-quarantine.*') if (p/'bot.cms').is_file() and (p/'unlock.key').is_file()]
    require(len(choices)==1)
    q=choices[0]; found=[]
    # Directly stream just the private config field. No PHP execution, SQL file or output.
    with sp.Popen(['openssl','cms','-decrypt','-binary','-inform','DER','-in',str(q/'bot.cms'),'-inkey',str(q/'unlock.key')],stdout=sp.PIPE,stderr=sp.DEVNULL) as reader:
        try:
            with tarfile.open(fileobj=reader.stdout,mode='r|') as outer:
                for member in outer:
                    require(member.name in ('db.sql.gz','code-private.tar.gz') and member.isfile() and 0<member.size<=160*1024*1024)
                    if member.name!='code-private.tar.gz': continue
                    f=outer.extractfile(member); require(f is not None)
                    with tarfile.open(fileobj=f,mode='r|gz') as inner:
                        for entry in inner:
                            p=PurePosixPath(entry.name)
                            if p.name!='config.php' or p.is_absolute() or '..' in p.parts or not entry.isfile(): continue
                            require(0<entry.size<=1024*1024)
                            value=inner.extractfile(entry).read()
                            if re.search(rb'(?m)^\s*\$adminnumber\s*=',value): found.append(parse_admin(value))
                    while f.read(1024*1024): pass
            while reader.stdout.read(1024*1024): pass
            require(reader.wait(timeout=45)==0 and len(found)==1)
        except Exception:
            reader.kill(); reader.wait(); raise
    return found[0]


def select_tester(candidate):
    # Fixed category markers only: never emit the candidate, SQL, row counts,
    # exceptions or any content from the private archive.
    marker('MYSQL_CLASS_TESTER_SECRET_SET' if candidate else 'MYSQL_CLASS_TESTER_ARCHIVE_FALLBACK')
    try:
        uid=positive(candidate) if candidate else archive_admin()
    except Exception:
        marker('MYSQL_CLASS_TESTER_SOURCE_FAILED')
        raise
    # Keep the original administrator access rule unchanged on both databases.
    for name, label in ((OLD,'LEGACY'),(DB,'TARGET')):
        try:
            matches=sql(name,"SELECT COUNT(*) FROM admin WHERE id_admin='"+str(uid)+"' AND rule='administrator';")
        except Exception:
            marker('MYSQL_CLASS_TESTER_'+label+'_QUERY_FAILED')
            raise
        if matches!=b'1':
            marker('MYSQL_CLASS_TESTER_'+label+'_NO_MATCH')
        require(matches==b'1')
        marker('MYSQL_CLASS_TESTER_'+label+'_MATCH')
    return uid


def decode_catalog_name(field):
    # information_schema names are returned as HEX(UTF-8) so delimiters and
    # MySQL's batch escaping cannot corrupt the catalog rows.
    require(re.fullmatch(r'[0-9A-Fa-f]{2,512}',field) is not None and len(field)%2==0)
    value=bytes.fromhex(field).decode('utf-8','strict')
    require(1<=len(value)<=64 and '\x00' not in value)
    return value


def quote_identifier(value):
    # Only use identifiers obtained from the scoped server catalog. Double
    # MySQL backticks, never interpolate a raw identifier or accept controls.
    require(1<=len(value)<=64 and all(ord(ch)>=32 and ord(ch)!=127 for ch in value))
    return '`'+value.replace('`','``')+'`'


def secret_values():
    # Collect credential-shaped DB columns privately, not records or financial fields.
    with stage('CRED_CATALOG'):
        rows=sql(DB,"SELECT HEX(CONVERT(TABLE_NAME USING utf8mb4)),HEX(CONVERT(COLUMN_NAME USING utf8mb4)) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='yasb' AND DATA_TYPE IN ('varchar','char','text','mediumtext','longtext','tinytext') ORDER BY TABLE_NAME,COLUMN_NAME;").decode('ascii').splitlines()
    values=set()
    for row in rows:
        with stage('CRED_COLUMN_NAME'):
            table,column=map(decode_catalog_name,row.split('\t'))
        if not CREDENTIAL_COLUMN.search(column): continue
        with stage('CRED_COLUMN_QUERY'):
            quoted_table=quote_identifier(table); quoted_column=quote_identifier(column)
            entries=sql(DB,f"SELECT DISTINCT HEX(CONVERT({quoted_column} USING utf8mb4)) FROM `yasb`.{quoted_table} WHERE CHAR_LENGTH({quoted_column}) BETWEEN 4 AND 4096 LIMIT 20001;").splitlines()
        with stage('CRED_COLUMN_DECODE'):
            for encoded in entries:
                v=bytes.fromhex(encoded.decode()).decode('utf-8','strict')
                if v: values.add(v)
        with stage('CRED_LIMIT'):
            require(len(values)<=20000)
    with stage('CRED_PAYMENT_QUERY'):
        rows=sql(DB,"SELECT HEX(CONVERT(NamePay USING utf8mb4)),HEX(CONVERT(ValuePay USING utf8mb4)) FROM PaySetting WHERE CHAR_LENGTH(ValuePay) BETWEEN 4 AND 4096 LIMIT 20001;").splitlines()
    with stage('CRED_PAYMENT_DECODE'):
        for row in rows:
            key,val=row.split(b'\t'); k=bytes.fromhex(key.decode()).decode(); v=bytes.fromhex(val.decode()).decode()
            if PAY_NAME.search(k): values.add(v)
    with stage('CRED_FINAL_LIMIT'):
        require(len(values)<=20000 and sum(len(v.encode()) for v in values)<=1024*1024)
    return sorted(values)


def patch_config(original,values):
    result=original.decode()
    # Retained target was installed with exactly these placeholder values.
    for key, old in {'APIKEY':'0:offline','adminnumber':'0','usernamebot':'offline_bot'}.items():
        value=str(values[key]); require(re.fullmatch(r'[A-Za-z0-9_:-]{1,160}',value))
        pattern=r"(?m)^(\$"+key+r"\s*=\s*)'"+re.escape(old)+r"';"
        result,n=re.subn(pattern,lambda m:m[1]+"'"+value+"';",result)
        require(n==1)
    return result.encode()


def private_json(path,value):
    with path.open('x') as out: json.dump(value,out,ensure_ascii=False)
    os.chmod(path,0o600)


def write_app(path,content):
    require(path in ('/app/config.php','/app/.yasb-staging-telegram.php'))
    docker('exec','-i',APP,'sh','-ec','umask 077; cat > "$1.new"; chmod 600 "$1.new"; mv -f "$1.new" "$1"','sh',path,data=content)


def wait_for(test, seconds=30):
    for _ in range(seconds):
        if test(): return
        time.sleep(1)
    raise ValueError('startup check failed')


def service(name,args):
    require(run('systemctl','is-active','--quiet',name,check=False).returncode!=0)
    run('systemd-run','--unit='+name.removesuffix('.service'),'--collect','--property=Restart=no','--property=StandardOutput=null','--property=StandardError=null','--',*args)


def start_rebecca():
    # The previously verified binary is reused in a new empty isolated runtime.
    # Never point the migrated records at a fresh panel without explicit mapping.
    created=False
    try:
        require(docker('container','inspect',REBECCA,check=False).returncode==1)
        available=re.search(r'(?m)^MemAvailable:\s+(\d+) kB',Path('/proc/meminfo').read_text())
        require(available and int(available[1])>=800*1024)
        paths=[p/'rebecca-server' for p in Path('/root').glob('yasb-quarantine.*') if (p/'rebecca-server').is_file() and (p/'bot.cms').is_file()]
        require(len(paths)==1 and 0<paths[0].stat().st_size<=240*1024*1024)
        docker('run','--pull=never','-d','--name',REBECCA,'--network=container:'+DB,'--memory=480m','--pids-limit=170','--log-driver=none','--security-opt=no-new-privileges','--read-only','--cap-drop=ALL','--user=10002:10002','--label','yasb.lab='+TARGET_LABEL,'--tmpfs=/tmp:rw,exec,size=300m,mode=1777','--tmpfs=/var/lib/rebecca:rw,size=80m,mode=1777','-e','HOME=/tmp','-e','UVICORN_HOST=127.0.0.1','-e','UVICORN_PORT=8000','-e','REBECCA_APP_DIR=/tmp','-e','REBECCA_DATA_DIR=/var/lib/rebecca','-e','SQLALCHEMY_DATABASE_URL=sqlite:////var/lib/rebecca/staging.sqlite3','localhost/yasb-legacy-php:8.3','sleep','infinity')
        created=True
        with paths[0].open('rb') as binary:
            sp.run(['docker','exec','-i',REBECCA,'sh','-ec','cat >/tmp/rebecca-server && chmod 700 /tmp/rebecca-server'],stdin=binary,stdout=sp.DEVNULL,stderr=sp.DEVNULL,timeout=90,check=True)
        docker('exec','-d',REBECCA,'sh','-ec','cd /tmp; exec ./rebecca-server >/dev/null 2>&1')
        wait_for(lambda:docker('exec',REBECCA,'curl','-sS','--max-time','3','-o','/dev/null','http://127.0.0.1:8000/',check=False).returncode==0,35)
        require(docker('exec',REBECCA,'sh','-ec','ls /sys/class/net').stdout.strip()==b'lo')
        marker('MYSQL_CLASS_CONNECT_REBECCA_HTTP_OK')
        return True
    except Exception:
        if created: docker('rm','-f','-v',REBECCA,check=False)
        marker('MYSQL_CLASS_CONNECT_REBECCA_DEFERRED')
        return False


def main(config_path):
    os.umask(0o077)
    require(not RUNTIME.exists() and not RUNTIME.is_symlink())
    require(run('stat','-f','-c','%T','/run').stdout.strip()==b'tmpfs')
    pid=guard_target(); marker('MYSQL_CLASS_CONNECT_TARGET_VERIFIED')
    try:
        cfg=load_private(config_path); require(set(cfg)=={'tokens','tester_id'})
    except Exception:
        marker('MYSQL_CLASS_TESTER_CONFIG_FAILED')
        raise
    tester=select_tester(cfg['tester_id']); marker('MYSQL_CLASS_CONNECT_TESTER_VERIFIED')
    identities=[]; usernames={}; provider=Provider()
    for role in ('primary','seller'):
        token=cfg['tokens'][role]; prefix=token.split(':',1)[0]
        identity=Identity(role,token,prefix+':'+secrets.token_urlsafe(36)); identities.append(identity)
        with stage(role.upper()+'_GETME'):
            reply=provider.call(identity,'getMe',{})
        with stage(role.upper()+'_IDENTITY'):
            identity.verify(reply); usernames[role]=reply['result']['username']
    marker('MYSQL_CLASS_CONNECT_IDENTITIES_OK')
    with stage('CREDENTIAL_SCAN'):
        values=secret_values()
    with stage('BROKER_GUARD'):
        gate=Guard(identities,[tester],(),values)
    with stage('BOT_RECHECK'):
        check=Broker(gate,provider,lambda *_:False); check.verify(stage)
    marker('MYSQL_CLASS_CONNECT_CREDENTIALS_OK')
    marker('MYSQL_CLASS_CONNECT_BOTS_VERIFIED')
    with stage('RUNTIME_PRECHECK'):
        require(all(run('systemctl','is-active','--quiet',unit,check=False).returncode!=0 for unit in UNITS))
        require(docker('exec',APP,'sh','-ec','test ! -e /tmp/yasb27-telegram.pid && test ! -e /app/.yasb-staging-telegram.php',check=False).returncode==0)
        require(docker('exec',APP,'sh','-ec','! curl -sS --max-time 1 -o /dev/null http://127.0.0.1:8081/ && ! curl -sS --max-time 1 -o /dev/null http://127.0.0.1:8765/',check=False).returncode==0)
    with stage('CONFIG_PATCH'):
        original=docker('exec',APP,'cat','/app/config.php').stdout
        aliases={i.role:i.alias for i in identities}
        patched=patch_config(original,{'APIKEY':aliases['primary'],'adminnumber':tester,'usernamebot':usernames['primary']})
    with stage('RUNTIME_DIR'):
        RUNTIME.mkdir(mode=0o700)
    modified=False; dml=False; php=False; rebecca=False; started=[]; result=False
    try:
        with stage('RUNTIME_FILES'):
            for name in ('telegram_guard.py','telegram_broker.py','telegram_bridge.py'):
                target=RUNTIME/name; shutil.copyfile(Path(__file__).with_name(name),target); os.chmod(target,0o600)
            sockets=RUNTIME/'sockets'; sockets.mkdir(mode=0o700)
            private_json(RUNTIME/'front.json',{'socket_directory':str(sockets),'aliases':aliases})
            private_json(RUNTIME/'broker.json',{'socket_directory':str(sockets),'aliases':aliases,'tokens':cfg['tokens'],'tester_ids':[tester],'staging_origins':[],'blocked_values':gate.blocked_values,'active_roles':['primary']})
        with stage('WRITE_APP'):
            write_app('/app/config.php',patched); modified=True
            write_app('/app/.yasb-staging-telegram.php',Path(__file__).with_name('telegram_transport.php').read_bytes())
        # Grant only necessary application DML, exclusively on the already migrated test clone.
        with stage('DML_GRANT'):
            sql(DB,"GRANT INSERT, UPDATE, DELETE ON yasb.* TO 'lab'@'%';",True); dml=True
        with stage('PHP_LINT'):
            docker('exec',APP,'php','-l','/app/config.php'); docker('exec',APP,'php','-l','/app/.yasb-staging-telegram.php')
        # No cron, schema installer, external provider or public ingress is started.
        with stage('PHP_START'):
            docker('exec','-d',APP,'sh','-ec','echo $$ >/tmp/yasb27-telegram.pid; exec php -d display_errors=0 -d auto_prepend_file=/app/.yasb-staging-telegram.php -S 127.0.0.1:8081 -t /app >/dev/null 2>&1'); php=True
        with stage('PANEL_HTTP'):
            wait_for(lambda: docker('exec',APP,'sh','-ec','curl -fsS --max-time 4 http://127.0.0.1:8081/panel/login.php | grep -q loginUsername',check=False).returncode==0,20)
        rebecca=start_rebecca()
        base=['/usr/bin/python3','-E','-s','-B',str(RUNTIME/'telegram_bridge.py')]
        with stage('FRONT_START'):
            service(UNITS[0],['/usr/bin/nsenter','-t',str(pid),'-n','--',*base,'front',str(RUNTIME/'front.json')]); started.append(UNITS[0])
            wait_for(lambda:(sockets/'front.sock').is_socket())
        with stage('BROKER_START'):
            service(UNITS[1],[*base,'broker',str(RUNTIME/'broker.json')]); started.append(UNITS[1])
            wait_for(lambda:(sockets/'broker.sock').is_socket() and all(run('systemctl','is-active','--quiet',unit,check=False).returncode==0 for unit in UNITS))
        with stage('BASELINE_GUARD'):
            require(docker('exec',APP,'sh','-ec','ls /sys/class/net').stdout.strip()==b'lo' and db_readonly(OLD))
        # Actual getMe over the local alias boundary. No raw provider response leaves host.
        with stage('ALIAS_PROBE'):
            response=docker('exec',APP,'curl','-fsS','--max-time','15','-X','POST','-H','Content-Type: application/json','-d','{}','http://127.0.0.1:8765/bot'+aliases['primary']+'/getMe').stdout
            require(json.loads(response).get('ok') is True)
        marker('MYSQL_CLASS_CONNECT_PRIMARY_BROKER_READY'); marker('MYSQL_CLASS_BASELINE_UNCHANGED'); result=True
    finally:
        if not result:
            if rebecca: docker('rm','-f','-v',REBECCA,check=False)
            for unit in reversed(started): run('systemctl','stop',unit,check=False)
            if php:
                docker('exec',APP,'sh','-ec','p=$(cat /tmp/yasb27-telegram.pid 2>/dev/null || true); case "$p" in *[!0-9]*|"") ;; *) kill "$p" 2>/dev/null || true ;; esac; rm -f /tmp/yasb27-telegram.pid',check=False)
            if dml: sql(DB,"REVOKE INSERT, UPDATE, DELETE ON yasb.* FROM 'lab'@'%';",True)
            if modified: write_app('/app/config.php',original); docker('exec',APP,'rm','-f','/app/.yasb-staging-telegram.php',check=False)
            shutil.rmtree(RUNTIME,ignore_errors=True)

def interrupted(signum,frame):
    raise InterruptedError('staging task interrupted')

if __name__=='__main__':
    signal.signal(signal.SIGTERM,interrupted); signal.signal(signal.SIGINT,interrupted)
    try:
        main(sys.argv[1]); marker('TASK_OK')
    except Exception:
        marker('TASK_FAILED'); raise SystemExit(1) from None
