=== ReactWoo Support Connector ===
Stable tag: 0.5.13
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
License: GPLv2 or later

Connects a WordPress website to ReactWoo Maintenance. Updates are delivered from the ReactWoo catalog.

== Changelog ==

= 0.5.13 =
* Fix: heartbeats are signed with the REST route the portal verifies, and are sent with the `index.php?rest_route=` URL form, so they work on subdirectory installs and when pretty permalinks are unavailable. Redirects are not followed.

= 0.5.12 =
* Security: remove the unused legacy v1 connect route. Enrolment uses the administrator-approved v2 bootstrap only.
* The signed status response no longer includes the maintenance connection ID. It is returned only during enrolment.

= 0.5.11 =
* Version realigned with update catalog; no functional changes.

= 0.3.1 =
* Recognise the ReactWoo dashboard by host, so sites whose MainWP Child stored the /wp-admin/ server URL re-enrol instead of being blocked.
* Re-enrol only when the stored MainWP site still matches, and ignore leftover Child options unless the plugin is active.

= 0.3.0 =
* Install the pinned maintenance components from a signed request after enrolment.
* Hide those components on managed sites, with a bypass for ReactWoo support users.

= 0.2.1 =
* Create the passwordless connection id during setup and turn off password authentication for that administrator.

= 0.2.0 =
* Passwordless maintenance connection and catalog updates.
