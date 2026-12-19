#!/usr/bin/env python3
"""Build and verify a WordPress plugin ZIP from Git-tracked files."""
from __future__ import annotations
import fnmatch, subprocess, sys, zipfile
from pathlib import Path, PurePosixPath

ROOT = Path(__file__).resolve().parents[1]
PLUGIN_DIR = "archondigital-autoblog"
OUTPUT = ROOT / "dist" / (PLUGIN_DIR + ".zip")
REQUIRED = (
    "archondigital-autoblog.php", "readme.txt", "uninstall.php",
    "includes/Autoloader.php", "includes/License/FreemiusBootstrap.php",
    "vendor/freemius/start.php",
)
FORBIDDEN_PREFIXES = (
    "tests/", "docs/", ".git/", ".github/", "tools/",
    "public/assets/aistudio/",
)
FORBIDDEN_FILES = {
    ".distignore", ".gitignore", "README.md", "package.json", "dev-server.mjs",
    "stage5-diagnostic-verbose.txt", "stage5-diagnostic.txt",
    "stage6-test-output.txt", "stage6-validation-after-slot-fix.txt",
    "stage6-validation.txt", "stage7-diagnostic.txt", "stage7-fatal-error.txt",
    "stage7-fatal-probe.php", "stage7-shutdown-diagnostic.php",
    "stage8-full-suite-diagnostic.txt", "stage8-full-suite-rerun.txt",
    "stage8a-from-k07-diagnostic.txt", "test-run-full.txt",
}

def tracked_files():
    result = subprocess.run(["git", "ls-files", "-z"], cwd=ROOT, check=True, capture_output=True)
    return [item.decode("utf-8") for item in result.stdout.split(b"\0") if item]

def load_patterns():
    return [line.strip().rstrip("/") for line in (ROOT / ".distignore").read_text(encoding="utf-8").splitlines()
            if line.strip() and not line.lstrip().startswith("#")]

def ignored(path, patterns):
    for pattern in patterns:
        if path == pattern or path.startswith(pattern + "/") or fnmatch.fnmatchcase(path, pattern):
            return True
        if "/" not in pattern and any(fnmatch.fnmatchcase(part, pattern) for part in PurePosixPath(path).parts):
            return True
    return False

def main():
    patterns = load_patterns()
    files = []
    for relative in tracked_files():
        if ignored(relative, patterns):
            continue
        source = ROOT / relative
        if source.is_symlink():
            raise RuntimeError("Refusing symlink in package: " + relative)
        if source.is_file():
            files.append(relative)
    missing = sorted(set(REQUIRED) - set(files))
    if missing:
        raise RuntimeError("Required runtime files missing: " + ", ".join(missing))
    OUTPUT.parent.mkdir(parents=True, exist_ok=True)
    if OUTPUT.exists():
        OUTPUT.unlink()
    with zipfile.ZipFile(OUTPUT, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
        for relative in sorted(files):
            archive.write(ROOT / relative, PLUGIN_DIR + "/" + relative)
    with zipfile.ZipFile(OUTPUT, "r") as archive:
        archived_files = {name[len(PLUGIN_DIR) + 1:] for name in archive.namelist()
                          if name.startswith(PLUGIN_DIR + "/") and not name.endswith("/")}
        missing = sorted(set(REQUIRED) - archived_files)
        if missing:
            raise RuntimeError("ZIP verification missing required files: " + ", ".join(missing))
        bad = sorted(path for path in archived_files if path in FORBIDDEN_FILES
                     or any(path.startswith(prefix) for prefix in FORBIDDEN_PREFIXES))
        if bad:
            raise RuntimeError("Forbidden files found in ZIP: " + ", ".join(bad))
        if len(archived_files) != len(files):
            raise RuntimeError("ZIP file count mismatch")
    print("Package: dist/archondigital-autoblog.zip")
    print("Files: " + str(len(files)))
    print("Bytes: " + str(OUTPUT.stat().st_size))
    print("Required runtime files: PASS")
    print("Distribution exclusions: PASS")

if __name__ == "__main__":
    try:
        sys.exit(main())
    except Exception as error:
        print("PACKAGE ERROR: " + str(error), file=sys.stderr)
        sys.exit(1)
