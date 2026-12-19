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
