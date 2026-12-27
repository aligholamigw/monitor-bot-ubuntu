#!/bin/sh
set -eu
export LC_ALL=C

iface=$(ip -o route show default 2>/dev/null | awk '$1=="default" {for(i=1;i<NF;i++) if($i=="dev"){print $(i+1);exit}}')
if [ -z "$iface" ]; then
    iface=$(ip -o -6 route show default 2>/dev/null | awk '$1=="default" {for(i=1;i<NF;i++) if($i=="dev"){print $(i+1);exit}}')
fi

disks=$(
    for path in /sys/block/*; do
        name=${path##*/}
        case "$name" in
            loop*|ram*|zram*|dm-*|md*|sr*) ;;
            *) printf '%s ' "$name" ;;
        esac
    done
)

sample() {
    read -r uptime rest < /proc/uptime
    awk -v uptime="$uptime" -v iface="$iface" -v disks="$disks" '
        BEGIN {
            count=split(disks, names, " ")
            for(i=1;i<=count;i++) disk[names[i]]=1
        }
        FILENAME=="/proc/stat" && $1=="cpu" {
            for (i=2;i<=9;i++) cpu+=$i
            idle=$5+$6
        }
        FILENAME=="/proc/net/dev" {
            colon=index($0, ":")
            if (colon) {
                name=substr($0, 1, colon-1)
                gsub(/^[[:space:]]+|[[:space:]]+$/, "", name)
                if (name==iface) {
                    split(substr($0, colon+1), counters, " ")
                    rx=counters[1]; tx=counters[9]; have_net=1
                }
            }
        }
        FILENAME=="/proc/diskstats" && ($3 in disk) {
            read_sectors+=$6; write_sectors+=$10; have_disk=1
        }
        FILENAME=="/proc/meminfo" && $1=="MemTotal:" {ram=$2}
        FILENAME=="/proc/meminfo" && $1=="MemAvailable:" {available=$2}
        END {
            printf "%.2f %.0f %.0f %.0f %.0f %.0f %.0f %.0f %.0f %d %d\n",
              uptime,cpu,idle,rx,tx,read_sectors,write_sectors,ram,available,have_net,have_disk
        }
    ' /proc/stat /proc/net/dev /proc/diskstats /proc/meminfo
}

first=$(sample)
sleep 1
second=$(sample)
printf 'monitor-bot-inventory-v1\n%s\n%s\n%s\n' "${iface:--}" "$first" "$second"
