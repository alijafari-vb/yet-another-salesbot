"""Operator-only domain leases for dedicated storefront pools."""
import argparse
import fcntl
import json
import os
from pathlib import Path
import re
import secrets
import socket
import ssl
import subprocess
import tempfile
import time


def records(host):
    answer = subprocess.run(
        ['dig', '+short', '+tries=1', '+time=4', 'TXT', '_yasb.' + host + '.'],
        check=True, capture_output=True, text=True, timeout=6)
    return [line[1:-1] for line in answer.stdout.splitlines()
            if re.fullmatch(r'"yasb=[0-9a-f]{48}"', line)]


def certificate_end(host, port=443, context=None):
    context = context or ssl.create_default_context()
    with socket.create_connection((host, port), timeout=5) as conn:
        with context.wrap_socket(conn, server_hostname=host) as stream:
            return int(ssl.cert_time_to_seconds(stream.getpeercert()['notAfter']))


def update(path, action, host, channel, seller, lookup=records, tls=certificate_end):
    if (len(host) > 247 or not re.fullmatch(
            r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}', host)
            or not re.fullmatch('[a-z][a-z0-9-]{0,63}', channel) or seller <= 0):
        raise ValueError('invalid binding')
    with path.with_name(path.name + '.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        entries = json.loads(path.read_text()) if path.exists() else {}
        row = entries.get(host)
        if row is not None and (row['channel'], row['seller']) != (channel, seller):
            raise ValueError('host reserved for another store')
        if action == 'issue':
            if row and row['until'] > time.time():
                raise ValueError('revoke active lease first')
            row = entries[host] = dict(channel=channel, seller=seller, until=0,
                                       proof='yasb=' + secrets.token_hex(24))
        elif action == 'revoke' and row:
            row.update(until=0, proof=None)
        elif action == 'verify' and row and row['proof']:
            try:
                if row['proof'] not in lookup(host):
                    raise ValueError('missing ownership record')
                until = min(int(time.time()) + 3600, tls(host))
                if until <= time.time():
                    raise ValueError('expired certificate')
                for other in entries.values():
                    if other is not row and other['until'] and (other['seller'] == seller or other['channel'] == channel):
                        other.update(until=0, proof=None)
                row['until'] = until
            except (OSError, ValueError, subprocess.SubprocessError):
                row['until'] = 0
        else:
            raise ValueError('no matching challenge')
        with tempfile.NamedTemporaryFile(dir=path.parent, mode='w', delete=False) as out:
            json.dump(entries, out)
            out.flush()
            os.fsync(out.fileno())
            os.fchmod(out.fileno(), 0o640)
        os.replace(out.name, path)
        if action == 'verify' and not row['until']:
            raise ValueError('DNS or TLS verification failed, route disabled')
        return row


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['issue', 'verify', 'revoke'])
    parser.add_argument('host')
    parser.add_argument('channel')
    parser.add_argument('seller', type=int)
    args = parser.parse_args()
    registry = Path(os.environ['YASB_DOMAIN_REGISTRY'])
    result = update(registry, **vars(args))
    if args.action == 'issue':
        print('_yasb.' + args.host, 'TXT', result['proof'])
    else:
        print('Valid until (Unix):', result['until'])
