# Standalone Maintenance stable candidate: Portal 0.5.50 + Bridge 0.9.15

**Owner approved publication after QA on 1 Jan 2027. Not production deployment approval.** Branch `release/maintenance-stable-2027-01` starts at `31c8d64d39ed2c7b6e8e86828270f5aa430c8d05`, the final stable-only parent following #98–#100, before native assessment #73 and the security/reservation stack. Do not merge this branch into main wholesale or build these release packages from main.

## Customer-facing fixes

- #98: Maintenance products are recognised regardless of their position in the catalogue; events for a site that is no longer registered stop retrying indefinitely.
- #99: reconnect an already-enrolled site on an over-limit plan without treating the reconnect as a new slot; new sites still respect plan limits. Missing-site-only dead events do not falsely report delivery attention; actual failed events still do.
- #100: connector update verification and stale presigned-link troubleshooting guidance.
- Retains the existing stable portal monitoring, offsite backup/restore-test reporting, monthly reports and Wordfence vulnerability workflows. No new native assessment route, Security Core orchestration, reservations, authority fencing, MCP write function or new active scans.

## Versions and preflight

| Component | Previously published | Candidate | Expected existing DB |
|---|---|---|---|
| Portal (reactwoo.com) | 0.5.45 | 0.5.50 | 1.9 |
| Bridge (maint.reactwoo.com) | 0.9.14 | 0.9.15 | 1.8 |
| Support Connector (customer sites) | 0.10.2 | unchanged | no rollout |

Portal 0.5.50 intentionally skips the unpublished security development versions 0.5.46–0.5.49. Future scanner-bearing builds must advance beyond 0.5.50; reconcile release metadata on main separately. No schema change versus stable release, but compare actual installed versions/DBs first; if a host has an unexpected version or DB schema, STOP before install. Do not downgrade a staging database already migrated by the security/reservation stack. Use an isolated production-baseline copy or fresh dummy subscription/site environment for rehearsal. Live data read-only preflight only; no subscription status, settings, scan or billing modifications.

## Acceptance and publication

1. Independent QA of exact candidate: all CI checks, reproducible two ZIPs, byte-for-byte tracked files and CRC/hash manifest; no new scanner/reservation files or scope changes. Verify the production-baseline 0.5.45/0.9.14 -> candidate upgrade on isolated staging copies, existing portal monitoring, report labels/print, reconnect limits, site-missing outbox, true failure alert, support totals, no schema changes/activation. Exercise backup/restore and rollback if baseline differs; no real payments or scans. Existing #98/#99 staging evidence is useful, but not an exact candidate verdict.
2. After clean exact-head CI + independent GO, merge into the **stable release branch only**, confirm merged tree equals reviewed tree, build the two ZIPs from the exact approved commit, recheck hashes and record evidence.
3. Publish the GitHub release with component-only tag `maintenance-v0.5.50-bridge-v0.9.15` (not starting with `v`, to avoid the connector catalog tag-trigger). Attach both versioned ZIPs, manifest.json, SHA256SUMS.txt. No connector catalog mutation; connector 0.10.2 already stable. Verify release visibility and exact attached asset SHA256. No production deployment or general feature activation.
4. Production install separately approved, portal first then bridge, with fresh plugin/database restore points, status and reports smoke. Rollback only after confirming no schema difference: reverse plugin swap with preserved data; unexpected baseline requires separate migration rehearsal and recovery plan. Hold LiteSpeed, active scans and MCP writes.

Reference historical staging GO: [#98](https://github.com/reactwoo/reactwoo-mainwp/pull/98#issuecomment-8130552819), [#99](https://github.com/reactwoo/reactwoo-mainwp/pull/99#issuecomment-8141160924). Previous stable tag `v0.10.2`, production baseline recorded in `STABLE-RELEASE-portal-0.5.45-bridge-0.9.14.md`.
