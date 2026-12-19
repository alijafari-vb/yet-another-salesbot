import json
import hashlib
import socket
from pathlib import Path
from unittest import TestCase, main
from unittest.mock import patch, call
import deploy_primary as deploy
import telegram_guard as g
import packet
from deploy_primary import parse_admin,patch_config
from test_telegram_guard import A,B
from test_telegram_broker import FakeProvider

class DeployTest(TestCase):
    def test_exact_legacy_admin_literal(self):
        self.assertEqual(parse_admin(b"<?php\n$adminnumber = '123456789';\n$APIKEY = 'fake';\n"),123456789)
        for data in (b"$adminnumber = getenv('x');", b"$adminnumber = '0';", b"$adminnumber='91';\n$adminnumber='92';"):
            with self.assertRaises((g.Denied,ValueError)): parse_admin(data)
    @patch.object(deploy, 'marker')
    @patch.object(deploy, 'sql', side_effect=[b'1',b'1'])
    def test_explicit_tester_must_match_both(self, sql, marker):
        self.assertEqual(deploy.select_tester('999999999'),999999999)
        self.assertEqual([x.args[0] for x in sql.call_args_list],[deploy.OLD,deploy.DB])
        self.assertEqual(marker.call_args_list,[call('MYSQL_CLASS_TESTER_SECRET_SET'),call('MYSQL_CLASS_TESTER_LEGACY_MATCH'),call('MYSQL_CLASS_TESTER_TARGET_MATCH')])

    @patch.object(deploy, 'marker')
    @patch.object(deploy, 'sql', side_effect=[b'1',b'0'])
    def test_target_mismatch_fails_closed(self, sql, marker):
        with self.assertRaises(g.Denied): deploy.select_tester('999999999')
        self.assertEqual(marker.call_args_list[-1],call('MYSQL_CLASS_TESTER_TARGET_NO_MATCH'))

    @patch.object(deploy, 'marker')
    @patch.object(deploy, 'sql')
    @patch.object(deploy, 'archive_admin', side_effect=ValueError('private'))
    def test_archive_failure_does_not_query(self, archive, sql, marker):
        with self.assertRaises(ValueError): deploy.select_tester('')
        sql.assert_not_called()
        self.assertEqual(marker.call_args_list,[call('MYSQL_CLASS_TESTER_ARCHIVE_FALLBACK'),call('MYSQL_CLASS_TESTER_SOURCE_FAILED')])

    @patch.object(deploy, 'marker')
    @patch.object(deploy, 'sql', side_effect=RuntimeError('private'))
    def test_sql_failure_reports_only_fixed_category(self, sql, marker):
        with self.assertRaises(RuntimeError): deploy.select_tester('999999999')
        self.assertEqual(marker.call_args_list[-1], call('MYSQL_CLASS_TESTER_LEGACY_QUERY_FAILED'))

    @patch.object(deploy, 'marker')
    def test_stage_reports_fixed_category_without_exception(self, marker):
        with self.assertRaises(RuntimeError):
            with deploy.stage('PRIMARY_GETME'):
                raise RuntimeError('private input')
        marker.assert_called_once_with('MYSQL_CLASS_STAGE_PRIMARY_GETME_FAILED')
        marker.reset_mock()
        with deploy.stage('CREDENTIAL_SCAN'):
            pass
        marker.assert_not_called()
        with self.assertRaises(g.Denied):
            with deploy.stage('private input'):
                pass

    @patch.object(deploy, 'marker')
    @patch.object(deploy, 'sql', side_effect=[b'6578616d706c65\t70617373776f7264',b'FF'])
    def test_credential_scan_invalid_encoding_is_classified(self, sql, marker):
        with self.assertRaises(UnicodeDecodeError):
            deploy.secret_values()
        marker.assert_called_once_with('MYSQL_CLASS_STAGE_CRED_COLUMN_DECODE_FAILED')

    @patch.object(deploy, 'marker')
    @patch.object(deploy, 'sql', side_effect=[b'6578616d706c65\t70617373776f7264',b'746573742D6F6E6C79',b''])
    def test_credential_scan_keeps_original_values(self, sql, marker):
        self.assertEqual(deploy.secret_values(),['test-only'])
        marker.assert_not_called()

    @patch.object(deploy, 'marker')
    def test_existing_webhook_is_classified_and_denied(self, marker):
        provider=FakeProvider(); provider.webhook='https://existing.example.test'
        broker=deploy.Broker(g.Guard([A,B],[91]),provider,lambda *_:False)
        with patch.dict(g.PINS,{i:hashlib.sha256((i+'bot').encode()).hexdigest() for i in ('primary','seller')}):
            with self.assertRaises(g.Denied): broker.verify(deploy.stage)
        marker.assert_called_once_with('MYSQL_CLASS_STAGE_PRIMARY_WEBHOOK_EMPTY_FAILED')
        self.assertFalse(broker.ready)

    @patch.object(deploy, 'marker')
    def test_provider_failure_has_fixed_reason(self, marker):
        with self.assertRaises(deploy.ProviderFailure):
            with deploy.stage('PRIMARY_GETME'):
                raise deploy.ProviderFailure('TLS')
        self.assertEqual(marker.call_args_list,[call('MYSQL_CLASS_PROVIDER_TLS'),call('MYSQL_CLASS_STAGE_PRIMARY_GETME_FAILED')])

    @patch('telegram_broker.HTTPSConnection')
    def test_provider_dns_failure_contains_no_private_data(self, connection):
        connection.return_value.request.side_effect=socket.gaierror('private text')
        with self.assertRaises(deploy.ProviderFailure) as ctx:
            deploy.Provider().call(A,'getMe',{})
        self.assertEqual(ctx.exception.category,'DNS')
        self.assertEqual(str(ctx.exception),'provider unavailable')

    @patch.object(deploy, 'marker')
    @patch.object(deploy, 'sql')
    def test_scan_quotes_legacy_identifiers_and_skips_unrelated_columns(self, sql, marker):
        catalog=[('legacy`archive-2','api_key'),('other table','شرح مشتری')]
        def fake_query(name, statement):
            self.assertEqual(name,deploy.DB)
            if 'information_schema.COLUMNS' in statement:
                rows=catalog if 'HEX(' not in statement else [(a.encode().hex(),b.encode().hex()) for a,b in catalog]
                return '\n'.join('\t'.join(row) for row in rows).encode()
            if 'FROM `yasb`.`legacy``archive-2`' in statement:
                self.assertIn('`api_key`',statement)
                return b'746573742D6F6E6C79'
            if 'FROM PaySetting' in statement:
                return b''
            self.fail('unexpected credential query')
        sql.side_effect=fake_query
        self.assertEqual(deploy.secret_values(),['test-only'])
        self.assertEqual(sql.call_count,3)
        marker.assert_not_called()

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
