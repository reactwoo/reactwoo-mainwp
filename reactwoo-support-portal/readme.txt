=== ReactWoo Support Portal ===
Stable tag: 0.5.49
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
License: GPLv2 or later

Customer maintenance account, support minutes, and the website each plan or pack covers.

== Changelog ==

= 0.5.49 =
* Support-minute reservations for approved remediation quotes (not wired to any screen or hook yet). Minutes are held per website under a per-customer lock so two approvals cannot take the same minutes; settlement spends through the existing usage path, capped at the approved minutes, tagged with the reservation and safe to retry; release and expiry free the minutes. New table rw_support_reservations and a nullable reservation_id column on rw_support_ledger (DB 1.12; 1.11 is the Security Core outbox). Existing balances are unchanged.
* Support reservations (QA R1): releasing a reservation takes the same per-customer lock as settling it, so a release can no longer land while usage is being charged; a settlement whose reservation changed under it is reported as a conflict and audited, never as settled.
* Support reservations (QA R2, insert failures): a settlement stores its plan (the usage rows it will write, each with its own key, unique in the ledger) before writing anything. A retry writes only the planned rows still missing and never works the usage out again from a later ledger. A plan that no longer fits (other minutes, another service period or plan website, an expired pool, ledger rows that do not match) is held for reconciliation, never closed short. A failed ledger insert is reported as a failure instead of returning the id of an earlier row. DB 1.13 (settle_plan on reservations, slice_key on the ledger).
* Support reservations (QA R3): ordinary support usage (RW_Support_Ledger::consume_for_site) takes the same per-customer lock and cannot use minutes an active reservation holds on that website; a settlement never takes another quote's held minutes. With no active reservation, usage is spent exactly as before. A started settlement keeps its minutes held until it is settled or reconciled.
* Support reservations (QA R1-b): the per-customer lock is never taken twice in one request, so release, reserve or usage called from inside a settlement on the same connection is refused as busy.
* Support reservations (QA R2-b): while a settlement plan is pending, its unwritten rows hold the exact pools they will draw from (as if already written), and the reservation's own minutes are no longer counted again. Ordinary usage, new reservations and other settlements cannot take those minutes. A retry checks that each pool still covers its missing rows; if not, it is held as reconcile/pool_short and nothing is written. No pool goes below zero.

= 0.5.48 =
* My Account → Maintenance: "Security checks" panel. Shows the last check in plain language, lets the customer opt in and choose how often (capped by the plan), offers "Run check now" on Standard and Business, and explains why checks are not running. It says plainly that this is a configuration check, not a malware scan. Customer wording names no hub, vendor or brand. Hidden while rw_security_assessments_enabled is off.
* Security checks panel (QA M1): a check that was left running is released once its lease is recovered, so "Run check now" is no longer disabled for ever; a cadence the form does not offer is refused with a plain message.

= 0.5.47 =
* Security assessments: durable outbox that submits validated native results to Security Core (security.assessment-submission/v1), signed with a dedicated portal-API credential. Off by default (rw_security_submissions_enabled) and inert until RW_SECURITY_CORE_KEY and RW_SECURITY_INSTALLATION_ID are set in wp-config and an HTTPS Security Core URL is configured.
* Held until Security Core declares the schema and source revision; acknowledged delivery only for the same run_uid; outage-aware retries (30 days), other failures stop after 20 attempts, rejected submissions are dead-lettered and audited; paced replay.
* Strict acknowledgement: security.assessment-response/v1 needs an integer site id, reason_code (nullable) and a date-time processed_at; an accepted answer must carry exactly one full security.finding/v1 for each of the three submitted native controls on this site, with checkpoint state open, resolved or unconfirmed. historical_only answers are kept as history only (nothing accepted, verified or checkpointed).
* Submissions carry the actual time the site answered (received_at from the run), not the enqueue time.
* New table rw_security_outbox and runs.submission_result (DB 1.11, so a site already on 1.10 upgrades in sequence).
* Security Core outbox (QA L1): when Security Core holds a submission although its capabilities still accept the revision, the hold is counted and backs off (1, 5, 15 minutes, 1 hour, 3 hours, then every 6 hours) instead of being sent again on every 15-minute tick.

= 0.5.46 =
* Security checks foundation (off by default): per-site opt-in and cadence capped by plan, scheduled and on-demand native policy checks through the signed connector route, retries by failure class, strict validation of the connector's answer, and a 13-month run history. New tables rw_security_sites and rw_security_runs (DB 1.10). Nothing is shown to customers or sent to Flow yet; turn on with the rw_security_assessments_enabled option only on staging.
* Security checks (QA M1): a check whose worker stopped part-way is taken back once its 5-minute lease runs out. It is retried with the usual back-off, or failed as lease_expired on its last attempt, so My Account no longer shows "A check is in progress" for ever. The attempt is counted when the check is claimed.
* Security checks (QA L2, L3): an unknown cadence is refused instead of being saved as "on" with no schedule; the 15-minute tick is removed when the feature is turned off or the plugin is deactivated.
* Security checks (QA N1): a worker whose lease was taken back can no longer finish, retry or start the run, so its late outcome does not count a failure or move the site's schedule.

= 0.5.45 =
Stable maintenance release candidate (with bridge 0.9.14). No database change (portal DB 1.9, bridge DB 1.8).
* Agency reports no longer name ReactWoo in their sources ("uptime checks (every 5 minutes)", "support tickets"), including figures from a hub still on bridge 0.9.13. The Wordfence Intelligence data attribution is kept. (Decision 5.)
* A report for a site in a subdirectory is titled with its path, for example "November 2026 report for example.com/shop".
* Monthly report stylesheet: the missing closing brace is restored (#91).

= 0.5.44 =
* Known vulnerabilities (staging QA S1/S1b): must-use plugins that report no version, or whose filename is not a plugin slug, no longer make the whole check look out of date. The monitoring panel says how many were not checked. Needs bridge 0.9.13 (health.v1 vulnerabilities.unassessed).
= 0.5.43 =
* Event compatibility (QA N2): the maintenance hub can ask which event types this portal files (hub-signed GET /reactwoo/v1/hub/events/capabilities, maint.event-capabilities/v1). A well-formed event of a type the portal does not file is refused as rw_event_type_unsupported instead of rw_event_invalid, so a hub on bridge 0.9.11 or later holds it until a portal that files it is installed, rather than dead-lettering it. The install order no longer loses events.
= 0.5.42 =
* Vulnerabilities with no CVSS score (security review H3): the hub sends them as vuln_needs_review, and the portal files them in ReactWoo Flow as a medium-priority item that says the severity is not known yet and names the fixed version. They are never filed as critical, and they are no longer left without any work item. Install this portal before bridge 0.9.8: an older portal refuses the new event type.
= 0.5.41 =
* Returning vulnerabilities (security review H2): when a vulnerability comes back on a site after it was resolved, the hub sends it as a new occurrence with its own key, so ReactWoo Flow files new work instead of returning the closed incident. The new incident says it is a recurrence and names the previous incident, which is looked up only for the same site. Needs bridge 0.9.7; with an older hub nothing changes.
= 0.5.40 =
* Monthly customer report (ReactWoo Connect P3-08, report.v1): built on days 1 to 5 of each month for the month before, from the hub's stored figures (uptime with coverage and outages, backups, the restore test, vulnerabilities found and resolved) plus completed support tickets and next steps. Shown in My Account with a print page that saves as PDF; every figure shows its source and when it was measured, and anything not measured is shown as unknown or not measured. Agency branding is used where it is on. The monthly email (summary and link, no attachment) is off until Pro Reports is retired for customers: set rw_portal_reports_email to 1. Needs bridge 0.9.5 (/report).
= 0.5.39 =
* Health in My Account (ReactWoo Connect P3-09): a Monitoring section on each site's dashboard shows our own checks: confirmed uptime, the last offsite backup, the last restore test and known vulnerabilities, each with when it was last checked. Results that are missing or out of date say so and are never shown as OK. The sites list shows uptime per site, and offline sites, failed offsite backups, failed restore tests and known vulnerabilities raise attention flags. Needs bridge 0.9.4 (health.v1); with an older hub the page looks as before.
= 0.5.38 =
* Downtime notice (ReactWoo Connect P3-04): when the hub reports a site still down after 15 minutes (monitor_still_down), the customer can get a short "we're on it" email, signed with the agency's support name when agency branding is on. Off by default: set the option rw_portal_downtime_notice to 1, or use the filter of the same name per site. No new Flow incident is filed.

= 0.5.37 =
* Dormant read-only security assessment foundation: a coverage helper is included for later use. No active scanning hooks are enabled, and no quotes, credits, or customer records are changed.

= 0.5.36 =
* Daily vulnerability check (ReactWoo Connect P3-07): a high or critical known vulnerability on a managed site becomes a ReactWoo Flow incident ("Security vulnerability"), with the version that fixes it. Restore-test failures now get their own incident wording.

= 0.5.35 =
* Restore drills (ReactWoo Connect P3-06): a failed monthly restore test from the hub becomes a ReactWoo Flow incident ("Restore test failed").

= 0.5.34 =
* Offsite backups (ReactWoo Connect P3-05): relays a client's backup destination from the hub to their site over the signed site channel (POST /hub/sites/{id}/backup-destination). Nothing is stored here; the audit log records the bucket, never the key.

= 0.5.33 =
* Email fallback, portal side (ReactWoo Connect P2-06). With ReactWoo Flow 0.8.0, a support email from a customer's address is filed against their connected website (when they have one, or the email names it). Flow still holds the request until the account holder confirms it or an operator verifies the sender.

= 0.5.32 =
* Agency branding (ReactWoo Connect P2-13). ReactWoo can mark a customer as an agency (user profile, "ReactWoo agency branding"). Agencies get a "Your branding" panel in My Account: agency name, support name, https website link, button colour (must keep white text readable, 4.5:1), admin footer and a login logo (PNG, JPEG or WebP up to 300 KB, re-encoded to PNG; SVG is not accepted). Saving sends a signed connect.branding/v1 profile to each of the agency's connected sites (connector 0.9.0+); a site that could not be reached is sent it again after its next heartbeat. "Go back to ReactWoo branding", or turning agency off, sends an empty profile. Audited as agency_branding_saved, _reset, _enabled and _disabled.

= 0.5.31 =
* Maintenance incidents into Flow (ReactWoo Connect P2-10). New hub-signed route POST /reactwoo/v1/hub/events receives maint.event/v1 events (website down, backup failed, backup overdue, hub lost contact) and files each as a ReactWoo Flow incident for the right site and customer, with the event's dedupe key so a resend returns the same incident. Events for disconnected sites are accepted but not filed. Without Flow the route answers 503 so the hub retries. Audited as hub_event_filed.

= 0.5.30 =
* Diagnostics relay (ReactWoo Connect P2-09). New hub-signed route GET /reactwoo/v1/hub/sites/{id}/diagnostics: the portal fetches the site's signed read-only diagnostics (connector 0.8.0+) with the site key, checks them against connect.diagnostics/v1, and returns a bounded copy. Only connected sites. Audited as diagnostics_read or diagnostics_read_failed.

= 0.5.29 =
* Reconciliation (ReactWoo Connect P2-08). After each site profile refresh, the portal compares what the site reports (WordPress, PHP and maintenance-child versions, child active) with the maintenance hub's read model. A difference must show on two checks in a row before it is recorded as reconcile_mismatch in the audit log; reconcile_cleared is logged when it goes away. Versions are compared only when the hub's data is fresh. Nothing is changed on either side.

= 0.5.28 =
* Support requests (ReactWoo Connect P2-04). My Account → Maintenance now has a Request support form (what you need, details, optional page address) that files the request in ReactWoo Flow and shows a reference. Email stays as a fallback link.
* New signed endpoint POST /reactwoo/v1/support/requests for the site's Get support page (P2-03). It needs the site's signature, an exact site address (copies are refused), a connected site and an active plan.
* Limits: 5 requests per site an hour and 20 a day. A retried request (same request ID, or the same text within 10 minutes) returns the first reference instead of filing again.
* The audit log records support_request_created, support_request_refused and support_request_failed without the request text.
* Form fields (select, textarea) are styled and have a visible edge on light and dark cards.
* The four refusal-audit reads from 0.5.27 carry inline code-check notes, and the code-check allowance is back to 151.

= 0.5.27 =
* Security audit: a refused account action is now written to the audit log as portal_action_refused, with the customer, the reason (csrf, replay, no_plan, ownership, site_not_owned), the action and the requested IDs. Before, it was only shown to the customer as a notice. The requested site is recorded in the message, not against that site, so it never appears on another customer's records. Logged-out posts are not recorded.
* The same applies to the ownership checks inside the site actions and the report download.

= 0.5.26 =
* Fix: a first-time Connect could be refused with "This plan already includes its website" because an earlier attempt that never connected (a timeout, a mistyped address, an abandoned authorisation) still used the plan's website slot. Only live sites and setups in progress count now. Connecting the same address again reuses that row; other abandoned attempts are set aside (superseded). A refusal is audited (maintenance_connect_refused).
* Fix: disconnect sets the connection state to not started as well as the status to disconnected.

= 0.5.25 =
* Fix: a heartbeat from a disconnected website is refused (rw_site_disconnected) and no longer marks it connected again. A heartbeat never resumes maintenance the customer paused.
* Fix: disconnecting a website tells it to forget its connection key.
* Fix: starting or failing to re-enrol a disconnected website no longer shows it as protected. Only a completed setup does.
* Fix: Connect WordPress redirects to the website's authorisation screen first time. Account actions are now processed before the page renders.
* Fix: Managed Sites (Rotate key, URL override, pages) and Audit Log links point at admin.php, where these pages live.
* Fix: with remote access turned off on the website, a backup request shows that refusal instead of "a snapshot is already being saved". A snapshot record stuck for over an hour no longer blocks new backups.
* New: a hub that does not finish the first check during setup is audited (maintenance_connection_failed).
* The temporary application password is named ReactWoo-Maintenance-setup.

= 0.5.24 =
* Fix: connecting a new website timed out at "Setup timed out while preparing maintenance". Since connector 0.5.12 the signed status response no longer includes the maintenance connection ID (security finding F1), but the portal still waited for it there. It now waits only for the maintenance agent to be active, then reads the ID from the identity call as before.
* New: every failed connection attempt writes a maintenance_connection_failed audit event, with the error code, state and attempt.

= 0.5.23 =
* Fix: the entitlement endpoint sends empty capabilities and allowances as JSON objects ({}), not lists ([]), as connect.entitlement/v1 requires.

= 0.5.22 =
* New: the site plugin download has a "What this adds to your website" note. It lists the plugins connecting installs, says the two maintenance plugins are hidden from the Plugins list, mentions safety snapshots, and points to Tools > ReactWoo Connect.

= 0.5.21 =
* New: hub-signed GET /reactwoo/v1/hub/sites/{id}/entitlement (connect.entitlement/v1) tells the maintenance hub what a site's plan allows: plan, subscription status, site state, support minutes, capability states from the site profile, whether remote writes are allowed and why not. Signed with the shared hub secret, nonce-protected, valid for one hour.

= 0.5.20 =
* Fix: Portal styles and scripts on the maintenance page now load only for signed-in customers.

= 0.5.19 =
* New: after a heartbeat, the portal fetches the site profile in the background when the stored one is older than 12 hours, keeps only the contract fields, and shows a one-line summary (versions, environment, actions available) on Tools > Managed Sites. Connectors before 0.5.20 are shown as too old to report one.

= 0.5.18 =
* New: heartbeats from connector 0.5.19+ include the site address. A website that reports its own address change (a clone or unreconnected move) is refused so it cannot pass as the real site. If only the portal's saved address differs, the heartbeat is accepted but flagged; filter `rw_portal_refuse_origin_mismatch` to refuse those too. Mismatches show on Tools > Managed Sites for seven days and are audited once a day as `site_origin_mismatch`.

= 0.5.17 =
* New: Tools > Managed Sites > Rotate key, and `wp rw-portal rotate-key <site_id>`, replace a site's connection key without reconnecting. If the website's confirmation is lost, both keys stay valid and the new one takes over the first time the website uses it. The old key stays valid for 15 minutes. Needs connector 0.5.18 on the website.

= 0.5.16 =
* Run pending updates now saves a snapshot of plugins, themes and the database on the website first, and asks the maintenance hub to update only once that snapshot is saved. If the snapshot fails, updates are not started and the card says nothing was changed. Requires bridge 0.3.12. Rebuilt from PR #14.

= 0.5.15 =
* New: Settings → Pause Remote Actions (or define RW_PORTAL_REMOTE_ACTIONS_PAUSED). While on, the portal sends no backups, updates, security scans, component installs, new connections or resumes. Heartbeats, status reads, suspend and disconnect keep working, and customers see that actions are paused.

= 0.5.14 =
* Run pending updates no longer shows a false failure when the maintenance hub is slow. A timeout is treated as started, and the portal checks the hub's pending update counts every minute (up to 20 minutes) and shows the confirmed result on the card.
* A snapshot job the website has no record of is described as such, rather than blamed on the maintenance hub.
* Request backup now starts an on-site snapshot through the connector (needs connector 0.5.16) and returns straight away. The portal checks progress every minute through WP-Cron, and the Request backup card shows whether the snapshot is in progress, saved (with its reference) or failed, and when the portal stopped waiting. MainWP 6.4.1 has no REST route that starts a backup.
* Security scan now starts Wordfence on the website through the connector. If Wordfence is not active the action card says a scan was not started.
* Run pending updates says the work has started, not that it has finished.
* Connector calls try `index.php?rest_route=` first, then `/wp-json/`. An older connector without the route gets a clear "update the connector" message.
* Specific hub errors are shown on the action card. Rate limit messages are unchanged. Ported from PR #13.

= 0.5.13 =
* Fix: heartbeats from connectors up to 0.5.12, which signed the /wp-json URL path, are accepted again, including on a subdirectory portal. They still need a valid signature from the site's secret and cannot be replayed. Ported from PR #13.

= 0.5.12 =
* Security: request nonces are claimed with one atomic database insert, also on sites with a persistent object cache (Redis/Memcached), where they were previously held in the cache and could be evicted.

= 0.5.11 =
* Security: site connection secrets are encrypted in the database (XChaCha20-Poly1305). Existing secrets are encrypted on first use.
* The maintenance hub shared secret is encrypted too. The settings screen no longer shows the saved value; leave the field blank to keep it.
* Define RW_PORTAL_ENCRYPTION_KEY (32 bytes, hex or base64) in wp-config.php before upgrading. Without it the key is derived from the AUTH_KEY and SECURE_AUTH_KEY salts, and regenerating those salts would disconnect every managed site.

= 0.5.10 =
* An admin who can manage WooCommerce can assign or change the website for purchased support minutes that have no site, from the Managed Sites queue.
* The same screen, and the subscription admin screen, can set the maintenance plan website stored as _rw_service_domain.
* Assignment uses the checkout website check, a nonce, and a private note on the order or subscription. Minute totals are not changed.

= 0.5.9 =
* Additional Support can be purchased and used only on the website stored for that customer's maintenance plan.
* Technical Support stays on the website stored on its own order line.
* Purchased minutes with no website are kept and flagged for assignment instead of being spent or removed.

= 0.5.8 =
* The Maintenance account is shown only for an entitled plan, and Additional Support in the cart requires an active or pending-cancel plan.
* A saved card starts checkout and is not charged unless that charge is explicitly enabled.
