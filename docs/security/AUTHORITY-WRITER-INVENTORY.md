# Authority writer inventory

Decision RW-AUTH-2026-12-31-01, D1 (phased deny-first adapters; 3/3 A). Every portal code path that changes security-finding authority must commit the shared deny (T1) before it changes the source, or that authority stays denied and the feature stays unmounted.

`tests/authority-writer-inventory.php` scans the portal for functions that write an authority table or option. It fails when a writer appears that isn't listed here, or a listed one disappears. **Dormant:** with `RW_AUTHORITY_FENCED_WRITERS` undefined (the default), nothing below changes runtime behaviour.

## Portal writers

| Writer | Writes | Status (switch on) | Remaining work |
|---|---|---|---|
| `RW_Sites::update_site` | any `managed_sites` column | **Fenced** when the change touches an authority column. It goes through `RW_Authority_Publisher::update_site()` (typed T2 on the dedicated PDO), or is refused. | none |
| `RW_Sites::update_status_by_subscription` | `status` for a subscription's sites | **Fenced:** one deny-first run per matching site (`update_sites()`). | Sites are selected before each fenced write. A site whose status changes in between is still updated, but under its own denial. |
| `RW_Sites::update_user_by_subscription` | `user_id` for a subscription's sites | **Fenced:** one deny-first run per site. | none |
| `RW_Sites::create_pending_site` | inserts a new site | **Denied by default:** a new site has no shared grant row, so Flow refuses it until a fenced writer publishes one. | none |
| `RW_Security_Assessments::write_settings` (via `upsert_settings`) | `security_sites` | **Fenced** for `enabled` / `connector_state` changes (`set_security()`), or refused. Run telemetry (`last_run_id`, `next_due_at`, …) isn't authority and isn't fenced. | none |
| `RW_Portal_Settings::register_settings` | the remote-actions pause (Settings API → `update_option`) | **Fenced:** `sanitize_remote_paused()` writes a change through `set_option()` (portal transition). `update_option()` then finds the value already current and writes nothing. If the fenced write fails, the old value is kept and an admin error is shown. | none for the settings form; other code must not `update_option()` this key |
| `RW_Site_Profile::store` (used by `refresh` and `maybe_schedule`) | `rw_site_profile_{id}` (capability profile) | **Fenced** when the advertised capabilities change: `set_option()` (site transition), or the record isn't stored. Bookkeeping that leaves capabilities unchanged (`fetched_at`, `requested_at`) is written normally. | none |
| `RW_DB::create_tables` | schema (`dbDelta`) | **Migration only**, never a runtime authority write. | Operational rule: run migrations with admission disabled (portal `ready = 0`). |
| `RW_DB::backfill_connection_state` | `connection_state` on upgrade | **Migration only**, but it changes an authority column through direct SQL. | Same operational rule. After the upgrade, a fenced no-op write per site (or `provision()`) republishes from fresh facts. |

## Writers outside the portal's own code

| Path | Status | Remaining work |
|---|---|---|
| WooCommerce subscription saves (admin, REST, CLI, cron, renewals, HPOS or CPT) | **Not fenced.** #105 hooks `woocommerce_before/after_*_object_save`, but a hook can't abort the save or put it on the shared connection. | Find a pre-mutation interception with proven abort semantics, or keep subscription-derived authority denied. **Blocks activation.** |
| Raw `add_option` / `delete_option` on authority keys | **Not abortable** (only degraded). | Only `set_option()` may write these keys. |
| Direct SQL, WP-CLI `db query`, other plugins | **Not fenced.** The drift fingerprint detects them on the next read. | Operational rule: disable admission first (`ready = 0`), then republish. |
| Per-site connector secrets (`rw_site_secret_*`) | Not authority in the current fact model (they authenticate collection, not Flow admission). | Confirm by vote if the model changes. |

## Typed writers (`RW_Authority_Publisher`)

`mutate()` is private. The public writers accept only fixed columns:
- `update_site()` / `update_sites()`: `SITE_COLUMNS`.
- `set_security()`: `SECURITY_COLUMNS`.
- `set_option()`: only the pause and profile keys.
- `adopt_rotated_key()`.

Nothing accepts an arbitrary callback, DDL or commit.
