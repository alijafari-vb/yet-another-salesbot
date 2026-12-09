"""Prepare an unpushed batch commit from reviewed member SHA manifest. No network, merge or push."""
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
from verify_scope import changed, verify

def git(*args, env=None, data=None):
    return subprocess.check_output(["git", *args], env=env, input=data).decode().strip()

def main():
    if len(sys.argv)!=2:
        raise SystemExit("usage: build_batch.py reviewed-manifest.json")
    manifest=json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))
    base=manifest["base"]
    bid=manifest["batch_id"]
    members=manifest["members"]
    if not re.fullmatch(r"BATCH-[0-9]{3,6}",bid) or not re.fullmatch(r"[0-9a-f]{40}",base):
        raise SystemExit("invalid batch ID/base")
    path="docs/coordination/batches/"+bid+".json"
    if not 2 <= len(members) <= 4:
        raise SystemExit("2-4 reviewed tasks required")
    with tempfile.TemporaryDirectory() as tmp:
        env=dict(os.environ,GIT_INDEX_FILE=str(Path(tmp)/"index"))
        git("read-tree",base,env=env)
        seen={path}
        parents=[base]
        for member in members:
            source, prior = member["head"], member["review_base"]
            if not all(re.fullmatch(r"[0-9a-f]{40}",x) for x in (source,prior)):
                raise SystemExit("invalid member revision")
            for p,status in changed(prior,source).items():
                if p in seen:
                    raise SystemExit("overlap: "+p)
                seen.add(p)
                if status=="D":
                    git("update-index","--force-remove","--",p,env=env)
                else:
                    entry=git("--literal-pathspecs","ls-tree",source,"--",p)
                    mode,kind,sha=entry.split("\t",1)[0].split()
                    if kind!="blob":
                        raise SystemExit("not a blob")
                    git("update-index","--add","--cacheinfo",mode,sha,p,env=env)
            parents.append(source)
        payload=(json.dumps(manifest,indent=2,sort_keys=True)+"\n").encode()
        sha=git("hash-object","-w","--stdin",data=payload)
        git("update-index","--add","--cacheinfo","100644",sha,path,env=env)
        tree=git("write-tree",env=env)
        args=["commit-tree",tree]
        for parent in parents:
            args += ["-p",parent]
        commit=git(*args,data=("Reviewed integration batch "+bid+"\n").encode())
    verify(base,commit,"coordination/a5/"+bid)
    print(commit)
    print("Unpushed commit only; A5 must verify source PR reviews and CI before publication.",file=sys.stderr)

if __name__=="__main__":
    main()
