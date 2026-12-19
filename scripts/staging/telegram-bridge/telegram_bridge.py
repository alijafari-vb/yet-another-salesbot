"""Bridge host Telegram broker to a networkless PHP clone over root-only Unix sockets.

Run `broker` in the host network, `front` in the clone's network namespace only.
Both configs are private runtime JSON, not repository files. No output contains inputs.
"""
import argparse
import fcntl
import hashlib
from http.client import HTTPConnection
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
import os
from pathlib import Path
import socket
import socketserver
import stat
import threading
import time
from telegram_guard import Guard, Identity, Denied, MAX_BODY, require
from telegram_broker import Broker, Provider, ProviderFailure, MAX_REPLY

FRONT_PORT = 8765
APP_PORT = 8081


class UnixConnection(HTTPConnection):
    def __init__(self, path):
        super().__init__('localhost', timeout=20)
        self.path = str(path)

    def connect(self):
        self.sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        self.sock.settimeout(self.timeout)
        self.sock.connect(self.path)


def response(conn, path, body, content_type='application/json', headers=None):
    try:
        conn.request('POST', path, body, {'Content-Type': content_type, **(headers or {})})
        result = conn.getresponse(); raw = result.read(MAX_REPLY + 1)
        require(len(raw) <= MAX_REPLY)
        return result.status, raw
    finally:
        conn.close()


def handler(post):
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *_): pass
        def setup(self):
            self.request.settimeout(20)
            super().setup()
        def do_POST(self):
            code, data = 403, b'{"ok":false,"error_code":403,"description":"Forbidden: staging request denied"}'
            try:
                require(not self.headers.get('Transfer-Encoding'))
                values = self.headers.get_all('Content-Length', [])
                require(len(values) == 1 and values[0].isdigit())
                length = int(values[0]); require(length <= MAX_BODY)
                raw = self.rfile.read(length); require(len(raw) == length)
                content = self.headers.get_all('Content-Type', []); require(len(content) <= 1)
                code, data = post(self.path, content[0] if content else 'application/json', raw)
                require(type(code) is int and isinstance(data, bytes) and len(data) <= MAX_REPLY)
            except ProviderFailure:
                code, data = 503, b'{"ok":false,"error_code":503,"description":"Staging provider unavailable"}'
            except Denied:
                code, data = 403, b'{"ok":false,"error_code":403,"description":"Forbidden: staging request denied"}'
            except Exception:
                code, data = 503, b'{"ok":false,"error_code":503,"description":"Staging request unavailable"}'
            try:
                self.send_response(code)
                self.send_header('Content-Type','application/json')
                self.send_header('Cache-Control','no-store')
                self.send_header('Content-Length',str(len(data)))
                self.end_headers(); self.wfile.write(data)
            except OSError: pass
    return Handler


class UnixServer(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
    daemon_threads = True
    def __init__(self, path, callback):
        path = Path(path)
        require(not path.exists() and not path.is_symlink() and path.parent.is_dir())
        require(path.parent.stat().st_uid == os.geteuid() and stat.S_IMODE(path.parent.stat().st_mode) == 0o700)
        super().__init__(str(path), handler(callback))
        os.chmod(path, 0o600)
    def handle_error(self, *_): pass


class TCPServer(socketserver.ThreadingMixIn, HTTPServer):
    daemon_threads = True
    def handle_error(self, *_): pass


def serve(server):
    t = threading.Thread(target=server.serve_forever, daemon=True); t.start(); return t


def json_body(value):
    return json.dumps(value, ensure_ascii=False, allow_nan=False, separators=(',',':')).encode()


def app_delivery(front_socket, identity, update):
    code, _ = response(UnixConnection(front_socket), '/deliver/' + identity.role, json_body(update))
    return code == 200


def front_post(aliases, observe=lambda _: None):
    def deliver(path, content_type, body):
        require(path in ('/deliver/primary','/deliver/seller') and content_type == 'application/json')
        role = path.rsplit('/',1)[1]
        # Primary secret uses the exact application convention; seller secret uses the same fixed derivation.
        secret = hashlib.sha256((aliases[role]+'_faoxima_webhook_secret').encode()).hexdigest()
        target = '/index.php' if role == 'primary' else '/api/seller-bot.php?channel=seller'
        code, _ = response(HTTPConnection('127.0.0.1', APP_PORT, timeout=20), target, body, headers={'X-Telegram-Bot-Api-Secret-Token':secret})
        observe('APP_HTTP_OK' if 200 <= code < 300 else 'APP_HTTP_REJECTED')
        return (200 if 200 <= code < 300 else 503), b'{}'
    return deliver


def broker_post(broker):
    def post(path, content_type, body):
        data = broker.outbound(path, content_type, body)
        code = 200 if data.get('ok') else data.get('error_code', 400)
        return (code if code in (200, 400, 403, 429) else 400), json_body(data)
    return post


def load_private(path):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
    try:
        s = os.fstat(fd)
        require(stat.S_ISREG(s.st_mode) and s.st_uid == os.geteuid() and stat.S_IMODE(s.st_mode) == 0o600 and 0 < s.st_size <= 2 * 1024 * 1024)
        with os.fdopen(fd, 'rb', closefd=False) as f: return json.load(f)
    finally: os.close(fd)


EVENTS=frozenset({'OUTBOUND_GUARD_DENIED','OUTBOUND_PROVIDER_ERROR','OUTBOUND_MESSAGE_OK','OUTBOUND_MENU_OK','OUTBOUND_OTHER_OK','OUTBOUND_PROVIDER_REJECTED','UPDATE_DENIED','UPDATE_ACCEPTED','APP_DELIVERY_ERROR','APP_DELIVERY_REJECTED','APP_DELIVERY_OK','APP_HTTP_OK','APP_HTTP_REJECTED','POLL_ERROR'})


ROLES = frozenset({'primary', 'seller'})
ROLE_EVENTS = frozenset(role + ':' + event for role in ROLES for event in EVENTS)


def observer(path, allowed=EVENTS):
    # Fixed counters only, root-only, bounded; no input or provider response is logged.
    def observe(event):
        if event not in allowed: return
        try:
            fd=os.open(path,os.O_WRONLY|os.O_APPEND|os.O_CREAT|os.O_NOFOLLOW,0o600)
            try:
                fcntl.flock(fd,fcntl.LOCK_EX)
                state=os.fstat(fd)
                if stat.S_ISREG(state.st_mode) and state.st_uid==os.geteuid() and stat.S_IMODE(state.st_mode)==0o600:
                    if state.st_size>=128*1024: os.ftruncate(fd,0)
                    os.write(fd,(event+'\n').encode('ascii'))
            finally: os.close(fd)
        except OSError: pass
    return observe


def role_observer(path):
    write = observer(path, ROLE_EVENTS)
    def observe(role, event):
        if role in ROLES and event in EVENTS:
            write(role + ':' + event)
    return observe


def loop(broker, alias):
    while True:
        try: broker.poll_once(alias)
        except Exception:
            broker.record(broker.guard.identities[alias], 'POLL_ERROR'); time.sleep(2)


def main():
    os.umask(0o077)
    parser=argparse.ArgumentParser(); parser.add_argument('mode', choices=['broker','front']); parser.add_argument('config'); args=parser.parse_args()
    cfg=load_private(args.config)
    directory=Path(cfg['socket_directory'])
    require(directory.is_absolute() and directory.stat().st_uid == os.geteuid() and stat.S_IMODE(directory.stat().st_mode)==0o700)
    broker_sock=directory/'broker.sock'; front_sock=directory/'front.sock'
    observe=observer(directory.parent/'status.log')
    if args.mode == 'front':
        # Root operator starts this mode ONLY with nsenter --net on the retained networkless clone.
        require({name for _,name in socket.if_nameindex()} == {'lo'})
        aliases=cfg['aliases']; require(set(aliases) == {'primary','seller'})
        def outbound(path, content_type, raw):
            return response(UnixConnection(broker_sock), path, raw, content_type)
        front=UnixServer(front_sock, front_post(aliases,observe)); serve(front)
        TCPServer(('127.0.0.1', FRONT_PORT),handler(outbound)).serve_forever()
    else:
        identities=[Identity(role,cfg['tokens'][role],cfg['aliases'][role]) for role in ('primary','seller')]
        gate=Guard(identities,cfg['tester_ids'],cfg.get('staging_origins',[]),cfg.get('blocked_values',[]))
        active_roles=set(cfg.get('active_roles',['primary','seller']))
        require('primary' in active_roles and active_roles <= {'primary','seller'})
        broker=Broker(gate,Provider(),lambda ident, update: app_delivery(front_sock,ident,update),observe,
                      role_observer(directory.parent/'status-by-role.log'))
        broker.verify()
        listener=UnixServer(broker_sock,broker_post(broker))
        for alias,identity in gate.identities.items():
            if identity.role in active_roles:
                threading.Thread(target=loop,args=(broker,alias),daemon=True).start()
        listener.serve_forever()

if __name__ == '__main__':
    try: main()
    except (Exception, KeyboardInterrupt): raise SystemExit(1) from None
