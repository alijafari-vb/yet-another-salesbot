"""Read-only local queue from an already fetched integration ref; no claims or GitHub writes."""
import json
import subprocess
import sys

def git(*args):
    return subprocess.check_output(["git", *args]).decode().strip()

def exists(ref, path):
    return subprocess.run(["git","cat-file","-e",ref+":"+path],
                          stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode == 0

def main():
    ref = sys.argv[1] if len(sys.argv)>1 else "origin/integration/next"
    base = git("rev-parse","--verify",ref+"^{commit}")
    data = json.loads(git("show",base+":docs/coordination/dispatch.json"))
    for task in data["tasks"]:
        tid = task["id"]
        delivered = any(c["status"] == "A" and c["path"].startswith("docs/coordination/handoffs/") and exists(base,c["path"])
                        for c in task["changes"])
        delivered = delivered or (task["kind"] == "adr_proposal_only" and exists(base, f"docs/coordination/decisions/{tid}.md"))
        missing = [p for p in [task["card"]] + task["depends_on_artifacts"] if not exists(base,p)]
        state = "delivered" if delivered else "eligible" if task["state"]=="ready" and not missing else task["state"]
        if state=="ready" and missing:
            state="blocked"
        print(json.dumps({"base":base,"role":task["role"],"task":tid,"state":state,"missing":missing,"branch":task["branch"]}))
    print("Local eligibility only; check remote PR/branch and owner dispatch before writing.",file=sys.stderr)

if __name__=="__main__":
    main()
