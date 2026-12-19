"""Text/callback staging broker. Provider credentials stay outside the app namespace.
No deployment or credential provisioning is performed by importing this module.
"""
from http.client import HTTPSConnection
from contextlib import nullcontext
import threading
import json
from telegram_guard import Guard, Denied, parse_body, positive, require

MAX_REPLY = 1024 * 1024


class Provider:
    def call(self, identity, method, payload):
        # Endpoint and TLS validation fixed; never follow redirects or accept a host from input.
        conn = HTTPSConnection('api.telegram.org', 443, timeout=30)
        try:
            body = json.dumps(payload, ensure_ascii=False, allow_nan=False).encode()
            conn.request('POST', '/bot' + identity.token + '/' + method, body, {'Content-Type': 'application/json'})
            response = conn.getresponse()
            raw = response.read(MAX_REPLY + 1)
            if response.status not in (200, 400, 403, 429) or len(raw) > MAX_REPLY:
                raise Denied('provider unavailable')
            result = json.loads(raw)
            require(isinstance(result, dict) and type(result.get('ok')) is bool)
            return result
        except Exception:
            raise Denied('provider unavailable') from None
        finally:
            conn.close()


class Broker:
    def __init__(self, guard, provider, deliver):
        require(isinstance(guard, Guard))
        self.guard = guard
        self.provider = provider
        self.deliver = deliver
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
        with self.lock:
            identity, method, data = self.guard.authorize(alias, method, data)
        return self.provider.call(identity, method, data)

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
                self.offset[alias] = update_id + 1
                continue
            # Only acknowledge delivery after app accepts. On failure, do not advance offset.
            if not self.deliver(identity, update):
                break
            self.offset[alias] = update_id + 1
            accepted += 1
        return accepted
