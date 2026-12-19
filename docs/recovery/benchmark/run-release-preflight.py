"""Exercise clean install, upgrade and installer replay on a disposable loopback database."""

import argparse
from contextlib import contextmanager
from email.parser import Parser
import hmac
from http.cookies import SimpleCookie
import json
import os
from pathlib import Path
import re
import secrets
import socket
import struct
import subprocess
import tempfile
import time
from urllib.parse import urlencode

from receipt_recovery import ROLLBACK, rehearse_snapshot
from rebecca_profile import REBECCA_MOUNT, REBECCA_REVISION, pool_settings
from release_seller_periods import close_seller_periods, pin_fixture_dates, summarize_seller_periods, verify_seller_periods
from run import SYSTEM_SCHEMAS, archive_checkout, ci_run, fixture_db_host, mysql, prepare_config, run, schema


BASELINE = "982cf2369627f01ce38d8914611f33ec9371f25e"
ASSISTANT_BASELINE = "b4845775d62ededb2a74be3384fc543d5137afa2"
FIXTURE_BALANCE = 432100
FIXTURE_WEBHOOK = "baseline-alpha"
FIXTURE_SELLER_INVOICE = "102030405060708090a0b0c0d0e0f010"
FIXTURE_DELIVERED_INVOICE = "ee" * 16
FIXTURE_BETA_INVOICE = "bb" * 16
FIXTURE_CHECKOUT_CUSTOMER = 420001
LOGIN_TITLE = "ورود به پنل مدیریت"
FINANCE_CASES = (
    ("alpha", 921, FIXTURE_DELIVERED_INVOICE, 1600, 1250, "fixture-paid-delivery"),
    ("beta", 922, FIXTURE_BETA_INVOICE, 1100, 2500, "fixture-paid-beta"),
)


def archive(repo, revision, target):
    archive_checkout(repo, revision, target)
    prepare_config(target)


def fixture_environment(database):
    # Legacy installation attempts webhook registration even with an empty fixture token.
    proxy = "http://127.0.0.1:1"
    return dict(os.environ, YASB_BENCH_SCHEMA=database, YASB_BENCH_USER="root", YASB_BENCH_DB_HOST=fixture_db_host(),
                http_proxy=proxy, https_proxy=proxy, ALL_PROXY=proxy, NO_PROXY="127.0.0.1", no_proxy="127.0.0.1")


def release_cli(root, environment):
    run(["php", "table.php"], cwd=root, env=environment)
    database = environment["YASB_BENCH_SCHEMA"]
    checkout_tables = mysql(f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{database}' "
                            "AND TABLE_NAME IN ('checkout_draft','checkout_seller_invoice','checkout_seller_delivery',"
                            "'checkout_seller_payment','checkout_seller_delivery_lease','checkout_seller_delivery_intent',"
                            "'checkout_seller_delivery_result','checkout_seller_credit','checkout_seller_credit_hold',"
                            "'checkout_seller_credit_settlement','checkout_seller_period_close','checkout_seller_refund',"
                            "'checkout_seller_renewal','checkout_gateway_notice',"
                            "'checkout_identity_request','checkout_identity_link','checkout_funnel_entry',"
                            "'checkout_campaign_consent','checkout_campaign','checkout_campaign_member','checkout_loyalty_entry')")
    if checkout_tables != "21":
        raise RuntimeError("The installer did not create the seller checkout tables")
    for action in ("install", "people-install", "receipts-install"):
        run(["php", "scripts/manual-sales.php", action], cwd=root, env=environment)
    status = run(["php", "scripts/manual-sales.php", "receipts-status"], cwd=root, env=environment).strip()
    if status != "MANUAL RECEIPTS PAUSED":
        raise RuntimeError(f"Expected a paused receipt writer after fixture install, got {status!r}")
    audit = json.loads(run(["php", "scripts/manual-sales.php", "receipts-check-all"], cwd=root, env=environment))
    if audit["checked"] != 0 or audit["blocked_total"] != 0:
        raise RuntimeError("The empty fixture receipt ledger did not pass its readiness audit")
    return json.loads(run(["php", "scripts/release-evidence.php"], cwd=root, env=environment))


def fastcgi_request(address, root, route, query="", proof="", body=None, bearer="", payment_signature=""):
    mounted = REBECCA_MOUNT + route
    parameters = {
        "SCRIPT_FILENAME": str(root) + route, "DOCUMENT_ROOT": str(root), "SCRIPT_NAME": mounted,
        "PHP_SELF": mounted, "REQUEST_URI": mounted + ("?" + query if query else ""),
        "REQUEST_METHOD": "POST" if body is not None else "GET", "QUERY_STRING": query,
        "REMOTE_ADDR": "127.0.0.1", "SERVER_NAME": "fixture.invalid", "SERVER_PORT": "443",
        "SERVER_PROTOCOL": "HTTP/1.1", "GATEWAY_INTERFACE": "CGI/1.1", "SERVER_SOFTWARE": "Rebecca",
        "REDIRECT_STATUS": "200", "HTTPS": "on",
    }
    if proof:
        parameters["HTTP_X_TELEGRAM_INIT_DATA"] = proof
    if bearer:
        parameters["HTTP_AUTHORIZATION"] = "Bearer " + bearer
    if payment_signature:
        parameters["HTTP_X_CHECKOUT_PAYMENT_SIGNATURE"] = payment_signature
    if body is not None:
        parameters.update(CONTENT_TYPE="application/json", CONTENT_LENGTH=str(len(body)))

    def length(value):
        return bytes([len(value)]) if len(value) < 128 else struct.pack("!I", len(value) | 0x80000000)

    block = bytearray()
    for key, value in parameters.items():
        name, encoded = key.encode(), value.encode()
        block.extend(length(name) + length(encoded) + name + encoded)

    with socket.socket(socket.AF_UNIX) as connection:
        connection.settimeout(10)
        connection.connect(str(address))
        # FastCGI responder, parameters, then empty parameter and request-body terminators.
        records = [(1, struct.pack("!HB5x", 1, 0)), (4, block), (4, b"")]
        if body:
            records.append((5, body))
        for kind, payload in (*records, (5, b"")):
            connection.sendall(struct.pack("!BBHHBB", 1, kind, 1, len(payload), 0, 0) + payload)
        response = bytearray()
        with connection.makefile("rb") as stream:
            while header := stream.read(8):
                version, kind, request_id, size, padding, _ = struct.unpack("!BBHHBB", header)
                record = stream.read(size + padding)
                if version != 1 or request_id != 1 or len(record) != size + padding:
                    raise RuntimeError("Invalid FastCGI response record")
                if kind == 6:  # FCGI_STDOUT
                    response.extend(record[:size])
                if kind == 3:  # FCGI_END_REQUEST
                    app_status, protocol_status = struct.unpack("!IB3x", record[:size])
                    if app_status or protocol_status:
                        raise RuntimeError(f"FastCGI request failed ({app_status}, {protocol_status})")
                    return response.decode("utf-8").replace("\r\n", "\n")
    raise RuntimeError("FastCGI response ended before FCGI_END_REQUEST")


def get_response(address, root, route, **request):
    headers, separator, body = fastcgi_request(address, root, route, **request).partition("\n\n")
    if not separator:
        raise RuntimeError(f"PHP-FPM returned no headers for {route}")
    headers = Parser().parsestr(headers, headersonly=True)
    return int(headers.get("Status", "200").split()[0]), headers, body


def verify_panel_profile(address, root):
    # This file lives only inside the disposable checkout and is reached through the local socket.
    with tempfile.NamedTemporaryFile(mode="w", suffix=".php", dir=root) as probe:
        probe.write('''<?php
header('Content-Type: application/json');
echo json_encode([
    'sapi' => PHP_SAPI,
    'version' => PHP_VERSION,
    'scope' => ini_get('open_basedir') === __DIR__ . ':/tmp',
    'sessions' => session_save_path() === __DIR__ . '/.sessions',
    'process_execution_disabled' => !function_exists('exec') && !function_exists('proc_open'),
]);
''')
        probe.flush()
        status, headers, body = get_response(address, root, "/" + Path(probe.name).name)
        runtime = json.loads(body)
        if status != 200 or "X-Powered-By" in headers or runtime["sapi"] != "fpm-fcgi" or not all(
                runtime[name] is True for name in ("scope", "sessions", "process_execution_disabled")):
            raise RuntimeError("The PHP-FPM worker did not load the Rebecca fixture restrictions")

    route = "/panel/login.php"
    status, headers, body = get_response(address, root, route)
    if status != 200 or "X-Powered-By" in headers or LOGIN_TITLE not in body or 'name="_csrf"' not in body:
        raise RuntimeError("Panel login did not render its form through the Rebecca PHP-FPM profile")
    cookies = SimpleCookie()
    for header in headers.get_all("Set-Cookie", []):
        cookies.load(header)
    session = cookies.get("PHPSESSID")
    if (session is None or not session["secure"] or not session["httponly"] or session["samesite"].lower() != "lax"
            or not re.fullmatch(r"[a-zA-Z0-9,-]+", session.value)
            or not (root / ".sessions" / f"sess_{session.value}").is_file()):
        raise RuntimeError("Panel login did not create an HTTPS session with the expected cookie attributes")

    redirect, protected_headers, _ = get_response(address, root, "/panel/index.php")
    if redirect != 303 or protected_headers.get("Location") != "login.php?next=index.php":
        raise RuntimeError("Anonymous access to the panel did not redirect within the application mount")
    return {"route": route, "status": status, "php": runtime["version"],
            "rebecca_profile": {"revision": REBECCA_REVISION, "https_session": True, "anonymous_redirect": redirect}}


def checkout_proof(channel, customer):
    fields = {"auth_date": int(time.time()), "user": json.dumps({"id": customer}, separators=(",", ":"))}
    payload = "\n".join(f"{key}={value}" for key, value in sorted(fields.items())).encode()
    fields["hash"] = hmac.digest(hmac.digest(b"WebAppData", channel["botToken"].encode(), "sha256"), payload, "sha256").hex()
    return urlencode(fields)


def verify_restored_checkout(address, root, channels):
    cases = (
        ("alpha", FIXTURE_CHECKOUT_CUSTOMER, FIXTURE_DELIVERED_INVOICE, 200, ("partial", 1250)),
        ("beta", FIXTURE_CHECKOUT_CUSTOMER, FIXTURE_BETA_INVOICE, 200, ("full", 2500)),
        ("alpha", FIXTURE_CHECKOUT_CUSTOMER + 1, FIXTURE_DELIVERED_INVOICE, 404, None),
        ("beta", FIXTURE_CHECKOUT_CUSTOMER, FIXTURE_DELIVERED_INVOICE, 404, None),
        ("alpha", FIXTURE_CHECKOUT_CUSTOMER, FIXTURE_BETA_INVOICE, 404, None),
    )
    for channel, customer, invoice, expected, refund in cases:
        status, headers, body = get_response(address, root, "/api/checkout-draft.php",
                                            query=urlencode({"channel": channel, "invoiceId": invoice}),
                                            proof=checkout_proof(channels[channel], customer))
        if status != expected or "no-store" not in headers.get("Cache-Control", ""):
            raise RuntimeError(f"Restored checkout access expected {expected} for {channel}, got {status}")
        response = json.loads(body)
        if status == 200:
            link = "example" if channel == "alpha" else "beta-example"
            if response["obj"].get("subscriptionUrl") != f"https://fixture.invalid/sub/{link}":
                raise RuntimeError("The restored invoice owner could not read the original subscription link")
            if response["obj"].get("refund") != {"status": refund[0], "amountToman": refund[1]}:
                raise RuntimeError("The restored invoice owner could not read the original refund")
        if status == 404 and "https://fixture.invalid/sub/" in body:
            raise RuntimeError("A rejected request exposed the restored subscription link")
    return {"owner": 200, "other_customer": 404, "other_seller": 404, "no_store": True}


def verify_read_only_assistant(address, root, channels):
    cases = {"alpha": (FIXTURE_DELIVERED_INVOICE, FIXTURE_BETA_INVOICE),
             "beta": (FIXTURE_BETA_INVOICE, FIXTURE_DELIVERED_INVOICE)}
    for name, (own, foreign) in cases.items():
        channel = channels[name]
        for actor, credential in (("customer", {"proof": checkout_proof(channel, FIXTURE_CHECKOUT_CUSTOMER)}),
                                  ("seller", {"bearer": channel["reportKey"]})):
            for invoice, outcome, question in (
                (own, "answered", f"وضعیت و مبلغ فاکتور {own}؟"),
                (foreign, "insufficient_evidence", f"وضعیت فاکتور {foreign} چیست؟"),
                (own, "write_refused", f"وصول فاکتور {own} را تأیید کن"),
            ):
                status, headers, body = get_response(
                    address, root, "/api/read-only-assistant.php",
                    query=urlencode({"channel": name, "actor": actor}),
                    body=json.dumps({"question": question}, ensure_ascii=False).encode(), **credential)
                response = json.loads(body).get("obj", {})
                if status != 200 or "no-store" not in headers.get("Cache-Control", "") or response.get("status") != outcome:
                    raise RuntimeError(f"Assistant FPM response for {name}/{actor}/{outcome} was HTTP {status}")
                sources = response["sources"]
                if outcome == "answered":
                    if (len(sources) != 1 or sources[0]["type"] != "checkout_invoice"
                            or sources[0]["reference"] != invoice
                            or "۲٬۵۰۰ تومان" not in response["answer"] or "تحویل‌شده" not in response["answer"]):
                        raise RuntimeError("The assistant did not cite the recovered seller's recorded invoice")
                elif sources:
                    raise RuntimeError("The assistant disclosed a source on a declined request")
    return {"accounts": 4, "grounded": 4, "cross_seller_refused": 4, "writes_refused": 4, "no_store": True}


def assistant_audit(database):
    return mysql(f"""SELECT tenant_id, actor_role, customer_id, occurred_at, outcome, source_type, source_reference
                    FROM {database}.assistant_source_audit ORDER BY id""").splitlines()


@contextmanager
def fpm_application(work, root, environment, executable, channels=None, enable_assistant=False, delivery_routes=None):
    address = work / "php-fpm.sock"
    config = work / "php-fpm.conf"
    for folder in (".sessions", ".logs", ".tmp"):
        (root / folder).mkdir(mode=0o700, exist_ok=True)
    error_log = root / ".logs/php-fpm.log"
    checkout_env = ""
    if channels is not None:
        if enable_assistant:
            environment = dict(environment, FAOXIMA_READ_ONLY_ASSISTANT="1")
            checkout_env += "env[FAOXIMA_READ_ONLY_ASSISTANT] = $FAOXIMA_READ_ONLY_ASSISTANT\n"
        environment = dict(environment, FAOXIMA_CHECKOUT_DRAFT_CHANNELS=json.dumps(channels))
        checkout_env += "env[FAOXIMA_CHECKOUT_DRAFT_CHANNELS] = $FAOXIMA_CHECKOUT_DRAFT_CHANNELS\n"
    if delivery_routes is not None:
        environment = dict(environment, FAOXIMA_CHECKOUT_DELIVERY_ROUTES=json.dumps(delivery_routes))
        checkout_env += "env[FAOXIMA_CHECKOUT_DELIVERY_ROUTES] = $FAOXIMA_CHECKOUT_DELIVERY_ROUTES\n"
    config.write_text(f"""[global]
error_log = {error_log}
[preflight]
listen = {address}
listen.mode = 0600
env[PATH] = /usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
env[MYSQL_PWD] = $MYSQL_PWD
env[YASB_BENCH_SCHEMA] = $YASB_BENCH_SCHEMA
env[YASB_BENCH_USER] = $YASB_BENCH_USER
env[YASB_BENCH_DB_HOST] = $YASB_BENCH_DB_HOST
env[http_proxy] = $http_proxy
env[https_proxy] = $https_proxy
env[no_proxy] = $no_proxy
""" + checkout_env + pool_settings(root, error_log))
    with tempfile.TemporaryFile(mode="w+") as log:
        process = subprocess.Popen([executable, "-F", "-y", str(config)], cwd=root,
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

            yield address
        finally:
            if process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait()
            address.unlink(missing_ok=True)


def checkout_channels():
    return {name: {"sellerId": seller, "botToken": f"{seller}:{secrets.token_hex(24)}",
                   "offers": {"fixture": {"target": "fixture", "finalPrice": 2500}}}
            for name, seller in (("alpha", 921), ("beta", 922))}


def fpm_login(work, root, environment, executable, verify_checkout=False, verify_assistant=False):
    channels = checkout_channels() if verify_checkout or verify_assistant else None
    if verify_assistant:
        for channel in channels.values():
            channel["reportKey"] = secrets.token_hex(32)
    with fpm_application(work, root, environment, executable, channels, verify_assistant) as address:
        web = verify_panel_profile(address, root)
        if verify_checkout:
            web['checkout_access'] = verify_restored_checkout(address, root, channels)
        if verify_assistant:
            web['assistant'] = verify_read_only_assistant(address, root, channels)
        return web


def seed_checkout(database):
    mysql(f"""USE {database}; INSERT INTO checkout_draft
        (tenant_id,customer_id,request_reference,operation_key,final_price,created_at,expires_at)
        VALUES (921,'fixture-customer','alpha-fixture-draft','getconfigafterpay|fixture',2500,4102443000,4102444800)""")
    mysql(f"""USE {database}; INSERT INTO checkout_seller_invoice (id,draft_id,issued_at)
        SELECT UNHEX('{FIXTURE_SELLER_INVOICE}'),id,4102443000 FROM checkout_draft
        WHERE tenant_id=921 AND customer_id='fixture-customer' AND request_reference='alpha-fixture-draft';
        INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at)
        VALUES (921,'fixture-payment',UNHEX('{FIXTURE_SELLER_INVOICE}'),2500,4102443001);
        INSERT INTO checkout_seller_delivery (invoice_id,state)
        VALUES (UNHEX('{FIXTURE_SELLER_INVOICE}'),'delivering');
        INSERT INTO checkout_seller_delivery_lease (invoice_id,token,expires_at)
        VALUES (UNHEX('{FIXTURE_SELLER_INVOICE}'),UNHEX('0123456789abcdef0123456789abcdef'),4102443121);
        INSERT INTO checkout_seller_delivery_intent (invoice_id,binding,service_expires_at)
        VALUES (UNHEX('{FIXTURE_SELLER_INVOICE}'),UNHEX(REPEAT('5a',32)),4102530000);
        INSERT INTO checkout_draft
        (tenant_id,customer_id,request_reference,operation_key,final_price,created_at,expires_at)
        VALUES (921,'{FIXTURE_CHECKOUT_CUSTOMER}','fixture-delivered','getconfigafterpay|fixture',2500,4102443000,4102444800);
        INSERT INTO checkout_seller_invoice (id,draft_id,issued_at)
        VALUES (UNHEX('{FIXTURE_DELIVERED_INVOICE}'),LAST_INSERT_ID(),4102443000);
        INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at)
        VALUES (921,'fixture-paid-delivery',UNHEX(REPEAT('ee',16)),2500,4102443001);
        INSERT INTO checkout_seller_delivery (invoice_id,state)
        VALUES (UNHEX(REPEAT('ee',16)),'delivered');
        INSERT INTO checkout_seller_delivery_result (invoice_id,subscription_url)
        VALUES (UNHEX(REPEAT('ee',16)),'https://fixture.invalid/sub/example');
        INSERT INTO checkout_draft
        (tenant_id,customer_id,request_reference,operation_key,final_price,created_at,expires_at)
        VALUES (922,'{FIXTURE_CHECKOUT_CUSTOMER}','fixture-delivered-beta','getconfigafterpay|fixture',2500,4102443000,4102444800);
        INSERT INTO checkout_seller_invoice (id,draft_id,issued_at)
        VALUES (UNHEX('{FIXTURE_BETA_INVOICE}'),LAST_INSERT_ID(),4102443000);
        INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at)
        VALUES (922,'fixture-paid-beta',UNHEX('{FIXTURE_BETA_INVOICE}'),2500,4102443001);
        INSERT INTO checkout_seller_delivery (invoice_id,state)
        VALUES (UNHEX('{FIXTURE_BETA_INVOICE}'),'delivered');
        INSERT INTO checkout_seller_delivery_result (invoice_id,subscription_url)
        VALUES (UNHEX('{FIXTURE_BETA_INVOICE}'),'https://fixture.invalid/sub/beta-example')""")


def verify_upgrade_data(database):
    balance = mysql(f"USE {database}; SELECT Balance FROM user WHERE id='101'")
    webhook = mysql(f"USE {database}; SELECT state, attempts, order_id FROM rialit_webhook_event WHERE event_id='{FIXTURE_WEBHOOK}'")
    draft = mysql(f"USE {database}; SELECT tenant_id,customer_id,final_price,expired_at FROM checkout_draft "
                  "WHERE request_reference='alpha-fixture-draft'")
    seller_delivery = mysql(f"""USE {database}; SELECT LOWER(HEX(i.id)), d.operation_key, j.state,
        p.tenant_id, p.payment_id, p.amount_toman, p.received_at, LOWER(HEX(lease.token)), lease.expires_at,
        LOWER(HEX(intent.binding)), intent.service_expires_at
        FROM checkout_seller_invoice AS i JOIN checkout_seller_delivery AS j ON j.invoice_id = i.id
        JOIN checkout_seller_payment AS p ON p.invoice_id = i.id
        JOIN checkout_seller_delivery_lease AS lease ON lease.invoice_id = i.id
        JOIN checkout_seller_delivery_intent AS intent ON intent.invoice_id = i.id
        JOIN checkout_draft AS d ON d.id = i.draft_id WHERE d.request_reference='alpha-fixture-draft'""")
    if balance != str(FIXTURE_BALANCE) or webhook != "pending\t0\talpha-fixture":
        raise RuntimeError(f"Upgraded wallet or queued webhook changed in {database}")
    if draft != "921\tfixture-customer\t2500\tNULL":
        raise RuntimeError(f"Seller draft changed in {database}")
    expected_delivery = (f"{FIXTURE_SELLER_INVOICE}\tgetconfigafterpay|fixture\tdelivering"
                         "\t921\tfixture-payment\t2500\t4102443001\t0123456789abcdef0123456789abcdef\t4102443121"
                         f"\t{'5a' * 32}\t4102530000")
    if seller_delivery != expected_delivery:
        raise RuntimeError(f"Seller invoice, verified payment, delivery or lease changed in {database}")
    link = mysql(f"""USE {database}; SELECT d.tenant_id, d.customer_id, j.state, result.subscription_url
        FROM checkout_seller_delivery_result AS result
        JOIN checkout_seller_delivery AS j ON j.invoice_id = result.invoice_id
        JOIN checkout_seller_invoice AS i ON i.id = j.invoice_id
        JOIN checkout_draft AS d ON d.id = i.draft_id WHERE d.request_reference='fixture-delivered'""")
    if link != f"921\t{FIXTURE_CHECKOUT_CUSTOMER}\tdelivered\thttps://fixture.invalid/sub/example":
        raise RuntimeError(f"Seller delivery result changed in {database}")


def credit_fixture(root, database):
    channels = {
        name: {"sellerId": seller, "botToken": f"{seller}:{secrets.token_hex(24)}",
               "offers": {"fixture": {"target": "fixture", "finalPrice": 2500, "wholesalePrice": wholesale}}}
        for name, seller, _, wholesale, _, _ in FINANCE_CASES
    }
    environment = dict(fixture_environment(database), FAOXIMA_CHECKOUT_DRAFT_CHANNELS=json.dumps(channels))

    def credit(*args):
        return json.loads(run(["php", "scripts/checkout-seller-credit.php", *args], cwd=root, env=environment))

    return credit


def finance_fixture(root, database, seed=False):
    credit = credit_fixture(root, database)
    if seed:
        for name, seller, invoice, wholesale, _, _ in FINANCE_CASES:
            credit("configure", name, "6000", "active")
            mysql(f"""USE {database};
                UPDATE checkout_draft SET wholesale_toman = {wholesale}
                WHERE id = (SELECT draft_id FROM checkout_seller_invoice WHERE id = UNHEX('{invoice}'));
                INSERT INTO checkout_seller_credit_hold (invoice_id,tenant_id,amount_toman,state,updated_at)
                VALUES (UNHEX('{invoice}'),{seller},{wholesale},'captured',4102443002);
                UPDATE checkout_seller_credit SET outstanding_toman={wholesale} WHERE tenant_id={seller};
            """)
        credit("settle", "alpha", "fixture-seller-settlement", "1600")
        credit("configure", "alpha", "6000", "suspended")

    evidence = {}
    for name, _, invoice, wholesale, refund_amount, payment in FINANCE_CASES:
        refund = credit("refund", name, invoice, payment, "fixture-refund", str(refund_amount))
        if refund["status"] != ("recorded" if seed else "replayed"):
            raise RuntimeError(f"Refund did not have the expected replay behavior for {name}")
        statement = credit("statement", name)["statement"]
        alpha = name == "alpha"
        expected = {"capturedToman": wholesale, "settledToman": 1600 if alpha else 0,
                    "refundedWholesaleToman": 800 if alpha else 1100, "prepaidToman": 800 if alpha else 0,
                    "outstandingToman": 0, "reservedToman": 0, "availableToman": 6000, "suspended": alpha, "reconciled": True}
        if any(statement.get(key) != value for key, value in expected.items()):
            raise RuntimeError(f"Finance statement changed for {name}")
        evidence[name] = {**expected, "refundedRetailToman": refund_amount, "receiptReplay": refund["status"]}
    return evidence


def growth_fixture(root, database, mode, clock):
    try:
        return json.loads(run(["php", "docs/recovery/benchmark/release-seller-growth.php", mode, str(clock)],
                              cwd=root, env=fixture_environment(database)))
    except subprocess.CalledProcessError as error:
        raise RuntimeError(f"Seller growth fixture {mode} failed: {error.stderr.strip()}") from error


def recover_upgrade(repo, work, current, source, candidate, fpm, installed, prior=None, periods=None, growth_clock=None,
                    assistant=False):
    if prior is None:
        rollback, previous = ROLLBACK, work / "rollback"
        archive(repo, rollback, previous)
    else:
        rollback, previous = prior
    restored, rollback_db = f"{source}_restored", f"{source}_rollback"
    database = installed["database"]
    expected_audit = assistant_audit(source) if assistant else None
    with schema(restored), schema(rollback_db):
        recovered = rehearse_snapshot(current, previous, source, restored, rollback_db, seed_action="seed-installed")
        paths = {}
        restored_finance = {}
        checkout_access = None
        for role, name, revision in (("rollback", rollback_db, previous), ("restored", restored, current)):
            verify_upgrade_data(name)
            environment = fixture_environment(name)
            # Use the same read-only catalog reader as the installation report for both restored schemas.
            evidence = json.loads(run(["php", "scripts/release-evidence.php"], cwd=current, env=environment))
            check_assistant = assistant and role == "restored"
            if assistant and assistant_audit(name) != expected_audit:
                raise RuntimeError(f"The {role} copy lost assistant source audit records")
            web = fpm_login(work, revision, environment, fpm, verify_checkout=role == "restored",
                            verify_assistant=check_assistant)
            if role == "restored":
                checkout_access = web.pop("checkout_access")
                if check_assistant:
                    restored_assistant = web.pop("assistant")
                    audit_after = assistant_audit(name)
                    if (restored_assistant != installed["assistant"] or audit_after[:len(expected_audit)] != expected_audit
                            or len(audit_after) - len(expected_audit) != 12):
                        raise RuntimeError("The restored assistant did not preserve its audit or append new records")
            if evidence["database"] != database or web != installed["web"]:
                raise RuntimeError(f"{role} catalog or panel differs from the upgraded installation")
            paths[role] = {"catalog_sha256": evidence["database"]["catalog_sha256"], "web": web,
                           "wallet_balance": FIXTURE_BALANCE, "pending_webhooks": 1}
            restored_finance[role] = finance_fixture(revision if periods is not None else current, name)
        verify_upgrade_data(source)

        if periods is not None:
            restored_periods = verify_seller_periods(work, credit_fixture(current, restored), periods)
        if growth_clock is not None:
            verify_seller_periods(work, credit_fixture(previous, rollback_db), periods)
            restored_growth = growth_fixture(current, restored, "replay", growth_clock)
            if restored_growth != installed["seller_growth"]:
                raise RuntimeError("Seller growth reports changed after recovery")
    result = {"candidate": candidate, "rollback": rollback, "ci_run": ci_run(), **recovered,
              "installed_paths": paths, "restored_checkout_access": checkout_access, "restored_seller_finance": restored_finance}
    if periods is not None:
        result["restored_seller_periods"] = restored_periods
    if growth_clock is not None:
        result["restored_seller_growth"] = restored_growth
        result["rollback_preserved_seller_closes"] = True
    if assistant:
        result["restored_assistant"] = restored_assistant
        result["assistant_audit"] = {"restored_original": len(expected_audit), "new_after_restore": 12,
                                     "rollback_copy_preserved": True}
    return result


def preflight(repo, baseline, candidate, fpm, recovery_output=None, seller_periods=False, seller_growth=False,
              assistant=False):
    if set(mysql("SHOW DATABASES").splitlines()) - SYSTEM_SCHEMAS:
        raise RuntimeError("Use a disposable loopback database with only system schemas")
    suffix = secrets.token_hex(4)
    clean_db, upgrade_db = f"yasb_clean_{suffix}", f"yasb_receipt_rehearsal_{suffix}_upgrade"
    with tempfile.TemporaryDirectory(prefix="yasb-release-") as temporary, schema(clean_db), schema(upgrade_db):
        work = Path(temporary)
        old, new = work / "baseline", work / "candidate"
        archive(repo, baseline, old)
        archive(repo, candidate, new)

        upgrade_env = fixture_environment(upgrade_db)
        run(["php", "table.php"], cwd=old, env=upgrade_env)
        mysql(f"USE {upgrade_db}; INSERT INTO user (id,username,Balance,agent) VALUES ('101','fixture',{FIXTURE_BALANCE},'f')")
        mysql(f"""USE {upgrade_db}; INSERT INTO rialit_webhook_event (event_id,event_type,order_id,token,payload)
            VALUES ('{FIXTURE_WEBHOOK}','payment.paid','alpha-fixture','FixtureToken','{{}}')""")
        if seller_periods:
            # The credit accounts, refunds and settlement must already exist before the upgrade.
            seed_checkout(upgrade_db)
            finance_fixture(old, upgrade_db, seed=True)
            pin_fixture_dates(upgrade_db)
        evidence = {}
        upgraded_periods = None
        growth_clock = None
        baseline_growth = None
        if seller_growth:
            growth_tables = mysql(f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{upgrade_db}' "
                                  "AND TABLE_NAME IN ('checkout_funnel_entry','checkout_campaign_consent',"
                                  "'checkout_campaign','checkout_campaign_member','checkout_loyalty_entry')")
            if growth_tables != ("5" if assistant else "0"):
                raise RuntimeError("The growth tables did not match the upgrade baseline")
            upgraded_periods = close_seller_periods(work, credit_fixture(old, upgrade_db))
            growth_clock = int(time.time())
            if assistant:
                if mysql(f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{upgrade_db}' "
                         "AND TABLE_NAME = 'assistant_source_audit'") != "0":
                    raise RuntimeError("The 2.5 baseline already contains an assistant audit table")
                baseline_growth = growth_fixture(old, upgrade_db, "seed", growth_clock)
        for path, environment in (("clean", fixture_environment(clean_db)), ("upgrade", upgrade_env), ("replay", upgrade_env)):
            report = release_cli(new, environment)
            if path != "clean" and report["database"] != evidence["clean"]["database"]:
                raise RuntimeError(f"Database catalog differed after {path}")
            if path == "upgrade" and not seller_periods:
                seed_checkout(upgrade_db)
            if path != "clean":
                verify_upgrade_data(upgrade_db)
                report["seller_finance"] = finance_fixture(new, upgrade_db, seed=path == "upgrade" and not seller_periods)
            if seller_periods:
                if path == "clean":
                    seed_checkout(clean_db)
                    report["seller_finance"] = finance_fixture(new, clean_db, seed=True)
                    pin_fixture_dates(clean_db)
                    report["seller_periods"] = summarize_seller_periods(close_seller_periods(work, credit_fixture(new, clean_db)))
                elif path == "upgrade" and upgraded_periods is None:
                    upgraded_periods = close_seller_periods(work, credit_fixture(new, upgrade_db))
                    report["seller_periods"] = summarize_seller_periods(upgraded_periods)
                else:
                    report["seller_periods"] = verify_seller_periods(work, credit_fixture(new, upgrade_db), upgraded_periods)
                if report["seller_periods"] != evidence.get("clean", report)["seller_periods"]:
                    raise RuntimeError(f"Seller closing balances differ after {path}")
            if growth_clock is not None:
                mode = "replay" if path == "replay" or (assistant and path == "upgrade") else "seed"
                report["seller_growth"] = growth_fixture(new, environment["YASB_BENCH_SCHEMA"], mode, growth_clock)
                expected_growth = baseline_growth if assistant else evidence.get("clean", report)["seller_growth"]
                if report["seller_growth"] != expected_growth:
                    raise RuntimeError(f"Seller growth reports changed after {path}")
            report["web"] = fpm_login(work, new, environment, fpm, verify_assistant=assistant)
            if report["php"]["version"] != report["web"]["php"]:
                raise RuntimeError(f"PHP CLI and FPM versions differed after {path}")
            if assistant:
                report["assistant"] = report["web"].pop("assistant")
                if len(assistant_audit(environment["YASB_BENCH_SCHEMA"])) != (24 if path == "replay" else 12):
                    raise RuntimeError(f"Assistant audit did not survive or receive new records after {path}")
            evidence[path] = report
        result = {"baseline": baseline, "candidate": candidate, "ci_run": ci_run(),
                  "fixture_wallet_balance": FIXTURE_BALANCE, "paths": evidence}
        if recovery_output is not None:
            recovery = recover_upgrade(repo, work, new, upgrade_db, candidate, fpm, evidence["replay"],
                                       (baseline, old) if seller_periods else None, upgraded_periods, growth_clock, assistant)
            recovery_output.write_text(json.dumps(recovery, indent=2) + "\n")
            result["recovery_snapshot_sha256"] = recovery["snapshot_sha256"]
        return result


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True, type=Path)
    parser.add_argument("--candidate", default="HEAD")
    parser.add_argument("--baseline", default=BASELINE)
    parser.add_argument("--php-fpm", default="php-fpm8.3")
    parser.add_argument("--recovery-output", type=Path, help="Write full recovery evidence from the upgraded fixture")
    parser.add_argument("--seller-periods", action="store_true", help="Carry 2.3 seller data into the candidate and verify stored closes")
    parser.add_argument("--seller-growth", action="store_true", help="Carry stored 2.4 closes and verify 2.5 growth data through recovery")
    parser.add_argument("--assistant", action="store_true", help="Verify 2.6 assistant access and audit from the accepted 2.5 baseline")
    args = parser.parse_args()
    if os.getuid() == 0:
        parser.error("Run the PHP-FPM fixture as an unprivileged user")
    if "MYSQL_PWD" not in os.environ:
        parser.error("MYSQL_PWD is required for the disposable database")
    if args.seller_periods and args.recovery_output is None:
        parser.error("--seller-periods requires --recovery-output")
    if args.seller_growth and not args.seller_periods:
        parser.error("--seller-growth requires --seller-periods")
    repo = args.repo.resolve()
    prefix = ["git", "-C", str(repo), "rev-parse", "--verify", "--end-of-options"]
    baseline = run([*prefix, args.baseline + "^{commit}"]).strip()
    candidate = run([*prefix, args.candidate + "^{commit}"]).strip()
    if args.assistant and (baseline != ASSISTANT_BASELINE or not args.seller_growth):
        parser.error("--assistant requires --seller-growth and the accepted 2.5 baseline")
    print(json.dumps(preflight(repo, baseline, candidate, args.php_fpm, args.recovery_output,
                               args.seller_periods, args.seller_growth, args.assistant), indent=2))
