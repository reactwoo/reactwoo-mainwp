#!/usr/bin/env python3
"""Create the support connector zip. CI writes an unversioned filename."""

from __future__ import annotations

import json
import os
import re
import zipfile
from pathlib import Path

# Every file in the plugin folder is packed (a hand-kept list once dropped
# uninstall.php). Hidden files are skipped.
#
# The zip is reproducible: sorted entries, fixed timestamps and permissions,
# stored without compression so zlib versions cannot change the bytes. The
# same commit always gives the same sha256, so the catalogue's sha256 can be
# checked against a local build.
FIXED_DATE = (1980, 1, 1, 0, 0, 0)


def plugin_files(source: Path) -> list[Path]:
    files = []
    for root, dirs, names in os.walk(source):
        dirs[:] = sorted(d for d in dirs if not d.startswith("."))
        for name in names:
            if not name.startswith("."):
                files.append(Path(root) / name)
    return sorted(files, key=lambda p: p.relative_to(source).as_posix())


def main() -> None:
    repo_root = Path(__file__).resolve().parent.parent
    pkg = json.loads((repo_root / "package.json").read_text(encoding="utf-8"))
    cfg = pkg.get("reactwooBuild") or {}
    folder = str(cfg.get("pluginFolder") or "reactwoo-support-connector")
    source = repo_root / str(cfg.get("sourceDir") or folder)
    zip_name = str(cfg.get("zipFile") or f"{folder}.zip")
    ci = os.environ.get("CI", "").lower() in ("1", "true", "yes")
    if not ci:
        text = (source / str(cfg.get("mainPhp") or f"{folder}.php")).read_text(encoding="utf-8", errors="replace")
        match = re.search(r"^\s*\*\s*Version:\s*([^\s\r\n]+)", text, re.MULTILINE)
        if match:
            stem = Path(zip_name).stem
            zip_name = f"{stem}-{match.group(1).strip()}{Path(zip_name).suffix or '.zip'}"

    out = repo_root / zip_name
    if out.exists():
        out.unlink()

    with zipfile.ZipFile(out, "w", zipfile.ZIP_STORED) as zf:
        for filepath in plugin_files(source):
            rel = filepath.relative_to(source).as_posix()
            info = zipfile.ZipInfo(f"{folder}/{rel}", date_time=FIXED_DATE)
            info.compress_type = zipfile.ZIP_STORED
            info.external_attr = (0o100644 & 0xFFFF) << 16
            info.create_system = 3
            zf.writestr(info, filepath.read_bytes())

    with zipfile.ZipFile(out, "r") as zf:
        names = zf.namelist()
        if any("\\" in name or name.startswith(f"{folder}/{folder}/") for name in names):
            raise RuntimeError("Invalid connector zip structure")
        if f"{folder}/{folder}.php" not in names:
            raise RuntimeError("Connector main file missing from zip")

    print(f"Created: {out}")


if __name__ == "__main__":
    main()
