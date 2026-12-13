# ReactWoo restore drill agent (Connect P3-06)

This runs on the drill account (`drill.reactwoo.click`), **not** inside WordPress. Once a month for each client site with offsite backups, it restores the latest backup into a silenced, password-protected copy, checks it works, wipes it and reports the result to maint.

## What it checks

| Check | How |
|---|---|
| `downloaded` | Every file arrived at the size maint listed. |
| `archives_intact` | `gzip -t` on the database dump, and `unzip -t` on every zip. |
| `database_imported` | The dump imports, and the site address can be read back. |
| `files_restored` | Plugins, themes, uploads and others unpack into `wp-content`. |
| `home_page` | The restored home page answers 200 through the password protection. |
| `title_matches` | The home page shows the site's own title. |
| `content_present` | There is at least one published post or page. |
| `wiped` | All tables, site files and downloads are gone afterwards. |

If the backup is too big for the account (5 GB), only the database is restored and checked, and the report says so. Encrypted backups are skipped with a reason.

## Safety

- **No storage keys here.** maint sends download links that expire within the hour.
- **Silenced before anything from the backup runs.** `rw-drill-silence.php` is installed as a must-use plugin, and installed again after unpacking. Together with `wp-config.php` constants it blocks email, WP-Cron and outgoing HTTP.
- **Not visible to anyone else.** The site is password-protected and noindex, and outgoing mail for the account is suspended at server level.
- **Nothing kept.** Everything is wiped after each drill, pass or fail. The account's own files (`.htaccess`, `.user.ini`, `php.ini`, `cgi-bin`, `.well-known`) are kept. Only the result is kept on maint.
- **Nothing to restore is not a failed drill.** A site with no offsite backup yet is recorded as skipped and retried the next day. Backup monitoring raises the missing backup.
- **Works with any permalink setting.** The agent calls maint with `?rest_route=`.
- **No passwords on command lines.** The database password goes into a mode-600 file and `wp-config.php`.

## Install (on the drill account)

```bash
cp run.php rw-drill-silence.php ~/drill/bin/
cp config.sample.php ~/drill/config.php && chmod 600 ~/drill/config.php
# Edit ~/drill/config.php: set 'secret' to the same value as RW_MAINT_DRILL_SECRET on maint.
php ~/drill/bin/run.php           # exits quietly when there is nothing to do
```

`~/drill/.db-credentials.env` needs `DB_NAME`, `DB_USER` and `DB_PASSWORD` (and optionally `DB_HOST`). `~/drill/.basic-auth.env` needs `BASIC_AUTH_USER` and `BASIC_AUTH_PASS`.

**Cron** (cPanel → Cron Jobs), every 15 minutes:

```
*/15 * * * * /usr/local/bin/php $HOME/drill/bin/run.php >/dev/null 2>&1
```

**Manual wipe:** `php ~/drill/bin/run.php --wipe`
