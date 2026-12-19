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
# Inspect only the reported line, locally; report an enum, never SQL or record content.
python3 - "$work/db.sql.gz" <<'PY'
import gzip, re, sys
with gzip.open(sys.argv[1], 'rb') as f:
    for n in range(1, 56):
        line=f.readline(1024*1024+1)
        if not line or len(line)>1024*1024:
            print("YASB_STATUS MYSQL_CLASS_LINE_UNAVAILABLE", flush=True)
            raise SystemExit(2)
s=re.sub(rb'^\s*/\*![0-9]{5,6}\s*', b'', line).strip().upper()
if re.match(rb'SET\s+(?:@@SESSION\s*\.\s*|SESSION\s+|@@)?SQL_LOG_BIN\b',s):
    category="SESSION_SQL_LOG_BIN"
elif re.match(rb'SET\s+(?:@@GLOBAL\s*\.\s*|GLOBAL\s+)GTID_PURGED\b',s):
    category="GLOBAL_GTID_PURGED"
elif re.search(rb'\bDEFINER\s*=',s):
    category="STATEMENT_DEFINER"
elif re.match(rb'SET\s+(?:@@GLOBAL\s*\.|GLOBAL\s+)',s):
    category="OTHER_GLOBAL_SET"
elif re.match(rb'SET\s+',s):
    category="OTHER_SET"
elif re.match(rb'CREATE\b',s):
    category="OTHER_CREATE"
elif re.match(rb'(GRANT|REVOKE)\b',s):
    category="ACCOUNT_PRIVILEGE"
elif re.match(rb'(DROP|ALTER|USE|INSERT|REPLACE)\b',s):
    category="OTHER_KNOWN_SQL"
else:
    category="UNCLASSIFIED_LINE"
print("YASB_STATUS MYSQL_CLASS_"+category, flush=True)
PY
echo YASB_STATUS TASK_OK
