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
# Validate the normalizer against synthetic known forms before opening the private stream.
cat > "$work/normalize_definers.py" <<'YASB_NORMALIZER'
"""Normalize explicit owners in mysqldump DDL, not data. Private bytes stay in a pipe."""
import argparse
import gzip
import io
import re
import sys

# Accept the accounts emitted by mysqldump, including backtick-escaped accounts.
_Q = rb"(?:`(?:``|[^`\r\n])*`|'(?:''|\\[^\r\n]|[^'\\\r\n])*'|[A-Za-z0-9_$%.:\-]+)"
_ACCOUNT = _Q + rb"[ \t]*@[ \t]*" + _Q
_DDL = rb"(?:VIEW|TRIGGER|PROCEDURE|FUNCTION|EVENT)\b"
_CREATE = rb"CREATE[ \t]+(?:OR[ \t]+REPLACE[ \t]+)?(?:ALGORITHM[ \t]*=[ \t]*(?:UNDEFINED|MERGE|TEMPTABLE)[ \t]+)?"
_PREFIX = rb"[ \t]*DEFINER[ \t]*=[ \t]*"
_SEC = rb"(?:[ \t]+SQL[ \t]+SECURITY[ \t]+(?:DEFINER|INVOKER))?"
_EXEC = rb"/\*![0-9]{5,6}[ \t]+"
PATTERNS = tuple(re.compile(p, re.I) for p in (
    rb"^[ \t]*" + _CREATE + _PREFIX + rb"(?P<account>" + _ACCOUNT + rb")(?=" + _SEC + rb"[ \t]+" + _DDL + rb")",
    rb"^[ \t]*" + _EXEC + _CREATE + _PREFIX + rb"(?P<account>" + _ACCOUNT + rb")(?=" + _SEC + rb"[ \t]+" + _DDL + rb")",
    rb"^[ \t]*(?:" + _EXEC + rb"CREATE[ \t]*\*/[ \t]*)?" + _EXEC + _PREFIX + rb"(?P<account>" + _ACCOUNT + rb")(?=" + _SEC + rb"[ \t]*\*/)",
))
_TOKEN = re.compile(rb"['\"`]|/\*|#[^\r\n]*|--(?=[\x00-\x20])")
_QUOTE = {q: re.compile(rb"\\[\s\S]|" + re.escape(q) + rb"(?:" + re.escape(q) + rb")?") for q in (b"'", b'"', b'`')}
_MAX_LINE = 64 * 1024 * 1024


def next_state(line, state):
    """Keep track of quoted strings and comments across physical lines."""
    i = 0
    while i < len(line):
        if state == b"/*":
            end = line.find(b"*/", i)
            if end < 0:
                return state
            i = end + 2
            state = None
        elif state in _QUOTE:
            match = _QUOTE[state].search(line, i)
            if not match:
                return state
            i = match.end()
            if match.group() == state:
                state = None
        else:
            match = _TOKEN.search(line, i)
            if not match:
                return None
            i = match.end()
            token = match.group()
            if token.startswith(b"#") or token == b"--":
                return None
            state = token
    return state


def rewrite(source, target, required_line=55):
    """Only replace explicitly named accounts in recognized DDL headers."""
    state = None
    changed = False
    number = 0
    while True:
        raw = source.readline(_MAX_LINE + 1)
        if not raw:
            break
        number += 1
        if len(raw) > _MAX_LINE:
            raise ValueError("unsupported line size")
        patched = raw
        if state is None:
            for pattern in PATTERNS:
                match = pattern.match(raw)
                if match:
                    start, end = match.span("account")
                    patched = raw[:start] + b"CURRENT_USER" + raw[end:]
                    if number == required_line:
                        changed = True
                    break
        if number == required_line and not changed:
            raise ValueError("reported definer statement not safely recognized")
        state = next_state(raw, state)
        target.write(patched)
    if not changed or state is not None:
        raise ValueError("dump cannot be normalized safely")


def fixture():
    cases = [
        (b"CREATE DEFINER=`old`@`localhost` TRIGGER t BEFORE INSERT ON a FOR EACH ROW SET NEW.id=1;\n", b"CREATE DEFINER=CURRENT_USER TRIGGER t BEFORE INSERT ON a FOR EACH ROW SET NEW.id=1;\n"),
        (b"/*!50003 CREATE*/ /*!50017 DEFINER=`old`@`localhost`*/ /*!50003 TRIGGER t ... */;;\n", b"/*!50003 CREATE*/ /*!50017 DEFINER=CURRENT_USER*/ /*!50003 TRIGGER t ... */;;\n"),
        (b"/*!50013 DEFINER=`old``name`@`localhost` SQL SECURITY DEFINER */\n", b"/*!50013 DEFINER=CURRENT_USER SQL SECURITY DEFINER */\n"),
        (b"CREATE ALGORITHM=UNDEFINED DEFINER='old'@'host' SQL SECURITY INVOKER VIEW v AS SELECT 1;\n", b"CREATE ALGORITHM=UNDEFINED DEFINER=CURRENT_USER SQL SECURITY INVOKER VIEW v AS SELECT 1;\n"),
        (b"/*!50106 CREATE*/ /*!50117 DEFINER=`old`@`localhost`*/ /*!50106 EVENT e ON SCHEDULE ... */;;\n", b"/*!50106 CREATE*/ /*!50117 DEFINER=CURRENT_USER*/ /*!50106 EVENT e ON SCHEDULE ... */;;\n"),
        (b"/*!50003 CREATE DEFINER=`old`@`localhost` PROCEDURE p() SELECT 1 */;;\n", b"/*!50003 CREATE DEFINER=CURRENT_USER PROCEDURE p() SELECT 1 */;;\n"),
    ]
    prefix = b"-- synthetic\n" * 54
    tail = (b"INSERT INTO t VALUES ('synthetic DEFINER=`old`@`host`');\n"
            b"INSERT INTO t VALUES ('multiline\nCREATE DEFINER=`old`@`host` VIEW v AS SELECT 1;\nend');\n"
            b"/* synthetic\nCREATE DEFINER=`old`@`host` VIEW v AS SELECT 1;\n*/\n"
            b"-- CREATE DEFINER=`old`@`host` VIEW v AS SELECT 1;\n"
            b"INSERT INTO t VALUES ('escaped\\\'quote');\n")
    for raw, expected in cases:
        out = io.BytesIO()
        rewrite(io.BytesIO(prefix + raw + tail), out)
        assert out.getvalue() == prefix + expected + tail
    # Refuse unknown clauses; do not silently import a partially normalized dump.
    for raw in (b"INSERT INTO t VALUES ('DEFINER=`old`@`host`');\n", b"CREATE DEFINER=unknown VIEW v AS SELECT 1;\n", b"-- no definition\n", b""):
        try:
            rewrite(io.BytesIO(prefix + raw), io.BytesIO())
        except ValueError:
            pass
        else:
            raise AssertionError("unsafe header accepted")
    # Subsequent recognized definitions should change; data and delimiters must not.
    out = io.BytesIO()
    rewrite(io.BytesIO(prefix + cases[0][0] + b"DELIMITER ;;\n" + cases[1][0] + b"DELIMITER ;\n"), out)
    assert out.getvalue() == prefix + cases[0][1] + b"DELIMITER ;;\n" + cases[1][1] + b"DELIMITER ;\n"
    print("11 synthetic normalization cases passed")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("archive", nargs="?")
    parser.add_argument("--fixture", action="store_true")
    args = parser.parse_args()
    if args.fixture:
        fixture()
        return
    if not args.archive:
        raise ValueError("archive required")
    with gzip.open(args.archive, "rb") as source:
        rewrite(source, sys.stdout.buffer)


if __name__ == "__main__":
    try:
        main()
    except (ValueError, OSError, EOFError):
        # Never print the SQL, filenames or exception text.
        sys.exit(2)
YASB_NORMALIZER
python3 -I "$work/normalize_definers.py" --fixture >/dev/null
# A complete read-only preflight, without exporting any SQL bytes.
if ! python3 -I "$work/normalize_definers.py" "$work/db.sql.gz" >/dev/null 2>&1; then
  echo YASB_STATUS MYSQL_CLASS_DEFINER_UNSUPPORTED
  exit 2
fi
echo YASB_STATUS MYSQL_CLASS_DEFINER_NORMALIZED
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
# Reuse the restricted lab DB account; never grant a global privilege or import as root.
old_reader='    with sp.Popen(["gzip", "-dc", str(path)], stdout=sp.PIPE, stderr=sp.DEVNULL) as reader:'
new_reader='    with sp.Popen([sys.executable, "-I", str(Path(__file__).with_name("normalize_definers.py")), str(path)], stdout=sp.PIPE, stderr=sp.DEVNULL) as reader:'
assert s.count(old_reader)==1
s=s.replace(old_reader,new_reader)
old_import='        load_dump(tmp/"db.sql.gz")\n    step("php-start")'
new_import='''        load_dump(tmp/"db.sql.gz")
        # All stored objects in this private schema must now use the scoped lab account.
        owners = sql(b"SELECT COUNT(*), COALESCE(SUM(d <> 'lab@%'),0) FROM (SELECT DEFINER d FROM information_schema.VIEWS WHERE TABLE_SCHEMA='yasb' UNION ALL SELECT DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='yasb' UNION ALL SELECT DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='yasb' UNION ALL SELECT DEFINER FROM information_schema.EVENTS WHERE EVENT_SCHEMA='yasb') objects", True).split(b"\t")
        require(len(owners)==2 and int(owners[0])>0 and owners[1]==b"0", "unexpected stored-object ownership")
        print("YASB_STATUS MYSQL_CLASS_DEFINER_VERIFIED",flush=True)
    step("php-start")'''
assert s.count(old_import)==1
s=s.replace(old_import,new_import)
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
