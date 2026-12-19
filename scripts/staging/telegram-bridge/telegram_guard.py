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
