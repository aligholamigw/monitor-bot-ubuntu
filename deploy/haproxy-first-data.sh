#!/usr/bin/env bash
set -euo pipefail

fail() { printf '%s\n' "$*" >&2; exit 1; }

# Add a first-data deadline to one client-first TCP frontend. Keep shorter
# inspection delays and leave the client, server and tunnel timers alone.
first_data_config() {
    LC_ALL=C awk -v target="$1" '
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
                    print "    tcp-request content reject if { req.len 0 } WAIT_END"
                }
            }
        }
    ' "$2"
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
