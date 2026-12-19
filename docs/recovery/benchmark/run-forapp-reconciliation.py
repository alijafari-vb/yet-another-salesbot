"""Exercise a real Forapp reconciliation from webhook to admin decision on a disposable database."""

import argparse
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import re
import secrets
import tempfile
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, ProxyHandler, Request, build_opener

from rialit_incident import ports, process, require
from run import SYSTEM_SCHEMAS, archive_checkout, mysql, prepare_config, run, schema


DATABASE = "yasb_forapp_rehearsal"
ORDER = "fixture-forapp-order"
EVENT = "fixture-forapp-deposit"
OWNER = "fixture-reviewer"
PEER = "fixture-shift-peer"
DECISION = "فاکتور و واریز تطبیق داده شد. مبلغ واریز ۲۰۰ تومان کمتر است."


def seed(root, env):
    code = """
require 'src/bootstrap.php';
require 'config.php';
$admin = $pdo->prepare("INSERT INTO admin (id_admin, rule, username, password, password_hash) VALUES (?, 'administrator', ?, '', ?)");
$hash = password_hash(getenv('YASB_FIXTURE_LOGIN'), PASSWORD_DEFAULT);
$admin->execute(['971', 'fixture-reviewer', $hash]);
$admin->execute(['972', 'fixture-shift-peer', $hash]);
if (!Faoxima\\Payments\\Receipts\\Settings::settingSet($pdo, 'sbv_api_key', getenv('YASB_FIXTURE_BANK_KEY'))) {
    throw new RuntimeException('Fixture bank key could not be stored');
}
$order = Faoxima\\Payments\\Receipts\\ReceiptOrders::prepare($pdo, 'fixture-forapp-order', '101', 60000);
if (empty($order['ok'])) {
    throw new RuntimeException('Fixture invoice could not be reserved');
}
echo $order['payment']['payable_rial'];
"""
    mysql(f"USE {DATABASE}; INSERT INTO user (id,username,Balance,agent) VALUES ('101','fixture',0,'f');"
          f"INSERT INTO Payment_report (id_user,id_order,time,price,Payment_Method,payment_Status,id_invoice,source) "
          f"VALUES ('101','{ORDER}',UNIX_TIMESTAMP(),60000,'cart to cart','Unpaid','wallet','bot');"
          "UPDATE setting SET Channel_Report=''")
    return int(run(["php", "-r", code], cwd=root, env=env))


class Panel:
    def __init__(self, base):
        self.base = base
        self.client = build_opener(ProxyHandler({}), HTTPCookieProcessor(CookieJar()))

    def get(self, path):
        return self.request(path)

    def request(self, path, body=None, headers=None):
        request = Request(self.base + path, data=body, headers=headers or {})
        with self.client.open(request, timeout=15) as response:
            return response.read().decode()

    def post(self, path, source, **fields):
        token = re.search(r'name="_csrf" value="([^"]+)"', source)
        require(token is not None, f"Protected form missing on {path}")
        return self.request(path, urlencode({**fields, "_csrf": token[1]}).encode(), {"Origin": self.base})

    def login(self, username, password):
        login = "/panel/login.php?next=forapp.php"
        self.post(login, self.get(login), username=username, password=password, login="1")
        require("مدیریت پرداخت‌های فوراپ" in self.get("/panel/forapp.php"), "Admin login did not reach the Forapp panel")


def exercise(base, login, bank_key, payable):
    bank = Panel(base)
    received = payable - 2000

    def send_deposit():
        event = json.dumps({"id": EVENT, "test": False, "is_deposit": True, "amount": received,
                            "unit": "rial", "bank": "synthetic", "code": "fixture-statement"})
        return json.loads(bank.request("/payment/forapp.php", event.encode(), {
            "Content-Type": "application/json", "X-API-Key": bank_key, "Idempotency-Key": EVENT,
        }))

    incoming = send_deposit()
    require(incoming.get("ok") and incoming["payment"]["status"] == "unmatched", f"Fixture was not detected: {incoming}")
    deposit = int(incoming["id"])
    reviewer, other = Panel(base), Panel(base)
    reviewer.login(OWNER, login)
    other.login(PEER, login)
    deposit_page = f"tab=deposits&deposit={deposit}"
    order_page = f"tab=receipts&order={ORDER}"
    route = "/panel/forapp.php"

    def view(agent, page):
        return agent.get(f"{route}?{page}")

    def act(agent, page, action, **fields):
        return agent.post(route, view(agent, page), _fx_action=action, _keep_qs=page, deposit_id=deposit, **fields)

    listing = view(reviewer, "tab=deposits")
    require(f'data-detail-title="واریز {deposit}"' in listing, "The webhook discrepancy was not listed in the review queue")
    detail = view(reviewer, deposit_page)
    require('value="assign_review"' in detail and ORDER in detail and "200 تومان کمتر" in detail,
            "The deposit does not show its estimated match and the amount difference")

    require("مسئولیت بررسی واریز برای شما ثبت شد" in act(reviewer, deposit_page, "assign_review"), "Assignment failed")
    require("مسئولیت بررسی واریز برای شما ثبت شد" in act(reviewer, deposit_page, "assign_review"), "Assignment replay failed")
    require("اپراتور دیگری" in act(other, deposit_page, "assign_review"), "The second admin took an assigned review")
    require("اپراتور دیگری" in act(other, deposit_page, "link_payment", id_order=ORDER), "The second admin linked an assigned review")
    require('value="delete_deposit"' not in view(reviewer, deposit_page), "Cleanup remains offered during review")
    require("قابل حذف نیست" in act(reviewer, deposit_page, "delete_deposit"), "Cleanup removed an unresolved deposit")
    require("به پرداخت متصل شد" in act(reviewer, deposit_page, "link_payment", id_order=ORDER), "The reviewer could not link the evidence")
    require("اپراتور دیگری" in act(other, order_page, "reject", id_order=ORDER, reason=DECISION), "The second admin finalized the review")
    require("رد شد" in act(reviewer, order_page, "reject", id_order=ORDER, reason=DECISION), "The reviewed payment was not rejected")
    require("قبلاً رد شده بود" in act(reviewer, order_page, "reject", id_order=ORDER, reason="دلیل بازپخش"), "Decision replay was not recognized")
    replay = send_deposit()
    require(replay.get("status") == "duplicate" and int(replay["id"]) == deposit, "Webhook replay lost the original deposit")
    require(DECISION in view(reviewer, deposit_page), "The original financial decision is no longer visible")

    payment = mysql(f"USE {DATABASE}; SELECT payment_Status, dec_not_confirmed, COALESCE(direct_payment_done,0) FROM Payment_report "
                    f"WHERE id_order='{ORDER}'").split("\t")
    bank_row = mysql(f"USE {DATABASE}; SELECT state, amount_rial, reviewed_by, note, CASE WHEN payload IS NULL THEN 0 ELSE 1 END "
                     f"FROM card_sms_deposit WHERE event_id='{EVENT}'").split("\t")
    counts = mysql(f"USE {DATABASE}; SELECT (SELECT COUNT(*) FROM card_sms_deposit), (SELECT COUNT(*) FROM wallet_ledger),"
                   "(SELECT Balance FROM user WHERE id='101')").split("\t")
    require(payment == ["reject", DECISION, "0"] and bank_row == ["reviewed_rejected", str(received), OWNER, DECISION, "1"]
            and counts == ["1", "0", "0"], "The stored decision, bank evidence, or zero financial effects did not reconcile")
    fields = ("action", "actor", "outcome", "expected_rial", "received_rial", "reason", "utc_epoch")
    rows = mysql(f"USE {DATABASE}; SELECT action,actor,outcome,COALESCE(expected_rial,0),COALESCE(received_rial,0),"
                 f"COALESCE(reason,''),created_at FROM card_sms_audit WHERE deposit_id={deposit} AND action IN "
                 "('deposit_review_assigned','admin_link','admin_reject','deposit_deleted') ORDER BY id").splitlines()
    audit = [dict(zip(fields, row.split("\t"))) for row in rows]
    require([a["action"] for a in audit] == ["deposit_review_assigned", "admin_link", "admin_reject"]
            and all(a["actor"] == OWNER for a in audit) and audit[-1]["reason"] == DECISION
            and [int(audit[-1][key]) for key in ("expected_rial", "received_rial")] == [payable, received],
            "The recorded assignment, link, and decision did not match the operator workflow")
    return {"detection": incoming["payment"]["status"], "expected_rial": payable, "received_rial": received,
            "difference_rial": payable - received, "deposit_state": bank_row[0], "payment_state": payment[0],
            "deposit_rows": 1, "wallet_credits": 0, "wallet_balance_toman": 0, "cleanup_blocked": True,
            "second_admin_blocked": True, "webhook_replay": replay["status"], "decision_replay": "original_preserved", "audit": audit}


def measure(repo, revision):
    require(not (set(mysql("SHOW DATABASES").splitlines()) - SYSTEM_SCHEMAS), "Use a dedicated database instance")
    proxy = "http://127.0.0.1:1"
    env = dict(os.environ, YASB_BENCH_SCHEMA=DATABASE, YASB_BENCH_USER="root", YASB_BENCH_DB_HOST="127.0.0.1",
               YASB_FIXTURE_LOGIN=secrets.token_hex(16), YASB_FIXTURE_BANK_KEY=secrets.token_hex(16),
               http_proxy=proxy, https_proxy=proxy, HTTP_PROXY=proxy, HTTPS_PROXY=proxy, ALL_PROXY=proxy,
               no_proxy="127.0.0.1", NO_PROXY="127.0.0.1")
    with tempfile.TemporaryDirectory(prefix="yasb-forapp-") as temp, schema(DATABASE):
        work = Path(temp)
        root = work / "app"
        archive_checkout(repo, revision, root)
        prepare_config(root)
        run(["php", "table.php"], cwd=root, env=env)
        payable = seed(root, env)
        (port,) = ports(1)
        address = f"127.0.0.1:{port}"
        sessions = work / "sessions"
        sessions.mkdir(mode=0o700)
        command = ["php", "-d", f"session.save_path={sessions}", "-S", address, "-t", str(root)]
        with process(work, command, port, "/panel/login.php", env):
            result = exercise(f"http://{address}", env["YASB_FIXTURE_LOGIN"], env["YASB_FIXTURE_BANK_KEY"], payable)
    return {"candidate": revision, "database": mysql("SELECT VERSION()"), "php": run(["php", "-r", "echo PHP_VERSION;"]), **result}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True, type=Path)
    parser.add_argument("--ref", default="HEAD")
    args = parser.parse_args()
    repo = args.repo.resolve()
    revision = run(["git", "-C", str(repo), "rev-parse", "--verify", "--end-of-options", args.ref + "^{commit}"]).strip()
    print(json.dumps(measure(repo, revision), ensure_ascii=False, indent=2))
