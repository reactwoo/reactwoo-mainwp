#!/usr/bin/env bash
# P1-12: time to first byte with and without the ReactWoo connector.
# Usage: perf-baseline.sh <label> <url> [<url> ...]
# Runs 100 logged-out, cache-busted requests per URL and prints p50/p95 TTFB in ms.
# Run it once with the connector active and once with it deactivated, alternating
# (A, B, A, B) so server load drifts evenly across both.
set -euo pipefail
label="$1"; shift
runs="${RUNS:-100}"
out="perf-${label}-$(date -u +%Y%m%dT%H%M%SZ).csv"
echo "url,ttfb_ms,peak_mem_bytes" > "$out"
for url in "$@"; do
  for i in $(seq 1 "$runs"); do
    sep='?'; [[ "$url" == *\?* ]] && sep='&'
    # -D - prints headers to stdout so the X-RW-Peak-Mem header can be read.
    res=$(curl -s -o /dev/null -D /tmp/rwperf.h -w '%{time_starttransfer}' -H 'Cache-Control: no-cache' "${url}${sep}rwperf=$RANDOM$i")
    mem=$(grep -i '^x-rw-peak-mem:' /tmp/rwperf.h | tr -dc '0-9' || true)
    printf '%s,%.1f,%s\n' "$url" "$(echo "$res * 1000" | bc -l)" "${mem:-}" >> "$out"
  done
done
python3 - "$out" <<'PY'
import csv, sys, statistics
rows = list(csv.DictReader(open(sys.argv[1])))
for url in dict.fromkeys(r["url"] for r in rows):
    t = sorted(float(r["ttfb_ms"]) for r in rows if r["url"] == url)
    m = [int(r["peak_mem_bytes"]) for r in rows if r["url"] == url and r["peak_mem_bytes"]]
    p95 = t[min(len(t) - 1, int(round(0.95 * len(t))) - 1)]
    mem = f"{max(m) / 1048576:.1f} MB" if m else "n/a"
    print(f"{url}\n  n={len(t)} p50={statistics.median(t):.0f} ms p95={p95:.0f} ms peak memory={mem}")
PY
echo "raw: $out"
