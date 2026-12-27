<?php
declare(strict_types=1);

final class PasarGuardMaintenance
{
    public static function restartScript(string $target): string
    {
        ensureFleet(preg_match('/^(docker|systemd):([a-zA-Z0-9][a-zA-Z0-9_.-]{0,79})$/D',$target,$match)===1,
            'نام دقیق کانتینر یا سرویس نود لازم است.');
        $name=$match[2];
        if ($match[1]==='docker') {
            return str_replace('@TARGET@',$name,<<<'SH'
set -eu
image=$(/usr/bin/docker inspect --type=container --format '{{.Config.Image}}' @TARGET@)
case "$image" in
  pasarguard/node|pasarguard/node:*|pasarguard/node@*|ghcr.io/pasarguard/node|ghcr.io/pasarguard/node:*|ghcr.io/pasarguard/node@*) ;;
  *) exit 41 ;;
esac
/usr/bin/docker restart --time 8 @TARGET@ >/dev/null
[ "$(/usr/bin/docker inspect --type=container --format '{{.State.Running}}' @TARGET@)" = true ]
SH
            )."\n";
        }
        ensureFleet(str_ends_with($name,'.service'),'نام کامل سرویس systemd را وارد کنید.');
        return str_replace('@TARGET@',$name,<<<'SH'
set -eu
/usr/bin/systemctl show --value -p ExecStart @TARGET@ | grep -Eq 'path=/[^ ;{}]*/pasarguard-node[ ;}]' || exit 41
/usr/bin/systemctl restart @TARGET@
/usr/bin/systemctl is-active --quiet @TARGET@
SH
        )."\n";
    }

    public static function swapScript(): string
    {
        return <<<'SH'
set -eu
umask 077
dir=/var/lib/monitor-bot-node
install -d -m 0700 "$dir"
[ ! -L "$dir" ]
exec 9>"$dir/swap.lock"
flock -x 9
swap="$dir/swapfile"
active_kib=$(awk 'NR>1 {sum+=$3} END {print sum+0}' /proc/swaps)
if [ "$active_kib" -ge 4194000 ] && ! grep -Fq "$swap " /proc/swaps && [ ! -f "$swap" ]; then
    printf 'existing_swap\n'
    exit 0
fi
[ ! -L "$swap" ]
if [ ! -e "$swap" ]; then
    free_kib=$(df -Pk "$dir" | awk 'NR==2 {print $4}')
    [ "$free_kib" -ge 6291456 ] || exit 43
    case "$(stat -f -c %T "$dir")" in ext2/ext3|xfs) ;; *) exit 44 ;; esac
    tmp=$(mktemp "$dir/.swap.XXXXXX")
    trap 'rm -f -- "$tmp"' EXIT
    chmod 0600 "$tmp"
    fallocate -l 4G "$tmp"
    mkswap "$tmp" >/dev/null
    ln -- "$tmp" "$swap"
    rm -f -- "$tmp"
    trap - EXIT
fi
[ -f "$swap" ] && [ "$(stat -c '%u:%a:%s' "$swap")" = '0:600:4294967296' ]
if ! awk -v path="$swap" 'NR>1 && $1==path {found=1} END{exit !found}' /proc/swaps; then
    swapon "$swap"
fi
if ! awk -v path="$swap" '$1==path && $3=="swap" {found=1} END{exit !found}' /etc/fstab; then
    printf '\n%s none swap sw,nofail 0 0\n' "$swap" >> /etc/fstab
    systemctl daemon-reload
fi
printf 'managed_swap\n'

SH;
    }
}
