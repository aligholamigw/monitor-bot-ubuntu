#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
source deploy/haproxy-first-data.sh

tmp=$(mktemp -d)
trap 'rm -f -- "$tmp"/{base,after,again,long,http,remote,legacy}; rmdir -- "$tmp"' EXIT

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

legacy_guard='    tcp-request content reject if { req.len 0 } WAIT_END'
guard='    tcp-request content reject unless { req.len gt 0 }'
first_data_config proxy "$tmp/base" > "$tmp/after"
[[ $(sed -n '6p' "$tmp/after") == "$guard" ]]
grep -qx '    tcp-request inspect-delay 3s' "$tmp/after"
grep -vF -- "$guard" "$tmp/after" | diff -u -- "$tmp/base" -
first_data_config proxy "$tmp/after" > "$tmp/again"
cmp -- "$tmp/after" "$tmp/again"

sed "/^frontend proxy$/a\\$legacy_guard" "$tmp/base" > "$tmp/legacy"
first_data_config proxy "$tmp/legacy" > "$tmp/again"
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
printf '%s\n' 'PASS legacy rule replacement, preserved routes and timers, idempotence, and stdin entry point'
if [[ -x /usr/sbin/haproxy ]]; then check_first_data_behavior; fi
