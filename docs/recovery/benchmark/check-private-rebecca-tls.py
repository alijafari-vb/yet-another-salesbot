"""Verify the registered TLS route of an independently identified alpha staging app."""

import argparse
from collections import Counter
import http.client
from http.cookies import CookieError, SimpleCookie
import json
from pathlib import Path
import re
import runpy
import ssl
import stat
import subprocess


CANDIDATE = "3cf2d0ac8db461c70a7766ed362cc9c88b523c52"
BASE = Path("/var/lib/rebecca/external-apps")
CHECKED_FILES = ("panel/login.php", "panel/index.php", "src/Orders/Checkout/CheckoutDrafts.php")
STAGING_LABEL = re.compile(r"(?<![a-z0-9])(?:staging|stage|yasb[-_]a8)(?![a-z0-9])", re.I)


def read_record(file):
    try:
        value = json.loads(file.read_text())
        return value if isinstance(value, dict) else {}
    except (OSError, ValueError):
        return {}


def registered_route(record):
    return (str(record.get("domain", "")).lower().rstrip("."), str(record.get("path", "")).strip("/"))


def candidate_checkout(root):
    git = ["git", "-c", f"safe.directory={root}", "-c", "core.fsmonitor=false", "-C", str(root)]
    head = subprocess.run(git + ["rev-parse", "--show-toplevel", "HEAD"], capture_output=True, text=True, timeout=4)
    if head.returncode or head.stdout.splitlines() != [str(root), CANDIDATE]:
        return False
    for path in CHECKED_FILES:
        source = subprocess.run(git + ["show", f"{CANDIDATE}:{path}"], capture_output=True, timeout=4)
        if source.returncode or source.stdout != (root / path).read_bytes():
            return False
    return True


def find_routes(base, sockets, production_id, production_db, archive_matches=None):
    meta = base / ".metadata"
    live = read_record(meta / (production_id + ".json"))
    live_socket = Path(str(live.get("socket", "/dev/null"))).resolve()
    app_base = (base / "apps").resolve()
    live_roots = {(app_base / production_id).resolve(), Path(str(live.get("root") or "/dev/null")).resolve()}
    records = {file.stem: read_record(file) for file in meta.glob("*.json") if not file.is_symlink()}
    mounts = Counter(registered_route(app) for app in records.values())
    staging = []
    for app_id, app in records.items():
        label = " ".join(str(app.get(key, "")) for key in ("name", "domain", "path"))
        domain, mount = registered_route(app)
        if (app_id == production_id or app.get("id") == production_id or app.get("enabled") is not True
                or app.get("runtime") != "php" or not STAGING_LABEL.search(label)
                or not re.fullmatch(r"[a-z0-9-]+(?:\.[a-z0-9-]+)+", domain)
                or not re.fullmatch(r"[a-z0-9_-]*", mount) or mounts[(domain, mount)] != 1
                or (domain, mount) == registered_route(live)):
            continue
        try:
            root = Path(app["root"]).resolve(strict=True)
            socket = Path(app["socket"]).resolve(strict=True)
            config = (root / "config.php").resolve(strict=True)
            if (not root.is_relative_to(app_base) or root == app_base or root in live_roots
                    or not config.is_relative_to(root)
                    or not socket.is_relative_to(sockets) or socket == live_socket
                    or not stat.S_ISSOCK(socket.stat().st_mode)):
                continue
            names = re.findall(r"""(?m)^[ \t]*\$dbname\s*=\s*['"]([a-zA-Z0-9_-]+)['"]\s*;""",
                               config.read_text())
            if len(names) != 1 or names[0] != app.get("database") or names[0] in (production_db, live.get("database")):
                continue
            if not candidate_checkout(root) and (archive_matches is None or not archive_matches(root)):
                continue
            staging.append((domain, mount))
        except (KeyError, OSError, TypeError, ValueError, subprocess.SubprocessError):
            continue
    return staging


def check_https(domain, mount):
    prefix = "/" + mount if mount else ""
    context = ssl.create_default_context()
    conn = http.client.HTTPSConnection(domain, 443, timeout=12, context=context)
    try:
        conn.request("GET", prefix + "/panel/login.php")
        response = conn.getresponse()
        status = response.status
        cookies = SimpleCookie()
        for name, value in response.getheaders():
            if name.lower() == "set-cookie":
                cookies.load(value)
        session = cookies.get("PHPSESSID")
        secure = bool(session and session["secure"] and session["httponly"] and session["samesite"].lower() == "lax")
        form = b'name="_csrf"' in response.read(262144)
    finally:
        conn.close()

    conn = http.client.HTTPSConnection(domain, 443, timeout=12, context=context)
    try:
        conn.request("GET", prefix + "/panel/index.php")
        protected = conn.getresponse()
        redirect = protected.status == 303 and protected.getheader("Location") in (
            "login.php?next=index.php", prefix + "/panel/login.php?next=index.php"
        )
    finally:
        conn.close()
    return {"rebecca_domain_tls": "passed" if status == 200 and secure and form and redirect else "failed",
            "certificate_valid": True, "panel_http": status, "secure_session": secure,
            "login_form": form, "anonymous_redirect": redirect}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--production-id", required=True)
    parser.add_argument("--production-db", required=True)
    parser.add_argument("--reference-repo", type=Path, help="Use the pinned provenance comparator for archive installs")
    args = parser.parse_args()
    if not re.fullmatch(r"[a-zA-Z0-9_-]+", args.production_id):
        parser.error("Invalid production app ID")
    archive_matches = None
    if args.reference_repo is not None:
        compare = runpy.run_path(str(Path(__file__).with_name("release-provenance.py")))["compare"]

        def archive_matches(root):
            return compare(args.reference_repo, CANDIDATE, root, False)["status"] == "scoped_match"

    staging = find_routes(BASE, Path("/run/php").resolve(), args.production_id, args.production_db, archive_matches)
    if len(staging) != 1:
        result = {"rebecca_domain_tls": "pending", "reason": "verified_staging_not_identified", "matching_staging": len(staging)}
    else:
        try:
            result = check_https(*staging[0])
        except ssl.SSLCertVerificationError:
            result = {"rebecca_domain_tls": "failed", "reason": "certificate_verification_failed"}
        except (OSError, http.client.HTTPException, CookieError, ValueError):
            result = {"rebecca_domain_tls": "failed", "reason": "https_request_failed"}
    print(json.dumps({"candidate": CANDIDATE, **result}))
    return int(result["rebecca_domain_tls"] != "passed")


if __name__ == "__main__":
    raise SystemExit(main())
