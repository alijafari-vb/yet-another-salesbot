"""Local TLS, synthetic DNS and real PHP storefront entry points."""
import json
import os
from pathlib import Path
import runpy
import socket
import ssl
import subprocess
import tempfile
import time
import unittest

domain = runpy.run_path('scripts/storefront-domain.py')
old, new = 'old.example.test', 'new.example.test'


class DomainTest(unittest.TestCase):
    def test_routes(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'domains.json'
            txt = {}
            def change(action, host=old, channel='alpha', seller=21, tls=lambda _: int(time.time()) + 7200):
                return domain['update'](path, action, host, channel, seller, txt.get, tls)

            def request(host, endpoint='app/storefront.php', channel='alpha', seller=21):
                offer = dict(target='standard', label='Standard', finalPrice=89000, wholesalePrice=54000)
                shops = {channel: dict(sellerId=seller, webOnly=True, offers=dict(standard=offer))}
                env = dict(os.environ, YASB_DOMAIN_REGISTRY=str(path),
                           FAOXIMA_STOREFRONT_WEB_ORIGIN='https://' + host,
                           FAOXIMA_STOREFRONT_WEB_ISSUER='fixture-local',
                           FAOXIMA_CHECKOUT_DRAFT_CHANNELS=json.dumps(shops))
                code = """
                $_SERVER['HTTP_HOST']=$argv[1];
                $_SERVER['HTTPS']='on';
                $_SERVER['REQUEST_METHOD']='GET';
                $_GET['channel']=$argv[2];
                http_response_code(200);
                register_shutdown_function(fn()=>fwrite(STDERR, (string)http_response_code()));
                require $argv[3];
                """
                result = subprocess.run(['php','-r',code,host,channel,endpoint], env=env,
                                        capture_output=True, text=True, check=True)
                return int(result.stderr)

            self.assertEqual(request(old), 404)
            proof = change('issue')['proof']
            txt[old] = ['incorrect']
            with self.assertRaises(ValueError):
                change('verify')
            self.assertEqual(request(old), 404)
            txt[old] = [proof]
            change('verify')
            for endpoint in ['app/storefront.php', 'app/storefront-manifest.php', 'api/storefront.php']:
                self.assertEqual(request(old, endpoint, 'beta'), 404)
                self.assertEqual(request(old, endpoint, seller=22), 404)
            self.assertEqual(request(old), 200)
            self.assertEqual(request(old, 'app/storefront-manifest.php'), 200)
            with self.assertRaises(ValueError):
                change('issue', old, 'beta', 22)
            txt[new] = [change('issue', new)['proof']]
            change('verify')
            self.assertEqual(request(new), 404)
            change('verify', new)
            self.assertEqual(request(old), 404)
            self.assertEqual(request(new), 200)
            with self.assertRaises(ValueError):
                change('verify', old)
            with self.assertRaises(ValueError):
                change('verify', new, tls=lambda _: 1)
            self.assertEqual(request(new), 404)
            change('verify', new)
            txt[new] = []
            with self.assertRaises(ValueError):
                change('verify', new)
            self.assertEqual(request(new), 404)
            txt[new] = [change('issue', new)['proof']]
            change('verify', new)
            self.assertEqual(request(new), 200)
            change('revoke', new)
            self.assertEqual(request(new), 404)
            with self.assertRaises(ValueError):
                change('verify', new)
            path.write_text('{')
            self.assertEqual(request(new), 404)

    def test_tls(self):
        with tempfile.TemporaryDirectory() as directory:
            cert, key = [str(Path(directory) / x) for x in ('cert.pem','key.pem')]
            subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1',
                            '-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost',
                            '-keyout',key,'-out',cert], check=True, stderr=subprocess.DEVNULL)
            with socket.socket() as sock:
                sock.bind(('127.0.0.1',0))
                port = sock.getsockname()[1]
            with subprocess.Popen(['openssl','s_server','-quiet','-www','-accept',f'127.0.0.1:{port}',
                                   '-cert',cert,'-key',key], stderr=subprocess.DEVNULL) as server:
                try:
                    context = ssl.create_default_context(cafile=cert)
                    for attempt in range(50):
                        try:
                            end = domain['certificate_end']('localhost', port, context)
                            break
                        except ConnectionRefusedError:
                            time.sleep(.05)
                    else:
                        self.fail('TLS listener unavailable')
                    self.assertGreater(end, time.time())
                    with self.assertRaises(ssl.SSLCertVerificationError):
                        domain['certificate_end']('127.0.0.1', port, context)
                    with self.assertRaises(ssl.SSLCertVerificationError):
                        domain['certificate_end']('localhost', port)
                finally:
                    server.terminate()


if __name__ == '__main__':
    unittest.main()
