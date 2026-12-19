#!/usr/bin/env bash
set -euo pipefail
umask 077
work=$(mktemp -d /run/yasb-start-repair.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
cat > "$work/telegram_guard.py" <<'YASB_REPAIR_SOURCE_0'
"""Staging-only Telegram boundary. No credentials, real records or logs in this module.

Use a separate local alias for each bot; actual Telegram tokens remain in the
networked broker. The isolated application never receives a live credential.
"""
from collections import OrderedDict
from dataclasses import dataclass
from email import policy
from email.parser import BytesParser
import hashlib
import json
import re
from urllib.parse import parse_qsl, urlsplit

PRIMARY_PIN = '5e976424f2c2ece7042061f7e794fdd130e95adc6dd5b2a8eacffacc22428327'
SELLER_PIN = '8fadbf6efcd9a00f520ddd2e5229c3f0bb6f9702b4b00c1387479821ffabff07'
PINS = {'primary': PRIMARY_PIN, 'seller': SELLER_PIN}
TOKEN = re.compile(r'[1-9][0-9]{0,15}:[A-Za-z0-9_-]{20,128}\Z')
INT = re.compile(r'[1-9][0-9]{0,15}\Z')
CALLBACK = re.compile(r'[A-Za-z0-9_-]{1,128}\Z')
CHAT_METHODS = frozenset({'sendmessage', 'editmessagetext', 'editmessagereplymarkup', 'editmessagecaption', 'deletemessage', 'sendchataction'})
MAX_BODY = 128 * 1024
FIELDS = {
    'sendmessage': {'chat_id','text','parse_mode','entities','link_preview_options','disable_web_page_preview','disable_notification','reply_to_message_id','allow_sending_without_reply','reply_markup'},
    'editmessagetext': {'chat_id','message_id','text','parse_mode','entities','link_preview_options','disable_web_page_preview','reply_markup'},
    'editmessagereplymarkup': {'chat_id','message_id','reply_markup'},
    'editmessagecaption': {'chat_id','message_id','caption','parse_mode','caption_entities','reply_markup'},
    'deletemessage': {'chat_id','message_id'},
    'sendchataction': {'chat_id','action'},
}

class Denied(ValueError):
    """Fixed error class; never include private inputs in exceptions."""


def require(condition):
    if not condition:
        raise Denied('staging boundary rejected request')


def positive(value):
    require(type(value) in (str, int) and INT.fullmatch(str(value)) is not None)
    return int(value)


def object_pairs(items):
    out = {}
    for key, value in items:
        require(isinstance(key, str) and key not in out)
        out[key] = value
    return out


def parse_body(content_type, raw):
    require(isinstance(raw, bytes) and len(raw) <= MAX_BODY)
    require(isinstance(content_type, str) and len(content_type) <= 256 and '\r' not in content_type and '\n' not in content_type)
    kind = content_type.split(';', 1)[0].strip().lower()
    try:
        if kind == 'application/json':
            value = json.loads(raw, object_pairs_hook=object_pairs, parse_constant=lambda _: require(False))
        elif kind == 'application/x-www-form-urlencoded':
            value = object_pairs(parse_qsl(raw.decode(), keep_blank_values=True, strict_parsing=True, max_num_fields=64, errors='strict'))
        elif kind == 'multipart/form-data':
            message = BytesParser(policy=policy.default).parsebytes(b'Content-Type: '+content_type.encode('ascii')+b'\r\nMIME-Version: 1.0\r\n\r\n'+raw)
            require(message.is_multipart() and not message.defects)
            fields = []
            for part in message.iter_parts():
                require(not part.is_multipart() and not part.defects and part.get_content_disposition() == 'form-data' and part.get_filename() is None)
                name = part.get_param('name', header='content-disposition')
                require(isinstance(name, str) and part.get_content_type() == 'text/plain' and len(fields) < 64)
                fields.append((name, part.get_payload(decode=True).decode('utf-8', 'strict')))
            value = object_pairs(fields)
        elif not raw:
            value = {}
        else:
            raise Denied('unsupported body')
    except (UnicodeError, ValueError, TypeError, RecursionError):
        raise Denied('invalid request') from None
    require(isinstance(value, dict) and len(value) <= 64)
    return value


@dataclass(frozen=True)
class Identity:
    role: str
    token: str
    alias: str

    def verify(self, reply):
        require(self.role in PINS and TOKEN.fullmatch(self.token) and TOKEN.fullmatch(self.alias))
        require(self.token != self.alias and self.token.split(':')[0] == self.alias.split(':')[0])
        require(isinstance(reply, dict) and reply.get('ok') is True and isinstance(reply.get('result'), dict))
        result = reply['result']
        require(result.get('is_bot') is True and positive(result.get('id')) == int(self.token.split(':')[0]))
        username = result.get('username')
        require(isinstance(username, str) and hashlib.sha256(username.lower().encode()).hexdigest() == PINS[self.role])


class Guard:
    def __init__(self, identities, tester_ids, staging_origins=(), blocked_values=()):
        identities = tuple(identities)
        self.identities = {item.alias: item for item in identities}
        require(len(identities) == len(self.identities) == 2 and {i.role for i in identities} == set(PINS))
        require(len({i.token for i in identities}) == 2 and not ({i.alias for i in identities} & {i.token for i in identities}))
        require(all(TOKEN.fullmatch(i.token) and TOKEN.fullmatch(i.alias) and i.token.split(':')[0] == i.alias.split(':')[0] for i in identities))
        self.tester_ids = frozenset(positive(x) for x in tester_ids)
        require(0 < len(self.tester_ids) <= 8)
        self.origins = frozenset(staging_origins)
        for origin in self.origins:
            parsed = urlsplit(origin)
            require(parsed.scheme == 'https' and parsed.hostname and not parsed.username and not parsed.password and not parsed.path and not parsed.query and not parsed.fragment)
        self.callbacks = OrderedDict()
        self.blocked_values = tuple(blocked_values)
        require(len(self.blocked_values) <= 20000 and all(isinstance(v,str) and 4 <= len(v) <= 4096 for v in self.blocked_values))

    def private_actor(self, message):
        require(isinstance(message, dict))
        chat, sender = message.get('chat'), message.get('from')
        require(isinstance(chat, dict) and isinstance(sender, dict) and chat.get('type') == 'private')
        actor = positive(chat.get('id'))
        require(actor == positive(sender.get('id')) and actor in self.tester_ids and sender.get('is_bot') is not True)
        return actor

    def accept_update(self, alias, update):
        """Only authenticated private tester updates. No group/channel/inline/payment events."""
        require(alias in self.identities and isinstance(update, dict))
        positive(update.get('update_id'))
        if set(update) == {'update_id', 'message'}:
            message = update['message']
            self.private_actor(message)
            require(isinstance(message.get('text'), str) and 0 < len(message['text']) <= 4096)
            require(not any(k in message for k in ('successful_payment','refunded_payment','web_app_data','passport_data','forward_origin','via_bot','business_connection_id')))
            return positive(message['chat']['id'])
        if set(update) == {'update_id', 'callback_query'}:
            cb = update['callback_query']
            require(isinstance(cb, dict) and isinstance(cb.get('message'), dict) and isinstance(cb.get('from'), dict))
            chat = cb['message'].get('chat', {})
            require(isinstance(chat, dict) and chat.get('type') == 'private')
            actor = positive(chat.get('id'))
            require(actor in self.tester_ids and actor == positive(cb['from'].get('id')) and cb['from'].get('is_bot') is not True and 'inline_message_id' not in cb)
            require(isinstance(cb.get('data'), str) and 0 < len(cb['data'].encode()) <= 64)
            ident = cb.get('id'); require(isinstance(ident, str) and CALLBACK.fullmatch(ident))
            self.callbacks[(alias, ident)] = actor
            while len(self.callbacks) > 1024:
                self.callbacks.popitem(last=False)
            return actor
        raise Denied('unsupported update')

    def without_offline_miniapp(self, data):
        # The retained clone deliberately uses localhost. Its generated Mini App
        # link cannot work in Telegram and must never block the other safe menu
        # buttons. Drop precisely that placeholder, not arbitrary external URLs.
        markup=data.get('reply_markup')
        if isinstance(markup,str):
            try: value=json.loads(markup, object_pairs_hook=object_pairs)
            except (ValueError,RecursionError): return data
        else: value=markup
        if not isinstance(value,dict) or not isinstance(value.get('inline_keyboard'),list): return data
        rows=value['inline_keyboard']; changed=False; cleaned=[]
        for row in rows:
            if not isinstance(row,list): return data
            keep=[]
            for button in row:
                if isinstance(button,dict) and button.get('web_app')=={'url':'https://localhost/app/'}:
                    changed=True
                else: keep.append(button)
            if keep: cleaned.append(keep)
        if not changed: return data
        result=dict(data)
        if cleaned: result['reply_markup']={**value,'inline_keyboard':cleaned}
        else:
            # Keep validation of any other markup fields; only discard an entirely
            # empty inline keyboard with no unexpected sibling keys.
            if set(value)=={'inline_keyboard'}: result.pop('reply_markup',None)
            else: result['reply_markup']={**value,'inline_keyboard':[]}
        return result

    def check_markup(self, raw):
        if raw is None or raw == '':
            return
        if isinstance(raw, str):
            try: raw = json.loads(raw, object_pairs_hook=object_pairs)
            except (ValueError, RecursionError): raise Denied('invalid markup') from None
        require(isinstance(raw, dict))
        # Do not let a real-data staging bot link to a production panel or external payment.
        todo = [(raw, 0)]; nodes = 0
        while todo:
            value, depth = todo.pop(); nodes += 1
            require(nodes <= 512 and depth <= 12)
            if isinstance(value, dict):
                require(not any(k in value for k in ('login_url','pay','switch_inline_query','switch_inline_query_current_chat','switch_inline_query_chosen_chat','request_users','request_chat','request_contact','request_location')))
                if 'url' in value:
                    require(isinstance(value['url'], str)); u = urlsplit(value['url']); require(u.scheme == 'https' and not u.username and not u.password and f'{u.scheme}://{u.netloc}' in self.origins)
                todo.extend((v, depth+1) for v in value.values())
            elif isinstance(value, list): todo.extend((v, depth+1) for v in value)

    def authorize(self, alias, method, data):
        require(alias in self.identities and isinstance(method, str) and isinstance(data, dict))
        method = method.lower()
        require(not any(k in data for k in ('inline_message_id','business_connection_id','message_thread_id','direct_messages_topic_id','from_chat_id','reply_parameters','allow_paid_broadcast','protect_content','message_effect_id','suggested_post_parameters')))
        if method == 'getme':
            require(not data)
        elif method == 'answercallbackquery':
            ident = data.get('callback_query_id'); require(isinstance(ident, str) and (alias, ident) in self.callbacks)
            require(set(data) <= {'callback_query_id','text','show_alert','cache_time'} and 'url' not in data)
        elif method in CHAT_METHODS:
            require(set(data) <= FIELDS[method] and positive(data.get('chat_id')) in self.tester_ids)
            data=self.without_offline_miniapp(data)
            self.check_markup(data.get('reply_markup'))
            if method.startswith('edit') or method == 'deletemessage': positive(data.get('message_id'))
            if method in ('sendmessage','editmessagetext'): require(isinstance(data.get('text'), str) and 0 < len(data['text']) <= 4096)
        else:
            raise Denied('method not permitted')
        # Refuse known private credentials embedded in application output. Never log the rejected payload.
        text = json.dumps(data, ensure_ascii=False)
        require(not re.search(r'[1-9][0-9]{5,15}:[A-Za-z0-9_-]{20,128}', text))
        require('-----BEGIN PRIVATE KEY-----' not in text and '-----BEGIN RSA PRIVATE KEY-----' not in text)
        require(not any(value in text for value in self.blocked_values))
        # Token and destination are selected by validated alias, never request input.
        # Disable remote URL preview fetches and paid operations on staging messages.
        safe = dict(data)
        if method in ('sendmessage', 'editmessagetext'):
            safe.pop('disable_web_page_preview', None)
            safe['link_preview_options'] = {'is_disabled': True}
        if method == 'sendmessage': safe['protect_content'] = True
        return self.identities[alias], method, safe
YASB_REPAIR_SOURCE_0
cat > "$work/telegram_broker.py" <<'YASB_REPAIR_SOURCE_1'
"""Text/callback staging broker. Provider credentials stay outside the app namespace.
No deployment or credential provisioning is performed by importing this module.
"""
from http.client import HTTPSConnection
from contextlib import nullcontext
import threading
import json
import socket
import ssl
from telegram_guard import Guard, Denied, parse_body, positive, require

MAX_REPLY = 1024 * 1024
PROVIDER_FAILURES = frozenset({'DNS','TLS','TIMEOUT','NETWORK','HTTP_AUTH','HTTP_STATUS','RESPONSE_LIMIT','INVALID_JSON','INVALID_RESPONSE','INTERNAL'})


class ProviderFailure(Denied):
    def __init__(self, category):
        require(category in PROVIDER_FAILURES)
        super().__init__('provider unavailable')
        self.category = category


class Provider:
    def call(self, identity, method, payload):
        # Endpoint and TLS validation fixed; never follow redirects or accept a host from input.
        conn = HTTPSConnection('api.telegram.org', 443, timeout=30)
        try:
            body = json.dumps(payload, ensure_ascii=False, allow_nan=False).encode()
            conn.request('POST', '/bot' + identity.token + '/' + method, body, {'Content-Type': 'application/json'})
            response = conn.getresponse()
            raw = response.read(MAX_REPLY + 1)
            if response.status not in (200, 400, 403, 429):
                raise ProviderFailure('HTTP_AUTH' if response.status == 401 else 'HTTP_STATUS')
            if len(raw) > MAX_REPLY:
                raise ProviderFailure('RESPONSE_LIMIT')
            result = json.loads(raw)
            if not isinstance(result, dict) or type(result.get('ok')) is not bool:
                raise ProviderFailure('INVALID_RESPONSE')
            return result
        except ProviderFailure:
            raise
        except socket.gaierror:
            raise ProviderFailure('DNS') from None
        except ssl.SSLError:
            raise ProviderFailure('TLS') from None
        except TimeoutError:
            raise ProviderFailure('TIMEOUT') from None
        except OSError:
            raise ProviderFailure('NETWORK') from None
        except (json.JSONDecodeError, UnicodeDecodeError):
            raise ProviderFailure('INVALID_JSON') from None
        except Exception:
            raise ProviderFailure('INTERNAL') from None
        finally:
            conn.close()


class Broker:
    def __init__(self, guard, provider, deliver, observe=lambda _: None):
        require(isinstance(guard, Guard))
        self.guard = guard
        self.provider = provider
        self.deliver = deliver
        self.observe = observe
        self.lock = threading.Lock()
        self.offset = {alias: 0 for alias in guard.identities}
        self.ready = False

    def verify(self, phase=lambda _: nullcontext()):
        # Fail closed if either identity differs or has an existing webhook. Never change webhooks.
        self.ready = False
        for identity in self.guard.identities.values():
            role=identity.role.upper()
            with phase(role+'_RECHECK_GETME'):
                reply=self.provider.call(identity, 'getMe', {})
            with phase(role+'_RECHECK_ID'):
                identity.verify(reply)
            with phase(role+'_WEBHOOK_REQUEST'):
                info = self.provider.call(identity, 'getWebhookInfo', {})
            with phase(role+'_WEBHOOK_EMPTY'):
                require(isinstance(info, dict) and info.get('ok') is True and isinstance(info.get('result'), dict) and info['result'].get('url') == '')
        self.ready = True

    def outbound(self, path, content_type, raw):
        require(self.ready and isinstance(path, str) and path.startswith('/bot') and path.count('/') == 2)
        alias, method = path[4:].split('/')
        data = parse_body(content_type, raw)
        try:
            with self.lock:
                identity, method, data = self.guard.authorize(alias, method, data)
        except Denied:
            self.observe('OUTBOUND_GUARD_DENIED')
            raise
        try:
            reply=self.provider.call(identity, method, data)
        except Exception:
            self.observe('OUTBOUND_PROVIDER_ERROR')
            raise
        if reply.get('ok') is True:
            self.observe('OUTBOUND_MESSAGE_OK' if method=='sendmessage' else 'OUTBOUND_OTHER_OK')
            if method=='sendmessage':
                markup=data.get('reply_markup')
                if isinstance(markup,str):
                    try: markup=json.loads(markup)
                    except ValueError: markup=None
                if isinstance(markup,dict) and any(isinstance(markup.get(k),list) and any(isinstance(row,list) and row for row in markup[k]) for k in ('inline_keyboard','keyboard')):
                    self.observe('OUTBOUND_MENU_OK')
        else: self.observe('OUTBOUND_PROVIDER_REJECTED')
        return reply

    def poll_once(self, alias, timeout=15):
        require(self.ready and alias in self.guard.identities and type(timeout) is int and 0 <= timeout <= 20)
        identity = self.guard.identities[alias]
        response = self.provider.call(identity, 'getUpdates', {'offset': self.offset[alias], 'timeout': timeout, 'limit': 20, 'allowed_updates': ['message', 'callback_query']})
        require(response.get('ok') is True and isinstance(response.get('result'), list) and len(response['result']) <= 20)
        accepted = 0
        for update in response['result']:
            require(isinstance(update, dict))
            update_id = positive(update.get('update_id'))
            if update_id < self.offset[alias]:
                continue
            try:
                with self.lock:
                    self.guard.accept_update(alias, update)
            except Denied:
                # Excluded actors/updates are dropped, not forwarded or logged.
                self.observe('UPDATE_DENIED')
                self.offset[alias] = update_id + 1
                continue
            self.observe('UPDATE_ACCEPTED')
            # Only acknowledge delivery after app accepts. On failure, do not advance offset.
            try:
                delivered=self.deliver(identity, update)
            except Exception:
                self.observe('APP_DELIVERY_ERROR')
                raise
            if not delivered:
                self.observe('APP_DELIVERY_REJECTED')
                break
            self.observe('APP_DELIVERY_OK')
            self.offset[alias] = update_id + 1
            accepted += 1
        return accepted
YASB_REPAIR_SOURCE_1
cat > "$work/telegram_bridge.py" <<'YASB_REPAIR_SOURCE_2'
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


def observer(path):
    # Fixed counters only, root-only, bounded; no input or provider response is logged.
    def observe(event):
        if event not in EVENTS: return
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


def loop(broker, alias):
    while True:
        try: broker.poll_once(alias)
        except Exception:
            broker.observe('POLL_ERROR'); time.sleep(2)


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
        broker=Broker(gate,Provider(),lambda ident, update: app_delivery(front_sock,ident,update),observe)
        broker.verify()
        listener=UnixServer(broker_sock,broker_post(broker))
        for alias,identity in gate.identities.items():
            if identity.role in active_roles:
                threading.Thread(target=loop,args=(broker,alias),daemon=True).start()
        listener.serve_forever()

if __name__ == '__main__':
    try: main()
    except (Exception, KeyboardInterrupt): raise SystemExit(1) from None
YASB_REPAIR_SOURCE_2
cat > "$work/test_telegram_guard.py" <<'YASB_REPAIR_SOURCE_3'
import hashlib
import json
from unittest import TestCase, main, mock
import telegram_guard as g

A = g.Identity('primary','100:'+'a'*32,'100:'+'b'*32)
B = g.Identity('seller','200:'+'c'*32,'200:'+'d'*32)

def message(actor=91, sender=91, chat_type='private', text='/start'):
    return {'update_id': 10, 'message': {'chat': {'id':actor,'type':chat_type}, 'from':{'id':sender,'is_bot':False}, 'text':text}}

def callback(actor=91, sender=91, query='1234'):
    return {'update_id': 11,'callback_query':{'message':{'chat':{'id':actor,'type':'private'}},'from':{'id':sender,'is_bot':False},'data':'menu','id':query}}

class GuardTest(TestCase):
    def setUp(self): self.guard=g.Guard([A,B],[91],['https://staging.example.test'])
    def rejects(self, fn, *args):
        with self.assertRaises(g.Denied): fn(*args)
    def test_offline_miniapp_button_does_not_block_safe_welcome(self):
        markup={'inline_keyboard':[[{'text':'Offline Mini App','web_app':{'url':'https://localhost/app/'}},{'text':'Account','callback_data':'accountbtn'}]]}
        _,_,safe=self.guard.authorize(A.alias,'sendMessage',{'chat_id':91,'text':'welcome','reply_markup':json.dumps(markup)})
        self.assertEqual(safe['reply_markup'],{'inline_keyboard':[[{'text':'Account','callback_data':'accountbtn'}]]})
        markup['inline_keyboard'][0][0]['web_app']['url']='https://production.example.test/app/'
        self.rejects(self.guard.authorize,A.alias,'sendMessage',{'chat_id':91,'text':'welcome','reply_markup':json.dumps(markup)})
    def test_identity(self):
        reply={'ok':True,'result':{'is_bot':True,'id':100,'username':'StageBot'}}
        self.rejects(A.verify, reply)
        with mock.patch.dict(g.PINS,{'primary':hashlib.sha256(b'stagebot').hexdigest()}):
            A.verify(reply)
            self.rejects(A.verify,{'ok':True,'result':{'is_bot':True,'id':200,'username':'StageBot'}})
    def test_empty_allowlist(self): self.rejects(g.Guard,[A,B],[])
    def test_live_token_not_alias(self): self.rejects(g.Guard,[g.Identity('primary',A.token,A.token),B],[91])
    def test_privacy(self):
        self.assertEqual(self.guard.accept_update(A.alias,message()),91)
        for update in (message(92,92),message(91,92),message(91,91,'group'),message(text=''),{'update_id':10,'pre_checkout_query':{}}, {'update_id':10,'message':{**message()['message'],'successful_payment':{}}}):
            self.rejects(self.guard.accept_update,A.alias,update)
    def test_callbacks_bound_to_bot(self):
        self.rejects(self.guard.authorize,A.alias,'answerCallbackQuery',{'callback_query_id':'1234'})
        self.guard.accept_update(A.alias,callback())
        self.guard.authorize(A.alias,'answerCallbackQuery',{'callback_query_id':'1234'})
        self.rejects(self.guard.authorize,B.alias,'answerCallbackQuery',{'callback_query_id':'1234'})
        self.rejects(self.guard.accept_update,B.alias,callback(91,92))
    def test_outbound(self):
        identity,method,data=self.guard.authorize(B.alias,'sendMessage',{'chat_id':'91','text':'hello'})
        self.assertEqual((identity,method),(B,'sendmessage'))
        self.assertTrue(data['protect_content']); self.assertEqual(data['link_preview_options'],{'is_disabled':True})
        for alias,method,fields in ((A.token,'sendMessage',{'chat_id':91,'text':'test'}),(A.alias,'sendMessage',{'chat_id':92,'text':'test'}),(A.alias,'setWebhook',{}),(A.alias,'getUpdates',{}),(A.alias,'forwardMessage',{}),(A.alias,'sendInvoice',{}),(A.alias,'sendMessage',{'chat_id':91,'text':'test','allow_paid_broadcast':True}),(A.alias,'sendMessage',{'chat_id':91,'text':'test','unknown':True}),(A.alias,'editMessageText',{'chat_id':91,'text':'test'})):
            self.rejects(self.guard.authorize,alias,method,fields)
    def test_links(self):
        self.guard.authorize(A.alias,'sendMessage',{'chat_id':91,'text':'test','reply_markup':{'inline_keyboard':[[{'text':'shop','web_app':{'url':'https://staging.example.test/app'}}]]}})
        for button in ({'url':'https://production.example.test/app'},{'web_app':{'url':'https://staging.example.test.evil.test/app'}},{'pay':True},{'switch_inline_query':'secret'},{'url':'https://staging.example.test@evil.test/app'}):
            self.rejects(self.guard.authorize,A.alias,'sendMessage',{'chat_id':91,'text':'test','reply_markup':{'inline_keyboard':[[button]]}})
    def test_parse(self):
        self.assertEqual(g.parse_body('application/json',b'{"chat_id":91,"text":"hello"}'),{'chat_id':91,'text':'hello'})
        self.assertEqual(g.parse_body('application/x-www-form-urlencoded',b'chat_id=91&text=hello'),{'chat_id':'91','text':'hello'})
        payload=b'--sep\r\nContent-Disposition: form-data; name="chat_id"\r\n\r\n91\r\n--sep\r\nContent-Disposition: form-data; name="text"\r\n\r\nhello\r\n--sep--\r\n'
        self.assertEqual(g.parse_body('multipart/form-data; boundary=sep',payload),{'chat_id':'91','text':'hello'})
        for content,body in [('application/json',b'{"chat_id":91,"chat_id":92}'),('application/x-www-form-urlencoded',b'chat_id=91&chat_id=92'),('application/json',b'[]'),('application/json',b'{"x":NaN}'),('multipart/form-data; boundary=sep',payload.replace(b'name="text"',b'name="text"; filename="data.txt"')),('text/plain',b'hello')]:
            self.rejects(g.parse_body,content,body)
if __name__=='__main__': main()
YASB_REPAIR_SOURCE_3
cat > "$work/test_telegram_broker.py" <<'YASB_REPAIR_SOURCE_4'
import hashlib
from unittest import TestCase, main, mock
import telegram_guard as g
from telegram_broker import Broker
from test_telegram_guard import A,B,message

class FakeProvider:
    def __init__(self): self.calls=[]; self.updates=[]; self.webhook=''; self.alter=False
    def call(self, identity, method, fields):
        self.calls.append((identity.role,method,fields))
        if method=='getMe': return {'ok':True,'result':{'is_bot':True,'id':int(identity.token.split(':')[0]),'username':identity.role+'Bot' if not self.alter else 'wrong'}}
        if method=='getWebhookInfo': return {'ok':True,'result':{'url':self.webhook}}
        if method=='getUpdates': return {'ok':True,'result':self.updates}
        return {'ok':True,'result':{'message_id':7}}

class BrokerTest(TestCase):
    def setUp(self):
        self.provider=FakeProvider(); self.delivered=[]; self.allow=True
        self.broker=Broker(g.Guard([A,B],[91]),self.provider,self.deliver)
    def deliver(self,identity,update): self.delivered.append((identity.role,update['update_id'])); return self.allow
    def verify(self):
        with mock.patch.dict(g.PINS,{i:hashlib.sha256((i+'bot').encode()).hexdigest() for i in ('primary','seller')}): self.broker.verify()
    def test_requires_verified_both(self):
        with self.assertRaises(g.Denied): self.broker.outbound('/bot'+A.alias+'/getMe','application/json',b'{}')
        self.verify(); self.assertTrue(self.broker.ready)
        self.provider.webhook='https://existing.example.test'
        with self.assertRaises(g.Denied): self.verify()
        self.assertFalse(self.broker.ready)
        self.assertFalse(any(method.lower() in ('setwebhook','deletewebhook') for _,method,_ in self.provider.calls))
    def test_unexpected_identity(self):
        self.provider.alter=True
        with self.assertRaises(g.Denied): self.verify()
        self.assertFalse(self.broker.ready)
    def test_poll_rejects_non_tester_and_retries_failed_delivery(self):
        self.verify(); self.provider.updates=[{**message(92,92),'update_id':5},{**message(),'update_id':6}]; self.allow=False
        self.assertEqual(self.broker.poll_once(A.alias,0),0); self.assertEqual(self.broker.offset[A.alias],6); self.assertEqual(self.delivered,[('primary',6)])
        self.allow=True
        self.assertEqual(self.broker.poll_once(A.alias,0),1); self.assertEqual(self.broker.offset[A.alias],7)
        self.assertEqual(self.broker.poll_once(A.alias,0),0)
        self.assertEqual(self.broker.offset[B.alias],0)
    def test_outbound_exact_alias_and_recipient(self):
        self.verify(); self.broker.outbound('/bot'+B.alias+'/sendMessage','application/json',b'{"chat_id":91,"text":"hello"}')
        role,method,body=self.provider.calls[-1]; self.assertEqual((role,method),('seller','sendmessage')); self.assertTrue(body['protect_content'])
        n=len(self.provider.calls)
        for path,body in [('/bot'+B.token+'/sendMessage',b'{"chat_id":91,"text":"hello"}'),('/bot'+A.alias+'/sendMessage',b'{"chat_id":92,"text":"hello"}'),('/bot'+A.alias+'/setWebhook',b'{}'),('/bot'+A.alias+'/sendMessage?x=1',b'{"chat_id":91,"text":"hello"}')]:
            with self.assertRaises(g.Denied): self.broker.outbound(path,'application/json',body)
        self.assertEqual(len(self.provider.calls),n)
if __name__=='__main__': main()
YASB_REPAIR_SOURCE_4
cat > "$work/test_telegram_bridge.py" <<'YASB_REPAIR_SOURCE_5'
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest import TestCase, main, mock
import hashlib
import io
import json
from email.message import Message
import os
import http.client
from telegram_bridge import handler, UnixServer, UnixConnection, response, serve, broker_post, front_post, app_delivery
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
if __name__=='__main__': main()
YASB_REPAIR_SOURCE_5
cat > "$work/repair_live.py" <<'YASB_REPAIR_SOURCE_6'
"""One fixed maintenance operation on the already running isolated primary staging clone.
No database restore, grants, production changes, or private status output.
"""
import hashlib, json, os, re, stat, subprocess as sp, sys, tempfile, time
from collections import Counter
from pathlib import Path

DB='yasb27-test-db'; APP='yasb27-test-app'; OLD='yasb135-db'
R=Path('/run/yasb27-test-telegram'); S=R/'sockets'
UNITS=('yasb27-test-front.service','yasb27-test-broker.service')
PIN='SHA256:S2XHMFY3WcUgYcC80KA/Da4uCxwqf2uIfFcMC2cEvRg'
# The exact old and new code maps are injected by the reviewed operator-task generator.
OLD_HASHES={'telegram_guard.py': '67cc1c0d8daade2576fa68a0eb654d0f75c48c3632c9d0750a122974e2a95fd3', 'telegram_broker.py': 'dc98ceaa8c24ca010c06d2493c69c29fe6a6ba8333d5e0634333af470bd14db8', 'telegram_bridge.py': 'eff92903d61fde31ffc8cf766a3fb2a9b919d5fd7615a02b718b8a074fcc597e'}
NEW_HASHES={'telegram_guard.py': '331cd4a7ed8a2c39d6346768975871e25a781750e48f1566bc0d938025cf2f1a', 'telegram_broker.py': '578a89654f1c22f96c31e071a8b8a385f422e562568de81bbcd99c43f26171b7', 'telegram_bridge.py': '4f94720f2fcf9e878d807113f9f9caf8a3a19caf77f579a244558150567d8680'}

def mark(s): print('YASB_STATUS '+s,flush=True)
def require(v):
    if not v: raise ValueError('maintenance guard failed')
def run(*args,data=None,check=True,timeout=60):
    return sp.run(args,input=data,stdin=sp.DEVNULL if data is None else None,stdout=sp.PIPE,stderr=sp.PIPE,check=check,timeout=timeout)
def docker(*args,**kw): return run('docker',*args,**kw)
def inspect(name,query): return docker('inspect','-f',query,name).stdout.decode().strip()
def active(unit): return run('systemctl','is-active','--quiet',unit,check=False).returncode==0
def sha(data): return hashlib.sha256(data).hexdigest()
def private(path):
    st=path.lstat(); require(stat.S_ISREG(st.st_mode) and st.st_uid==0 and stat.S_IMODE(st.st_mode)==0o600 and st.st_size<=2*1024*1024)
    return path.read_bytes()
def directory(path):
    st=path.lstat(); require(stat.S_ISDIR(st.st_mode) and st.st_uid==0 and stat.S_IMODE(st.st_mode)==0o700)
def db_readonly(name):
    output=docker('exec',name,'sh','-ec','MYSQL_PWD="$MYSQL_PASSWORD" mysql --binary-mode --local-infile=0 --batch --skip-column-names -ulab yasb -e "SHOW GRANTS FOR CURRENT_USER(); SELECT @@event_scheduler;"').stdout.splitlines()
    require(len(output)==3 and b'DISABLED' in output and any(b'GRANT SELECT ON `yasb`.*' in s for s in output) and any(b'GRANT USAGE ON *.*' in s for s in output) and not any(b'WITH GRANT OPTION' in s for s in output))
def guard():
    require(os.geteuid()==0 and not os.getenv('DOCKER_HOST') and not os.getenv('DOCKER_CONTEXT'))
    require(run('ssh-keygen','-lf','/etc/ssh/ssh_host_ed25519_key.pub').stdout.decode().split()[1]==PIN)
    directory(R); directory(S)
    for name in (DB,APP):
        require(inspect(name,'{{ index .Config.Labels "yasb.lab" }}')=='offline-27-test' and inspect(name,'{{.State.Running}}')=='true')
    require(inspect(DB,'{{ index .Config.Labels "yasb.run" }}')==inspect(APP,'{{ index .Config.Labels "yasb.run" }}'))
    require(inspect(DB,'{{.HostConfig.NetworkMode}}')=='none' and docker('exec',APP,'sh','-ec','ls /sys/class/net').stdout.strip()==b'lo')
    require(inspect(OLD,'{{ index .Config.Labels "yasb.lab" }}')=='offline-135' and inspect(OLD,'{{.HostConfig.NetworkMode}}')=='none'); db_readonly(OLD)
    pid=int(inspect(DB,'{{.State.Pid}}')); apid=int(inspect(APP,'{{.State.Pid}}')); require(pid>0 and apid>0)
    require(os.path.samefile(f'/proc/{pid}/ns/net',f'/proc/{apid}/ns/net'))
    require(all(active(u) for u in UNITS))
    return pid

def wait(test,seconds=25):
    for _ in range(seconds):
        if test(): return
        time.sleep(1)
    raise ValueError('service check failed')

def stop():
    for unit in reversed(UNITS): run('systemctl','stop',unit,check=False)
    wait(lambda:not any(active(u) for u in UNITS))
    for name in ('front.sock','broker.sock'):
        path=S/name
        try: st=path.lstat()
        except FileNotFoundError: continue
        require(stat.S_ISSOCK(st.st_mode) and st.st_uid==0 and stat.S_IMODE(st.st_mode)==0o600); path.unlink()
    for unit in UNITS: run('systemctl','reset-failed',unit,check=False)
    wait(lambda:all(run('systemctl','show','-p','LoadState','--value',u,check=False).stdout.strip() in (b'not-found',b'') for u in UNITS))

def install(data):
    for name,content in data.items():
        require(name in OLD_HASHES); target=R/name
        fd,raw=tempfile.mkstemp(prefix='.'+name+'.',dir=R); tmp=Path(raw)
        try:
            with os.fdopen(fd,'wb') as f: f.write(content)
            os.replace(tmp,target)
        finally:
            if tmp.exists(): tmp.unlink()

def start(pid,restart=False):
    base=['/usr/bin/python3','-E','-s','-B',str(R/'telegram_bridge.py')]
    for unit,args,name in ((UNITS[0],['/usr/bin/nsenter','-t',str(pid),'-n','--',*base,'front',str(R/'front.json')],'front.sock'),(UNITS[1],[*base,'broker',str(R/'broker.json')],'broker.sock')):
        run('systemd-run','--unit='+unit.removesuffix('.service'),'--collect','--property=Restart='+('on-failure' if restart else 'no'),'--property=RestartSec=3s','--property=StandardOutput=null','--property=StandardError=null','--',*args)
        wait(lambda:(S/name).is_socket() and active(unit))

def local_api(alias,method,payload):
    require(re.fullmatch(r'[1-9][0-9]{0,15}:[A-Za-z0-9_-]{20,128}',alias) and method in ('getMe','sendMessage'))
    out=docker('exec','-i',APP,'curl','-sS','--max-time','20','-X','POST','-H','Content-Type: application/json','--data-binary','@-','http://127.0.0.1:8765/bot'+alias+'/'+method,data=json.dumps(payload,ensure_ascii=False).encode(),timeout=30).stdout
    return json.loads(out)

def event_counts():
    try: data=private(R/'status.log')
    except FileNotFoundError: return Counter()
    allowed={'OUTBOUND_GUARD_DENIED','OUTBOUND_PROVIDER_ERROR','OUTBOUND_MESSAGE_OK','OUTBOUND_MENU_OK','OUTBOUND_OTHER_OK','OUTBOUND_PROVIDER_REJECTED','UPDATE_DENIED','UPDATE_ACCEPTED','APP_DELIVERY_ERROR','APP_DELIVERY_REJECTED','APP_DELIVERY_OK','APP_HTTP_OK','APP_HTTP_REJECTED','POLL_ERROR'}
    return Counter(s for s in data.decode('ascii').splitlines() if s in allowed)

def diagnose_log():
    # The private contents remain captured in root memory; only enum flags leave.
    raw=docker('exec',APP,'sh','-ec','if test -f /app/error_log; then tail -c 262144 /app/error_log; fi',check=False).stdout.lower()
    for needle,category in ((b'php fatal error','PHP_FATAL'),(b'pdoexception','PHP_DB_ERROR'),(b'[webhook] update acceptance deferred','PHP_UPDATE_DEFERRED'),(b'staging request denied','APP_GUARD_DENIED'),(b'telegram rejected the request','APP_TELEGRAM_REJECTED')):
        if needle in raw: mark('MYSQL_CLASS_START_'+category)

def main():
    os.umask(0o077)
    pid=guard(); mark('MYSQL_CLASS_START_TARGET_VERIFIED')
    old={n:private(R/n) for n in OLD_HASHES}
    new={n:(Path(sys.argv[1])/n).read_bytes() for n in NEW_HASHES}
    require(all(sha(new[n])==NEW_HASHES[n] for n in new))
    require(set(old)==set(new))
    already=all(sha(old[n])==sha(new[n]) for n in old)
    require(already or all(sha(old[n])==OLD_HASHES[n] for n in old))
    for name,value in new.items(): compile(value,name,'exec')
    cfg=json.loads(private(R/'broker.json')); front=json.loads(private(R/'front.json'))
    require(set(cfg['aliases'])=={'primary','seller'} and cfg['aliases']==front['aliases'] and cfg['active_roles']==['primary'] and len(cfg['tester_ids'])==1)
    tester=cfg['tester_ids'][0]; require(type(tester)==int and 0<tester<10**16)
    alias=cfg['aliases']['primary']; require(local_api(alias,'getMe',{}).get('ok') is True)
    diagnose_log()
    changed=False
    try:
        if not already:
            changed=True; stop(); install(new); start(pid)
        require(local_api(alias,'getMe',{}).get('ok') is True); db_readonly(OLD)
        require(docker('exec',APP,'sh','-ec','ls /sys/class/net').stdout.strip()==b'lo')
    except Exception:
        if changed:
            try: stop(); install(old); start(pid,False); mark('MYSQL_CLASS_START_ROLLBACK_OK')
            except Exception: mark('MYSQL_CLASS_START_ROLLBACK_FAILED')
        raise
    mark('MYSQL_CLASS_START_ALREADY_REPAIRED' if already else 'MYSQL_CLASS_START_REPAIRED')
    if not already:
        # One fixed test message only, to the approved tester, after installation.
        probe=local_api(alias,'sendMessage',{'chat_id':tester,'text':'آزمون اتصال ربات تست ۲.۷؛ این پیام فقط از محیط آزمایشی ارسال شده است.'})
        mark('MYSQL_CLASS_START_OUTBOUND_PROBE_OK' if probe.get('ok') is True else 'MYSQL_CLASS_START_OUTBOUND_PROBE_FAILED')
    # Never fabricate or replay a Telegram user event. Observe only genuine
    # updates received from Telegram; an already-approved rerun is read-only.
    for _ in range(20 if not already else 1):
        status=event_counts()
        if status['OUTBOUND_MENU_OK']>0: break
        time.sleep(1)
    status=event_counts()
    for event,category in (('UPDATE_ACCEPTED','UPDATE_ACCEPTED'),('APP_HTTP_OK','APP_HTTP_OK'),('APP_HTTP_REJECTED','APP_HTTP_REJECTED'),('OUTBOUND_GUARD_DENIED','GUARD_DENIED'),('OUTBOUND_PROVIDER_ERROR','PROVIDER_ERROR'),('OUTBOUND_PROVIDER_REJECTED','PROVIDER_REJECTED'),('OUTBOUND_MENU_OK','MENU_OK'),('POLL_ERROR','POLL_ERROR')):
        if status[event]>0: mark('MYSQL_CLASS_START_'+category)
    if not status['OUTBOUND_MENU_OK']: mark('MYSQL_CLASS_START_MENU_NOT_OBSERVED')
    diagnose_log(); db_readonly(OLD); mark('MYSQL_CLASS_BASELINE_UNCHANGED')
    mark('TASK_OK')

if __name__=='__main__':
    try: main()
    except Exception:
        mark('TASK_FAILED'); raise SystemExit(1) from None
YASB_REPAIR_SOURCE_6
if ! (cd "$work" && /usr/bin/python3 -B -m unittest -q test_telegram_guard test_telegram_broker test_telegram_bridge) > "$work/test.log" 2>&1; then
  echo YASB_STATUS TASK_FAILED; exit 1
fi
echo YASB_STATUS MYSQL_CLASS_START_UNIT_TESTS_OK
/usr/bin/python3 -I -B "$work/repair_live.py" "$work"
