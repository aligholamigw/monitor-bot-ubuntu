"""Close only idle IPv4 TCP sockets owned by HAProxy on a retired floating IP."""

import errno
import ipaddress
import json
import os
from pathlib import Path
import socket
import struct
import subprocess
import sys


HEADER = struct.Struct("=IHHII")
DIAG, DESTROY = 20, 21
ESTABLISHED, CLOSE_WAIT, LISTEN = 1, 8, 10
INACTIVE_MS = 10_000
MAX_CLOSE = 2048


def socket_row(body):
    if len(body) < 72 or body[0] != socket.AF_INET:
        raise RuntimeError("Invalid IPv4 socket diagnostics")
    data = body[72:]
    idle = None
    while len(data) >= 4:
        size, kind = struct.unpack_from("=HH", data)
        if size < 4 or size > len(data):
            raise RuntimeError("Invalid TCP information attribute")
        if kind == 2 and size >= 60:  # INET_DIAG_INFO, struct tcp_info
            idle = min(struct.unpack_from("=I", data, 4 + offset)[0] for offset in (44, 52))
        data = data[(size + 3) & ~3:]
    sockid = body[4:52]
    inode = struct.unpack_from("=I", body, 68)[0]
    return body[1], sockid, inode, idle


class TcpDiag:
    def __init__(self, channel):
        self.channel = channel
        self.seq = 0

    def request(self, operation, flags, states, sockid=bytes(48)):
        self.seq += 1
        body = struct.pack("=BBBBI", socket.AF_INET, socket.IPPROTO_TCP, 2, 0, states) + sockid
        packet = HEADER.pack(HEADER.size + len(body), operation, flags, self.seq, 0) + body
        self.channel.sendto(packet, (0, 0))
        while True:
            data, _, recv_flags, sender = self.channel.recvmsg(65536)
            if sender[0] != 0 or recv_flags & socket.MSG_TRUNC:
                raise RuntimeError("Invalid netlink response")
            while data:
                if len(data) < HEADER.size:
                    raise RuntimeError("Incomplete netlink message")
                size, kind, reply_flags, seq, _ = HEADER.unpack_from(data)
                if not HEADER.size <= size <= len(data):
                    raise RuntimeError("Invalid netlink message length")
                body, data = data[HEADER.size:size], data[(size + 3) & ~3:]
                if seq != self.seq:
                    continue
                if reply_flags & 0x10:  # NLM_F_DUMP_INTR
                    raise RuntimeError("Socket inventory changed during dump")
                if kind in (2, 3):  # NLMSG_ERROR (including ACK), NLMSG_DONE
                    result = struct.unpack_from("=i", body)[0] if body else 0
                    if result:
                        raise OSError(abs(result), os.strerror(abs(result)))
                    return
                if kind != DIAG:
                    raise RuntimeError("Unexpected socket diagnostics response")
                yield socket_row(body)
                if flags == 1:
                    return

    def dump(self, *states):
        return self.request(DIAG, 0x301, sum(1 << state for state in states))

    def current(self, sockid):
        return next(self.request(DIAG, 1, 0, sockid), None)

    def destroy(self, sockid):
        list(self.request(DESTROY, 5, 0, sockid))


def process_sockets():
    output = subprocess.check_output(
        ["systemctl", "show", "-p", "MainPID", "-p", "ControlGroup", "haproxy.service"],
        text=True, timeout=3,
    )
    values = dict(line.split("=", 1) for line in output.splitlines())
    group = values["ControlGroup"]
    if not group.startswith("/") or not group.endswith("/haproxy.service") or ".." in Path(group).parts:
        raise RuntimeError("HAProxy service cgroup unavailable")
    pid = int(values["MainPID"])
    if pid <= 1:
        raise RuntimeError("HAProxy MainPID unavailable")
    master = Path("/proc") / str(pid)
    if (master / "exe").resolve().name != "haproxy":
        raise RuntimeError("Unexpected HAProxy executable")
    executable = (master / "exe").stat()
    namespace = Path("/proc/self/ns/net").stat()
    if not os.path.samestat((master / "ns/net").stat(), namespace):
        raise RuntimeError("HAProxy uses a different network namespace")
    file = Path("/sys/fs/cgroup" + group) / "cgroup.procs"
    if not file.exists():
        file = Path("/sys/fs/cgroup/pids" + group) / "cgroup.procs"
    members = file.read_text().split()
    if str(pid) not in members:
        raise RuntimeError("HAProxy MainPID not present in cgroup")
    inodes = set()
    for member in members:
        proc = Path("/proc") / member
        try:
            if not os.path.samestat((proc / "exe").stat(), executable):
                continue
            if not os.path.samestat((proc / "ns/net").stat(), namespace):
                continue
            for entry in (proc / "fd").iterdir():
                try:
                    link = os.readlink(entry)
                except FileNotFoundError:
                    continue
                if link.startswith("socket:["):
                    inodes.add(int(link[8:-1]))
        except FileNotFoundError:
            continue
    if not inodes or not os.path.samestat((master / "exe").stat(), executable):
        raise RuntimeError("HAProxy processes changed")
    return inodes


def local_port(sockid):
    return sockid[:2]


def eligible(row):
    state, sockid, inode, idle = row
    return (state in (ESTABLISHED, CLOSE_WAIT) and inode != 0 and sockid[40:] != b"\xff" * 8
            and idle is not None and idle >= INACTIVE_MS)


def drain(diag, owned, address):
    listeners = {local_port(sockid) for _, sockid, inode, _ in diag.dump(LISTEN)
                 if inode in owned and sockid[4:8] in (address, bytes(4))}
    if not listeners:
        raise RuntimeError("No HAProxy IPv4 listener on retired address")
    stats = dict(matched=0, eligible=0, closed=0, skipped=0, listeners=len(listeners))
    candidates = []
    for row in diag.dump(ESTABLISHED, CLOSE_WAIT):
        _, sockid, inode, _ = row
        if inode not in owned or sockid[4:8] != address or local_port(sockid) not in listeners:
            continue
        stats["matched"] += 1
        if eligible(row):
            stats["eligible"] += 1
            if len(candidates) < MAX_CLOSE:
                candidates.append(row)
    for _, sockid, inode, _ in candidates:
        try:
            current = diag.current(sockid)
            if current and current[1:3] == (sockid, inode) and eligible(current):
                diag.destroy(sockid)
                stats["closed"] += 1
                continue
        except OSError as error:
            if error.errno not in (errno.ENOENT, errno.ESTALE):
                raise
        stats["skipped"] += 1
    return stats


def inspect(diag, owned):
    listeners = {local_port(sockid) for _, sockid, inode, _ in diag.dump(LISTEN) if inode in owned}
    if not listeners:
        raise RuntimeError("No HAProxy IPv4 TCP listeners")
    # Verify kernel SOCK_DESTROY on a private loopback connection made by this script.
    with socket.socket() as listener, socket.socket() as client:
        listener.bind(("127.0.0.1", 0))
        listener.listen()
        client.settimeout(1)
        client.connect(listener.getsockname())
        accepted, _ = listener.accept()
        with accepted:
            inode = os.fstat(accepted.fileno()).st_ino
            row = None
            for current in diag.dump(ESTABLISHED):
                if current[2] == inode:
                    row = current
            if not row or row[3] is None or row[1][40:] == b"\xff" * 8 or not diag.current(row[1]):
                raise RuntimeError("Kernel socket identity unavailable")
            diag.destroy(row[1])
            try:
                if client.recv(1) == b"":
                    return {"listeners": len(listeners), "self_test": True}
            except ConnectionResetError:
                return {"listeners": len(listeners), "self_test": True}
            raise RuntimeError("Loopback socket destruction not verified")


def available_kib():
    for line in Path("/proc/meminfo").read_text().splitlines():
        if line.startswith("MemAvailable:"):
            return int(line.split()[1])
    raise RuntimeError("Available memory counter unavailable")


def main(mode, old, new, interface):
    if os.geteuid() != 0:
        raise RuntimeError("HAProxy socket check requires root")
    with socket.socket(socket.AF_NETLINK, socket.SOCK_RAW, 4) as kernel:  # NETLINK_SOCK_DIAG
        kernel.bind((0, 0))
        kernel.settimeout(2)
        diag, owned = TcpDiag(kernel), process_sockets()
        if mode == "inspect":
            return inspect(diag, owned)
        old_ip, new_ip = ipaddress.IPv4Address(old), ipaddress.IPv4Address(new)
        devices = json.loads(subprocess.check_output(
            ["ip", "-j", "-4", "addr", "show", "dev", interface], timeout=3,
        ))
        floating = {address["local"] for device in devices for address in device["addr_info"]
                    if address["prefixlen"] == 32}
        if mode != "drain" or old_ip == new_ip or not {old, new} <= floating:
            raise RuntimeError("Retired and replacement /32 addresses must both be present")
        before = available_kib()
        result = drain(diag, owned, old_ip.packed)
        result.update(mem_before_kib=before, mem_after_kib=available_kib())
        return result


if __name__ == "__main__":
    try:
        print(json.dumps(main(*sys.argv[1:])))
    except (OSError, ValueError, KeyError, RuntimeError, subprocess.SubprocessError) as error:
        print(str(error), file=sys.stderr)
        sys.exit(1)
