#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
source deploy/haproxy-first-data.sh

tmp=$(mktemp -d)
trap 'rm -f -- "$tmp"/{base,after,again,long,http,remote}; rmdir -- "$tmp"' EXIT

cat > "$tmp/base" <<'CFG'
defaults
    mode tcp
    timeout client 1h
    timeout server 1h
frontend proxy
    bind *:8443
    tcp-request inspect-delay 3s
    tcp-request content accept if HTTP
    default_backend tunnel
frontend unrelated
    bind *:2525
    default_backend tunnel
backend tunnel
    server local 127.0.0.1:8000
CFG

guard='    tcp-request content reject if { req.len 0 } WAIT_END'
first_data_config proxy "$tmp/base" > "$tmp/after"
[[ $(sed -n '6p' "$tmp/after") == "$guard" ]]
grep -qx '    tcp-request inspect-delay 3s' "$tmp/after"
grep -vF -- "$guard" "$tmp/after" | diff -u -- "$tmp/base" -
first_data_config proxy "$tmp/after" > "$tmp/again"
cmp -- "$tmp/after" "$tmp/again"

sed 's/inspect-delay 3s/inspect-delay 20s/' "$tmp/base" > "$tmp/long"
first_data_config proxy "$tmp/long" > "$tmp/after"
grep -qx '    tcp-request inspect-delay 10s' "$tmp/after"
first_data_config unrelated "$tmp/base" > "$tmp/after"
grep -A2 -x 'frontend unrelated' "$tmp/after" | grep -qx '    tcp-request inspect-delay 10s'

sed 's/mode tcp/mode http/' "$tmp/base" > "$tmp/http"
if first_data_config proxy "$tmp/http" > "$tmp/after" 2>/dev/null; then exit 1; fi
[[ ! -s $tmp/after ]]
if first_data_config missing "$tmp/base" > "$tmp/after" 2>/dev/null; then exit 1; fi
[[ ! -s $tmp/after ]]
if bash -s -- unsupported < deploy/haproxy-first-data.sh > "$tmp/remote" 2>&1; then exit 1; fi
grep -q 'Usage:' "$tmp/remote"
printf '%s\n' 'PASS first-data deadline, frontend scope, idempotence, and stdin entry point'
