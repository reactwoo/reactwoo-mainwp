#!/usr/bin/env python3
"""The connector release zip must contain every plugin file, byte for byte,
and be reproducible (same commit, same sha256)."""

import hashlib
import os
import pathlib
import subprocess
import sys
import zipfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
FOLDER = "reactwoo-support-connector"
failures = 0


def check(name, ok):
    global failures
    print(("ok  " if ok else "FAIL ") + name)
    failures += 0 if ok else 1


def build():
    env = dict(os.environ, CI="true")
    subprocess.run([sys.executable, str(ROOT / "scripts" / "package_zip.py")], cwd=ROOT, env=env, check=True, capture_output=True)
    out = ROOT / f"{FOLDER}.zip"
    data = out.read_bytes()
    out.unlink()
    return data


first = build()
second = build()
check("the same commit always produces the same zip", hashlib.sha256(first).digest() == hashlib.sha256(second).digest())

tmp = ROOT / ".package-test.zip"
tmp.write_bytes(first)
with zipfile.ZipFile(tmp) as zf:
    entries = {n: zf.read(n) for n in zf.namelist() if not n.endswith("/")}
tmp.unlink()

tracked = subprocess.run(["git", "ls-files", FOLDER], cwd=ROOT, check=True, capture_output=True, text=True).stdout.split()
expected = {f: (ROOT / f).read_bytes() for f in tracked if not pathlib.Path(f).name.startswith(".")}
check("every tracked plugin file is in the zip (uninstall.php included)", set(expected) == set(entries) and f"{FOLDER}/uninstall.php" in entries)
check("each file in the zip is byte-identical to the repository", all(entries[k] == v for k, v in expected.items() if k in entries))
check("nothing outside the plugin folder is packed", all(k.startswith(f"{FOLDER}/") and "/../" not in k for k in entries))

sys.exit(1 if failures else 0)
