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
| `RW_DB::create_tables` | schema (`dbDelta`) | **Inside a maintenance window:** with the switch on, `RW_DB::maybe_upgrade()` runs the upgrade through `RW_Authority_Publisher::maintenance()`. That's a portal transition (`ready = 0`, every site denied), then a republish of every site from fresh facts. If the window can't be opened, the upgrade waits for a later request. If the authority store exists but the publisher is not loaded or has no verified connection, the upgrade **waits** (no DDL, version unchanged, `rw_portal_db_upgrade_deferred` set) instead of running unfenced (QA #110 M110-1). `maintenance_end()` closes only `maintenance:` tokens (`not_maintenance`, M110-2). The windowed upgrade runs at `wp_loaded`, not `plugins_loaded`: the close republishes every site and needs WooCommerce Subscriptions initialised (M110-3). | Verify on isolated WordPress (Grok). If the authority store doesn't exist yet, the upgrade runs normally: there are no grants to protect. |
| `RW_DB::backfill_connection_state` | `connection_state` on upgrade (direct SQL) | **Inside a maintenance window:** with the switch on, `RW_DB::maybe_upgrade()` runs the upgrade through `RW_Authority_Publisher::maintenance()`. That's a portal transition (`ready = 0`, every site denied), then a republish of every site from fresh facts. If the window can't be opened, the upgrade waits for a later request. If the authority store exists but the publisher is not loaded or has no verified connection, the upgrade **waits** (no DDL, version unchanged, `rw_portal_db_upgrade_deferred` set) instead of running unfenced (QA #110 M110-1). `maintenance_end()` closes only `maintenance:` tokens (`not_maintenance`, M110-2). The windowed upgrade runs at `wp_loaded`, not `plugins_loaded`: the close republishes every site and needs WooCommerce Subscriptions initialised (M110-3). | Verify on isolated WordPress (Grok). If the authority store doesn't exist yet, the upgrade runs normally: there are no grants to protect. |

## Writers outside the portal's own code

| Path | Status | Remaining work |
|---|---|---|
| WooCommerce subscription saves through `save()` (admin, REST, CLI, cron, renewals, `update_status`, CPT and HPOS) | **Fenced, deny-first with a live-request lease** (decision RW-AUTH-2026-12-31-02, A 3/3). `before_*_object_save` runs T1 for every site of the subscription, then holds each token row on a **separate** lease connection; a failed T1 or lease **aborts the save** (the exception `WC_Abstract_Order::save()` swallows). Every abort is recorded in `rw_authority_events` and announced via `rw_authority_woo_save_aborted`, so a dropped downgrade is visible. `after_*_object_save` (outermost save only) ends the lease and runs T3 from fresh facts. **Fence gate:** a lost lease never permits `release()` (`unfenced_writer`); only the writer's own after-save or `operator_release()` closes a Woo token. | Writes that bypass `save()` (direct post or meta writes, item-only saves, direct SQL) stay under the direct-SQL / drift rule. Renewal retries after an abort need checking on real WooCommerce Subscriptions (Grok). |
| Scheduled WooCommerce Subscriptions actions (`woocommerce_scheduled_subscription_payment`, `…_expiration`, `…_end_of_prepaid_term`, `…_trial_end`, `…_payment_retry`, including the admin "Process renewal" action) | **Whole action fenced** (decision RW-AUTH-2026-12-31-03, A 2/3, Grok's conditions 1-7), `RW_Authority_Scheduled`. At `PHP_INT_MIN` (before WCS's priority 0 repair path) T1 + lease for every subscription the action touches (a retry's come from its renewal order); inner subscription saves nest; renewal-order writes run while the sites are denied. At `PHP_INT_MAX` the lease ends and T3 republishes. If the fence fails, none of the action's callbacks run (detached for that run only), nothing is thrown to Action Scheduler, and exactly one deferred copy is scheduled (same hook, args and group; 5 min doubling to 1 h; 6 attempts, then `defer_exhausted` + `rw_authority_scheduled_action_alert`). A callback that throws leaves the tokens denied until an owned release (`save_unfinished`). A retry whose renewal order maps to no subscription is deferred, never run. The pending check, insert and per-action counter run under a per-action MySQL named lock (`GET_LOCK`), so overlapping deferrals insert one copy; if the lock cannot be taken nothing is inserted (`defer_failed` + alert). | Needs real WCS 9.6 QA on CPT and HPOS: no renewal order, email or charge on deferral; exactly one order on the deferred run; automatic gateways never charge the previous renewal order; WCS retry rules undisturbed (Grok). |
| Raw `add_option` / `delete_option` on authority keys | **Not abortable** (only degraded). | Only `set_option()` may write these keys. |
| Direct SQL, WP-CLI `db query`, other plugins | **Operator procedure:** `$t = RW_Authority_Publisher::maintenance_begin( 'reason' );`, then do the work, then `RW_Authority_Publisher::maintenance_end( $t );`. The window denies every site, and `release()` refuses its token. Closing the last window republishes from fresh facts. Without a window, the drift fingerprint still detects changes on the next read. | Changes made without a window are not fenced. |
| Per-site connector secrets (`rw_site_secret_*`) | Not authority in the current fact model (they authenticate collection, not Flow admission). | Confirm by vote if the model changes. |

## Typed writers (`RW_Authority_Publisher`)

`mutate()` is private. The public writers accept only fixed columns:
- `update_site()` / `update_sites()`: `SITE_COLUMNS`.
- `set_security()`: `SECURITY_COLUMNS`.
- `set_option()`: only the pause and profile keys.
- `adopt_rotated_key()`.

Nothing accepts an arbitrary callback, DDL or commit.

## API authority markers (dormant; decision RW-AUTH-2027-01-01-02, piece 1)

With `RW_AUTHORITY_MARKER_OUTBOX` set to true (default off), every publisher transaction that changes authority rows also inserts a snapshot into `rw_authority_marker_outbox`, on the same PDO and in the same transaction. That covers T1 denies (site, portal, installation), site publication (T3 and `republish_all`), the portal grant, and key adoption. If the outbox is enabled but unavailable, the authority change rolls back (fail closed). A site grant carries the exact canonical stamp, and anything non-affirmative is a `revoke`. `RW_Authority_Marker_Sender::send_once()` is never scheduled. It sends the oldest rows in commit order using the existing portal → API signature and deletes them only after a verified, attempt-bound ACK. The API side is API #69–#71.

## Site ownership (dormant; vote RW-AUTH-2027-01-02-01, A and S1)

API receipts and Flow findings are keyed by managed-site id, so an id must never serve two customers.

- **Binding:** the first grant records the site's customer in `rw_authority_site_tenants`. An id that was never granted is not bound and may change customer freely.
- **Different customer:** the id is retired permanently, even if the first customer returns. The portal record still changes customer, but security authority for that id is only ever denied, and the new customer's identifiers never reach its authority row or markers. `rw_authority_events` records `site_retired` once; `site_retired( $site_id )` reads the state. The new customer needs a **new managed-site record** and a fresh scan.
- **Same customer, new subscription:** an ordinary fenced change.
- **Where it is checked:** in the T2 transaction of a customer change (`update_site()` / `update_sites()`, which `RW_Sites::update_user_by_subscription()` uses), and again at every publication, which also covers direct SQL in a maintenance window.
- **Not covered:** direct SQL that changes a customer and back again within one maintenance window leaves no trace to detect.
- **Needs the table:** if `rw_authority_site_tenants` is missing, every publisher write is refused. Only the test fixture creates it. Any grant that already exists when the table is added binds to the site's customer at its next publication, so create it before the first grant.
- **No customer-facing step yet:** nothing in the portal prompts for the new site record.
- **Retirement marker:** once an id is retired, every marker for it is a `security.authority-site-retirement/v1` record with state `retire`, no stamp and no customer identifiers. It has its own schema on purpose: an API that does not know it refuses the batch and the queue waits, so a retirement is never applied as an ordinary revoke. It needs API #75 or later.
