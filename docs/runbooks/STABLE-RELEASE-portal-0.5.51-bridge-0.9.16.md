# Standalone Maintenance stable candidate: Portal 0.5.51 + Bridge 0.9.16

**Candidate only.** Publication and production installation each need Paul's approval.

Built from `release/maintenance-stable-2027-01` at `9311f0bd` (Portal 0.5.50, Bridge 0.9.15) plus two reviewed fixes:

- #116 at `d7def83b` (portal): monthly reports stay with the customer they were made for.
- #117 at `915c8850` (hub): a website's customer is kept up to date when it is enrolled again.

Nothing else is included. In particular: no security scanning, support reservations, customer reconnection or MCP writes.

| Component | Published | Candidate | DB |
|---|---|---|---|
| Portal (reactwoo.com) | 0.5.50 | 0.5.51 | 1.9, unchanged |
| Bridge (maint.reactwoo.com) | 0.9.15 | 0.9.16 | 1.8, unchanged |
| Support Connector (customer sites) | 0.10.2 | unchanged | no rollout |

Later builds from `main` must use versions above these. Do not merge this branch into `main`.

## Before publication

1. All checks green on the exact candidate commit. Both ZIPs build identically twice and match `SHA256SUMS.txt`.
2. Independent QA confirms that the candidate differs from the two tested fixes only in versions, packaging and release notes.
3. Review complete, and Paul approves publication.
4. Merge into the stable release branch only. Confirm the merged tree equals the reviewed tree, then build from that exact commit.
5. Publish a GitHub release with the component tag `maintenance-v0.5.51-bridge-v0.9.16`. It must not start with `v`, which would publish the connector. Attach both ZIPs, `manifest.json` and `SHA256SUMS.txt`, then check the attached hashes.

## Production installation (separate approval)

1. Confirm the installed versions are 0.5.50 and 0.9.15, and the databases 1.9 and 1.8. Stop if not.
2. Take fresh plugin and database restore points on both hosts.
3. Install the portal first, then the bridge.
4. Check: the account page opens; a customer's monthly reports list, open and print; the logs are clean; one hourly report run completes.
5. **Expected:** older reports whose customer cannot be confirmed stop showing. They are kept, and the audit log lists them as `report_customer_unknown`.

**Rollback:** reinstall the previous plugin versions; there is no database change. Read the rollback note in the private programme register first, and prefer a corrected release.
