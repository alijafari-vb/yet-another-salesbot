"""Choose draft checks only when a passing baseline for this exact PR/base is known."""
import json
import os
import re
import subprocess
from pathlib import Path
from urllib.request import Request, urlopen

DOCS = {"README.md", "AGENTS.md", "CHANGELOG.md"}
TRACKING = {"checks.tsv", "weights.tsv", "evidence.tsv", "versions.tsv", "steps.tsv"}


def classify(paths):
    mode = "docs"
    if not paths:
        return "full"
    for path in paths:
        if path in DOCS or (path.startswith("docs/") and path.endswith(".md")):
            continue
        # The plan job validates the route/evidence index on every revision.
        if path == "docs/recovery/UI-UX/audit.tsv":
            continue
        if path.startswith("docs/recovery/evidence/") and path.endswith((".png", ".webp", ".jpg", ".txt")):
            continue
        if path in {"docs/recovery/post-2.7/roadmap/" + name for name in TRACKING}:
            continue
        if path.startswith("app/assets/") and path.endswith((".css", ".png", ".webp", ".jpg")):
            mode = "ui"
            continue
        # Includes JS, PHP, SQL, fixtures, CI, packaging, batches and weight definitions.
        return "full"
    return mode


def eligible(event):
    pr = event.get("pull_request", {})
    return (event.get("action") == "synchronize" and pr.get("draft") is True
            and pr["head"]["repo"]["full_name"] == pr["base"]["repo"]["full_name"]
            and re.fullmatch("[0-9a-f]{40}", event.get("before", "")) is not None)


def prior_pass(runs, before, number, base):
    # The PR list in the REST payload can reflect the *current* base. Use the
    # immutable run title written at dispatch and the exact code revision instead.
    matches = [r for r in runs if r["head_sha"] == before and r["event"] == "pull_request"
               and r["path"] == ".github/workflows/regression.yml"
               and r["display_title"] == f"Regression PR {number} base {base}"]
    return bool(matches) and max(matches, key=lambda r: r["id"])["conclusion"] == "success"


def git(*args):
    return subprocess.check_output(["git", *args], stderr=subprocess.DEVNULL, timeout=30)


def select(event):
    if not eligible(event):
        return "full"
    pr, before = event["pull_request"], event["before"]
    head = pr["head"]["sha"]
    if not re.fullmatch("[0-9a-f]{40}", head) or git("rev-parse", "HEAD").decode().strip() != head:
        return "full"
    if b"[full-ci]" in git("log", "-1", "--format=%s", head):
        return "full"
    # Fetch only one commit normally. A multi-commit push or rebase uses full CI
    # if its base is missing. Both sides of a rename must be considered.
    changes = git("diff", "--no-renames", "--name-only", "-z", before, head, "--")
    mode = classify([p.decode() for p in changes.split(b"\0") if p])
    if mode == "full":
        return mode
    url = (os.environ["GITHUB_API_URL"] + "/repos/" + os.environ["GITHUB_REPOSITORY"]
           + "/actions/runs?event=pull_request&head_sha=" + before + "&per_page=50")
    request = Request(url, headers={"Authorization": "Bearer " + os.environ["GH_TOKEN"]})
    with urlopen(request, timeout=10) as response:
        runs = json.load(response)["workflow_runs"]
    if prior_pass(runs, before, pr["number"], pr["base"]["sha"]):
        return mode
    return "full"


if __name__ == "__main__":
    try:
        mode = select(json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text()))
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError) as error:
        print("::notice::Using full regression because the baseline is uncertain (" + type(error).__name__ + ")")
        mode = "full"
    print("Selected regression scope:", mode)
    with open(os.environ["GITHUB_OUTPUT"], "a") as out:
        print("mode=" + mode, file=out)
