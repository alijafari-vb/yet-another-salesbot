from pathlib import Path
from tempfile import TemporaryDirectory
from unittest import TestCase, main, mock
import hashlib
import io
import json
from email.message import Message
import os
import http.client
from telegram_bridge import handler, UnixServer, UnixConnection, response, serve, broker_post, front_post, app_delivery, observer, role_observer
from telegram_broker import Broker
import telegram_guard as g
from test_telegram_guard import A,B,message
from test_telegram_broker import FakeProvider

class HTTPBridgeTest(TestCase):
    def test_denial_is_definitive_telegram_error(self):
        def deny(*args): raise g.Denied('private detail')
        h=object.__new__(handler(deny)); h.headers=Message()
        h.headers['Content-Length']='2'; h.headers['Content-Type']='application/json'
        h.path='/bot/test'; h.rfile=io.BytesIO(b'{}'); h.wfile=io.BytesIO()
        h.send_response=mock.Mock(); h.send_header=mock.Mock(); h.end_headers=mock.Mock()
        h.do_POST()
        h.send_response.assert_called_once_with(403)
        self.assertEqual(json.loads(h.wfile.getvalue())['error_code'],403)
        self.assertNotIn(b'private detail',h.wfile.getvalue())
    def test_scoped_http_broker(self):
        backend=FakeProvider(); broker=Broker(g.Guard([A,B],[91]),backend,lambda *_:True)
        with mock.patch.dict(g.PINS,{i:hashlib.sha256((i+'bot').encode()).hexdigest() for i in ('primary','seller')}): broker.verify()
        with TemporaryDirectory() as d:
            os.chmod(d,0o700); path=Path(d)/'broker.sock'
            try: listener=UnixServer(path,broker_post(broker))
            except PermissionError:
                if os.environ.get('CI') == 'true': raise
                self.skipTest('local execution sandbox denies socket creation; required in CI')
            serve(listener)
            try:
                self.assertEqual(os.stat(path).st_mode & 0o777, 0o600)
                code,_=response(UnixConnection(path),'/bot'+A.alias+'/sendMessage',b'chat_id=91&text=hello','application/x-www-form-urlencoded')
                self.assertEqual(code,200)
                self.assertEqual(backend.calls[-1][0:2],('primary','sendmessage'))
                for path_suffix,body in [('/bot'+B.alias+'/sendMessage',b'chat_id=92&text=hello'),('/bot'+B.token+'/sendMessage',b'chat_id=91&text=hello'),('/bot'+B.alias+'/setWebhook',b'url=https%3A%2F%2Fexample.test')]:
                    count=len(backend.calls)
                    code,_=response(UnixConnection(path),path_suffix,body,'application/x-www-form-urlencoded')
                    self.assertEqual(code,403); self.assertEqual(len(backend.calls),count)
            finally: listener.shutdown(); listener.server_close()
    def test_front_routes_only_expected_paths(self):
        front=front_post({'primary':A.alias,'seller':B.alias})
        with mock.patch('telegram_bridge.response',return_value=(200,b'{}')) as proxy:
            self.assertEqual(front('/deliver/primary','application/json',b'{}')[0],200)
            self.assertEqual(proxy.call_args.args[1],'/index.php')
            self.assertEqual(front('/deliver/seller','application/json',b'{}')[0],200)
            self.assertEqual(proxy.call_args.args[1],'/api/seller-bot.php?channel=seller')
            self.assertEqual(proxy.call_args.kwargs['headers']['X-Telegram-Bot-Api-Secret-Token'],hashlib.sha256((B.alias+'_faoxima_webhook_secret').encode()).hexdigest())
            with self.assertRaises(g.Denied): front('/deliver/arbitrary','application/json',b'{}')
    def test_role_observer_separate_private_file_and_fixed_labels(self):
        with TemporaryDirectory() as d:
            aggregate=Path(d)/'status.log'
            scoped=Path(d)/'status-by-role.log'
            observer(aggregate)('UPDATE_ACCEPTED')
            log=role_observer(scoped)
            log('primary','UPDATE_ACCEPTED')
            log('seller','OUTBOUND_MENU_OK')
            log('unknown','UPDATE_ACCEPTED')
            log('primary','unrecognized')
            self.assertEqual(aggregate.read_text(),'UPDATE_ACCEPTED\n')
            self.assertEqual(scoped.read_text(),'primary:UPDATE_ACCEPTED\nseller:OUTBOUND_MENU_OK\n')
            self.assertEqual(scoped.stat().st_mode & 0o777,0o600)

if __name__=='__main__': main()
