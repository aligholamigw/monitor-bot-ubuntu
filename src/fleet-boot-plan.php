<?php
declare(strict_types=1);

final class FleetBootPlan
{
    public static function script(string $iface, string $primary, array $assigned, array $remove): string
    {
        ensureFleet(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,14}$/D',$iface)===1 && App::publicIPv4($primary),
            'کارت شبکه یا IP اصلی معتبر نیست.');
        foreach ([...$assigned,...$remove] as $ip) {
            ensureFleet(App::publicIPv4($ip) && $ip!==$primary,'IP شناور معتبر نیست.');
        }
        ensureFleet(!array_intersect($assigned,$remove),'شناور اختصاص‌یافته نباید حذف شود.');
        $add=implode(' ',$assigned);
        $prune=implode(' ',$remove);
        return strtr(<<<'SH'
set -eu
umask 022
install -d -m 0755 /usr/local/lib/monitor-bot
dir=/usr/local/lib/monitor-bot
unit=/etc/systemd/system/monitor-bot-floating.service
apply=$(mktemp "$dir/.float.XXXXXX")
service=$(mktemp /etc/systemd/system/.monitor-bot-floating.XXXXXX)
trap 'rm -f -- "$apply" "$service"' EXIT
cat > "$apply" <<'BOOT_SCRIPT'
#!/bin/sh
set -eu
PATH=/usr/sbin:/usr/bin:/sbin:/bin
iface=@IFACE@
primary=@PRIMARY@
on_interface() { ip -4 -o addr show dev "$iface" | grep -Fq " $1/"; }
on_interface "$primary"
failed=0
for address in @ADD@; do
    on_interface "$address" && continue
    if ip -4 -o addr show | grep -Fq " $address/"; then
        echo "Floating IPv4 already configured on another interface: $address" >&2
        failed=1
        continue
    fi
    if ! ip -4 addr add "$address/32" dev "$iface" || ! on_interface "$address"; then
        failed=1
    fi
done
exit "$failed"
BOOT_SCRIPT
cat > "$service" <<'BOOT_UNIT'
[Unit]
Description=Apply Monitor Bot floating IPv4 addresses
Wants=network-online.target
After=network-online.target
Before=haproxy.service
StartLimitIntervalSec=0

[Service]
Type=oneshot
ExecStart=/usr/local/lib/monitor-bot/restore-floating-ipv4
Restart=on-failure
RestartSec=5s
TimeoutStartSec=20s

[Install]
WantedBy=multi-user.target
BOOT_UNIT
chmod 0755 "$apply"
chmod 0644 "$service"
mv -f -- "$apply" "$dir/restore-floating-ipv4"
if ! cmp -s -- "$service" "$unit"; then
    mv -f -- "$service" "$unit"
    systemctl daemon-reload
fi
systemctl is-enabled --quiet monitor-bot-floating.service || systemctl enable --quiet monitor-bot-floating.service
"$dir/restore-floating-ipv4"
for address in @REMOVE@; do
    if ip -4 -o addr show dev @IFACE@ | grep -Fq " $address/32 "; then
        ip -4 addr del "$address/32" dev @IFACE@
        printf 'removed %s\n' "$address"
    fi
done
ip -4 -o addr show dev @IFACE@ scope global | awk '$4 ~ /\/32$/ {sub(/\/32$/,"",$4); print "present " $4}'
SH
        , ['@IFACE@'=>escapeshellarg($iface),'@PRIMARY@'=>escapeshellarg($primary),'@ADD@'=>$add,'@REMOVE@'=>$prune])."\n";
    }
}
