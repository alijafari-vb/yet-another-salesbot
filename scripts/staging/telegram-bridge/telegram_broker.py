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
    def __init__(self, guard, provider, deliver, observe=lambda _: None, observe_role=lambda *_: None):
        require(isinstance(guard, Guard))
        self.guard = guard
        self.provider = provider
        self.deliver = deliver
        self.observe = observe
        self.observe_role = observe_role
        self.lock = threading.Lock()
        self.offset = {alias: 0 for alias in guard.identities}
        self.ready = False

    def record(self, identity, event):
        self.observe(event)
        self.observe_role(identity.role, event)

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
            self.record(identity, 'OUTBOUND_PROVIDER_ERROR')
            raise
        if reply.get('ok') is True:
            self.record(identity, 'OUTBOUND_MESSAGE_OK' if method=='sendmessage' else 'OUTBOUND_OTHER_OK')
            if method=='sendmessage':
                markup=data.get('reply_markup')
                if isinstance(markup,str):
                    try: markup=json.loads(markup)
                    except ValueError: markup=None
                if isinstance(markup,dict) and any(isinstance(markup.get(k),list) and any(isinstance(row,list) and row for row in markup[k]) for k in ('inline_keyboard','keyboard')):
                    self.record(identity, 'OUTBOUND_MENU_OK')
        else: self.record(identity, 'OUTBOUND_PROVIDER_REJECTED')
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
                self.record(identity, 'UPDATE_DENIED')
                self.offset[alias] = update_id + 1
                continue
            self.record(identity, 'UPDATE_ACCEPTED')
            # Only acknowledge delivery after app accepts. On failure, do not advance offset.
            try:
                delivered=self.deliver(identity, update)
            except Exception:
                self.record(identity, 'APP_DELIVERY_ERROR')
                raise
            if not delivered:
                self.record(identity, 'APP_DELIVERY_REJECTED')
                break
            self.record(identity, 'APP_DELIVERY_OK')
            self.offset[alias] = update_id + 1
            accepted += 1
        return accepted
