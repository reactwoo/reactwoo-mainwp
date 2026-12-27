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

## Version note for the draft stack

The draft security-scan stack (#89 → #90 → #92 → #93) currently uses portal 0.5.45–0.5.48. Once this candidate takes 0.5.45, that stack will be renumbered (0.5.46 onwards) when it is next rebased onto `main`. Its database versions (1.10, 1.11, 1.12) are unaffected.
