"""A fixed file manifest, with an explicit editable-free owner approval digest."""
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import sys

NAMES=('deploy_primary.py','telegram_bridge.py','telegram_broker.py','telegram_guard.py','telegram_transport.php')
PIN='SHA256:S2XHMFY3WcUgYcC80KA/Da4uCxwqf2uIfFcMC2cEvRg'
TOKEN=re.compile(r'[1-9][0-9]{0,15}:[A-Za-z0-9_-]{20,128}\Z')


def bundle(path): return {name:(Path(path)/name).read_bytes() for name in NAMES}


def manifest(files):
    if set(files)!=set(NAMES) or any(not isinstance(content,bytes) or not 0<len(content)<=100000 for content in files.values()): raise ValueError('invalid fixed bundle')
    content=''.join(hashlib.sha256(files[name]).hexdigest()+'  '+name+'\n' for name in NAMES).encode()
    return hashlib.sha256(content).hexdigest()


def encode(files,tokens,tester_id,expected):
    if manifest(files)!=expected or set(tokens)!={'primary','seller'} or not all(isinstance(v,str) and TOKEN.fullmatch(v) for v in tokens.values()) or tokens['primary']==tokens['seller']:
        raise ValueError('invalid fixed bundle or credentials')
    if not isinstance(tester_id,str) or (tester_id and not re.fullmatch(r'[1-9][0-9]{0,15}',tester_id)): raise ValueError('invalid tester')
    return json.dumps({'files':{name:base64.b64encode(content).decode() for name,content in files.items()},'config':{'tokens':tokens,'tester_id':tester_id}}).encode()


def decode(payload,expected):
    if not isinstance(payload,bytes) or not 0<len(payload)<=800000: raise ValueError('invalid payload')
    packet=json.loads(payload)
    if set(packet)!={'files','config'} or set(packet['files'])!=set(NAMES) or set(packet['config'])!={'tokens','tester_id'}: raise ValueError('invalid payload')
    files={name:base64.b64decode(v,validate=True) for name,v in packet['files'].items()}
    cfg=packet['config']; encode(files,cfg['tokens'],cfg['tester_id'],expected)
    return files,cfg

if __name__=='__main__':
    try:
        files=bundle(Path(__file__).parent)
        if sys.argv[1:]==['digest']:
            print(manifest(files))
        elif len(sys.argv)==3 and sys.argv[1]=='pack':
            sys.stdout.buffer.write(encode(files,{'primary':os.environ['BOT_A'],'seller':os.environ['BOT_B']},os.environ.get('TESTER_ID',''),sys.argv[2]))
        else: raise ValueError('invalid command')
    except Exception: raise SystemExit(1) from None
