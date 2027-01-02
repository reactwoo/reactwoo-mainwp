#!/usr/bin/env python3
"""Build the two standalone Maintenance packages from tracked Git bytes only."""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import subprocess
import zipfile
from pathlib import Path, PurePosixPath

ROOT = Path(__file__).resolve().parent.parent
PLUGINS = {
    "reactwoo-support-portal": ("0.5.51", "RW_PORTAL_VERSION"),
    "reactwoo-maint-bridge": ("0.9.15", "RW_MAINT_VERSION"),
}
FIXED_DATE = (1980, 1, 1, 0, 0, 0)


def git(*args: str) -> bytes:
    return subprocess.check_output(["git", "-C", str(ROOT), *args])


def build(folder: str, version: str, constant: str, out: Path) -> dict:
    entries = {}
    for row in git("ls-tree", "-r", "-z", "HEAD", "--", folder).split(b"\x00"):
        if not row:
            continue
        metadata, raw_path = row.split(b"\t", 1)
        mode, kind, oid = metadata.decode("ascii").split()
        path = raw_path.decode("utf-8")
        parts = PurePosixPath(path).parts
        if mode not in {"100644", "100755"} or kind != "blob" or not parts or parts[0] != folder:
            raise RuntimeError(f"Unexpected Git entry: {path}")
        if any(p in {".", ".."} or p.startswith(".") for p in parts) or "\\" in path:
            raise RuntimeError(f"Unsafe or unexpected hidden plugin entry: {path}")
        entries[path] = git("cat-file", "blob", oid)
    main = f"{folder}/{folder}.php"
    source = entries[main].decode("utf-8")
    if re.search(r"^\s*\*\s*Version:\s*([^\s]+)", source, re.M).group(1) != version:
        raise RuntimeError(f"Wrong version header in {main}")
    if f"define( '{constant}', '{version}' );" not in source:
        raise RuntimeError(f"Wrong version constant in {main}")
    package = out / f"{folder}-{version}.zip"
    with zipfile.ZipFile(package, "w", zipfile.ZIP_STORED) as zf:
        for path, content in sorted(entries.items()):
            info = zipfile.ZipInfo(path, FIXED_DATE)
            info.compress_type = zipfile.ZIP_STORED
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            zf.writestr(info, content)
    with zipfile.ZipFile(package) as zf:
        if zf.testzip() is not None or zf.namelist() != sorted(entries):
            raise RuntimeError(f"ZIP integrity or file list check failed: {package}")
        if any(zf.read(p) != content for p, content in entries.items()):
            raise RuntimeError(f"ZIP data does not match Git tree: {package}")
    return {"filename": package.name, "version": version, "members": len(entries),
            "sha256": hashlib.sha256(package.read_bytes()).hexdigest()}


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--output", type=Path, required=True)
    out = parser.parse_args().output.resolve()
    out.mkdir(parents=True, exist_ok=True)
    manifest = {"source_commit": git("rev-parse", "HEAD").decode("ascii").strip(),
                "source_tree": git("rev-parse", "HEAD^{tree}").decode("ascii").strip(),
                "packages": [build(folder, version, constant, out)
                             for folder, (version, constant) in PLUGINS.items()]}
    (out / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
    sums = "".join(f"{p['sha256']}  {p['filename']}\n" for p in manifest["packages"])
    (out / "SHA256SUMS.txt").write_text(sums, encoding="ascii")
    print(json.dumps(manifest, indent=2))


if __name__ == "__main__":
    main()
