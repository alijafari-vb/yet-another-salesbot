#!/usr/bin/env python3
"""Build the dedicated staging Worker configuration from approved staging inputs."""
import argparse
import getpass
import json
import os
import re
import secrets
import stat
import warnings
from urllib.parse import urlsplit

ROLES = ("primary", "seller")
NEW_STAGING_PEER = "yasb-staging-edge-v1"

def https_url(value, *, core=False):
    parsed = urlsplit(value)
    if (parsed.scheme != "https" or not parsed.hostname
            or parsed.username or parsed.password or parsed.fragment):
        raise ValueError("Invalid HTTPS configuration")
    if core and (parsed.path != "/api/checkout-gateway.php" or parsed.query):
        raise ValueError("Invalid core gateway endpoint")
    return value

def validate_routes(routes):
    if not isinstance(routes, list) or not routes:
        raise ValueError("Invalid failover routes")
    names = set()
    result = []
    for index, entry in enumerate(routes):
        if not isinstance(entry, dict) or set(entry) - {"name", "url", "priority", "capabilities"}:
            raise ValueError("Invalid failover route")
        name = entry.get("name")
        if not isinstance(name, str) or not re.fullmatch(r"[a-z][a-z0-9-]{0,63}", name) or name in names:
            raise ValueError("Invalid failover route name")
        names.add(name)
        url = https_url(entry.get("url"), core=True)
        priority = entry.get("priority", (index + 1) * 10)
        if type(priority) is not int or priority < 1 or priority > 9999:
            raise ValueError("Invalid failover route priority")
        route = {"name": name, "url": url, "priority": priority}
        capabilities = entry.get("capabilities")
        if capabilities is not None:
            if not isinstance(capabilities, dict) or any(
                    key not in {"primaryMiniApp", "sellerSupport", "sellerCards", "sellerPlans", "telegramUpdates"}
                    or type(value) is not bool for key, value in capabilities.items()):
                raise ValueError("Invalid failover route capabilities")
            route["capabilities"] = capabilities
        result.append(route)
    return result

def build_config(peer, key, core_url, channels, tester_ids, *, ingress_password, pending_seller=False,
                 routes=None, dynamic_registry=False):
    if not re.fullmatch(r"[a-z][a-z0-9-]{0,63}", peer):
        raise ValueError("Invalid staging peer")
    if not re.fullmatch(r"[0-9a-f]{64}", key):
        raise ValueError("Invalid staging peer key")
    if not re.fullmatch(r"[0-9a-f]{64}", ingress_password) or ingress_password == key:
        raise ValueError("Invalid independent staging ingress password")
    roles = ("primary",) if pending_seller else ROLES
    if set(channels) != set(roles):
        raise ValueError("Invalid roles for the staging setup phase")
    tokens = set()
    secrets = set()
    for role in roles:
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
    config = {
        "GATEWAY_PEER": peer,
        "GATEWAY_KEY": key,
        "GATEWAY_CHANNELS": json.dumps(channels, separators=(",", ":")),
        "CORE_GATEWAY_URL": https_url(core_url, core=True),
        "CORE_GATEWAY_PASSWORD": ingress_password,
        "STAGING_TESTER_IDS": json.dumps(tester_ids, separators=(",", ":")),
    }
    if pending_seller:
        config.update(STAGING_MANAGED_SELLER_PENDING="1", ENABLE_TELEGRAM_UPDATES="1")
    if routes is not None:
        config["GATEWAY_ROUTES"] = json.dumps(validate_routes(routes), separators=(",", ":"))
    if dynamic_registry:
        config["GATEWAY_DYNAMIC_CHANNELS"] = "1"
    return config

def new_staging_peer():
    """Generate an independent staging identity; no existing settings are read."""
    key = secrets.token_hex(32)
    return NEW_STAGING_PEER, key, {
        NEW_STAGING_PEER: {"key": key, "channels": list(ROLES)}
    }


def read_managed_seller(path):
    flags = os.O_RDONLY | os.O_NONBLOCK | os.O_NOFOLLOW
    fd = os.open(path, flags)
    with os.fdopen(fd, encoding="utf-8") as file:
        info = os.fstat(file.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o600:
            raise ValueError("Invalid managed seller artifact permissions")
        bundle = json.load(file)
    reservation = bundle["reservation"]
    core = bundle["coreChannel"]
    worker = bundle["workerChannel"]
    if set(core) != {"seller"} or set(worker) != {"seller"} or reservation["channel"] != "seller":
        raise ValueError("Invalid managed seller channel")
    core, worker = core["seller"], worker["seller"]
    owner, bot, tenant = (reservation[field] for field in ("owner_id", "bot_id", "tenant_id"))
    token = worker["botToken"]
    if (any(type(value) is not int or value < 1 for value in (owner, bot, tenant))
            or core["registrationOwner"] != owner or core["sellerId"] != tenant or core["agentSetup"] is not True
            or core["identityApp"] != reservation["username"] or core["botToken"] != token
            or not isinstance(token, str) or not token.startswith(f"{bot}:")
            or core["webhookSecret"] != worker["webhookSecret"]
            or urlsplit(worker["storeUrl"]).query != "channel=seller"):
        raise ValueError("Managed seller core and Worker settings disagree")
    return worker, owner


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
    parser.add_argument("--new-peer", action="store_true", help="Generate a fresh staging peer, not an existing credential")
    parser.add_argument("--core-peer-output", help="New private core peer fragment; required with --new-peer")
    setup = parser.add_mutually_exclusive_group()
    setup.add_argument("--pending-seller", action="store_true", help="Start the staging Worker with only the manager bot")
    setup.add_argument("--managed-seller", help="Private artifact from checkout-managed-bot.php prepare-staging")
    parser.add_argument("--routes", help="JSON array of private failover core routes (no credentials)")
    parser.add_argument("--dynamic-registry", action="store_true", help="Allow signed core route registry for dynamic seller channels")
    args = parser.parse_args()
    if args.new_peer != bool(args.core_peer_output):
        parser.error("--new-peer and --core-peer-output must be used together")
    if args.new_peer and os.path.abspath(args.output) == os.path.abspath(args.core_peer_output):
        parser.error("Output paths must differ")
    warnings.simplefilter("error", getpass.GetPassWarning)
    try:
        # Sources are supplied explicitly. Never read the current runtime configuration.
        managed = read_managed_seller(args.managed_seller) if args.managed_seller else None
        if args.new_peer:
            if os.path.lexists(args.output) or os.path.lexists(args.core_peer_output):
                raise FileExistsError()
            peer, key, core_peer = new_staging_peer()
        else:
            peer = getpass.getpass("Staging peer name: ")
            key = getpass.getpass("Staging peer key: ")
        core = getpass.getpass("Approved staging HTTPS core URL: ")
        ingress_password = getpass.getpass("Staging core ingress password: ")
        channels = {}
        for role in (("primary",) if args.pending_seller else ROLES):
            if role == "seller" and managed is not None:
                channels[role] = managed[0]
                continue
            channels[role] = {
                "botToken": getpass.getpass(role + " test bot token: "),
                "webhookSecret": getpass.getpass(role + " staging webhook secret: "),
                "storeUrl": getpass.getpass(role + " staging store URL: "),
            }
        ids = json.loads(getpass.getpass("Approved tester IDs (JSON integer array): "))
        routes = json.loads(args.routes) if args.routes else None
        config = build_config(peer, key, core, channels, ids, ingress_password=ingress_password,
                              pending_seller=args.pending_seller, routes=routes,
                              dynamic_registry=args.dynamic_registry)
        if managed is not None and managed[1] not in ids:
            raise ValueError("Managed seller owner must be authorized in the staging Worker")
        if managed is not None:
            # Replace the pending setting when applying the two-channel configuration.
            config.update(STAGING_MANAGED_SELLER_PENDING="0", ENABLE_TELEGRAM_UPDATES="1")
        if args.new_peer:
            write_config(args.core_peer_output, core_peer)
        try:
            write_config(args.output, config)
        except OSError:
            if args.new_peer:
                # Remove only the new fragment this invocation wrote.
                os.unlink(args.core_peer_output)
            raise
    except (ValueError, TypeError, KeyError, OSError, EOFError, KeyboardInterrupt, getpass.GetPassWarning):
        print("STOP: input invalid, unavailable, or output already exists; no values disclosed.")
        return 1
    if args.new_peer:
        print("PASS: two new private staging artifacts created. Peer NOT registered; no publication or transfer performed.")
    else:
        print("PASS: new private staging JSON created. No publication or transfer performed.")
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
