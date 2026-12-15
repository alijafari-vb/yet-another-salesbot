#!/usr/bin/env python3
"""V1 host-side release coordinator for the reviewed legacy claims candidate.

Only explicit --install plus interactive operator approval permits cutover.
No provider mutation or automatic live database restore. Keep individual
retirement evidence private on the target. Native host compatibility and
customer-facing smoke are required; a fixture pass alone is not admission.
"""
import os, re, json, hashlib, subprocess as sp, tempfile, shutil, runpy, datetime
from pathlib import Path
# The candidate and every host path/count are explicitly selected by the operator.
REV=None; APP=None; B=None; OPTIONS=None; LOCK=None
READY=HISTORICAL=DRAFTS=RETIRED=0; REASONS={}

def configure():
    import argparse
    global REV,APP,B,OPTIONS,READY,HISTORICAL,DRAFTS,RETIRED,REASONS
    p=argparse.ArgumentParser(description='Fail-closed V1 host rollout with independently reviewed retirement records')
    p.add_argument('--candidate',required=True);p.add_argument('--app',type=Path,required=True);p.add_argument('--backup',type=Path,required=True)
    p.add_argument('--prepare-helper',type=Path,required=True);p.add_argument('--prepare-sha256',required=True)
    p.add_argument('--snapshot-helper',type=Path,required=True);p.add_argument('--snapshot-sha256',required=True)
    for key in ('ready','historical','drafts','retired-missing','retired-absent','vendor-removals'):p.add_argument('--'+key,type=int,required=True)
    p.add_argument('--reviewed-record',type=Path,help='Reuse exact unchanged private receipts from an earlier pre-cutover attempt')
    p.add_argument('--install',action='store_true',help='Allow interactive cutover after all read-only gates')
    OPTIONS=p.parse_args();REV=OPTIONS.candidate;APP=OPTIONS.app;B=OPTIONS.backup
    ck(re.fullmatch('[a-f0-9]{40}',REV) and APP.is_absolute() and B.is_absolute(),'ARGUMENTS')
    ck(all(re.fullmatch('[a-f0-9]{64}',v) for v in (OPTIONS.prepare_sha256,OPTIONS.snapshot_sha256)),'HELPER_DIGESTS')
    READY,HISTORICAL,DRAFTS=OPTIONS.ready,OPTIONS.historical,OPTIONS.drafts
    REASONS={k:v for k,v in [('historical_credential_missing',OPTIONS.retired_missing),('provider_account_not_found',OPTIONS.retired_absent)] if v}
    RETIRED=sum(REASONS.values())
    ck(min(READY,HISTORICAL,DRAFTS,OPTIONS.retired_missing,OPTIONS.retired_absent,OPTIONS.vendor_removals)>=0 and 1<=RETIRED<=32,'COUNTS')

def ck(ok,name):
    if not ok: raise RuntimeError(name)
def sha(p): return hashlib.sha256(p.read_bytes()).hexdigest()
def ask(message):
    print(message,flush=True)
    with open('/dev/tty') as f: return f.readline().strip()

def validate_review_rows(rows,summary):
    ck(summary.get('migratable')==READY and summary.get('already_confirmed')==0 and summary.get('historical')==HISTORICAL and summary.get('unfunded_drafts')==DRAFTS,'INVENTORY_DRIFT')
    ck(summary.get('blocked_reasons')==REASONS,'BLOCKERS_CHANGED')
    ck(len(rows)==RETIRED and len({r['invoice_id'] for r in rows})==RETIRED and len({r['schema'] for r in rows})==1,'REVIEW_RECORDS')
    from collections import Counter
    ck(dict(Counter(r['reason'] for r in rows))==REASONS,'REVIEW_REASON_COUNTS')
    for r in rows:
        ck(r['trial']['state']=='delivered' and r['price_state']=='zero' and r['financial'] in [['local_evidence_unclassified'],['invoice_service_payload']],'REVIEW_EVIDENCE')
        ck(r['reason'] in ('historical_credential_missing','provider_account_not_found'),'REVIEW_REASON')
def records_to_manifest(rows,summary,reviewed,revision):
    ck(reviewed,'REVIEW_NOT_CONFIRMED')
    validate_review_rows(rows,summary)
    receipts=[]; holds=[]
    for r in rows:
        receipt={'format':'yasb-private-retirement-review-v1','revision':revision,'observation':r,'reviewer_confirmation':'Operator reviewed exact case and confirmed retirement, no continuing service or financial obligation','reviewed_at':datetime.datetime.now(datetime.timezone.utc).isoformat()}
        content=json.dumps(receipt,sort_keys=True,ensure_ascii=False).encode()+b'\n'
        holds.append({**{k:r[k] for k in ('invoice_id','customer_id','panel_id','username','reason')},'continuity':'retired_trial','receipt_sha256':hashlib.sha256(content).hexdigest()})
        receipts.append(content)
    return {'format':'yasb-rebecca-continuity-v1','schema':rows[0]['schema'],'invoices':holds},receipts

def reuse_reviewed_manifest(record,rows,summary,revision):
    validate_review_rows(rows,summary)
    ck(record.is_absolute() and record.resolve()==record and record.parent==B
       and record.name.startswith('v1-final-') and record.is_dir()
       and record.stat().st_uid==0 and record.stat().st_mode&0o077==0,'REVIEW_RECORD_PATH')
    ck(not any((record/n).exists() for n in ('FILES_SWITCHED','APPLY_STARTED','COVERED','INSTALLED','previous-path')),'REVIEW_RECORD_CUTOVER')
    def private_bytes(name):
        p=record/name
        ck(p.is_file() and not p.is_symlink() and p.stat().st_uid==0
           and p.stat().st_mode&0o077==0,'REVIEW_RECORD_PERMISSIONS')
        return p.read_bytes()
    check_plan(json.loads(private_bytes('plan.json')),'ready')
    manifest=json.loads(private_bytes('holds.json'))
    ck(set(manifest)=={'format','schema','invoices'} and manifest['format']=='yasb-rebecca-continuity-v1'
       and manifest['schema']==rows[0]['schema'] and len(manifest['invoices'])==RETIRED,'REVIEW_MANIFEST')
    by_id={r['invoice_id']:r for r in rows};seen=set();receipts=[]
    for i,hold in enumerate(manifest['invoices'],1):
        key=hold.get('invoice_id')
        ck(key in by_id and key not in seen,'REVIEW_IDENTITY_CHANGED')
        seen.add(key);row=by_id[key]
        raw=private_bytes(f'retirement-{i}.json');receipt=json.loads(raw)
        expected={**{k:row[k] for k in ('invoice_id','customer_id','panel_id','username','reason')},
                  'continuity':'retired_trial','receipt_sha256':hashlib.sha256(raw).hexdigest()}
        ck(hold==expected and receipt.get('format')=='yasb-private-retirement-review-v1'
           and receipt.get('revision')==revision and receipt.get('observation')==row
           and receipt.get('reviewer_confirmation')=='Operator reviewed exact case and confirmed retirement, no continuing service or financial obligation'
           and isinstance(receipt.get('reviewed_at'),str) and bool(receipt['reviewed_at']),'REVIEW_EVIDENCE_CHANGED')
        receipts.append(raw)
    return manifest,receipts

def writer_process_present(app,uid,proc_root=Path('/proc')):
    # The release coordinator itself has --app in its command line.
    # Exclude only its exact PID, not other root processes or app workers.
    coordinator=str(os.getpid())
    for p in proc_root.iterdir():
        if not p.name.isdigit() or p.name==coordinator:continue
        try:
            if p.stat().st_uid==uid or str(app).encode() in (p/'cmdline').read_bytes() or os.readlink(p/'cwd').startswith(str(app)+'/') or os.readlink(p/'cwd')==str(app):return True
        except OSError:pass
    return False

def patch_audit(s):
    a="                $evidence = $claims->legacyAuditOwnership($kind, $row, $reason, $reviewDeadline);"
    ck(s.count(a)==1,'AUDIT_ANCHOR')
    return s.replace(a,a.replace('$reviewDeadline);','$reviewDeadline, true);')+'''\n                if ($kind === Claims::INVOICE && in_array($reason, ['historical_credential_missing','provider_account_not_found'], true)) {
                    $q = $pdo->prepare("SELECT id,code_panel FROM marzban_panel WHERE BINARY name_panel=? AND type='rebecca' LIMIT 2");
                    $q->execute([$row['Service_location']]); $panels=$q->fetchAll(PDO::FETCH_ASSOC);
                    $q=$pdo->prepare("SELECT id,user_id,code_panel,username,state,source,created_at,updated_at FROM test_account_reservation WHERE BINARY id_invoice=? LIMIT 2");
                    $q->execute([$row['id_invoice']]); $trials=$q->fetchAll(PDO::FETCH_ASSOC);
                    $q=$pdo->prepare("SELECT price_product FROM invoice WHERE BINARY id_invoice=? AND BINARY id_user=? AND BINARY Service_location=? AND BINARY username=? LIMIT 2");
                    $q->execute([$row['id_invoice'],$row['id_user'],$row['Service_location'],$row['username']]); $prices=$q->fetchAll(PDO::FETCH_COLUMN);
                    $financial=legacyClaimOrderEvidence($pdo,$row);
                    $lifecycle=$reason==='provider_account_not_found'
                        ? $evidence===['local_provider_id_present','by_id_absent','by_alias_absent']
                        : in_array($evidence,[['local_provider_id_unavailable','historical_link_absent','by_alias_absent'],['local_provider_id_unavailable','historical_link_absent','by_alias_identity_visible','provider_status_disabled']],true);
                    $valid = count($panels)===1 && count($trials)===1 && (string)$trials[0]['user_id']===(string)$row['id_user']
                        && $trials[0]['code_panel']===$panels[0]['code_panel'] && $trials[0]['username']===$row['username']
                        && $trials[0]['state']==='delivered' && in_array($row['Status'],['disabled','send_on_hold','on_hold'],true)
                        && count($prices)===1 && preg_match('/\\A0+(?:\\.0+)?\\z/',trim((string)$prices[0]))===1
                        && array_diff($financial,['local_evidence_unclassified','invoice_service_payload'])===[] && $lifecycle;
                    if ($valid) {
                        $record=['schema'=>$schema,'invoice_id'=>$row['id_invoice'],'customer_id'=>(string)$row['id_user'],'panel_id'=>(string)$panels[0]['id'],'username'=>$row['username'],'reason'=>$reason,'status'=>$row['Status'],'trial'=>$trials[0],'price_state'=>'zero','financial'=>$financial,'provider'=>$evidence];
                        if (file_put_contents(getenv('V1_PRIVATE_EVIDENCE'),json_encode($record,JSON_THROW_ON_ERROR).PHP_EOL,FILE_APPEND|LOCK_EX)===false) throw new RuntimeException('receipt_write_failed');
                    }
                    $evidence[]=$valid?'retirement_review_ready':'retirement_review_failed';
                }
''')

def check_plan(report,phase):
    exp={'confirmed':0,'ready':READY,'historical':HISTORICAL,'unfunded_drafts':DRAFTS,'blocked':0,'held':RETIRED}
    if phase=='covered':exp.update(confirmed=READY,ready=0)
    ck(report.get('status')=='staged_'+phase and report.get('outcomes')==exp and report.get('held_dispositions')=={'retired_trial':RETIRED},'PLAN_'+phase.upper())

def validate_origin(value):
    m=re.fullmatch(r'https://([A-Za-z0-9.-]+)(?::([1-9][0-9]{0,4}))?((?:/[A-Za-z0-9._-]+)*)/?',value)
    ck(m is not None and (not m[2] or int(m[2])<=65535) and not set(m[3].split('/'))&{'.','..'},'ORIGIN_INVALID')
    return value.rstrip('/')

def config_with_origin(source,origin):
    env='FAOXIMA_REBECCA_LOCAL_HTTPS_ORIGIN'
    line="putenv('"+env+'='+origin+"');"
    if env in source:
        ck(source.count(env)==1 and line in source,'CONFIG_ORIGIN_CONFLICT')
        return source
    pat=r'(?m)^\s*\$dbhost[ \t]*=[ \t]*([\'"])(?:localhost|127\.0\.0\.1|)\1[ \t]*;'
    out,n=re.subn(pat,lambda m:m.group(0)+'\n'+line,source)
    ck(n==1,'CONFIG_FORMAT')
    return out

def main():
    global LOCK
    import fcntl
    os.umask(0o077)
    ck(os.geteuid()==0,'ROOT_REQUIRED')
    ck(APP.is_dir() and not APP.is_symlink() and B.is_dir() and B.resolve()==B and APP.resolve()==APP,'INSTALLATION_PATH')
    LOCK=(B/'v1-final.lock').open('a');fcntl.flock(LOCK,fcntl.LOCK_EX|fcntl.LOCK_NB)
    import getpass
    origin=validate_origin(getpass.getpass('Rebecca HTTPS URL: '))
    R=Path(tempfile.mkdtemp(prefix='v1-final-',dir=B)); print('RELEASE RECORD:',R,flush=True)
    log=(R/'private.log').open('ab')
    env=os.environ.copy()
    for key in ('http_proxy','HTTP_PROXY','https_proxy','HTTPS_PROXY','all_proxy','ALL_PROXY'):env.pop(key,None)
    env.update(FAOXIMA_REBECCA_LOCAL_HTTPS_ORIGIN=origin,V1_PRIVATE_EVIDENCE=str(R/'observations.jsonl'),GIT_TERMINAL_PROMPT='0')
    def run(*a,data=None,timeout=240,allow=(0,),cwd=None):
        p=sp.run([str(x) for x in a],input=data,stdout=sp.PIPE,stderr=sp.PIPE,timeout=timeout,env=env,cwd=cwd)
        log.write(p.stderr);log.flush()
        if p.returncode not in allow:
            log.write(p.stdout);log.flush();raise RuntimeError('COMMAND_FAILED_'+Path(a[0]).name)
        return p.stdout
    def php(root,*args,allow=(0,)):
        return json.loads(run('/usr/bin/php8.3','-d','display_errors=0','-d','log_errors=0',root/'scripts/rebecca-claims-maintenance.php',*args,allow=allow,timeout=210,cwd=root))
    print('PREPARING PINNED SOURCE',flush=True)
    src=R/'source';src.mkdir()
    run('git','-C',R,'init','-q');run('git','-C',R,'fetch','-q','--depth=1','https://github.com/alijafari-vb/yet-another-salesbot.git',REV,timeout=360)
    ck(run('git','-C',R,'rev-parse','FETCH_HEAD').decode().strip()==REV,'REVISION')
    run('tar','-xf','-','-C',src,data=run('git','-C',R,'archive',REV))
    cfg=APP/'config.php';ck(cfg.is_file() and not cfg.is_symlink(),'CONFIG')
    original=cfg.read_bytes(); newcfg=config_with_origin(original.decode(),origin).encode()
    (src/'config.php').unlink();(src/'config.php').symlink_to(cfg)
    audit=R/'audit';shutil.copytree(src,audit,symlinks=True)
    p=audit/'scripts/rebecca-legacy-claims.php';p.write_text(patch_audit(p.read_text()))
    run('/usr/bin/php8.3','-l',p)
    summary=php(audit,'--legacy-audit');(R/'audit-summary.json').write_text(json.dumps(summary))
    evidence=R/'observations.jsonl';ck(evidence.is_file(),'RETIREMENT_EVIDENCE_MISSING')
    rows=[json.loads(x) for x in evidence.read_text().splitlines()]
    # Validate before displaying exact local records; no receipt is written yet.
    ck(len(rows)==RETIRED and summary.get('blocked_reasons')==REASONS and summary.get('migratable')==READY,'RETIREMENT_INVENTORY_CHANGED')
    for i,r in enumerate(rows,1):
        lifecycle='disabled' if 'provider_status_disabled' in r['provider'] else 'absent'
        print(f"{i}: {r['username']} | invoice {r['invoice_id']} | delivered trial | price 0 | {lifecycle}",flush=True)
    if OPTIONS.reviewed_record:
        manifest,receipts=reuse_reviewed_manifest(OPTIONS.reviewed_record,rows,summary,REV)
        print('EXACT PRIOR RETIREMENT APPROVAL VERIFIED',flush=True)
    else:
        confirmation='RETIRE'+str(RETIRED)
        reviewed=ask(f'Review these exact {RETIRED} records locally. If ALL are disposable trials with no remaining service or financial obligation, type {confirmation}:')==confirmation
        manifest,receipts=records_to_manifest(rows,summary,reviewed,REV)
    for i,c in enumerate(receipts,1):(R/f'retirement-{i}.json').write_bytes(c)
    hold=R/'holds.json';hold.write_text(json.dumps(manifest,ensure_ascii=False))
    db=manifest['schema'];ck(re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_-]*',db) and db.lower() not in ('mysql','sys','performance_schema','information_schema'),'DATABASE_NAME')
    args=['--expected-schema='+db,'--legacy-hold-file='+str(hold)]
    plan=php(src,*args,'--legacy-plan',allow=(5,));check_plan(plan,'ready')
    (R/'plan.json').write_text(json.dumps(plan));digest=plan['digest'];ck(re.fullmatch('[a-f0-9]{64}',digest),'PLAN_DIGEST')
    print(f'PLAN READY: {READY} migrations, {RETIRED} reviewed retirement records, 0 blockers',flush=True)
    # Save the clean candidate and reviewed manifest even if installation is not admitted.
    return R,src,original,newcfg,env,log,run,php,args,digest,db

def install(state):
    import stat, ctypes, time, gzip, signal
    R,src,original,newcfg,env,log,run,php,args,digest,db=state
    A=APP; ident=A.name;ck(re.fullmatch('[a-f0-9]{12}',ident),'APP_ID')
    F=Path('/etc/cron.d/rebecca-php-'+ident); P=Path('/etc/php/8.3/fpm/pool.d/rebecca-'+ident+'.conf')
    U='rbphp_'+ident; SOCK='/run/php/rebecca-'+ident+'.sock'; H=F.with_name('.'+F.name+'.'+R.name); HP=P.with_name('.'+P.name+'.'+R.name)
    prep=OPTIONS.prepare_helper; trial=OPTIONS.snapshot_helper
    ck(sha(prep)==OPTIONS.prepare_sha256,'PREPARE_HELPER')
    ck(sha(trial)==OPTIONS.snapshot_sha256,'SNAPSHOT_HELPER')
    h=runpy.run_path(str(prep)); old=h['scan'](h['P']/'old'); pinned=h['scan'](h['P']/'v1')
    ck(h['digest'](old)==h['OLD'] and h['digest'](pinned)==h['V1'],'OLD_REFERENCES'); new=h['scan'](src)
    managed={k:v for k,v in new.items() if not h['matches'](k,['installer','install.sh','.env.example'])}; gone=set(old)-set(new)
    ck(len(gone)==OPTIONS.vendor_removals and all(n.startswith('vendor/') for n in gone),'DELETED_PATHS'); ck({'table.php','app/index.php','index.php','vendor/autoload.php','scripts/rebecca-legacy-holds.php'}<=set(managed),'PACKAGE')
    uid,gid=A.stat().st_uid,A.stat().st_gid;ck(A.owner()==U,'APP_OWNER')
    def safe(root,n):
        p=root
        for k in Path(n).parts:
            ck(k not in ('.','..','/'),'PATH');p=p/k;ck(not p.is_symlink(),'MANAGED_SYMLINK')
        return p
    def livecheck():
        ck((A/'config.php').read_bytes()==original,'CONFIG_DRIFT')
        for n in set(managed)|gone:
            cur=safe(A,n);prior=safe(h['P']/'installed',n)
            ck(cur.exists()==prior.exists(),'MANAGED_PATH_DRIFT')
            if cur.exists():ck(cur.is_file() and prior.is_file() and sha(cur)==sha(prior),'MANAGED_FILE_DRIFT')
    livecheck();ck(not H.exists() and not HP.exists(),'PAUSED_MARKER')
    cron=run('crontab','-l');lines=cron.splitlines(True);hit=[i for i,l in enumerate(lines) if str(A).encode() in l and not l.lstrip().startswith(b'#')]
    ck(len(hit)==1 and re.search(re.escape((str(A)+'/cron/cron.php').encode())+rb"(?=[\s\"']|$)",lines[hit[0]]),'ROOT_CRON');lines[hit[0]]=b'# V1-PAUSE '+lines[hit[0]];off=b''.join(lines)
    (R/'root-cron.before').write_bytes(cron);(R/'root-cron.paused').write_bytes(off)
    def poolcheck():
        ck(P.is_file() and not P.is_symlink(),'POOL');cfg=P.read_text()
        for k,v in [('user',U),('group',U),('listen',SOCK)]:
            ck([x.strip() for x in re.findall(r'(?m)^\s*'+k+r'\s*=\s*([^;\n]+)',cfg)]==[v],'POOL_CONFIG')
        ck(not re.search(r'disable_functions[^\n]*\bputenv\b',cfg),'POOL_PUTENV_DISABLED')
    poolcheck();run('/usr/sbin/php-fpm8.3','-t');ck(b'putenv' not in b'\n'.join(l for l in run('/usr/sbin/php-fpm8.3','-i').splitlines() if l.startswith(b'disable_functions ')),'FPM_PUTENV_DISABLED')
    run('docker','image','inspect','mysql:8.0.46');run('runuser','-u',U,'--','/usr/bin/php8.3','-r','exit(function_exists("putenv")?0:1);')
    def sql(q):return run('mysql','--protocol=socket','--default-character-set=utf8mb4','-NB',db,'-e',"SET SESSION time_zone='+00:00'; "+q)
    ck(sql('SELECT DATABASE()').decode().strip()==db,'DB_TARGET')
    ck(sql('SELECT COUNT(*) FROM rebecca_account_claim').strip()==b'0','CLAIMS_CHANGED')
    (R/'config-v1.php').write_bytes(newcfg);run('/usr/bin/php8.3','-l',R/'config-v1.php')
    print('OFFLINE PREFLIGHT PASS',flush=True)
    if ask('STOP the bot in Rebecca. Ensure no other writer is changing this bot\'s accounts. Then type STOPPED:')!='STOPPED':raise RuntimeError('STOP_NOT_CONFIRMED')
    stage=None;switched=False;apply_started=False;admitted=False;cron_paused=False
    def listener():return SOCK.encode() in run('ss','-xlH')
    def running():return writer_process_present(A,uid)
    def reload():run('/usr/sbin/php-fpm8.3','-t');run('systemctl','reload','php8.3-fpm')
    def restore_pool():
        if HP.exists():
            ck(not P.exists(),'POOL_DRIFT');os.rename(HP,P);reload()
    def restore_cron():
        if H.exists():
            if F.exists():ck(F.is_file() and not F.is_symlink() and sha(F)==sha(H),'APP_CRON_DRIFT');H.unlink()
            else:os.rename(H,F)
        if cron_paused:
            cur=run('crontab','-l');ck(cur in (cron,off),'ROOT_CRON_DRIFT')
            if cur==off:run('crontab','-',data=cron)
            ck(run('crontab','-l')==cron,'CRON_RESTORE')
    def swap():
        ck(ctypes.CDLL(None,use_errno=True).renameat2(-100,os.fsencode(A),-100,os.fsencode(stage),2)==0,'DIRECTORY_SWAP')
    def snap_context():
        g=runpy.run_path(str(trial))['snapshot'].__globals__;g.update(sql=sql,log=log);return g
    def restore_test(g,opening,dump):
        charset,collation=sql('SELECT DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM information_schema.schemata WHERE schema_name=DATABASE()').decode().split()
        ck(all(re.fullmatch('[A-Za-z0-9_]+',x) for x in (charset,collation)),'DB_COLLATION')
        cid=run('docker','run','--rm','-d','--pull=never','--network=none','--log-driver=none','--memory=1g','--cpus=1','--tmpfs','/var/lib/mysql:rw,size=768m','-e','MYSQL_ALLOW_EMPTY_PASSWORD=yes','-e','MYSQL_DATABASE='+db,'mysql:8.0.46','--skip-log-bin','--skip-networking','--event-scheduler=OFF').decode().strip()
        try:
            for i in range(90):
                if sp.run(['docker','exec',cid,'sh','-c','test "$(cat /proc/1/comm)" = mysqld && mysqladmin -uroot ping --silent'],stdout=sp.DEVNULL,stderr=sp.DEVNULL).returncode==0:break
                time.sleep(2)
            else:raise RuntimeError('RESTORE_START')
            def copied(q):return run('docker','exec',cid,'mysql','--default-character-set=utf8mb4','-uroot','-NB',db,'-e',"SET SESSION time_zone='+00:00'; "+q)
            copied('ALTER DATABASE CHARACTER SET '+charset+' COLLATE '+collation)
            run('docker','exec','-i',cid,'mysql','--default-character-set=utf8mb4','-uroot',db,data=dump)
            g['sql']=copied;restored=g['snapshot']();g['sql']=sql
            ck(restored[:2]==opening[:2],'RESTORE_COMPARISON')
            q='SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()';ck(copied(q)==sql(q),'RESTORE_TABLES')
        finally:g['sql']=sql;run('docker','rm','-f',cid)
    try:
        ck(run('crontab','-l')==cron,'CRON_DRIFT');run('crontab','-',data=off);cron_paused=True;ck(run('crontab','-l')==off,'CRON_PAUSE')
        if F.exists():ck(F.is_file() and not F.is_symlink(),'APP_CRON');os.rename(F,H)
        if listener():poolcheck();os.rename(P,HP);reload()
        for _ in range(90):
            socket_active=listener()
            process_active=running()
            db_active=sql('SELECT COUNT(*) FROM information_schema.processlist WHERE db=DATABASE() AND ID<>CONNECTION_ID()').strip()!=b'0'
            if not (socket_active or process_active or db_active):break
            time.sleep(1)
        else:
            print(f'WRITER CHECK socket={socket_active} process={process_active} db_sessions={db_active}',flush=True)
            raise RuntimeError('WRITERS_ACTIVE')
        ck(sql("SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE() AND status='ENABLED'").strip()==b'0','DB_EVENTS_ACTIVE')
        livecheck();g=snap_context();opening=g['snapshot']()
        run('tar','-czf',R/'files.tar.gz','-C',A.parent,A.name);run('gzip','-t',R/'files.tar.gz')
        dump=run('mysqldump','--protocol=socket','--default-character-set=utf8mb4','--single-transaction','--quick','--skip-lock-tables','--routines','--events','--triggers','--hex-blob','--no-tablespaces','--set-gtid-purged=OFF',db)
        ck(dump.count(b'CREATE TABLE ')>=97,'DUMP_INCOMPLETE')
        with gzip.open(R/'database.sql.gz','wb') as f:f.write(dump)
        run('gzip','-t',R/'database.sql.gz');(R/'SHA256SUMS').write_text(''.join(sha(R/n)+'  '+n+'\n' for n in ['files.tar.gz','database.sql.gz']))
        restore_test(g,opening,dump);ck(g['snapshot']()==opening,'BACKUP_DRIFT');print('FRESH BACKUP RESTORE PASS',flush=True)
        # Only the existing candidate migration's documented projection fields may change.
        for t,keys in g['tracked'].items():
            if t.lower()=='invoice':keys.remove('user_info')
            if t.lower()=='admin_manual_subscription' and 'provider_id' in keys:keys.remove('provider_id')
        protected=g['snapshot']()
        parent=Path(tempfile.mkdtemp(prefix='.v1-final-',dir=A.parent.parent));stage=parent/'previous';ck(parent.stat().st_dev==A.stat().st_dev,'FILESYSTEM');run('cp','-a',A,stage)
        for n in gone:safe(stage,n).unlink()
        for n,v in managed.items():
            dest=safe(stage,n);missing=[];p=dest.parent
            while not p.exists():missing.append(p);p=p.parent
            for p in reversed(missing):p.mkdir(mode=0o755);os.chown(p,uid,gid)
            ck(not dest.exists() or dest.is_file(),'FILE_TYPE')
            mode=stat.S_IMODE(dest.stat().st_mode) if dest.exists() else (0o755 if v[1] else 0o644)
            tmp=dest.with_name('.v1-tmp-'+os.urandom(8).hex());shutil.copyfile(src/n,tmp);os.chown(tmp,uid,gid);tmp.chmod(mode);os.replace(tmp,dest);ck(sha(dest)==v[2],'COPY_VERIFY')
        ck((stage/'config.php').read_bytes()==original,'STAGE_CONFIG');(stage/'config.php').write_bytes(newcfg);run('/usr/bin/php8.3','-l',stage/'config.php')
        ck(not running() and not listener(),'WRITERS_RESTARTED');ck(g['snapshot']()==protected,'DATA_DRIFT')
        latest=php(src,*args,'--legacy-plan',allow=(5,));check_plan(latest,'ready');ck(latest['digest']==digest,'PLAN_DRIFT')
        (R/'previous-path').write_text(str(stage));swap();switched=True;(R/'FILES_SWITCHED').touch()
        ck(not running() and not listener(),'WRITERS_RESTARTED');apply_started=True;(R/'APPLY_STARTED').touch()
        applied=php(A,*args,'--legacy-apply='+digest);(R/'apply.json').write_text(json.dumps(applied));ck(applied.get('status')=='staged_applied' and applied.get('migrated')==READY,'APPLY_REPORT')
        covered=php(A,*args,'--legacy-plan');check_plan(covered,'covered');(R/'coverage.json').write_text(json.dumps(covered))
        ck(sql("SELECT COUNT(*) FROM rebecca_account_claim WHERE state='confirmed'").strip()==str(READY).encode() and sql('SELECT COUNT(*) FROM rebecca_account_claim').strip()==str(READY).encode(),'CLAIM_COUNT')
        after=g['snapshot']();ck(g['compare'](protected,after) and protected[2]==after[2],'FINANCIAL_OR_TRIGGER_DRIFT')
        (R/'COVERED').touch();restore_pool();print(f'V1 INSTALLED AND COVERED: {READY} / {RETIRED}',flush=True)
        if ask('START the bot in Rebecca. Check existing paid subscriptions, link refresh and Mini App. If all work type PASS; otherwise type FAIL:')!='PASS':
            ask('STOP the bot immediately in Rebecca. Type STOPPED once it is stopped:')
            raise RuntimeError('CUSTOMER_SMOKE_NOT_CONFIRMED')
        restore_cron();(R/'INSTALLED').touch();admitted=True;print('V1 RELEASE COMPLETED',flush=True)
    except BaseException:
        safe_revert=not apply_started
        if apply_started and not (R/'COVERED').exists():
            try:
                safe_revert=(not listener() and not running() and sql('SELECT COUNT(*) FROM rebecca_account_claim').strip()==b'0' and snap_context()['snapshot']()==opening)
            except BaseException: safe_revert=False
        if safe_revert:
            if switched:swap();switched=False
            restore_pool();restore_cron();print('INSTALL BLOCKED BEFORE MIGRATION; OLD VERSION RETAINED. START OLD BOT.',flush=True)
        else:
            print('REVIEW REQUIRED: migration was attempted. If the bot is running, STOP it now. No automatic database restore. Private release record:',R,flush=True)
        raise

if __name__=='__main__':
    try:
        import signal
        def interrupted(signum,frame):raise RuntimeError('INTERRUPTED')
        for sig in (signal.SIGTERM,signal.SIGHUP,signal.SIGINT):signal.signal(sig,interrupted)
        configure();state=main()
        if OPTIONS.install:install(state)
        else:print('PREPARED ONLY - LIVE UNCHANGED',flush=True)
    except BaseException as e:
        print('STOP',str(e) if isinstance(e,RuntimeError) else type(e).__name__,flush=True)
        raise SystemExit(1)
