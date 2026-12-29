=== ReactWoo Support Connector ===
Stable tag: 0.10.2
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
License: GPLv2 or later

Connects a WordPress website to ReactWoo Maintenance. Updates are delivered from the ReactWoo catalog.

== Changelog ==

= 0.10.2 =
* Fix (G3-1): offsite backups to ReactWoo's R2 destination are no longer reported as unfinished when the site also has an empty S3-Compatible destination stored (no keys, path or endpoint). While ReactWoo's destination is in use, empty stored S3-Compatible destinations are left out of what UpdraftPlus reads, so UpdraftPlus no longer tries to upload to them. Configured S3-Compatible destinations of the site are kept and still receive backups. An empty stored destination also no longer keeps "S3-Compatible" switched on as if the site had one of its own.

= 0.10.1 =
* Dormant read-only security assessment foundation: a native collector and control catalogue are included for later use. No active scanning hooks are enabled, and nothing on the site is scanned or changed.

= 0.10.0 =
* Offsite backups (ReactWoo Connect P3-05): ReactWoo's hub can give this site its client's Cloudflare R2 bucket and a key limited to that bucket (signed connect.backup-destination/v1). The key is stored encrypted and handed to UpdraftPlus only at run time as an extra S3-Compatible destination; it is never saved in UpdraftPlus's own settings, and the site's own destinations are left alone. Only Cloudflare R2 endpoints and ReactWoo bucket names are accepted.

= 0.9.0 =
* New: agency branding. When an agency sets its own branding in its ReactWoo account, ReactWoo sends it to this website (signed with the connection key): the name, website link, login logo, colour, footer line and the name shown on the Get support page. Only safe values are kept (https links and images, plain text, #RRGGBB colours); anything else falls back to ReactWoo's. Clearing it restores ReactWoo's branding. A copy of the website at another address doesn't accept changes.

= 0.8.0 =
* New: read-only diagnostics for ReactWoo support (signed, like the site profile). It reports configuration and health facts so ReactWoo can spot common problems without logging in: HTTPS, errors shown to visitors, a debug log in a public folder, the file editor, late scheduled tasks, an old PHP version and search-engine visibility, plus versions, memory limit and the number of active plugins. No passwords, keys, personal data, file contents or plugin names are sent, and nothing on the site is changed.

= 0.7.1 =
* Fix: on a website where the admin footer already shows "Managed by ReactWoo", the connector no longer adds the same line a second time. The footer shows it once.

= 0.7.0 =
* New: ReactWoo branding on connected websites. The login page shows the ReactWoo logo, linked to ReactWoo and labelled "Maintained by ReactWoo" for screen readers, and the admin footer says "Managed by ReactWoo". The public website is not changed. This replaces the White Label extension's branding.
* The branding comes from a profile, so an agency's own name, link, logo, colour and footer can replace ReactWoo's later. Unsafe values in a profile are ignored.
* The login page loads only the small branding file, not the whole plugin.
* The ReactWoo Connect page (Tools) explains the branding. To turn it off, add define( 'RW_CONNECTOR_BRANDING', false ); to wp-config.php.

= 0.6.0 =
* New: a Get support page in the admin menu (administrators only). Choose what you need, describe it, optionally add the page address, and send it to ReactWoo. You get a reference straight away and we reply by email.
* Requests are signed with this website's connection key, so ReactWoo knows which website and account they are from. A copy of the website at another address can't send requests.
* If a request is refused (for example too many in an hour), the message explains why and what you typed is kept.

= 0.5.25 =
* Fix: a copy of a connected website (a staging clone, or a backup restored at another address) no longer sends heartbeats with the original's connection key. It stays silent until it is reconnected or disconnected, so it can never report as the original.
* Change: deleting this plugin also deletes its safety snapshots (copies of the database) in wp-content/reactwoo-private. Only the plugin's own snapshot files are removed, and links are never followed.

= 0.5.24 =
* Performance: on a logged-out visitor's page the connector now reads only its small loader (2 files instead of 16) and runs nothing. It loads in full for admin, cron, WP-CLI and REST requests, for logged-in visitors, and when its own scheduled jobs run. Measured: about 0.1 ms per page without opcache (was 2.5 ms), 0.04 ms with opcache (was 0.35 ms).
* A website that is not enrolled no longer schedules an hourly heartbeat; deactivating the plugin clears it.

= 0.5.23 =
* Fix: deleting this plugin now also removes the maintenance plugin folders it installed when WordPress cannot delete them itself (no filesystem access during uninstall). Only those two folders, only inside the plugins directory, and links are never followed.

= 0.5.22 =
* Fix: when the customer disconnects the website, it forgets its connection key and stops sending heartbeats. A signed disconnect call from ReactWoo does this straight away. If the website was offline at the time, it does it on its next heartbeat, when ReactWoo replies that it is disconnected.
* Fix: deleting this plugin now deactivates and deletes the maintenance plugins it installed itself (never ones that were already on the site) and removes all of its settings. The previous maintenance link backup and the safety snapshots are kept.
* Fix: the hidden maintenance plugins' admin scripts and styles are no longer loaded while the site is managed.

= 0.5.21 =
* New: Tools > ReactWoo Connect, for administrators. It shows the connection state, every plugin ReactWoo installed (including the two maintenance plugins hidden from the Plugins list), what is stored on the site and how to stop ReactWoo maintenance. A Status link is added to the plugin row. No front-end assets.

= 0.5.20 =
* New: signed, read-only GET reactwoo-connector/v2/profile returns the site profile (connect.site_profile/v1): WordPress, PHP, Elementor, Atomic and WooCommerce versions, environment, maintenance components and the state of each ReactWoo capability. It contains no secrets, no personal data and no plugin list. Capabilities that change the site show as off while the owner has turned remote access off or the site address has changed.

= 0.5.19 =
* New: clone and move detection. The connector records the site address when it is connected (sites already connected record it on first use). If the address later changes, for example on a staging copy or after a migration, remote actions are refused until the site is reconnected; status reads still work. http/https and www changes do not count. Heartbeats now report the site address, and an admin notice explains what to do.

= 0.5.18 =
* New: the connection key can be rotated from ReactWoo without reconnecting. The portal sends a new key over the signed channel; the old key keeps working for 15 minutes so requests already in flight are not lost. Repeating a rotation is harmless.

= 0.5.17 =
* New: site-owner kill switch. Set define( 'RW_CONNECTOR_REMOTE_DISABLED', true ) in wp-config.php, or the rw_connector_remote_disabled option to 1, to refuse every signed ReactWoo request. The site keeps working and keeps sending heartbeats, which report that remote access is off. An admin notice shows while it is on.

= 0.5.16 =
* New: signed `POST /reactwoo-connector/v2/snapshot` queues an on-site snapshot of plugins, themes and the database and answers straight away (HTTP 202) with a `job_id`, which is also the `backup_ref`. The work runs in WP-Cron. Signed `POST /reactwoo-connector/v2/snapshot-status` reports queued, running, done or failed. Only one snapshot runs at a time, and a job that never starts or never finishes is reported as failed.
* The archive is written under `wp-content/reactwoo-private/snapshots/` with folders 0750 and archives 0600, and Apache is denied by `.htaccess`. The 256 MB cap applies to the finished zip; a larger zip is refused and no partial files are kept. The three newest snapshots are kept. Uploads, large cache tables and Wordfence traffic tables are left out and named in the manifest. It is a rollback point on the same server, not an offsite copy.
* New: signed `POST /reactwoo-connector/v2/security-scan` starts a Wordfence scan. When Wordfence is not active the call fails and says a scan was not started. A scan that is already running is reported as such.
* Both routes need the site's HMAC signature. Ported from PR #13.

= 0.5.15 =
* Security: request nonces are claimed with one atomic database insert instead of a transient, so a signed request cannot be replayed after a cache flush or by two simultaneous copies. Expired nonces are pruned automatically.

= 0.5.14 =
* Security: the connection secret is encrypted in the database (XChaCha20-Poly1305). The key comes from RW_CONNECTOR_ENCRYPTION_KEY when defined, otherwise from the AUTH_KEY and SECURE_AUTH_KEY salts in wp-config.php. Existing secrets are encrypted on first use.
* If the key changes (for example the salts are regenerated), the site shows an admin notice asking to reconnect instead of failing silently.

= 0.5.13 =
* Fix: heartbeats are signed with the REST route the portal verifies, and are sent with the `index.php?rest_route=` URL form, so they work on subdirectory installs and when pretty permalinks are unavailable. Redirects are not followed.

= 0.5.12 =
* Security: remove the unused legacy v1 connect route. Enrolment uses the administrator-approved v2 bootstrap only.
* The signed status response no longer includes the maintenance connection ID. It is returned only during enrolment.

= 0.5.11 =
* Version realigned with update catalog; no functional changes.

= 0.3.1 =
* Recognise the ReactWoo dashboard by host, so sites whose maintenance agent stored the /wp-admin/ server URL re-enrol instead of being blocked.
* Re-enrol only when the stored maintenance site still matches, and ignore leftover maintenance agent settings unless the plugin is active.

= 0.3.0 =
* Install the pinned maintenance components from a signed request after enrolment.
* Hide those components on managed sites, with a bypass for ReactWoo support users.

= 0.2.1 =
* Create the passwordless connection id during setup and turn off password authentication for that administrator.

= 0.2.0 =
* Passwordless maintenance connection and catalog updates.
