# Phase 1 exit gate: cross-tenant and replay checks on staging

**Goal:** prove on real servers that one customer can't act on another customer's website, and that a captured signed request can't be reused, altered or pointed at another site. **Pass:** every check below passes.

**Who:** Grok. **Time:** about 45 minutes. **Where:** staging portal, maint and two **disposable** sites. Never use a customer site. Nothing here changes a site; every request either reads status or must be refused.

## 0. Set up

1. Two test customers on the staging portal, each with an active maintenance subscription: **CUST-A** and **CUST-B**. Note CUST-B's WordPress user ID.
2. Two disposable WordPress sites with connector 0.5.23 or later. Enrol **SITE-A** under CUST-A and **SITE-B** under CUST-B, using the normal Connect flow (P1-13 step 1).
3. From Support Portal → Managed Sites, note the portal site IDs of SITE-A and SITE-B.
4. Versions: portal 0.5.27 or later and bridge 0.3.17 or later. Earlier builds refuse correctly but don't write the refusals to the audit log, so section 4 can't pass.
5. On maint, Settings → MainWP Bridge → **Support Portal URL** must be set to the staging portal. If it is empty, the hub can't confirm who owns a site and G1 is refused with 503 instead of 403 (known gap 92b). The script then reports G1 as **BLOCKED**. That isn't a security failure, but the gate hasn't passed: set the URL and rerun section 2.
6. Note the time (UTC) before you start, so the audit logs can be filtered to this run.
7. Copy `docs/runbooks/scripts/portal-replay-check.php` to the staging portal server and `docs/runbooks/scripts/child-heartbeat-replay.php` to SITE-A's server.

## 1. Customer B against customer A's site (browser)

Log in to the staging portal as **CUST-B** and open My Account → Maintenance. For each action form on the page (Check site, Request backup, Pause, Disconnect), use the browser's developer tools to change the hidden `site_id` field to **SITE-A's** ID, then submit.

| # | Expect |
|---|---|
| 1.1 | Every action is refused with a generic message. Nothing names SITE-A, CUST-A or "MainWP". |
| 1.2 | SITE-A is unchanged: still connected, no new check time, no backup started (check as CUST-A or in Managed Sites). |
| 1.3 | Submitting the same form a second time (browser back, resubmit) is refused as already used. |
| 1.4 | With the `site_id` changed to a number that doesn't exist, the reply is the same generic refusal, so a customer can't probe which IDs exist. |

Then, logged out, in a private window:

| # | Do | Expect |
|---|---|---|
| 1.5 | Open `https://<staging portal>/?rest_route=/reactwoo/v1/hub/sites/<SITE-A id>/entitlement` | 401 or 403, no site data |
| 1.6 | Send a POST with any JSON to `https://maint.reactwoo.com/?rest_route=/reactwoo-connect/v1/jobs` (for example `curl -i -X POST -H 'Content-Type: application/json' -d '{}' '<that address>'`) | 401 or 403 |

Use the `?rest_route=` form shown. The hub doesn't serve `/wp-json/` addresses, so those return 404, which proves nothing either way. A 404 on the `?rest_route=` form is a FAIL to report.

## 2. Replay, tampering and cross-site signing from the portal

On the staging portal server:

```sh
wp eval-file portal-replay-check.php <SITE-A id> <SITE-B id> <CUST-B user id>
```

Expect every line to say **PASS**:

| Check | Meaning |
|---|---|
| C1 | A correctly signed status request to SITE-A is accepted (proves the test itself works) |
| C2 | The identical request sent again is refused (replay) |
| C3 | A request timestamped 10 minutes ago is refused |
| C4 | A signature made for one route doesn't work on another |
| C5 | A request to SITE-A signed with SITE-B's key is refused |
| H1–H3 | The same for portal → maint: accepted, replay refused, changed body refused |
| G1 | A Connect job for SITE-A on behalf of CUST-B is refused with `rw_connect_tenant_mismatch` |
| G2 | An unsigned Connect job request is refused |

## 3. Replay and spoofing from a website

On SITE-A's server:

```sh
wp eval-file child-heartbeat-replay.php <SITE-B id>
```

| Check | Meaning |
|---|---|
| P1 | A correctly signed heartbeat is accepted |
| P2 | The identical heartbeat sent again is refused |
| P3 | A heartbeat from SITE-A claiming to be SITE-B is refused |
| P4 | A heartbeat with a changed body is refused |

## 4. Afterwards

- Check the audit logs for entries since the start time:

| Log | Expect |
|---|---|
| Staging portal: Support Portal → Audit Log | A `portal_action_refused` entry for each refused form in 1.1, 1.3 and 1.4, for CUST-B's user ID, naming the action, a reason (`csrf`, `replay`, `ownership` or `site_not_owned`) and the requested site. Nothing is filed against SITE-A itself. |
| Maint: Tools → MainWP Bridge Audit | A `connect_job_refused` entry for G1 with `rw_connect_tenant_mismatch`. No `connect_job_queued` entry for SITE-A. |

- Signed requests that fail signing checks (C2–C5, H2–H3, G2, P2–P4) and logged-out requests (1.5, 1.6) are refused before anyone is identified. They aren't written to an audit log, so unauthenticated traffic can't fill it. Their evidence is the script output and the status codes.
- No action was carried out on SITE-A for CUST-B: there is no new check time, no backup and no job.
- Delete the two scripts from the servers.
- Disconnect and delete SITE-A and SITE-B (P1-13 step 6).

## Report back

Paste the script output and pass/fail for 1.1–1.6. For any FAIL, send the time (UTC) and the relevant audit-log and PHP error-log lines. Don't change any code.
