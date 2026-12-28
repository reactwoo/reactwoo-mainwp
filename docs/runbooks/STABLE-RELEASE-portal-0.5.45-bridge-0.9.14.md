# Stable Maintenance release candidate: portal 0.5.45 + bridge 0.9.14

Status: **candidate, not approved for deployment.** Paul's owner release decision 2 (26 Dec 2026): prepare the stable customer-facing portal and bridge release independently of native security scanning. Publication or deployment needs Paul's separate explicit approval after the Phase 3 staging gate is GO.

## Scope

Built from stable `main` plus two focused changes. It contains **no** draft security-scan or reservation code (#73, #89, #90, #92, #93 are excluded).

| Change | PR | Component |
|---|---|---|
| Monthly report stylesheet: missing closing brace restored | #91 (merged `9cb19a6`) | portal |
| Agency reports carry no ReactWoo attribution in source labels; Wordfence attribution kept; title includes the site path | #94 | portal + bridge |
| Version bump and these notes | this PR | portal + bridge |
| G3-1: empty stored S3-compatible instances no longer fail UpdraftPlus offsite backups | #96 (merged `7b0cf1cc`) | Support Connector 0.10.2 |
| G3-3: live backup status no longer falls back to "unknown" when the hourly refresh records MainWP's unknown after a definite UpdraftPlus result for the same backup (read side only; history unchanged) | #97 | bridge (version stays 0.9.14: not yet released) |

The previous stable versions are portal 0.5.44 and bridge 0.9.13 (`f8f1698`, #88). Before deploying, confirm the versions actually running on staging and production (WordPress → Plugins). If production is older than 0.5.44 / 0.9.13, the release also carries every change in between: read `reactwoo-support-portal/readme.txt` from the production version up.

## Database and data

- Portal DB stays **1.9**. Bridge DB stays **1.8**. No migration, no new option, no new cron event.
- `report.v1` gains an optional `site.path`. Stored reports without it still render, titled by host only.
- Already-stored reports keep their old source strings in storage, but the portal removes the `ReactWoo ` prefix whenever it displays one, so old and new reports both display neutrally.

## Order

1. **Backup:** take a backup of the portal site and the hub, with a restore point, and record the current portal and bridge versions.
2. **Portal 0.5.45 first.** Its display-side neutralisation already fixes reports built from a hub still on bridge 0.9.13.
3. **Bridge 0.9.14** on the MainWP hub. From then on the hub sends `uptime checks (every 5 minutes)`.
4. **Smoke test:**
   - open one agency-branded report and one non-agency report (page and print);
   - check that no "ReactWoo" appears in agency sources and that the Wordfence line is present;
   - check that a subdirectory site's title shows its path.
   - The existing maintenance status, alerts and support flows load.

## Rollback

There is no schema change, so rolling back is a plain plugin swap in reverse order:

1. Reinstall bridge 0.9.13 on the hub.
2. Reinstall portal 0.5.44.

Each version works with either version of the other: 0.5.44 shows whatever label the hub sends, and 0.5.45 neutralises it. No data clean-up is needed.

## Packages

- Build from the exact merge commit only. The existing QA-only workflow branch `qa/stable-maintenance-9cb19a6f` pins checkout to `9cb19a6`. Re-point it (or make a new QA-only branch) at the merge of this candidate, and record:
  - zip names: `reactwoo-support-portal-0.5.45`, `reactwoo-maint-bridge-0.9.14`;
  - member counts and SHA-256;
  - CRC and byte-for-byte comparison with the tracked tree;
  - the manifest.
- Do not merge or tag the QA-only branch.

## Gates (all required)

- [ ] #94 and this PR: CI green, independent QA (Grok), merged with Paul's approval.
- [ ] Phase 3 staging: isolated backup/restore drill, stale/unknown monitoring and agency white-label report check. Exit gate GO.
- [ ] Packages built from the exact merge; digests recorded in `react-cloud/docs/status/CURRENT-STATUS.md`.
- [ ] Paul's explicit approval to deploy. Portal first, then bridge, canary first where possible.

## Production result (27 Dec 2026)

Released as tag `v0.10.2` on `main` `18bea7fc` (tree identical to the QA'd head `fa2f1426`). Recorded in react-cloud `docs/status/CURRENT-STATUS.md` 5bj–5bl.

**Real production baseline.** The baseline above (portal 0.5.44 / bridge 0.9.13, "no migration") was the staging baseline, not production's:

| Component | Where it runs in production | Before | After |
|---|---|---|---|
| Support Portal | **reactwoo.com** (not maint.reactwoo.com) | 0.5.37, portal DB 1.9 | 0.5.45, portal DB 1.9 (no migration) |
| Maint Bridge | **maint.reactwoo.com** (MainWP hub) | 0.9.2, bridge DB **1.6**, no `rw_maint_event_outbox` table | 0.9.14, bridge DB **1.8** (`RW_Maint_DB::maybe_upgrade()` created `rw_maint_event_outbox` and the 1.7/1.8 columns) |
| Support Connector | customer sites, through the update catalog | 0.10.1 | 0.10.2 published to `stable` by the `Restore connector catalog` workflow on the `main` merge; checked on vancom.net (MainWP site 21) |

So production took 8 portal releases (0.5.38–0.5.45) and 12 bridge releases (0.9.3–0.9.14) in one step, including a bridge schema change. Staging QA had covered only 0.5.44/0.9.13 → 0.5.45/0.9.14. Paul approved deploying straight to production with verified full DB and plugin backups first (Decision 455b).

**Rollback from this production state.** The plain swap in "Rollback" above does not apply, because bridge DB 1.6 → 1.8 is a schema change and 0.9.2 does not know the new table or columns:
1. Portal: reinstall 0.5.37 from `/home/reactwoo/rw-backups/release-portal-0.5.45-20261227-164321/` (portal DB was not migrated, so no DB restore is needed).
2. Bridge: put the hub in maintenance mode, restore the plugin archive **and** the DB export from `/home/reactwoom/rw-backups/release-bridge-0.9.14-20261227-164321/`, then check `rw_maint_db_version` is 1.6 and the 9 bridge cron hooks. Anything the hub recorded after 16:45 UTC on 27 Dec is lost by a DB restore; export the bridge tables first if it is needed.
3. Connector: republish 0.10.1 with `publish-update.yml` and `restore=true` if 0.10.2 must be withdrawn.

**Next time.** Before any stable release, record the production versions and DB versions in the runbook's Scope, and if production is behind the QA baseline either rehearse that exact upgrade on staging from a production copy or get Paul's explicit approval to skip it.

**Follow-ups found in production (fixed after the release, not part of it):** Maintenance product detection looked only at the 20 newest products, so `rw_maintenance_portal_v2` had to be set to `yes` on reactwoo.com; bridge outbox events for a site the portal no longer has (`404 rw_site_missing`) retried for days. Both are fixed in the follow-up PR to `main` (5bn).

## Rolling a connector update out through MainWP

Learned in the Support Connector 0.10.2 rollout (react-cloud status 5bu, 28 Dec 2026).

- **"Success" from MainWP CLI does not mean the site updated.** `wp mainwp plugin <id> --upgrade=reactwoo-support-connector` prints `Success: Updates completed` even when the child site reports a failed update (for example `Download failed.`). It only reports exceptions on the hub side.
- **For every site, after the upgrade:**
  1. run `wp mainwp sync <id>` and read the connector's version from the synced plugin list (it must be the new version and active);
  2. check the MainWP update log entry for that site and plugin: its state must not be `failed`;
  3. check the homepage answers HTTP 200 (directly or after one redirect) with no critical-error text.
- **A failed update can drop the offer.** After a failure MainWP may stop listing the update for that site even though the site is still on the old version, and a re-sync may not bring it back, so a MainWP retry is not always possible. Record such sites; do not report them as updated.
- **Known cause of "Download failed.": an expired package link** (react-cloud status 5bv). The update API signed package links for 10 minutes, but WordPress reuses the cached link for up to 1 hour from MainWP (12 hours by default). An upgrade more than 10 minutes after the site's last update check then gets R2 `403 ExpiredRequest`. Fix: `reactwoo-api` PR #56 (13-hour links). Until that is deployed, run `wp mainwp sync <id>` immediately before each site's upgrade and upgrade straight away; if a site still fails, check its stored `update_plugins` package link before anything else.
- **Diagnose other child-side failures separately.** If the catalog check returns the new version and the package downloads from the hub with HTTP 200 and the expected SHA-256, the failure is on the child site (outbound download, filesystem permissions). Checking a child site needs Paul's approval.

## Version note for the draft stack

The draft security-scan stack (#89 → #90 → #92 → #93) currently uses portal 0.5.45–0.5.48. Once this candidate takes 0.5.45, that stack will be renumbered (0.5.46 onwards) when it is next rebased onto `main`. Its database versions (1.10, 1.11, 1.12) are unaffected.
