"""Exercise the fixed release with synthetic checkout and Rialit traffic on a disposable database."""

import argparse
from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor
import contextlib
import hmac
import json
from math import ceil
import os
from pathlib import Path
import runpy
import secrets
import shutil
import subprocess
import sys
import tempfile
import threading
import time
from urllib.parse import urlencode

from run import STATEMENT_COUNTERS, SYSTEM_SCHEMAS, mysql, mysql_command, run, schema, summary
from rialit_incident import require


HERE = Path(__file__).resolve().parent
PREFLIGHT = runpy.run_path(str(HERE / 'run-release-preflight.py'))
RIALIT = runpy.run_path(str(HERE / 'run-rialit-paid.py'))
RIALIT_ROUTE = '/payment/rialit.php'
CHECKOUT_ROUTE = '/api/checkout-draft.php'
TIERS = {1000: (24, 1), 10000: (60, 6), 100000: (120, 12)}
LIMITS = {'p95_ingress_ms': 500, 'p95_checkout_ms': 500, 'max_queue_age_seconds': 300,
          'queue_recovery_seconds': 60, 'http_errors': 0, 'financial_mismatches': 0}
RIALIT_AMOUNT = 60000


def sql(database, statement):
    return mysql(f'USE {database};\n{statement}')


def counters():
    names = ','.join(f"'{name}'" for name in STATEMENT_COUNTERS)
    rows = mysql(f'SHOW GLOBAL STATUS WHERE Variable_name IN ({names})').splitlines()
    require(len(rows) == len(STATEMENT_COUNTERS), 'Missing SQL status counters')
    return sum(int(row.split('\t')[1]) for row in rows)


@contextlib.contextmanager
def sample_processes():
    """Measure host-visible PHP and database processes in the dedicated test profile."""
    previous, ticks, peak = {}, Counter(), Counter()
    stop = threading.Event()
    clock = os.sysconf('SC_CLK_TCK')
    page_size = os.sysconf('SC_PAGE_SIZE')

    def sample(initial=False):
        totals = Counter()
        for path in Path('/proc').glob('[0-9]*/stat'):
            try:
                before, after = path.read_text().rsplit(')', 1)
                name = before.split('(', 1)[1]
                fields = after.split()
                if name in ('mariadbd', 'mysqld'):
                    group = 'database'
                elif name.startswith('php'):
                    group = 'php'
                else:
                    continue
                if fields[0] == 'Z':
                    continue
                totals[group] += int(fields[21]) * page_size
                cpu = int(fields[11]) + int(fields[12])
                identity = (path.parent.name, fields[19])
                # Exclude CPU spent before the phase by processes already running.
                ticks[group] += max(0, cpu - previous.get(identity, cpu if initial else 0))
                previous[identity] = cpu
            except (OSError, ValueError, IndexError):
                continue
        for group, value in totals.items():
            peak[group] = max(peak[group], value)

    sample(initial=True)

    def poll():
        while not stop.wait(.1):
            sample()

    result = {}
    thread = threading.Thread(target=poll)
    thread.start()
    try:
        yield result
    finally:
        stop.set()
        thread.join()
        sample()
        result.update({name: {'observed_cpu_seconds': round(ticks[name] / clock, 3),
                              'peak_combined_rss_mib': round(value / 2**20, 2)} for name, value in peak.items()})


def install_history(database, customers, active):
    digits = ' UNION ALL '.join(f'SELECT {n} AS n' for n in range(10))
    sql(database, f"""
        CREATE TEMPORARY TABLE history (n INT PRIMARY KEY);
        INSERT INTO history SELECT a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n
            FROM ({digits}) a CROSS JOIN ({digits}) b CROSS JOIN ({digits}) c CROSS JOIN ({digits}) d CROSS JOIN ({digits}) e
            WHERE a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n < {customers};
        SET @past = UNIX_TIMESTAMP() - 172800;
        INSERT INTO user (id,username,Balance,agent)
            SELECT CAST(10000000+n AS CHAR),CONCAT('load-fixture-',n),60000,'f' FROM history;
        INSERT INTO user (id,username,Balance,agent) VALUES ('101','load-wallet',0,'f');
        INSERT INTO checkout_draft (id,tenant_id,customer_id,request_reference,operation_key,final_price,created_at,expires_at,expired_at)
            SELECT n+1,921+MOD(n,2),CAST(10000000+n AS CHAR),'load-history','getconfigafterpay|fixture',2500,@past,@past+1800,@past+1800
            FROM history ORDER BY n;
        INSERT INTO checkout_seller_invoice (id,draft_id,issued_at)
            SELECT UNHEX(LPAD(HEX(n+1),32,'0')),n+1,@past FROM history ORDER BY n;
        INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at)
            SELECT UNHEX(LPAD(HEX(n+1),32,'0')),'delivered',@past FROM history ORDER BY n;
        INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at)
            SELECT 921+MOD(n,2),CONCAT('load-history-',n),UNHEX(LPAD(HEX(n+1),32,'0')),2500,@past FROM history ORDER BY n;
        INSERT INTO Payment_report (id_user,id_order,time,price,Payment_Method,payment_Status,id_invoice,direct_payment_done)
            SELECT CAST(10000000+n AS CHAR),CONCAT('load-history-',n),@past,60000,'rialit','paid','wallet',1 FROM history ORDER BY n;
        INSERT INTO wallet_ledger (id_user,direction,amount,balance_after,category,id_order,created_at)
            SELECT CAST(10000000+n AS CHAR),'credit',60000,60000,'rialit',CONCAT('load-history-',n),FROM_UNIXTIME(@past) FROM history ORDER BY n;
        INSERT INTO rialit_webhook_event (event_id,event_type,order_id,state,received_at,processed_at)
            SELECT CONCAT('load-history-',n),'payment.paid',CONCAT('load-history-',n),'completed',@past,@past+1 FROM history ORDER BY n;
        INSERT INTO Payment_report (id_user,id_order,time,price,Payment_Method,payment_Status,id_invoice,rialit_token,rialit_payer_id)
            SELECT '101',CONCAT('bench-order-',n),UNIX_TIMESTAMP(),60000,'rialit','Unpaid','wallet',CONCAT('Fixture',n),101
            FROM history WHERE n < {active} ORDER BY n;
        DELETE FROM PaySetting WHERE NamePay IN ('rialit_trusted_ips','rialit_trusted_proxies','apirialit','chashbackrialit');
        INSERT INTO PaySetting (NamePay,ValuePay) VALUES
            ('rialit_trusted_ips','127.0.0.1'),('rialit_trusted_proxies',''),('apirialit','test-fixture'),('chashbackrialit','0');
        UPDATE setting SET Channel_Report='';
    """)
    return counts(database, 'SELECT COUNT(*) FROM `user` WHERE id <> \'101\'', 'SELECT COUNT(*) FROM checkout_draft',
                  "SELECT COUNT(*) FROM Payment_report WHERE id_order LIKE 'load-history-%'",
                  "SELECT COUNT(*) FROM rialit_webhook_event WHERE state='completed'")


def counts(database, *queries):
    return list(map(int, sql(database, 'SELECT ' + ','.join(f'({query})' for query in queries)).split('\t')))


class Workload:
    def __init__(self, address, root, channels):
        self.address, self.root, self.channels = address, root, channels
        self.samples, self.errors, self.statuses = defaultdict(list), Counter(), Counter()
        self.lock = threading.Lock()

    def request(self, name, route, expected=200, **request):
        start = time.monotonic()
        status = None
        try:
            status, headers, body = PREFLIGHT['get_response'](self.address, self.root, route, **request)
            if status != expected:
                raise RuntimeError(f'expected HTTP {expected}, got {status}')
            if route == RIALIT_ROUTE:
                require(body.strip() == 'ok' and headers.get('Cache-Control') == 'no-store, max-age=0',
                        'Unexpected Rialit acknowledgement')
                return True
            if route == CHECKOUT_ROUTE and expected == 200:
                require('no-store' in headers.get('Cache-Control', ''), 'Checkout response can be cached')
                return json.loads(body)['obj']
            return True
        except (RuntimeError, ValueError, OSError, KeyError) as error:
            with self.lock:
                self.errors[f'{name}: {type(error).__name__} (status={status})'] += 1
            return None
        finally:
            with self.lock:
                self.samples[name].append((time.monotonic() - start) * 1000)
                self.statuses[f'{name}: {status}'] += 1

    def ingress(self, number, event_id):
        return self.request('rialit_ingress', RIALIT_ROUTE, body=json.dumps({'event_id': event_id, 'type': 'payment.paid',
            'data': {'id': f'Fixture{number}', 'order_id': f'bench-order-{number}'}}).encode())

    def checkout(self, number, name, operation, other=False, expected=200, **fields):
        channel = self.channels[name]
        customer = 10000000 + number // 2 + int(other)
        request = {'query': urlencode({'channel': name, **(fields if operation == 'read' else {})})}
        if operation != 'read':
            raw = json.dumps(fields, separators=(',', ':')).encode()
            request['body'] = raw
        if operation == 'payment':
            request['query'] += '&event=payment'
            request['payment_signature'] = hmac.digest(bytes.fromhex(channel['paymentSigningKey']),
                f'yasb.checkout.payment.v1\n{name}\n'.encode() + raw, 'sha256').hex()
        else:
            request['proof'] = PREFLIGHT['checkout_proof'](channel, customer)
        return self.request(f'checkout_{operation}', CHECKOUT_ROUTE, expected=expected, **request)

    def report(self, name):
        tenant = self.channels[name]
        query = {'channel': name, 'export': 'seller-invoices'}
        page = self.request('checkout_seller_report', CHECKOUT_ROUTE, query=urlencode(query), bearer=tenant['reportKey'])
        if not (page and len(page['invoices']) == 100 and page['next'] == page['invoices'][-1]['invoiceId']):
            return False
        query['after'] = page['next']
        next_page = self.request('checkout_seller_report', CHECKOUT_ROUTE, query=urlencode(query), bearer=tenant['reportKey'])
        other = 'beta' if name == 'alpha' else 'alpha'
        wrong_scope = self.request('checkout_seller_report', CHECKOUT_ROUTE,
            query=urlencode(query | {'channel': other}), bearer=self.channels[other]['reportKey'], expected=404)
        if not (next_page and len(next_page['invoices']) == 100 and wrong_scope):
            return False
        items = [*page['invoices'], *next_page['invoices']]
        return (len({item['invoiceId'] for item in items}) == 200 and
                all((int(item['customerId']) - 10000000) % 2 == tenant['sellerId'] - 921 for item in items))

    def pair(self, number):
        name, other = ('alpha', 'beta') if number % 2 == 0 else ('beta', 'alpha')
        reference, event_id = f'load-live-{number//2}', f'load-event-{number}'
        self.ingress(number, event_id)
        quote = self.checkout(number, name, 'quote', requestReference=reference, offer='fixture')
        self.ingress(number, event_id)
        if number % 4 == 0:
            self.ingress(number, f'load-repeat-{number}')
        quote2 = self.checkout(number, name, 'quote', requestReference=reference, offer='fixture')
        if not (quote == quote2 and quote and quote['finalPrice'] == 2500):
            return False
        invoice = self.checkout(number, name, 'invoice', draftId=quote['draftId'])
        invoice2 = self.checkout(number, name, 'invoice', draftId=quote['draftId'])
        if not (invoice and invoice2 and invoice['invoiceId'] == invoice2['invoiceId']
                and all(item['finalPrice'] == 2500 and item['status'] in ('awaiting_payment', 'ready_for_delivery')
                        for item in (invoice, invoice2))):
            return False
        invoice_id = invoice['invoiceId']
        inputs = {'invoiceId': invoice_id, 'amountToman': 2500, 'paymentId': reference}
        received = self.checkout(number, name, 'payment', **inputs)
        replayed = self.checkout(number, name, 'payment', **inputs)
        owner = self.checkout(number, name, 'read', invoiceId=invoice_id)
        wrong_seller = self.checkout(number, other, 'read', invoiceId=invoice_id, expected=404)
        wrong_customer = self.checkout(number, name, 'read', other=True, invoiceId=invoice_id, expected=404)
        report_ok = self.report(name) if number % 8 in (2, 3) else True
        return bool(received == replayed == {'invoiceId': invoice_id, 'status': 'ready_for_delivery'}
                    and owner and owner['status'] == 'ready_for_delivery' and wrong_seller and wrong_customer and report_ok)


def queue_state(database):
    row = sql(database, "SELECT COUNT(*),COALESCE(MAX(UNIX_TIMESTAMP()-received_at),0),COALESCE(SUM(attempts),0) "
                        "FROM rialit_webhook_event WHERE state IN ('pending','retry')")
    return dict(zip(('open', 'oldest_age_seconds', 'attempts'), map(int, row.split('\t'))))


def drain_queue(root, env, database):
    command = ['php', 'load-worker.php']
    queued = queue_state(database)
    blocked = json.loads(run([*command, 'block'], cwd=root, env=env))
    blocked_state = queue_state(database)
    require(blocked['batch'] == {'processed': 0, 'completed': 0, 'retry': 0, 'failed': 0, 'deferred': 1}
            and blocked['notifications'] == 0 and blocked_state['open'] == queued['open']
            and blocked_state['attempts'] == queued['attempts'], 'Quota block altered business data or queue attempts')
    oldest, stats, timings, raised = queued['oldest_age_seconds'], Counter(), [], 0
    start = time.monotonic()
    while True:
        batch = json.loads(run(command, cwd=root, env=env))
        timings.append(batch['worker_ms'])
        stats.update(batch['batch'])
        raised += batch['notifications']
        state = queue_state(database)
        oldest = max(oldest, state['oldest_age_seconds'])
        if state['open'] == 0 or time.monotonic() - start >= LIMITS['queue_recovery_seconds']:
            break
        if batch['batch']['deferred']:
            time.sleep(.25)
        elif batch['batch']['processed'] == 0:
            break
    terminal_age = int(sql(database, "SELECT COALESCE(MAX(processed_at-received_at),0) FROM rialit_webhook_event "
        "WHERE state='completed' AND (event_id LIKE 'load-event-%' OR event_id LIKE 'load-repeat-%')"))
    return {'blocked_preserved_queue': True, 'worker_batches': len(timings), 'batch_ms': summary(timings),
            'worker': dict(stats), 'notifications': raised, 'after': state,
            'max_observed_age_seconds': max(oldest, terminal_age), 'recovery_seconds': round(time.monotonic() - start, 3)}


def balances(database):
    return counts(database,
        "SELECT COUNT(*) FROM checkout_draft WHERE request_reference LIKE 'load-live-%'",
        "SELECT COUNT(*) FROM checkout_seller_payment WHERE payment_id LIKE 'load-live-%'",
        "SELECT COALESCE(SUM(amount_toman),0) FROM checkout_seller_payment WHERE payment_id LIKE 'load-live-%'",
        "SELECT COUNT(*) FROM checkout_seller_payment p JOIN checkout_seller_invoice i ON i.id=p.invoice_id "
        "JOIN checkout_draft d ON d.id=i.draft_id JOIN checkout_seller_delivery s ON s.invoice_id=i.id "
        "WHERE p.payment_id LIKE 'load-live-%' AND p.tenant_id=d.tenant_id AND s.state='ready_for_delivery'",
        "SELECT COUNT(*) FROM rialit_webhook_event WHERE event_id LIKE 'load-%' AND event_id NOT LIKE 'load-history-%' "
        "AND state='completed' AND attempts=0",
        "SELECT COUNT(*) FROM Payment_report WHERE id_order LIKE 'bench-order-%' AND payment_Status='paid' AND direct_payment_done=1",
        "SELECT COUNT(*) FROM payment_fulfillment WHERE id_order LIKE 'bench-order-%' AND state='completed'",
        "SELECT COUNT(*) FROM wallet_ledger WHERE id_order LIKE 'bench-order-%'",
        "SELECT COUNT(DISTINCT id_order) FROM wallet_ledger WHERE id_order LIKE 'bench-order-%'",
        "SELECT COALESCE(SUM(amount),0) FROM wallet_ledger WHERE id_order LIKE 'bench-order-%'",
        "SELECT Balance FROM `user` WHERE id='101'")


def run_tier(repo, revision, executable, customers, active, concurrency):
    database = 'yasb_load_' + secrets.token_hex(4)
    with tempfile.TemporaryDirectory(prefix='r904-') as name, schema(database):
        work = Path(name)
        root = work / 'checkout'
        PREFLIGHT['archive'](repo, revision, root)
        shutil.copyfile(root / 'docs/recovery/benchmark/rialit-paid/gateway.php', root / 'gateway.php')
        shutil.copyfile(HERE / 'rialit-paid/load-worker.php', root / 'load-worker.php')
        env = dict(PREFLIGHT['fixture_environment'](database),
                   YASB_BENCH_DB_HOST=os.environ.get('YASB_LOAD_DB_HOST', '127.0.0.1'))
        require(env['YASB_BENCH_DB_HOST'] in ('localhost', '127.0.0.1'), 'Use a loopback-only test database')
        PREFLIGHT['release_cli'](root, env)
        historical = install_history(database, customers, active)
        require(historical == [customers] * 4, 'Incomplete synthetic customer or historical records')

        channels = PREFLIGHT['checkout_channels']()
        for channel in channels.values():
            channel['paymentSigningKey'] = secrets.token_hex(32)
            channel['reportKey'] = secrets.token_hex(32)
        routes = {channel['sellerId']: {'fixture': {'driver': 'rebecca', 'panelCode': 'load-fixture-' + name,
            'rebeccaAdminId': 51, 'serviceId': 71, 'durationDays': 30, 'dataLimitBytes': 10737418240}}
            for name, channel in channels.items()}
        port_args = lambda port: ['-S', f'127.0.0.1:{port}', 'gateway.php']
        with RIALIT['php_server'](root, work / 'gateway.log', env, port_args) as gateway_port:
            RIALIT['configure_gateway'](root, gateway_port)
            with PREFLIGHT['fpm_application'](work, root, env, executable, channels, delivery_routes=routes) as address:
                PREFLIGHT['verify_panel_profile'](address, root)
                workload = Workload(address, root, channels)
                scheduled = [number for number in range(active) for _ in range(2 if number % 4 == 0 else 1)]
                sql_start = counters()
                start = time.monotonic()
                with sample_processes() as ingress_resources, ThreadPoolExecutor(max_workers=concurrency) as threads:
                    projections = list(threads.map(workload.pair, scheduled))
                request_seconds = time.monotonic() - start
                ingress_sql = counters() - sql_start
                sql_start = counters()
                with sample_processes() as worker_resources:
                    queue = drain_queue(root, env, database)
                worker_sql = counters() - sql_start
                require(workload.request('panel_after_load', '/panel/login.php') is True, 'Panel did not recover')

        events = active + ceil(active / 4)
        final = balances(database)
        expected = [active, active, 2500*active, active, events, active, active, active, active,
                    RIALIT_AMOUNT*active, RIALIT_AMOUNT*active]
        metrics = {key: summary(values) for key, values in workload.samples.items()}
        observed = {'p95_ingress_ms': metrics['rialit_ingress']['p95'],
            'p95_checkout_ms': max(value['p95'] for key, value in metrics.items() if key.startswith('checkout_')),
            'max_queue_age_seconds': queue['max_observed_age_seconds'], 'queue_recovery_seconds': queue['recovery_seconds'],
            'http_errors': sum(workload.errors.values()),
            'financial_mismatches': projections.count(False) + sum(left != right for left, right in zip(final, expected))}
        passed = all(value <= LIMITS[key] for key, value in observed.items()) and queue['after']['open'] == 0 \
            and queue['notifications'] == active and queue['worker']['failed'] == queue['worker']['retry'] == 0
        names = ('checkout_drafts', 'seller_payments', 'seller_toman', 'ready_and_correct_tenant', 'completed_queue_events',
                 'paid_wallet_orders', 'completed_fulfillments', 'wallet_entries', 'unique_wallet_orders', 'wallet_toman',
                 'wallet_balance_toman')
        return {'customers': customers, 'historical_orders_per_surface': customers, 'active_orders_per_surface': active,
            'clients': concurrency, 'whole_order_replays': len(scheduled) - active,
            'requests': sum(workload.statuses.values()), 'request_seconds': round(request_seconds, 3),
            'status_counts': dict(workload.statuses), 'error_counts': dict(workload.errors), 'request_ms': metrics,
            'database_statements': {'request_batch': ingress_sql, 'worker_and_observer': worker_sql},
            'sampled_process_resources': {'request_batch': ingress_resources, 'worker': worker_resources},
            'queue': queue, 'financial_totals': dict(zip(names, final)), 'checks': observed, 'passed': passed}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repo', required=True, type=Path)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--php-fpm', default='php-fpm8.3')
    parser.add_argument('--customers', type=int, nargs='+', choices=TIERS, default=list(TIERS))
    args = parser.parse_args()
    require(os.environ.get('MYSQL_PWD') and os.getuid() != 0, 'Use an unprivileged user and the disposable database password')
    require(not (set(mysql('SHOW DATABASES').splitlines()) - SYSTEM_SCHEMAS), 'Use a database with only system schemas')
    repo = args.repo.resolve()
    revision = run(['git', '-C', str(repo), 'rev-parse', '--verify', '--end-of-options', args.ref + '^{commit}']).strip()
    results = []
    for customers in args.customers:
        result = run_tier(repo, revision, args.php_fpm, customers, *TIERS[customers])
        results.append(result)
        print(f'{customers}: HTTP errors={result["checks"]["http_errors"]}, passed={result["passed"]}', file=sys.stderr, flush=True)
    report = {'candidate': revision, 'database': mysql('SELECT VERSION()'), 'php': run(['php', '-r', 'echo PHP_VERSION;']),
              'limits': LIMITS, 'tiers': results, 'passed': all(item['passed'] for item in results)}
    print(json.dumps(report, indent=2))
    return 0 if report['passed'] else 1


if __name__ == '__main__':
    raise SystemExit(main())
