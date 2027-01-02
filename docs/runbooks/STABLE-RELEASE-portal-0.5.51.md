# Standalone Maintenance stable candidate: Portal 0.5.51

**Candidate only.** Publication and production installation each need Paul's approval.

Built from `release/maintenance-stable-2027-01` at `9311f0bd` (Portal 0.5.50, Bridge 0.9.15) plus #116 at `d7def83b`: monthly reports stay with the customer they were made for. Nothing else is included.

| Component | Published | Candidate | DB |
|---|---|---|---|
| Portal (reactwoo.com) | 0.5.50 | 0.5.51 | 1.9, unchanged |
| Bridge (maint.reactwoo.com) | 0.9.15 | not released here | 1.8 |
| Support Connector (customer sites) | 0.10.2 | not released here | |

Later builds from `main` must use a portal version above 0.5.51. Do not merge this branch into `main`.

## Before publication

1. All checks green on the exact candidate commit. The portal ZIP builds identically twice and matches its checksum. The bridge folder is identical to the published 0.9.15 source.
2. Independent QA confirms that the candidate differs from #116 only in versions, packaging and release notes.
3. Review complete, and Paul approves publication.
4. Merge into the stable release branch only. Confirm the merged tree equals the reviewed tree, then build from that exact commit.
5. Publish a GitHub release with the component tag `maintenance-portal-v0.5.51`. It must not start with `v`, which would publish the connector. Attach only the portal ZIP, `manifest.json` and its checksum, then check the attached hash.

## Production installation (separate approval)

1. Confirm the installed portal is 0.5.50 and its database 1.9. Stop if not.
2. Take a fresh plugin and database restore point.
3. Install the portal.
4. Check: the account page opens; a customer's monthly reports list, open and print; the logs are clean; one hourly report run completes.
5. **Expected:** older reports whose customer cannot be confirmed stop showing. They are kept, and the audit log lists them as `report_customer_unknown`.

**Rollback:** reinstall 0.5.50; there is no database change. Read the rollback note in the private programme register first, and prefer a corrected release.
