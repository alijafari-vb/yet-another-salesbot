import json
import os
import stat
import tempfile
import unittest
from pathlib import Path
from prepare_staging_worker import build_config, write_config

def fixture():
    channels = {
        "primary": {"botToken": "101:fixture-primary", "webhookSecret": "a"*64, "storeUrl": "https://fixture.invalid/store"},
        "seller": {"botToken": "202:fixture-seller", "webhookSecret": "b"*64, "storeUrl": "https://fixture.invalid/store"},
    }
    return channels

class TestStagingBuilder(unittest.TestCase):
    def build(self, channels=None, url="https://fixture.invalid/api/checkout-gateway.php", ids=None):
        return build_config("fixture", "c"*64, url, channels or fixture(), ids if ids is not None else [101,202])
    def test_exact_five_keys_and_private_file(self):
        config = self.build()
        self.assertEqual(set(config), {"GATEWAY_PEER","GATEWAY_KEY","GATEWAY_CHANNELS","CORE_GATEWAY_URL","STAGING_TESTER_IDS"})
        with tempfile.TemporaryDirectory() as d:
            output = Path(d) / "fixture.json"
            write_config(output, config)
            self.assertEqual(stat.S_IMODE(output.stat().st_mode), 0o600)
            self.assertEqual(json.loads(output.read_text()), config)
            with self.assertRaises(FileExistsError):
                write_config(output, config)
    def test_reject_wrong_endpoint(self):
        with self.assertRaises(ValueError):
            self.build(url="https://fixture.invalid/other")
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
