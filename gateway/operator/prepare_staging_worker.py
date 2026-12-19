#!/usr/bin/env python3
"""Owner-input-only configuration builder for the dedicated staging Worker."""
import argparse
import getpass
import json
import os
import re
import warnings
from urllib.parse import urlsplit

ROLES = ("primary", "seller")

def https_url(value, *, core=False):
    parsed = urlsplit(value)
    if (parsed.scheme != "https" or not parsed.hostname
            or parsed.username or parsed.password or parsed.fragment):
        raise ValueError("Invalid HTTPS configuration")
    if core and (parsed.path != "/api/checkout-gateway.php" or parsed.query):
        raise ValueError("Invalid core gateway endpoint")
    return value

def build_config(peer, key, core_url, channels, tester_ids):
    if not re.fullmatch(r"[a-z][a-z0-9-]{0,63}", peer):
        raise ValueError("Invalid staging peer")
    if not re.fullmatch(r"[0-9a-f]{64}", key):
        raise ValueError("Invalid staging peer key")
    if set(channels) != set(ROLES):
        raise ValueError("Both staging roles are required")
    tokens = set()
    secrets = set()
    for role in ROLES:
        entry = channels[role]
        if set(entry) != {"botToken", "webhookSecret", "storeUrl"}:
            raise ValueError("Invalid channel fields")
        token = entry["botToken"]
        secret = entry["webhookSecret"]
        if not re.fullmatch(r"[1-9][0-9]*:[A-Za-z0-9_-]+", token):
            raise ValueError("Invalid test bot credential")
        if not re.fullmatch(r"[0-9a-f]{64}", secret):
            raise ValueError("Invalid staging webhook credential")
        bot_id = token.split(":", 1)[0]
        if bot_id in tokens or secret in secrets:
            raise ValueError("Staging channels must use distinct identities")
        tokens.add(bot_id)
        secrets.add(secret)
        https_url(entry["storeUrl"])
    if (not isinstance(tester_ids, list) or not 1 <= len(tester_ids) <= 100
            or any(type(i) is not int or not 0 < i <= 9007199254740991 for i in tester_ids)
            or len(set(tester_ids)) != len(tester_ids)):
        raise ValueError("Invalid staging tester allowlist")
    return {
        "GATEWAY_PEER": peer,
        "GATEWAY_KEY": key,
        "GATEWAY_CHANNELS": json.dumps(channels, separators=(",", ":")),
        "CORE_GATEWAY_URL": https_url(core_url, core=True),
        "STAGING_TESTER_IDS": json.dumps(tester_ids, separators=(",", ":")),
    }

def write_config(path, config):
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL
    flags |= getattr(os, "O_NOFOLLOW", 0)
    fd = os.open(path, flags, 0o600)
    with os.fdopen(fd, "w", encoding="utf-8") as file:
        json.dump(config, file, ensure_ascii=False)
        file.write("\n")

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", required=True, help="New private file; never overwritten")
    args = parser.parse_args()
    warnings.simplefilter("error", getpass.GetPassWarning)
    try:
        # All values are supplied by the owner from an approved staging source.
        # This utility never reads the existing runtime, environment, or bot config.
        peer = getpass.getpass("Staging peer name: ")
        key = getpass.getpass("Staging peer key: ")
        core = getpass.getpass("Approved staging HTTPS core URL: ")
        channels = {}
        for role in ROLES:
            channels[role] = {
                "botToken": getpass.getpass(role + " test bot token: "),
                "webhookSecret": getpass.getpass(role + " staging webhook secret: "),
                "storeUrl": getpass.getpass(role + " staging store URL: "),
            }
        ids = json.loads(getpass.getpass("Approved tester IDs (JSON integer array): "))
        config = build_config(peer, key, core, channels, ids)
        write_config(args.output, config)
    except (ValueError, TypeError, KeyError, OSError, EOFError, KeyboardInterrupt, getpass.GetPassWarning):
        print("STOP: input invalid, unavailable, or output already exists; no values disclosed.")
        return 1
    print("PASS: new private staging JSON created. No publication or transfer performed.")
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
