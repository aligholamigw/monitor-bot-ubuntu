#!/usr/bin/env bash
set -euo pipefail
umask 077

usage() { echo 'Usage: sudo bash deploy/enable-https.sh DOMAIN [PORT] [--allow-ufw]'; }
fail() { printf '%s\n' "$*" >&2; exit 1; }
if [[ "${1:-}" == --help ]]; then usage; exit 0; fi
[[ "$EUID" == 0 ]] || fail 'Run on the bot server with sudo.'
host="${1:-}"
host="${host,,}"
port="${2:-19478}"
allow_ufw="${3:-}"
[[ "$host" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$ && ${#host} -le 253 ]] || fail 'Enter a full DNS hostname.'
[[ "$port" =~ ^[1-9][0-9]{3,4}$ ]] && ((port >= 1024 && port <= 65535 && port != 17491)) || fail 'Choose a TCP port between 1024 and 65535, excluding 17491.'
[[ $# -le 3 && ( -z "$allow_ufw" || "$allow_ufw" == --allow-ufw ) ]] || { usage; exit 1; }
. /etc/os-release
[[ "$ID" == ubuntu && "$VERSION_ID" == 24.04 ]] || fail 'Ubuntu 24.04 is required.'
systemctl is-active --quiet monitor-bot-web.service || fail 'First install the local dashboard with sudo bash install.sh --panel.'

deploy_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
private_dir=/etc/monitor-bot-https
origin_file=/etc/monitor-bot/web-origin
origin="https://$host:$port"
old_origin=$(cat "$origin_file" 2>/dev/null || true)
if [[ -n "$old_origin" && "$old_origin" != "$origin" ]]; then
    fail "HTTPS is configured for $old_origin. Use the existing hostname and port."
fi
if ! systemctl is-active --quiet monitor-bot-https.service || [[ "$old_origin" != "$origin" ]]; then
    [[ -z "$(ss -H -ltn "sport = :$port")" ]] || fail "TCP $port is busy. Choose another port."
    if command -v docker >/dev/null && docker info >/dev/null 2>&1; then
        published=$(docker ps --format '{{.Ports}}')
        if grep -Eq ":${port}->" <<< "$published"; then fail "Docker already publishes TCP $port. Choose another port."; fi
    fi
fi

install -d -m 0700 "$private_dir" "$private_dir/acme"
install -d -m 0755 /opt/monitor-bot/https
scratch=$(mktemp -d)
trap 'rm -f -- "$scratch"/caddy_*.deb "$scratch/usr/bin/caddy"; rmdir -- "$scratch/usr/bin" "$scratch/usr" "$scratch" 2>/dev/null || true' EXIT

if [[ ! -x /usr/bin/certbot ]] || ! /usr/bin/certbot plugins 2>/dev/null | grep -F 'dns-cloudflare' >/dev/null || [[ ! -x /usr/bin/curl ]]; then
    apt-get update
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends certbot python3-certbot-dns-cloudflare ca-certificates curl
fi
# Extract the Ubuntu package's executable. Installing the package would provision a separate default service.
if [[ -x /usr/bin/caddy ]]; then
    ln -sfn /usr/bin/caddy /opt/monitor-bot/https/caddy.next
else
    if ! apt-cache show caddy >/dev/null 2>&1; then apt-get update; fi
    (cd "$scratch" && apt-get download caddy)
    dpkg-deb --fsys-tarfile "$scratch"/caddy_*.deb | tar -x -C "$scratch" ./usr/bin/caddy
    install -m 0755 "$scratch/usr/bin/caddy" /opt/monitor-bot/https/caddy.next
fi
mv -f -- /opt/monitor-bot/https/caddy.next /opt/monitor-bot/https/caddy

credentials="$private_dir/cloudflare.ini"
if [[ ! -s "$credentials" ]]; then
    read -r -s -p "Cloudflare DNS token for the zone of $host: " token </dev/tty
    printf '\n'
    [[ "$token" =~ ^[a-zA-Z0-9_-]+$ ]] || fail 'Enter a Cloudflare API token.'
    printf 'dns_cloudflare_api_token = %s\n' "$token" >"$credentials"
    unset token
fi
chmod 0600 "$credentials"

cert_dir="$private_dir/acme/live/monitor-bot-panel"
if [[ ! -s "$cert_dir/fullchain.pem" ]]; then
    read -r -p 'Certificate contact email: ' email </dev/tty
    [[ "$email" == *@* ]] || fail 'Enter an email address for the certificate account.'
    email_args=(--email "$email")
else
    email_args=()
fi
/usr/bin/certbot certonly --non-interactive --agree-tos "${email_args[@]}" \
    --config-dir "$private_dir/acme" --work-dir /var/lib/monitor-bot-https-acme --logs-dir /var/log/monitor-bot-https-acme \
    --dns-cloudflare --dns-cloudflare-credentials "$credentials" --dns-cloudflare-propagation-seconds 30 \
    --keep-until-expiring --cert-name monitor-bot-panel -d "$host"

cat >"$private_dir/Caddyfile" <<EOF
{
    admin off
    auto_https off
    servers {
        protocols h1 h2
        strict_sni_host
        timeouts {
            read_header 10s
            read_body 30s
        }
    }
}

$origin {
    tls {\$CREDENTIALS_DIRECTORY}/fullchain.pem {\$CREDENTIALS_DIRECTORY}/privkey.pem
    header Strict-Transport-Security "max-age=15552000"
    request_body {
        max_size 131072
    }
    reverse_proxy 127.0.0.1:17491 {
        header_up Host $host:$port
    }
}
EOF
CREDENTIALS_DIRECTORY="$cert_dir" /opt/monitor-bot/https/caddy validate --config "$private_dir/Caddyfile" --adapter caddyfile
/usr/bin/php -l "$deploy_dir/../web/router.php" >/dev/null
install -m 0644 "$deploy_dir/../web/router.php" /opt/monitor-bot/web/router.php.next
mv -f -- /opt/monitor-bot/web/router.php.next /opt/monitor-bot/web/router.php
printf '%s\n' "$origin" >"$private_dir/web-origin"
install -m 0640 -o root -g monitorbot "$private_dir/web-origin" "$origin_file"
runuser -u monitorbot -- touch -- /var/lib/monitor-bot/automation.lock
install -m 0644 "$deploy_dir"/monitor-bot-https{.service,-renew.service,-renew.timer} /etc/systemd/system/
systemctl daemon-reload
systemctl restart monitor-bot-https.service

# Check the public hostname, certificate, front controller and HTTPS Origin policy on the local socket.
curl_flags=(--noproxy '*' --max-time 10 --silent --show-error --resolve "$host:$port:127.0.0.1")
curl "${curl_flags[@]}" --fail "$origin/" >/dev/null
test_status=$(curl "${curl_flags[@]}" --output /dev/null --write-out '%{http_code}' \
    -H "Origin: $origin" -H 'Content-Type: application/json' --data '{"action":"session"}' "$origin/api")
[[ "$test_status" == 401 ]] || fail "Panel session endpoint returned HTTP $test_status, expected HTTP 401."
systemctl enable monitor-bot-https.service
systemctl enable --now monitor-bot-https-renew.timer

if command -v ufw >/dev/null && LC_ALL=C ufw status | grep -Fqx 'Status: active'; then
    if [[ "$allow_ufw" == --allow-ufw ]]; then
        ufw allow "$port/tcp" comment 'Monitor Bot HTTPS'
    else
        printf 'UFW is active. For public access, run sudo ufw allow %s/tcp.\n' "$port"
    fi
fi
printf 'Dashboard: %s\n' "$origin"
