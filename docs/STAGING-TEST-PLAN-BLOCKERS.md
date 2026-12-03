# Staging test plan: dashboard actions (snapshot, Wordfence scan, updates)

Do not run this against production. Use a staging child site enrolled to the staging portal and the staging MainWP hub. Deploy connector 0.5.16, portal 0.5.14 and bridge 0.3.10 from the same pull request together. The connector publish workflow reads the plugin header and publishes only when that version is higher than the catalog.

## Before you start

- Note the child site's connector version, the portal version, and the bridge version.
- Confirm the child is enrolled and a heartbeat has been received after the new connector is installed.
- With an older connector (0.5.15 or below), Request backup and Security scan should say the connector needs updating, not fail silently.
- Wordfence does not have to be active for the failure check. Install it only for the success check.
- The snapshot is stored on the child under `wp-content/reactwoo-private/snapshots/`. Apache is denied by `.htaccess`. If the child uses nginx, confirm a direct request for a snapshot file returns 403 before treating the file as private.

## Dashboard buttons

Use the maintenance account for the staging site. Each button still asks for the confirmation tick. After three uses in 15 minutes, the rate-limit message appears on that action card and the action does not run.

1. **Request backup.** Expect a quick notice that the snapshot has started, not that it is saved. The card shows "Snapshot in progress" until the portal's next progress check, then "Latest snapshot saved" with a `rwsnap_...` reference. On the child, the zip should contain `manifest.json`, `database.sql`, `plugins/` and `themes/`, the archive should be mode 0600 and the folders 0750. Request a snapshot while one is running: expect "already being saved" and no second job. Take four snapshots: only the three newest stay. A zip over 256 MB is refused with the limit named, and no partial files remain. A direct request for a snapshot file must not return the zip.
2. **Security scan, Wordfence inactive.** Expect a failure that says Wordfence is not active and that a scan was not started.
3. **Security scan, Wordfence active.** Expect a notice that a scan has started, or that one is already running. Do not expect scan results in the same response.
4. **Run pending updates.** Expect an "updates started" notice that does not claim the updates finished. If the hub takes longer than the portal waits (20 seconds), the notice says the hub is still working on them rather than showing a failure. The Run pending updates card then shows progress, and the portal checks the hub's pending counts every minute for up to 20 minutes. The card says the updates finished only when nothing is left pending; otherwise it says how many were still waiting, or that the result could not be confirmed. A second request while one is running is refused with a note on the card. In MainWP, the call is `POST /mainwp/v2/updates/{site id}/update`. A suspended site should fail with the hub message, and the portal should not say the updates ran.

## What this does not prove

- The snapshot is on the child disk. It is not an offsite copy, and this plan does not restore it.
- MainWP's own daily automatic updates are not gated by this pull request.
- Nginx will still serve the snapshot directory unless the server is told to deny it.

## Updates wait for a snapshot (portal 0.5.16, bridge 0.3.12)

1. On a staging site with a pending plugin update, click Run pending updates. The card says a snapshot is being saved first; the Request backup card shows the snapshot in progress.
2. Within a few minutes the snapshot finishes and the Run pending updates card changes to "Updates requested". The hub audit log shows `site_run_updates_requested`, and `rw_maint_sites.last_backup_ref` holds the snapshot reference.
3. Call the hub `run-updates` route without `backup_ref`: it answers 409 `rw_update_unprotected` and logs `update_blocked_unprotected`. MainWP is not called.
4. Make the snapshot fail (for example, a read-only `wp-content/reactwoo-private`): the card says updates were not started and nothing was changed.
5. The hub's own daily automatic updates are not gated by this. Switch them off in MainWP until this is live; `hub_auto_updates_unprotected` logs any site that still has them on.

