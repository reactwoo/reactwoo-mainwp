#!/usr/bin/env python3
"""Fail on PHPCS errors that are not in the reviewed baseline.

PHPCS has no baseline of its own. tools/static/phpcs-baseline.json records,
for each file, how many errors of each sniff were reviewed and accepted (all
false positives; see the review notes in that file). This script reads a
`phpcs --report=json` file and fails when any file has more errors of a sniff
than the baseline allows, or an error in a file or sniff the baseline does not
list. Counts are per file and sniff, not per line, so moving code does not
break the build.

    vendor/bin/phpcs --report=json --report-file=phpcs.json || true
    python3 scripts/phpcs_baseline.py phpcs.json            # check
    python3 scripts/phpcs_baseline.py phpcs.json --write    # print a new baseline

Warnings are reported by PHPCS but never fail the build.
"""

import argparse
import collections
import json
import pathlib
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
BASELINE = ROOT / "tools" / "static" / "phpcs-baseline.json"
PLUGINS = ("reactwoo-support-connector/", "reactwoo-support-portal/", "reactwoo-maint-bridge/")


def relative(path):
    path = str(path).replace("\\", "/")
    for plugin in PLUGINS:
        i = path.find("/" + plugin)
        if i >= 0:
            return path[i + 1:]
        if path.startswith(plugin):
            return path
    return path


def error_counts(report):
    counts = collections.defaultdict(collections.Counter)
    lines = collections.defaultdict(list)
    for path, data in report.get("files", {}).items():
        rel = relative(path)
        for msg in data.get("messages", []):
            if msg.get("type") != "ERROR":
                continue
            counts[rel][msg["source"]] += 1
            lines[(rel, msg["source"])].append(f'{rel}:{msg.get("line")} {msg["source"]}: {msg.get("message", "")}')
    return counts, lines


def new_errors(counts, baseline):
    problems = []
    for rel, sniffs in sorted(counts.items()):
        allowed = baseline.get(rel, {})
        for sniff, n in sorted(sniffs.items()):
            limit = int(allowed.get(sniff, 0))
            if n > limit:
                problems.append((rel, sniff, n, limit))
    return problems


def load_baseline(path=BASELINE):
    if not path.exists():
        return {}
    data = json.loads(path.read_text())
    return data.get("errors", {})


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("report", type=pathlib.Path)
    parser.add_argument("--write", action="store_true", help="print a baseline for the current findings")
    args = parser.parse_args(argv)

    report = json.loads(args.report.read_text())
    counts, lines = error_counts(report)
    totals = report.get("totals", {})

    if args.write:
        errors = {rel: dict(sorted(s.items())) for rel, s in sorted(counts.items())}
        print(json.dumps({"errors": errors}, indent=2))
        return 0

    problems = new_errors(counts, load_baseline())
    for rel, sniff, n, limit in problems:
        print(f"FAIL {rel}: {sniff} {n} (baseline allows {limit})")
        for line in lines[(rel, sniff)]:
            print(f"     {line}")
    if problems:
        print("\nFix these, or if they are reviewed false positives, add a phpcs:ignore with a reason.")
        return 1

    # Tell the author when the baseline can shrink.
    baseline = load_baseline()
    stale = [(rel, sniff, int(n), counts.get(rel, {}).get(sniff, 0)) for rel, s in baseline.items() for sniff, n in s.items() if counts.get(rel, {}).get(sniff, 0) < int(n)]
    for rel, sniff, limit, n in stale:
        print(f"note {rel}: {sniff} now {n}, baseline {limit}; lower it in tools/static/phpcs-baseline.json")
    print(f"ok  no new PHPCS errors ({totals.get('errors', 0)} in baseline, {totals.get('warnings', 0)} warnings)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
