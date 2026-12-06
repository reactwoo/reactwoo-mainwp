# Connect gateway API v1 (maint.reactwoo.com)

Namespace `reactwoo-connect/v1` on the maint bridge (0.3.14+). Only the Support Portal calls it, signed with the hub shared secret (HMAC-SHA256 over `METHOD|route|timestamp|nonce|sha256(body)`). Every route is a POST so the tenant id is inside the signed body.

| Route | Body | Result |
|---|---|---|
| `POST /jobs` | `portal_site_id`, `tenant_id`, `capability`, `idempotency_key` (8–128 of `A-Za-z0-9._:-`), `args` (object, ≤16 KB), `actor` | 201 new job, 200 same job for a repeated request |
| `POST /jobs/{job_id}/status` | `tenant_id` | 200 job, 404 if missing or another tenant |
| `POST /jobs/{job_id}/cancel` | `tenant_id` | 200 cancelled; 409 if already started |

Job (`connect.job/v1`, schema `connect-job.v1.schema.json`): `schema`, `job_id` (26 hex), `state`, `capability`, `portal_site_id`, `attempts`, `error_code` (null when none), `result`, `created_at`, `finished_at` (RFC 3339 UTC, null until finished). Arguments and idempotency keys are never returned. Errors use the WordPress REST shape `{code, message, data: {status}}` (`connect-error.v1.schema.json`).

States: `queued → executing → completed | failed | unknown_outcome`, or `queued → cancelled`. A write that dies or crashes mid-run is `unknown_outcome` and is never retried automatically.

Checks at intake (fail closed) and again, uncached, just before a write runs:

| Error | Status | Meaning |
|---|---|---|
| `rw_connect_invalid` / `rw_connect_unknown_capability` | 400 / 413 | Bad request |
| `rw_connect_idempotency_conflict` | 409 | Key reused for different arguments |
| `rw_remote_actions_paused` | 503 | Hub paused (every job, reads included) |
| `rw_connect_entitlement_unavailable` | 503 | Portal entitlement could not be fetched |
| `rw_connect_tenant_mismatch` | 403 | Site belongs to another customer |
| `rw_connect_capability_unavailable` | 409 | Capability not `enabled` for the site |
| `rw_connect_not_entitled` | 403 | Write with `writes_allowed: false` (message lists reasons) |

Jobs run in the background (Action Scheduler if present, else WP-Cron), one at a time per site (MySQL `GET_LOCK`). A five-minute sweep runs queued jobs whose event was lost and marks jobs executing for over 15 minutes as `unknown_outcome`.

Phase 1 registers no executors: every job ends `failed` with `rw_connect_no_executor` until an executor is added with `RW_Connect_Gateway::register_executor()`.
