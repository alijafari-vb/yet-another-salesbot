"""Compare the tracked application code in a frozen Rebecca archive to a Git revision."""

import argparse
import json
from pathlib import Path
import stat
import subprocess
import tarfile
import tempfile


ROOT_FILES = frozenset({
    ".htaccess", "admin.php", "botapi.php", "composer.json", "composer.lock", "function.php", "index.php",
    "info.php", "jdf.php", "keyboard.php", "panels.php", "sendmessage.php", "table.php", "version", "webhooks.php",
})
APP_DIRS = frozenset({"api", "app", "cronbot", "customer", "lib", "panel", "payment", "src", "sub", "vpnbot"})
GENERATED_DIRS = ("app/assets/", "panel/uploads/")
STATES = ("identical", "rebecca_initialized", "different", "missing", "unsafe")
HOOK_START = b"$hookParams = ["
HOOK_END = b"if (!is_array($rxSetHookResp) || empty($rxSetHookResp['ok'])) {"
HOOK_REPLACEMENT = b"// Webhook is configured by Rebecca with a secret token.\n"


def included(name):
    parts = name.split("/")
    if len(parts) == 1:
        return name in ROOT_FILES
    return (parts[0] in APP_DIRS and name != "app/index.php" and not name.startswith(GENERATED_DIRS)
            and not any(part.startswith(".") for part in parts) and parts[-1] != "config.php")


def rebecca_table(original):
    # Mirror faoximaTableInitializer in Rebecca d367873. Compare the full result byte for byte.
    if original.count(HOOK_START) != 1:
        return None
    start = original.index(HOOK_START)
    end = original.find(HOOK_END, start)
    if end == -1:
        return None
    close = original.find(b"\n}\n", end)
    if close == -1:
        return None
    return original[:start] + HOOK_REPLACEMENT + original[close + len(b"\n}\n"):]


def compare_file(root, name, reference):
    path = root / name
    try:
        if path.resolve() != path or not stat.S_ISREG(path.lstat().st_mode):
            return "unsafe"
        transformed = rebecca_table(reference) if name == "table.php" else None
        limit = max(len(reference), len(transformed or b"")) + 1
        with path.open("rb") as source:
            installed = source.read(limit)
    except FileNotFoundError:
        return "missing"
    except (OSError, RuntimeError):
        return "unsafe"
    if installed == reference:
        return "identical"
    if transformed is not None and installed == transformed:
        return "rebecca_initialized"
    return "different"


def compare(repo, revision, root, details):
    git = ["git", "-C", str(repo)]
    commit = subprocess.check_output([*git, "rev-parse", "--verify", "--end-of-options", revision + "^{commit}"],
                                     text=True, timeout=30).strip()
    results = {state: [] for state in STATES}
    with tempfile.TemporaryFile() as output:
        subprocess.run([*git, "archive", commit], stdout=output, check=True, timeout=30)
        output.seek(0)
        with tarfile.open(fileobj=output, mode="r:") as reference:
            for entry in reference:
                if entry.isdir() or not included(entry.name):
                    continue
                if entry.isreg():
                    with reference.extractfile(entry) as source:
                        state = compare_file(root, entry.name, source.read())
                else:
                    state = "unsafe"
                results[state].append(entry.name)
    counts = {state: len(paths) for state, paths in results.items()}
    if not sum(counts.values()):
        raise ValueError("The Git reference has no tracked application files in scope.")
    differences = counts["different"] + counts["missing"] + counts["unsafe"]
    report = {"format": 1, "reference": commit, "status": "differences_found" if differences else "scoped_match",
              "counts": counts}
    if details:
        report["paths"] = results
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, default=Path.cwd(), help="trusted local Git repository")
    parser.add_argument("--revision", required=True, help="Git revision in the trusted repository")
    parser.add_argument("--snapshot", required=True, type=Path, help="root of an unpacked, frozen private code archive")
    parser.add_argument("--details", action="store_true", help="include reference file names by status for local review")
    args = parser.parse_args()
    if not args.snapshot.is_dir():
        parser.error("--snapshot must be the root of an unpacked code archive")
    try:
        report = compare(args.repo, args.revision, args.snapshot.resolve(strict=True), args.details)
    except (OSError, ValueError, subprocess.SubprocessError, tarfile.TarError) as error:
        parser.exit(2, f"Could not compare the code archive ({type(error).__name__}).\n")
    print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
