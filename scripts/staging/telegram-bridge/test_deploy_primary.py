import json
from pathlib import Path
from unittest import TestCase, main
import telegram_guard as g
import packet
from deploy_primary import parse_admin,patch_config
from test_telegram_guard import A,B

class DeployTest(TestCase):
    def test_exact_legacy_admin_literal(self):
        self.assertEqual(parse_admin(b"<?php\n$adminnumber = '123456789';\n$APIKEY = 'fake';\n"),123456789)
        for data in (b"$adminnumber = getenv('x');", b"$adminnumber = '0';", b"$adminnumber='91';\n$adminnumber='92';"):
            with self.assertRaises((g.Denied,ValueError)): parse_admin(data)
    def test_exact_offline_config(self):
        data=b"<?php\n$APIKEY = '0:offline';\n$adminnumber = '0';\n$usernamebot = 'offline_bot';\n$dbname='yasb';\n"
        out=patch_config(data,{'APIKEY':A.alias,'adminnumber':'91','usernamebot':'StagingBot'})
        self.assertIn(b"$dbname='yasb';",out); self.assertIn(A.alias.encode(),out)
        with self.assertRaises(g.Denied): patch_config(data.replace(b'0:offline',b'live:token'),{'APIKEY':A.alias,'adminnumber':'91','usernamebot':'StagingBot'})
    def test_manifest_and_packet(self):
        files=packet.bundle(Path(__file__).parent); digest=packet.manifest(files)
        raw=packet.encode(files,{'primary':A.token,'seller':B.token},'91',digest)
        actual,cfg=packet.decode(raw,digest); self.assertEqual(actual,files)
        changed=dict(files); changed['telegram_transport.php']+=b'\n'
        self.assertNotEqual(packet.manifest(changed),digest)
        with self.assertRaises(ValueError): packet.encode(changed,{'primary':A.token,'seller':B.token},'91',digest)
        with self.assertRaises(ValueError): packet.decode(raw,'0'*64)
    def test_sensitive_data_guard(self):
        guard=g.Guard([A,B],[91],blocked_values=['example-password'])
        for text in ('secret example-password','123456789:abcdefghijklmno123456789'):
            with self.assertRaises(g.Denied): guard.authorize(A.alias,'sendMessage',{'chat_id':91,'text':text})
if __name__=='__main__': main()
