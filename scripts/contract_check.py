#!/usr/bin/env python3
"""ReactWoo Connect contract check (P1-10).

1. Every docs/contracts/*.schema.json is a valid JSON Schema (2020-12) with an
   x-status of "stable" or "draft".
2. Every example in docs/contracts/examples/<stem>--<label>.json validates
   against docs/contracts/<stem>.schema.json, and every schema has one.
3. With --samples DIR, every payload the PHP code produced in the test run
   (tests/run.php with RW_CONTRACT_OUT=DIR) validates too.
4. With --base REF, a stable schema may not change in a breaking way compared
   with REF, and may not be deleted. A breaking change needs a new version
   file (for example entitlement.v2.schema.json).

Exit status 1 on any problem.
"""

import argparse
import json
import pathlib
import subprocess
import sys

from jsonschema import Draft202012Validator, FormatChecker

ROOT = pathlib.Path(__file__).resolve().parent.parent
CONTRACTS = ROOT / "docs" / "contracts"
EXAMPLES = CONTRACTS / "examples"


def load_schemas(directory=CONTRACTS):
    return {p.name[: -len(".schema.json")]: json.loads(p.read_text()) for p in sorted(directory.glob("*.schema.json"))}


def check_schemas(schemas):
    problems = []
    for stem, schema in schemas.items():
        try:
            Draft202012Validator.check_schema(schema)
        except Exception as exc:  # noqa: BLE001
            problems.append(f"{stem}: not a valid JSON Schema: {exc}")
        if schema.get("x-status") not in ("stable", "draft"):
            problems.append(f"{stem}: x-status must be stable or draft")
    return problems


def validate_dir(schemas, directory, kind, require_each=False):
    problems = []
    seen = set()
    if directory.is_dir():
        for path in sorted(directory.glob("*.json")):
            stem = path.name.split("--", 1)[0]
            if stem not in schemas:
                problems.append(f"{kind} {path.name}: no schema named {stem}.schema.json")
                continue
            seen.add(stem)
            validator = Draft202012Validator(schemas[stem], format_checker=FormatChecker())
            for err in sorted(validator.iter_errors(json.loads(path.read_text())), key=lambda e: list(e.path)):
                where = "/".join(str(p) for p in err.absolute_path) or "(root)"
                problems.append(f"{kind} {path.name}: {where}: {err.message}")
    if require_each:
        for stem in schemas:
            if stem not in seen:
                problems.append(f"{stem}: no example in docs/contracts/examples/")
    return problems


def _types(node):
    t = node.get("type")
    if t is None:
        return None
    return set(t) if isinstance(t, list) else {t}


def breaking_changes(old, new, path="$"):
    """Changes to a stable schema that could break a producer or consumer."""
    out = []
    if not isinstance(old, dict) or not isinstance(new, dict):
        return out

    ot, nt = _types(old), _types(new)
    if ot is not None and (nt is None or not ot <= nt):
        if nt is None or ot - nt:
            out.append(f"{path}: type changed from {sorted(ot)} to {sorted(nt) if nt else 'any'}")
    if ot is None and nt is not None and "properties" not in old:
        out.append(f"{path}: type narrowed to {sorted(nt)}")

    if "const" in old and old.get("const") != new.get("const"):
        out.append(f"{path}: const changed from {old['const']!r} to {new.get('const')!r}")
    if "const" not in old and "const" in new:
        out.append(f"{path}: const added")

    if "enum" in old:
        removed = [v for v in old["enum"] if v not in new.get("enum", old["enum"])]
        if "enum" not in new:
            pass
        elif removed:
            out.append(f"{path}: enum values removed {removed}")
    elif "enum" in new:
        out.append(f"{path}: enum added")

    for key in ("pattern", "minimum", "maximum", "minLength", "maxLength", "minItems", "maxItems", "format"):
        if old.get(key) != new.get(key) and (key in old or key in new):
            out.append(f"{path}: {key} changed from {old.get(key)!r} to {new.get(key)!r}")

    old_req, new_req = set(old.get("required", [])), set(new.get("required", []))
    for name in sorted(new_req - old_req):
        out.append(f"{path}: {name} is newly required")
    for name in sorted(old_req - new_req):
        out.append(f"{path}: {name} is no longer required (consumers rely on it)")

    old_ap, new_ap = old.get("additionalProperties", True), new.get("additionalProperties", True)
    if old_ap is not False and new_ap is False:
        out.append(f"{path}: additionalProperties is now false")
    if isinstance(old_ap, dict) and isinstance(new_ap, dict):
        out.extend(breaking_changes(old_ap, new_ap, f"{path}.*"))

    old_props, new_props = old.get("properties", {}), new.get("properties", {})
    for name, sub in old_props.items():
        if name not in new_props:
            out.append(f"{path}.{name}: property removed")
        else:
            out.extend(breaking_changes(sub, new_props[name], f"{path}.{name}"))
    for name in new_props:
        if name not in old_props and old_ap is False and name in new_req:
            pass  # already reported as newly required

    if isinstance(old.get("items"), dict) and isinstance(new.get("items"), dict):
        out.extend(breaking_changes(old["items"], new["items"], f"{path}[]"))
    for key in ("anyOf", "oneOf"):
        if key in old:
            if len(new.get(key, [])) < len(old[key]):
                out.append(f"{path}: {key} options removed")
            else:
                for i, (a, b) in enumerate(zip(old[key], new[key])):
                    out.extend(breaking_changes(a, b, f"{path}<{key}{i}>"))
    return out


def base_schemas(ref):
    try:
        names = subprocess.run(
            ["git", "ls-tree", "--name-only", ref, "docs/contracts/"],
            cwd=ROOT, check=True, capture_output=True, text=True,
        ).stdout.split()
    except subprocess.CalledProcessError as exc:
        raise SystemExit(f"cannot read {ref}: {exc.stderr.strip()}")
    out = {}
    for name in names:
        if not name.endswith(".schema.json"):
            continue
        text = subprocess.run(["git", "show", f"{ref}:{name}"], cwd=ROOT, check=True, capture_output=True, text=True).stdout
        out[pathlib.Path(name).name[: -len(".schema.json")]] = json.loads(text)
    return out


def compat_problems(base, current):
    problems = []
    for stem, old in base.items():
        if old.get("x-status", "stable") != "stable":
            continue
        if stem not in current:
            problems.append(f"{stem}: stable schema deleted")
            continue
        for change in breaking_changes(old, current[stem]):
            problems.append(f"{stem}: breaking change: {change}")
    return problems


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--samples", type=pathlib.Path, help="directory of payloads written by the PHP test run")
    parser.add_argument("--base", help="git ref to compare stable schemas against, e.g. origin/main")
    args = parser.parse_args(argv)

    schemas = load_schemas()
    problems = check_schemas(schemas)
    problems += validate_dir(schemas, EXAMPLES, "example", require_each=True)
    if args.samples:
        if not any(args.samples.glob("*.json")):
            problems.append(f"no samples in {args.samples}: run tests/run.php with RW_CONTRACT_OUT set")
        problems += validate_dir(schemas, args.samples, "sample")
    if args.base:
        problems += compat_problems(base_schemas(args.base), schemas)

    for p in problems:
        print(f"FAIL {p}")
    if problems:
        return 1
    count = len(list(EXAMPLES.glob("*.json")))
    samples = len(list(args.samples.glob("*.json"))) if args.samples else 0
    print(f"ok  {len(schemas)} schemas, {count} examples, {samples} samples" + (f", compatible with {args.base}" if args.base else ""))
    return 0


if __name__ == "__main__":
    sys.exit(main())
