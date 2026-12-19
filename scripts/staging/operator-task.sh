#!/bin/bash
set -euo pipefail
umask 077
shopt -s nullglob
choices=()
for q in /root/yasb-quarantine.*; do
  [[ -f "$q/bot.cms" && -f "$q/unlock.key" && -f "$q/rebecca-server" ]] && choices+=("$q")
done
if (( ${#choices[@]} != 1 )); then echo YASB_STATUS BACKUP_MISSING; exit 2; fi
q=${choices[0]}
echo YASB_STATUS PRIVATE_BACKUP_READY
echo YASB_STATUS REBECCA_BINARY_READY
# Rehearsal data lives in tmpfs and is removed even on failure.
work=$(mktemp -d /dev/shm/yasb-restore.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
openssl cms -decrypt -binary -inform DER -in "$q/bot.cms" -inkey "$q/unlock.key" | python3 -c '
import sys, tarfile, shutil
from pathlib import Path
expected={"db.sql.gz":160*1024**2,"code-private.tar.gz":96*1024**2}
with tarfile.open(fileobj=sys.stdin.buffer,mode="r|") as t:
    for m in t:
        if m.name not in expected or not m.isfile() or m.issparse() or not 0<m.size<=expected.pop(m.name):
            raise ValueError("unexpected archive entry")
        with (Path(sys.argv[1])/m.name).open("xb") as f:
            shutil.copyfileobj(t.extractfile(m),f)
    if expected: raise ValueError("incomplete archive")
while sys.stdin.buffer.read(1024**2): pass
' "$work"
ln -s "$q/rebecca-server" "$work/exe"
curl --proto '=https' --tlsv1.2 -fsSL --max-time 45 https://raw.githubusercontent.com/alijafari-vb/yet-another-salesbot/d5c6f633189f17990d224673f54cc4ae137534aa/scripts/staging/legacy_lab.py -o "$work/lab.py"
printf '%s  %s\n' 39de4abcd1f9382b819d8939635e0c91a9b684e947cf4e508705454fb7d1dc23 "$work/lab.py" | sha256sum -c --status
python3 - "$work/lab.py" <<'PY'
import sys
from pathlib import Path
p=Path(sys.argv[1]); s=p.read_text()
old='        require(reader.wait()==0 and result.returncode==0, "database import failed")'
new=r'''        gz=reader.wait()
        if gz or result.returncode:
            err=result.stderr or b""
            code=re.search(rb"\bERROR\s+(\d{4})\b",err,re.I)
            state=re.search(rb"\(([A-Z0-9]{5})\)",err)
            line=re.search(rb"\bat line (\d{1,10})\b",err,re.I)
            v=lambda x: x.group(1).decode() if x else "NA"
            print("MYSQL_IMPORT_DIAG", "code="+v(code), "state="+v(state), "line="+v(line), "mysql_rc="+str(result.returncode), "gzip_rc="+str(gz), "stderr_bytes="+str(len(err)),flush=True)
            for k,phrases in {"SANDBOX":(b"unknown command",b"sandbox mode"),"ACCESS":(b"access denied",b"privilege"),"SYNTAX":(b"syntax",b"unknown collation",b"unknown variable"),"PACKET":(b"max_allowed_packet",b"packet bigger"),"CONNECTION":(b"lost connection",b"server has gone away",b"can't connect"),"DOCKER":(b"oci runtime",b"docker daemon",b"container is not running"),"BINARY":(b"ascii",b"binary-mode"),"STORAGE":(b"disk full",b"no space left",b"table is full"),"DEFINER":(b"definer",)}.items():
                if any(x in err.lower() for x in phrases): print("YASB_STATUS MYSQL_CLASS_"+k,flush=True)
        require(gz==0 and result.returncode==0, "database import failed")'''
assert s.count(old)==1
s=s.replace(old,new)
# The private restore must not print raw MySQL/PHP errors, only known stage markers.
p.write_text(s)
compile(s,str(p),"exec")
PY
systemctl start docker
rc=0
tar -chf - -C "$work" db.sql.gz code-private.tar.gz exe | python3 -I "$work/lab.py" --restore > "$work/log" 2>&1 || rc=$?
# Keep output limited to known markers; never export the private log.
for marker in MYSQL_8046_OK SCHEMA_OK LEGACY_LOGIN_OK REBECCA_HTTP_OK ISOLATED_COPY_OK; do
  if grep -qx "$marker" "$work/log"; then echo "YASB_STATUS $marker"; fi
done
grep -E '^MYSQL_IMPORT_DIAG |^YASB_STATUS MYSQL_CLASS_' "$work/log" || true
if (( rc )); then
  stage=$(sed -nE 's/^LAB_STOP ([a-z0-9_-]+) .*/\1/p' "$work/log" | tail -n 1 | tr '[:lower:]-' '[:upper:]_')
  if [[ "$stage" =~ ^[A-Z_]{1,40}$ ]]; then echo "YASB_STATUS LAB_STOP_$stage"; fi
  echo YASB_STATUS TASK_FAILED
  exit "$rc"
fi
echo YASB_STATUS TASK_OK
