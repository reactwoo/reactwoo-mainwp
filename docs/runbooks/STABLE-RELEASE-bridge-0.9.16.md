# Standalone Maintenance stable candidate: Bridge 0.9.16

**Candidate only.** Production installation needs Paul's separate approval.

Built on the Portal 0.5.51 candidate (#123, `9018f9a2`) plus #117 at `95f04b91`. Only the bridge is released here:

- A website's customer is kept up to date when it is enrolled again, and a save that fails is reported and can be retried.
- A MainWP entry is not removed while another working site record uses it.

| Component | Published | Candidate | DB |
|---|---|---|---|
| Bridge (maint.reactwoo.com) | 0.9.15 | 0.9.16 | 1.8, unchanged |
| Portal (reactwoo.com) | see #123 | not released here | 1.9 |
| Support Connector (customer sites) | 0.10.2 | not released here | |

Works with Portal 0.5.50 and 0.5.51. Later builds from `main` must use a bridge version above 0.9.16. Do not merge this branch into `main`.

## Before publication

1. #123 is merged into the stable release branch first, unchanged.
2. All checks green on the exact candidate commit. The bridge ZIP builds identically twice and matches its checksum. The portal folder is identical to #123.
3. Independent QA and review both pass the exact commit.
4. Merge into the stable release branch only. Confirm the merged tree equals the reviewed tree, then build from that exact commit.
5. Publish a GitHub release with the component tag `maintenance-bridge-v0.9.16`. It must not start with `v`. Attach only the bridge ZIP, `manifest.json` and its checksum, then check the attached hash.

## Production installation (separate approval)

1. Confirm the installed bridge is 0.9.15 and its database 1.8. Stop if not.
2. Take a fresh plugin and database restore point.
3. Install the bridge.
4. Check: the portal's connection test passes; one site's check and sync work; the logs are clean.

**Rollback:** reinstall 0.9.15; there is no database change. Read the rollback note in the private programme register first.
