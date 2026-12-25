import json
import os
import stat
import tempfile
import unittest
from contextlib import redirect_stdout
from io import StringIO
from unittest.mock import patch
from pathlib import Path
from prepare_staging_worker import build_config, write_config, new_staging_peer, NEW_STAGING_PEER, main

def fixture():
    channels = {
        "primary": {"botToken": "101:fixture-primary", "webhookSecret": "a"*64, "storeUrl": "https://fixture.invalid/store"},
        "seller": {"botToken": "202:fixture-seller", "webhookSecret": "b"*64, "storeUrl": "https://fixture.invalid/store"},
    }
    return channels

class TestStagingBuilder(unittest.TestCase):
    def build(self, channels=None, url="https://fixture.invalid/api/checkout-gateway.php", ids=None, ingress_password="d"*64):
        return build_config("fixture", "c"*64, url, channels or fixture(), ids if ids is not None else [101,202],
                            ingress_password=ingress_password)
    def test_new_staging_peer_has_fresh_key_and_only_test_roles(self):
        peer, key, core_fragment = new_staging_peer()
        self.assertEqual(peer, NEW_STAGING_PEER)
        self.assertRegex(key, r"^[0-9a-f]{64}$")
        self.assertEqual(core_fragment, {peer: {"key": key, "channels": ["primary", "seller"]}})
        self.assertNotEqual(key, new_staging_peer()[1])
        cfg = build_config(peer, key, "https://fixture.invalid/api/checkout-gateway.php", fixture(), [101, 202],
                           ingress_password="d"*64)
        self.assertEqual(cfg["GATEWAY_PEER"], peer)
        self.assertEqual(cfg["GATEWAY_KEY"], core_fragment[peer]["key"])

    def test_new_mode_writes_private_matching_fragments_without_peer_prompts(self):
        channels = fixture()
        answers = ["https://fixture.invalid/api/checkout-gateway.php", "d"*64]
        for role in ("primary", "seller"):
            answers.extend(channels[role][field] for field in ("botToken", "webhookSecret", "storeUrl"))
        answers.append("[101, 202]")
        with tempfile.TemporaryDirectory() as d:
            worker = Path(d) / "worker.json"
            core = Path(d) / "core.json"
            argv = ["prepare_staging_worker.py", "--new-peer", "--output", str(worker), "--core-peer-output", str(core)]
            output = StringIO()
            with patch("sys.argv", argv), patch("getpass.getpass", side_effect=answers) as prompts, redirect_stdout(output):
                self.assertEqual(main(), 0)
            self.assertEqual(prompts.call_count, len(answers))
            self.assertTrue(all(stat.S_IMODE(path.stat().st_mode) == 0o600 for path in (worker, core)))
            cfg = json.loads(worker.read_text())
            fragment = json.loads(core.read_text())
            self.assertEqual(fragment[cfg["GATEWAY_PEER"]]["key"], cfg["GATEWAY_KEY"])
            self.assertNotIn(cfg["GATEWAY_KEY"], output.getvalue())
            self.assertIn("Peer NOT registered", output.getvalue())
            with patch("sys.argv", argv), patch("getpass.getpass") as prompts, redirect_stdout(StringIO()):
                self.assertEqual(main(), 1)
                prompts.assert_not_called()
            self.assertEqual(json.loads(worker.read_text()), cfg)

    def test_exact_worker_keys_and_private_file(self):
        config = self.build()
        self.assertEqual(set(config), {"GATEWAY_PEER", "GATEWAY_KEY", "GATEWAY_CHANNELS", "CORE_GATEWAY_URL",
                                       "CORE_GATEWAY_PASSWORD", "STAGING_TESTER_IDS"})
        with tempfile.TemporaryDirectory() as d:
            output = Path(d) / "fixture.json"
            write_config(output, config)
            self.assertEqual(stat.S_IMODE(output.stat().st_mode), 0o600)
            self.assertEqual(json.loads(output.read_text()), config)
            with self.assertRaises(FileExistsError):
                write_config(output, config)

    def test_managed_seller_import_keeps_both_runtimes_in_sync(self):
        channels = fixture()
        seller = channels["seller"]
        seller["storeUrl"] += "?channel=seller"
        bundle = {
            "reservation": {"channel": "seller", "owner_id": 42, "bot_id": 202, "tenant_id": 22,
                            "username": "FixtureSellerBot"},
            "coreChannel": {"seller": {"registrationOwner": 42, "sellerId": 22, "agentSetup": True,
                                       "identityApp": "FixtureSellerBot", "botToken": seller["botToken"],
                                       "webhookSecret": seller["webhookSecret"]}},
            "workerChannel": {"seller": seller},
        }
        primary = channels["primary"]
        answers = ["fixture", "c"*64, "https://fixture.invalid/api/checkout-gateway.php", "d"*64,
                   primary["botToken"], primary["webhookSecret"], primary["storeUrl"]]
        with tempfile.TemporaryDirectory() as d:
            source = Path(d) / "managed.json"
            output = Path(d) / "worker.json"
            write_config(source, bundle)
            argv = ["prepare_staging_worker.py", "--managed-seller", str(source), "--output", str(output)]
            report = StringIO()
            with patch("sys.argv", argv), redirect_stdout(report):
                with patch("getpass.getpass", side_effect=answers + ["[43]"]):
                    self.assertEqual(main(), 1)
                self.assertFalse(output.exists())
                with patch("getpass.getpass", side_effect=answers + ["[42, 43]"]) as prompts:
                    self.assertEqual(main(), 0)
                    self.assertEqual(prompts.call_count, len(answers) + 1)
                config = json.loads(output.read_text())
                self.assertEqual(json.loads(config["GATEWAY_CHANNELS"]), channels)
                self.assertEqual(config["STAGING_MANAGED_SELLER_PENDING"], "0")
                self.assertEqual(config["ENABLE_TELEGRAM_UPDATES"], "1")
                self.assertNotIn(seller["botToken"], report.getvalue())
                self.assertNotIn(seller["webhookSecret"], report.getvalue())
                output.unlink()

                bundle["coreChannel"]["seller"]["webhookSecret"] = "e"*64
                source.write_text(json.dumps(bundle))
                with patch("getpass.getpass") as prompts:
                    self.assertEqual(main(), 1)
                    prompts.assert_not_called()
                bundle["coreChannel"]["seller"]["webhookSecret"] = seller["webhookSecret"]
                source.write_text(json.dumps(bundle))
                source.chmod(0o644)
                with patch("getpass.getpass") as prompts:
                    self.assertEqual(main(), 1)
                    prompts.assert_not_called()
                source.unlink()
                write_config(Path(d) / "elsewhere.json", bundle)
                source.symlink_to(Path(d) / "elsewhere.json")
                with patch("getpass.getpass") as prompts:
                    self.assertEqual(main(), 1)
                    prompts.assert_not_called()
                self.assertFalse(output.exists())

    def test_pending_seller_only_prompts_for_manager_credentials(self):
        primary = fixture()["primary"]
        answers = ["fixture", "c"*64, "https://fixture.invalid/api/checkout-gateway.php", "d"*64,
                   primary["botToken"], primary["webhookSecret"], primary["storeUrl"], "[42]"]
        with tempfile.TemporaryDirectory() as d:
            output = Path(d) / "worker.json"
            argv = ["prepare_staging_worker.py", "--pending-seller", "--output", str(output)]
            with patch("sys.argv", argv), patch("getpass.getpass", side_effect=answers) as prompts, redirect_stdout(StringIO()):
                self.assertEqual(main(), 0)
            self.assertEqual(prompts.call_count, len(answers))
            config = json.loads(output.read_text())
            self.assertEqual(json.loads(config["GATEWAY_CHANNELS"]), {"primary": primary})
            self.assertEqual(config["STAGING_MANAGED_SELLER_PENDING"], "1")
            self.assertEqual(config["ENABLE_TELEGRAM_UPDATES"], "1")
        with self.assertRaises(ValueError):
            self.build(channels={"primary": primary})

    def test_failover_routes_and_dynamic_registry_are_optional_and_validated(self):
        channels = fixture()
        routes = [
            {"name": "primary", "url": "https://core.fixture.invalid/api/checkout-gateway.php", "priority": 10},
            {"name": "backup", "url": "https://backup.fixture.invalid/api/checkout-gateway.php", "priority": 20,
             "capabilities": {"sellerSupport": True, "telegramUpdates": True}},
        ]
        config = self.build(channels)
        config = build_config("fixture", "c"*64, "https://fixture.invalid/api/checkout-gateway.php", channels, [101, 202],
                              ingress_password="d"*64, routes=routes, dynamic_registry=True)
        saved = json.loads(config["GATEWAY_ROUTES"])
        self.assertEqual([route["name"] for route in saved], ["primary", "backup"])
        self.assertEqual(saved[1]["capabilities"], {"sellerSupport": True, "telegramUpdates": True})
        self.assertEqual(config["GATEWAY_DYNAMIC_CHANNELS"], "1")
        for bad in ([], [{"name": "primary", "url": "https://fixture.invalid/other"}],
                    [{"name": "a", "url": "https://a.invalid/api/checkout-gateway.php"},
                     {"name": "a", "url": "https://b.invalid/api/checkout-gateway.php"}],
                    [{"name": "a", "url": "https://a.invalid/api/checkout-gateway.php?key=secret"}],
                    [{"name": "a", "url": "https://a.invalid/api/checkout-gateway.php",
                      "capabilities": {"sellerSupport": "yes"}}]):
            with self.assertRaises(ValueError):
                build_config("fixture", "c"*64, "https://fixture.invalid/api/checkout-gateway.php", channels, [101, 202],
                             ingress_password="d"*64, routes=bad)
    def test_reject_wrong_endpoint(self):
        with self.assertRaises(ValueError):
            self.build(url="https://fixture.invalid/other")
    def test_reject_missing_or_reused_ingress_password(self):
        for password in ("", "c"*64):
            with self.assertRaises(ValueError):
                self.build(ingress_password=password)
    def test_reject_shared_bot(self):
        channels = fixture()
        channels["seller"]["botToken"] = "101:another-fixture"
        with self.assertRaises(ValueError):
            self.build(channels)
    def test_reject_empty_or_invalid_allowlist(self):
        for ids in ([], [0], [1,1], ["1"]):
            with self.assertRaises(ValueError):
                self.build(ids=ids)

if __name__ == "__main__":
    unittest.main()
