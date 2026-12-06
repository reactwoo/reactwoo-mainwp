# P1-12 Performance baseline: does Connect slow a site down?

**Goal:** record time to first byte (TTFB), peak memory and database growth on two reference sites, with and without the connector. **Pass:** the connector adds no more than 5 % to p95 TTFB, and its database rows stay bounded.

**Who:** someone with cPanel/SSH and WP-CLI on the sites (Grok). **Time:** about 1 hour of work plus a 24-hour wait. **Where:** staging copies only. Never deactivate the connector on a live customer site.

## 0. Choose two reference sites

| | Site | Why |
|---|---|---|
| A | reactwoo.com **staging** | WooCommerce, Elementor, many plugins: heavy |
| B | a small brochure site's **staging** copy, or a fresh WordPress install with the connector enrolled | light, so the connector's share is easier to see |

Both need connector **0.5.21** active and the site enrolled. Turn page caching **off** for the test (or exclude `?rwperf=`), otherwise you measure the cache, not PHP.

## 1. Prepare (each site)

```sh
cd /path/to/site
wp plugin list --name=reactwoo-support-connector --fields=name,status,version
cp /path/to/repo/docs/runbooks/rw-perf-probe.php wp-content/mu-plugins/
curl -sI "https://SITE/?rwperf=1" | grep -i x-rw-peak-mem    # header must appear
```

Pick two URLs per site: the home page, plus a product page (A) or a content page (B).

## 2. Measure TTFB and memory (each site)

Run from the same machine each time, ideally the server itself or one close to it. Alternate the connector state so server load drifts evenly across both:

```sh
S=docs/runbooks/perf-baseline.sh
U1="https://SITE/"; U2="https://SITE/product/example/"
wp plugin activate   reactwoo-support-connector && $S A-on-1  "$U1" "$U2"
wp plugin deactivate reactwoo-support-connector && $S A-off-1 "$U1" "$U2"
wp plugin activate   reactwoo-support-connector && $S A-on-2  "$U1" "$U2"
wp plugin deactivate reactwoo-support-connector && $S A-off-2 "$U1" "$U2"
wp plugin activate   reactwoo-support-connector
```

Deactivating the connector also stops it hiding the maintenance plugins, which load either way, so this measures the connector itself. Leave the connector **active** when you finish.

Record the p50, p95 and peak memory for each run, and use the average of the two "on" and two "off" runs.

## 3. Database rows (each site)

At the start, and again 24 hours later with the connector active:

```sh
wp db query "SELECT
  SUM(option_name LIKE '\_rw\_nonce\_%')            AS nonce_rows,
  SUM(option_name LIKE 'rw\_connector\_%')          AS connector_options,
  SUM(CASE WHEN option_name LIKE 'rw\_%' AND autoload IN ('yes','on','auto-on') THEN LENGTH(option_value) ELSE 0 END) AS rw_autoload_bytes
FROM $(wp db prefix)options;"
wp cron event list --fields=hook,next_run_relative,recurrence | grep -i -E 'rw_|reactwoo'
ls wp-content/reactwoo-private/snapshots 2>/dev/null | wc -l
```

## 4. Clean up

```sh
rm wp-content/mu-plugins/rw-perf-probe.php
```

Turn page caching back on.

## 5. Report back (copy this table)

| Site | URL | p95 off (ms) | p95 on (ms) | Change | Peak memory off / on | Pass (≤ 5 %)? |
|---|---|---|---|---|---|---|
| A | home | | | | | |
| A | product | | | | | |
| B | home | | | | | |
| B | page | | | | | |

| Site | nonce rows t0 → t+24h | connector options | rw autoload bytes | rw cron hooks | snapshots |
|---|---|---|---|---|---|
| A | | | | | |
| B | | | | | |

**What to expect:**
- On a logged-out front-end request the connector only registers hooks: no remote calls, no assets. The difference should be within noise, a few ms at most.
- Nonce rows are written only by signed requests from ReactWoo. Each expires after 5 minutes and isn't autoloaded, and expired rows are pruned in batches on about 1 in 50 new requests. So expect up to a few dozen; steady growth past about 100 is a finding.
- No `rw_` option should be autoloaded beyond a few hundred bytes.

Anything else is a finding: send the raw CSV files with the report.
