#!/usr/bin/env bash
set -euo pipefail

fail() { printf '%s\n' "$*" >&2; exit 1; }

first_data_guard='tcp-request content reject unless { req.len gt 0 }'

# Add a first-data deadline to one client-first TCP frontend. Keep shorter
# inspection delays and leave the client, server and tunnel timers alone.
first_data_config() {
    LC_ALL=C awk -v target="$1" -v guard="$first_data_guard" '
        function reject(message) { rejected=1; print message > "/dev/stderr"; exit 1 }
        function section() {
            return $1 ~ /^(global|defaults|frontend|backend|listen|peers|resolvers|userlist|mailers|cache|program|ring|log-forward|http-errors|traces|fcgi-app|crt-store|acme)$/
        }
        function duration_ms(value, number) {
            if (value !~ /^[0-9]+(us|ms|s|m|h|d)?$/) reject("Unsupported inspection delay: " value)
            number = value + 0
            if (number <= 0) reject("Inspection delay must be positive")
            if (value ~ /us$/) return number / 1000
            if (value ~ /s$/ && value !~ /ms$/) return number * 1000
            if (value ~ /[mhd]$/) return number * 60000
            return number
        }
        { lines[NR] = $0 }
        $1 !~ /^#/ && section() {
            selected = ($1 == "frontend" && $2 == target)
            defaults = ($1 == "defaults")
            if (defaults) { default_mode = ""; named_defaults = named_defaults || ($2 != "" && $2 !~ /^#/) }
            if (selected) {
                if (++found != 1) reject("Duplicate frontend")
                if ($3 != "" && $3 !~ /^#/) reject("Frontend uses an explicit defaults section")
                start = NR
                inherited_mode = default_mode
                inherits_named = named_defaults
            }
        }
        defaults && $1 == "mode" { default_mode = $2 }
        selected && $1 == "mode" { mode = $2 }
        selected && $1 == "bind" && $2 !~ /^\// { binds++ }
        selected && $1 == "tcp-request" && $2 == "inspect-delay" {
            if (delay_line) reject("Duplicate inspection delay")
            delay_line = NR
            shorter = duration_ms($3) <= 10000
        }
        selected && $1 == "tcp-request" && $2 == "content" && $3 == "reject" && $4 == "if" &&
            $5 == "{" && $6 == "req.len" && $7 == "0" && $8 == "}" && $9 == "WAIT_END" &&
            ($10 == "" || $10 ~ /^#/) { guard_lines[NR] = 1 }
        selected && $1 == "tcp-request" && $2 == "content" && $3 == "reject" && $4 == "unless" &&
            $5 == "{" && $6 == "req.len" && $7 == "gt" && $8 == "0" && $9 == "}" &&
            ($10 == "" || $10 ~ /^#/) { guard_lines[NR] = 1 }
        END {
            if (rejected) exit 1
            if (found != 1 || !binds || (mode != "tcp" && (mode != "" || inherited_mode != "tcp" || inherits_named))) {
                reject("Expected one named TCP frontend with a network bind and a known mode")
            }
            for (i=1; i<=NR; i++) {
                if (i == delay_line && !shorter) sub(/inspect-delay[ \t]+[^ \t#]+/, "inspect-delay 10s", lines[i])
                if (!(i in guard_lines)) print lines[i]
                if (i == start) {
                    if (!delay_line) print "    tcp-request inspect-delay 10s"
                    print "    " guard
                }
            }
        }
    ' "$2"
}

check_first_data_behavior() {
    if ! command -v python3 >/dev/null; then
        printf '%s\n' 'Behavioral probe unavailable (python3 not installed).'
        return
    fi
    # Isolated sockets exercise the installed HAProxy binary without touching live listeners.
    python3 - "$first_data_guard" <<'PY'
from pathlib import Path
import select
import socket
import subprocess
import sys
import tempfile
import time

with tempfile.TemporaryDirectory(prefix="mb-haproxy-probe-", dir="/tmp") as tmp:
    config = Path(tmp) / "probe.cfg"
    config.write_text(f"""defaults
    mode tcp
    timeout connect 1s
    timeout client 6s
    timeout server 6s
frontend probe
    bind unix@{tmp}/front
    tcp-request inspect-delay 2s
    {sys.argv[1]}
    acl valid_probe req.payload(0,4) -m bin 47455420
    tcp-request content accept if valid_probe
    use_backend routed if valid_probe
    default_backend fallback
backend routed
    server probe unix@{tmp}/routed
backend fallback
    server probe unix@{tmp}/fallback
""")
    with socket.socket(socket.AF_UNIX) as routed, socket.socket(socket.AF_UNIX) as fallback:
        for listener, name in ((routed, "routed"), (fallback, "fallback")):
            listener.bind(f"{tmp}/{name}")
            listener.listen(2)
        with subprocess.Popen(["/usr/sbin/haproxy", "-db", "-f", str(config)]) as proxy:
            try:
                for _ in range(60):
                    if proxy.poll() is not None:
                        raise RuntimeError("Isolated HAProxy did not start")
                    if Path(f"{tmp}/front").exists():
                        break
                    time.sleep(0.05)
                with socket.socket(socket.AF_UNIX) as client:
                    client.connect(f"{tmp}/front")
                    client.sendall(b"GE")
                    if select.select([routed, fallback], [], [], 0.1)[0]:
                        raise RuntimeError("HAProxy routed before the request prefix arrived")
                    client.sendall(b"T ")
                    routed.settimeout(1)
                    with routed.accept()[0] as upstream:
                        upstream.settimeout(1)
                        with upstream.makefile("rb") as payload:
                            if payload.read(4) != b"GET ":
                                raise RuntimeError("HAProxy did not forward the request bytes")

                with socket.socket(socket.AF_UNIX) as idle:
                    idle.connect(f"{tmp}/front")
                    if select.select([idle, fallback], [], [], 0.2)[0]:
                        raise RuntimeError("HAProxy closed or routed before the first-data deadline")
                    idle.settimeout(3.5)
                    try:
                        data = idle.recv(1)
                    except ConnectionResetError:
                        data = b""
                    if data or select.select([fallback], [], [], 0)[0]:
                        raise RuntimeError("HAProxy routed an empty connection")
            finally:
                if proxy.poll() is None:
                    proxy.terminate()
                    try:
                        proxy.wait(timeout=2)
                    except subprocess.TimeoutExpired:
                        proxy.kill()
                        proxy.wait()
print("HAProxy probe passed: valid request routed before the deadline; empty connection closed.")
PY
}

main() {
    local action=${1:-} frontend=${2:-} config=/etc/haproxy/haproxy.cfg service=haproxy.service
    local pid arg path='' configs=0 next='' candidate backup checksum cleanup state
    [[ $action == inspect || $action == plan || $action == apply ]] ||
        fail "Usage: $0 inspect | $0 {plan|apply} TCP_FRONTEND"
    [[ $EUID == 0 ]] || fail 'Run as root on the Doko server.'

    # Only use the standard single configuration, confirmed from the running master.
    systemctl is-active --quiet "$service" || fail 'HAProxy is not active.'
    pid=$(systemctl show -p MainPID --value "$service")
    [[ $pid =~ ^[1-9][0-9]*$ && -r /proc/$pid/cmdline ]] || fail 'Cannot verify the running HAProxy master.'
    while IFS= read -r -d '' arg; do
        if [[ $next == config ]]; then
            path=$arg
            ((configs+=1))
            next=''
        elif [[ $arg == -f ]]; then
            next=config
        elif [[ $arg == -f* ]]; then
            fail 'Unsupported HAProxy -f argument.'
        fi
    done < "/proc/$pid/cmdline"
    [[ $configs == 1 && $next == '' && $path == "$config" && -f $config && ! -L $config ]] ||
        fail 'Expected a single active /etc/haproxy/haproxy.cfg file.'

    if [[ $action == inspect ]]; then
        printf '%s\n' 'Configured HAProxy frontends:'
        awk '$1=="frontend" {print $2}' "$config"
        printf '%s\n' 'Current HAProxy TCP listeners:'
        ss -Hlntp | awk '/"haproxy"/ {print $4}'
        for state in syn-recv syn-sent; do
            printf 'Host %s: ' "$state"
            timeout 3 ss -Htn state "$state" | wc -l
        done
        return
    fi

    [[ $frontend =~ ^[[:alnum:]_.:-]+$ ]] || fail 'Enter the exact TCP frontend name from inspect.'
    [[ $(systemctl show -p CanReload --value "$service") == yes ]] || fail 'HAProxy does not support reload.'
    if [[ $action == apply ]]; then
        exec 9> "${config%/*}/.edge-panel.lock"
        flock -n 9 || fail 'Another HAProxy configuration update is running.'
    fi
    checksum=$(sha256sum -- "$config")
    candidate=$(mktemp -- "${config%/*}/.first-data.candidate.XXXXXX")
    printf -v cleanup '%q' "$candidate"
    trap "rm -f -- $cleanup" EXIT
    first_data_config "$frontend" "$config" > "$candidate" || fail 'The frontend was not changed.'
    /usr/sbin/haproxy -c -f "$candidate"
    check_first_data_behavior || fail 'The first-data behavior could not be verified. No configuration was applied.'
    if cmp -s -- "$config" "$candidate"; then
        if [[ $action == apply ]]; then
            systemctl reload "$service" && systemctl is-active --quiet "$service" || fail 'Reload verification failed.'
        fi
        printf 'First-data guard already configured on %s.\n' "$frontend"
        return
    fi
    if [[ $action == plan ]]; then
        printf 'Validated first-data guard for %s. Apply it to make it active.\n' "$frontend"
        return
    fi
    [[ $(sha256sum -- "$config") == "$checksum" ]] || fail 'Config changed while preparing the update. Retry.'
    backup=$(mktemp -- "$config.before-first-data.XXXXXX")
    cat -- "$config" > "$backup"
    chown --reference="$config" "$candidate"
    chmod --reference="$config" "$candidate"
    mv -f -- "$candidate" "$config"
    if ! systemctl reload "$service" || ! systemctl is-active --quiet "$service"; then
        cp --preserve=mode,ownership -- "$config" "$candidate"
        cat -- "$backup" > "$candidate"
        mv -f -- "$candidate" "$config"
        systemctl reload "$service" && systemctl is-active --quiet "$service" ||
            fail "Previous file restored from $backup. Verify the service manually."
        fail "Reload failed. Previous configuration restored from $backup."
    fi
    printf 'First-data guard active on %s. Backup: %s\n' "$frontend" "$backup"
}

if [[ -z ${BASH_SOURCE[0]:-} || ${BASH_SOURCE[0]} == "$0" ]]; then
    main "$@"
fi
