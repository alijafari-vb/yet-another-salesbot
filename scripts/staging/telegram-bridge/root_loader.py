"""Fixed owner-approved SSH entrypoint. This loader receives a verified bundle over stdin.
No code or provider credential is read from the owner comment. No private output escapes.
"""
import json
import os
from pathlib import Path
import re
import subprocess as sp
import sys
import tempfile

# packet.py is concatenated ahead of this loader by the trusted workflow. Its CLI
# entrypoint is removed by the workflow (only the definitions are needed here).


def root_main(expected):
    os.umask(0o077)
    if os.geteuid()!=0 or not re.fullmatch(r'[a-f0-9]{64}',expected): raise ValueError('invalid root context')
    p=sp.run(['ssh-keygen','-lf','/etc/ssh/ssh_host_ed25519_key.pub'],capture_output=True,check=True,timeout=10)
    if p.stdout.decode().split()[1]!=PIN: raise ValueError('wrong host')
    files,cfg=decode(sys.stdin.buffer.read(800001),expected)
    with tempfile.TemporaryDirectory(prefix='yasb27-connect.',dir='/dev/shm') as tmp:
        folder=Path(tmp)
        for name,content in files.items():
            path=folder/name; path.write_bytes(content); os.chmod(path,0o600)
        config=folder/'private.json'; config.write_text(json.dumps(cfg)); os.chmod(config,0o600)
        status=1
        try:
            with (folder/'result').open('wb') as output:
                proc=sp.run(['flock','-w','5','/run/lock/yasb-staging-operator.lock','timeout','900s','/usr/bin/python3','-E','-s','-B',str(folder/'deploy_primary.py'),str(config)],stdin=sp.DEVNULL,stdout=output,stderr=sp.DEVNULL,timeout=920)
                status=proc.returncode
            with (folder/'result').open() as output:
                for i,line in enumerate(output):
                    if i>=40: break
                    if re.fullmatch(r'YASB_STATUS (?:MYSQL_CLASS_[A-Z_]{1,40}|TASK_OK|TASK_FAILED)\n?',line): print(line.strip())
        finally: print('STAGING_TASK_EXIT='+str(status if 0<=status<=255 else 1))
        return status

try:
    raise SystemExit(root_main(sys.argv[1]))
except (Exception, KeyboardInterrupt):
    print('STAGING_TASK_EXIT=1')
    raise SystemExit(1) from None
