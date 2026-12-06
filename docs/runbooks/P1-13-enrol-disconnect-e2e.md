# P1-13 End-to-end: enrol, disconnect, re-enrol, revoke

**Goal:** prove the whole customer lifecycle works on real servers, twice in a row. **Pass:** every step gives the expected result on both runs, with no duplicate sites in the portal or on maint.

**Who:** Grok (cPanel, WP-CLI, portal and maint admin). **Time:** about 1 hour per run. **Where:** staging portal, maint and a **disposable** WordPress site. Never use a customer site.

Versions: portal 0.5.25 (staging), bridge 0.3.16 (maint), connector 0.5.22 from the catalogue.

## 0. Set up

1. Create a fresh WordPress site on its own subdomain, for example `connect-e2e-1.<your test domain>`, with HTTPS. Call it **CHILD**.
2. On the **staging** portal, use a test customer account with an active test maintenance subscription. Call it **CUSTOMER**.
3. Keep three windows open: the staging portal as CUSTOMER, the staging portal admin (Support Portal → Managed Sites), and maint admin (MainWP → Sites).
4. Note the starting counts. They must come back to the same numbers at the end:

```sh
# on maint
wp db query "SELECT COUNT(*) FROM $(wp db prefix)mainwp_wp WHERE url LIKE '%connect-e2e-1%';"
wp db query "SELECT portal_site_id, status, mainwp_site_id FROM $(wp db prefix)rw_maint_sites WHERE site_url LIKE '%connect-e2e-1%';"
```

## 1. Enrol

| # | Do | Expect |
|---|---|---|
| 1.1 | As CUSTOMER, in My Account → Maintenance, open **What this adds to your website** under the download button | The note lists the connector, a maintenance agent and an activity log, says the two are hidden, and mentions Tools → ReactWoo Connect. **It never says "MainWP".** |
| 1.2 | Download the site plugin, then install and activate it on CHILD | Plugins shows "ReactWoo Support Connector 0.5.21" with a **Status** link |
| 1.3 | In the portal, choose **Connect WordPress**, enter CHILD's address and approve the WordPress authorisation screen | The portal returns to the account page with the site **Connected** within about a minute. No error notice. |
| 1.4 | On CHILD, open Tools → ReactWoo Connect | Status **Connected**, managed from the staging portal host. The maintenance agent and activity log are **Active** and **Hidden**. No "MainWP" anywhere on the page. |
| 1.5 | On CHILD, open Plugins as an ordinary administrator | Only the ReactWoo connector is listed. The two maintenance plugins don't appear. |
| 1.6 | On CHILD, Users → Application Passwords for the authorising admin | The temporary **ReactWoo-Maintenance-setup** application password has been **revoked** (none left). |
| 1.7 | On maint, MainWP → Sites | Exactly **one** entry for CHILD, connected |
| 1.8 | Staging portal admin, Support Portal → Managed Sites | CHILD is listed with a profile summary (versions and environment) after the first heartbeat (wait up to 1 hour, or run `wp cron event run rw_connector_heartbeat` on CHILD) |

Record the portal site ID (Managed Sites) and the MainWP site ID (maint).

## 2. Use it

| # | Do | Expect |
|---|---|---|
| 2.1 | As CUSTOMER, choose **Check site**, then **Request backup** | Both succeed. The backup card shows a snapshot in progress, then saved. On CHILD: `ls wp-content/reactwoo-private/snapshots` shows a zip, and requesting it over the web gives 403 or 404. |
| 2.2 | Customer error messages | Any error the customer sees never says "MainWP" |

## 3. Revoke access (three independent switches)

| # | Do | Expect | Undo |
|---|---|---|---|
| 3.1 | On CHILD: `wp option update rw_connector_remote_disabled 1` | Tools → ReactWoo Connect says **Connected, remote access off**. CUSTOMER → Request backup is refused with a clear message, and nothing changes on CHILD. | `wp option update rw_connector_remote_disabled 0` |
| 3.2 | On maint: `wp option update rw_maint_remote_actions_paused 1` | Every customer action that reaches the site is refused as paused, **including Check site and sync** (`last_check_at` doesn't change). Status reads and Disconnect still work. | `wp option update rw_maint_remote_actions_paused 0` |
| 3.3 | Staging portal admin → Support Portal → Managed Sites (`admin.php?page=rw-portal-sites`) → **Rotate key** for CHILD | Succeeds. Within 15 minutes a heartbeat still lands (`wp cron event run rw_connector_heartbeat`, then the portal's last-seen time updates). CUSTOMER → Check site still works with the new key. | — |

## 4. Disconnect

| # | Do | Expect |
|---|---|---|
| 4.1 | As CUSTOMER, **Disconnect** CHILD | The portal shows Disconnected, and every customer action on it is refused |
| 4.2 | On maint: the two queries from step 0 | `rw_maint_sites.status = disconnected` |
| 4.3 | On maint, MainWP → Sites | CHILD is **removed**. The maint audit log shows `mainwp_site_removed`. |
| 4.4 | On CHILD: `wp option get rw_connector_site_id`, `wp option get rw_connector_portal_url`, `wp option get rw_connector_site_secret` | All three are **gone**: the portal told the site to forget its key. The portal audit log shows `site_disconnect_notice_sent`. |
| 4.5 | Offline case. Before 4.1, save the three options from 4.4 (`wp option get … --format=json > /tmp/rw-key.json`). After 4.4, put them back with `wp option update`, as if CHILD had been offline when the customer disconnected. Then run `wp cron event run rw_connector_heartbeat` on CHILD. | The portal **refuses** the heartbeat (`site_heartbeat_refused` in its audit log). CHILD stays **Disconnected**, the customer page does **not** say "protected", and the three options are **gone** again on CHILD. |

> Fixed in portal 0.5.25, connector 0.5.22 and bridge 0.3.16: disconnect now removes the site from MainWP and makes the website forget its key.

## 5. Re-enrol

| # | Do | Expect |
|---|---|---|
| 5.1 | As CUSTOMER, **Connect WordPress** again for CHILD (or **Reconnect** if offered) | Connected within about a minute |
| 5.2 | Staging portal admin, Support Portal → Managed Sites | **The same portal site ID** as in step 1. No second row for CHILD. |
| 5.3 | maint: the step 0 queries | Exactly **one** `mainwp_wp` row (a new MainWP ID) and one `rw_maint_sites` row for CHILD, status active. The portal audit log has `maintenance_setup_completed` and no `mainwp_action_failed`. |
| 5.4 | CHILD, Tools → ReactWoo Connect | Connected, with a new "connected since" date |
| 5.5 | CUSTOMER → Check site | Works |

## 6. Remove completely

1. As CUSTOMER, Disconnect.
2. On CHILD: deactivate and delete the ReactWoo connector. **Expect:** the maintenance agent and activity log are **deactivated and deleted with it** (they were installed by ReactWoo), and no `rw_connector_` options remain (`wp option list --search='rw_connector_*'`). The `rw_connector_child_link_backup` option and `wp-content/reactwoo-private` are kept on purpose.
3. On maint, remove CHILD from MainWP if it's still there.
4. Delete CHILD.

## 7. Run it again

Repeat steps 0 to 6 on a **new** disposable site (`connect-e2e-2…`). Both runs must pass.

## Report back

For each run: pass or fail per step number. For every fail, send the step, what happened, the time (UTC), and the relevant lines from CHILD's PHP error log and from the audit logs on the portal (Support Portal → Audit Log) and on maint (Tools → MainWP Bridge Audit). Also send the answers recorded in **4.3, 4.4 and 4.5**.
