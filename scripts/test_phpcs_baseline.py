#!/usr/bin/env python3
"""Tests for scripts/phpcs_baseline.py."""

import pathlib
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import phpcs_baseline as pb  # noqa: E402

failures = 0


def check(name, ok):
    global failures
    print(("ok  " if ok else "FAIL ") + name)
    failures += 0 if ok else 1


def report(*messages):
    files = {}
    for path, kind, source in messages:
        files.setdefault("/runner/work/reactwoo-mainwp/" + path, {"messages": []})["messages"].append({"type": kind, "source": source, "line": 1, "message": "m"})
    return {"totals": {}, "files": files}


SQL = "WordPress.DB.PreparedSQL.InterpolatedNotPrepared"
ESC = "WordPress.Security.EscapeOutput.OutputNotEscaped"
base = {"reactwoo-support-portal/includes/class-rw-sites.php": {SQL: 2}}

counts, _ = pb.error_counts(report(("reactwoo-support-portal/includes/class-rw-sites.php", "ERROR", SQL)))
check("paths are made relative to the repository", "reactwoo-support-portal/includes/class-rw-sites.php" in counts)
check("errors within the baseline pass", pb.new_errors(counts, base) == [])

counts, _ = pb.error_counts(report(*[("reactwoo-support-portal/includes/class-rw-sites.php", "ERROR", SQL)] * 3))
check("one more error of a baselined sniff fails", len(pb.new_errors(counts, base)) == 1)

counts, _ = pb.error_counts(report(("reactwoo-support-portal/includes/class-rw-sites.php", "ERROR", ESC)))
check("a new sniff in a baselined file fails", len(pb.new_errors(counts, base)) == 1)

counts, _ = pb.error_counts(report(("reactwoo-maint-bridge/includes/new.php", "ERROR", ESC)))
check("an error in a new file fails", len(pb.new_errors(counts, base)) == 1)

counts, _ = pb.error_counts(report(("reactwoo-maint-bridge/includes/new.php", "WARNING", ESC)))
check("warnings never fail", pb.new_errors(counts, base) == [])

real = pb.load_baseline()
check("the committed baseline lists 151 reviewed errors", sum(sum(v.values()) for v in real.values()) == 151)
check("every baselined path is inside a plugin", all(p.startswith(pb.PLUGINS) for p in real))

sys.exit(1 if failures else 0)
