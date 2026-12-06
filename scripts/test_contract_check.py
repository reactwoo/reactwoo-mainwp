#!/usr/bin/env python3
"""Tests for scripts/contract_check.py: it must catch breaking changes."""

import copy
import json
import pathlib
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import contract_check as cc  # noqa: E402

failures = 0


def check(name, ok):
    global failures
    print(("ok  " if ok else "FAIL ") + name)
    if not ok:
        failures += 1


base = json.loads((cc.CONTRACTS / "entitlement.v1.schema.json").read_text())


def changed(mutate):
    new = copy.deepcopy(base)
    mutate(new)
    return cc.compat_problems({"entitlement.v1": base}, {"entitlement.v1": new})


check("an unchanged schema is compatible", changed(lambda s: None) == [])
check("adding an optional property is compatible", changed(lambda s: s["properties"].update(extra={"type": "string"})) == [])
check("adding an enum value is compatible", changed(lambda s: s["properties"]["maintenance_plan"]["enum"].append("enterprise")) == [])
check("widening a type is compatible", changed(lambda s: s["properties"].__setitem__("site_id", {"type": ["integer", "string"]})) == [])

for label, mutate in [
    ("removing a property", lambda s: s["properties"].pop("site_url")),
    ("requiring a new field", lambda s: s["required"].append("brand_new")),
    ("dropping a required field", lambda s: s["required"].remove("reasons")),
    ("changing a type", lambda s: s["properties"].__setitem__("tenant_id", {"type": "string"})),
    ("removing an enum value", lambda s: s["properties"]["maintenance_plan"]["enum"].remove("business")),
    ("changing the schema const", lambda s: s["properties"].__setitem__("schema", {"const": "connect.entitlement/v2"})),
]:
    check(f"{label} is a breaking change", len(changed(mutate)) > 0)

check("deleting a stable schema is breaking", cc.compat_problems({"entitlement.v1": base}, {}) != [])
draft = dict(base, **{"x-status": "draft"})
check("draft schemas may change freely", cc.compat_problems({"x.v1": draft}, {}) == [])

schemas = cc.load_schemas()
check("every schema is valid and has a status", cc.check_schemas(schemas) == [])
check("every schema has a valid example", cc.validate_dir(schemas, cc.EXAMPLES, "example", require_each=True) == [])
bad = copy.deepcopy(json.loads((cc.EXAMPLES / "connect-job.v1--queued.json").read_text()))
bad["state"] = "running"
v = cc.Draft202012Validator(schemas["connect-job.v1"])
check("a job with an unknown state fails validation", not v.is_valid(bad))
leak = dict(json.loads((cc.EXAMPLES / "connect-job.v1--queued.json").read_text()), idempotency_key="abc12345")
check("a job that leaks its idempotency key fails validation", not v.is_valid(leak))

if failures:
    print(f"\n{failures} failed")
    sys.exit(1)
