#!/usr/bin/python3
"""Local bridge between the authenticated dashboard and OpenSSH PTYs."""

import base64
import binascii
import errno
import fcntl
import ipaddress
import json
import os
import pty
import re
import secrets
import signal
import socket
import struct
import tempfile
import termios
import time


RUNTIME = "/run/monitor-bot-terminal"
SESSIONS = {}
MAX_SESSIONS = 4


class TerminalError(Exception):
    pass


class Terminal:
    def __init__(self, owner, host, password):
        self.owner = owner
        self.created = self.last = time.monotonic()
        self.size = None
        self.pending = bytearray()
        self.done = False
        address = ipaddress.ip_address(host["ip"])
        port = int(host["port"])
        user = host["user"]
        key = host["host_key"]
        if not 1 <= port <= 65535 or not re.fullmatch(r"[a-z_][a-zA-Z0-9_.-]{0,63}", user):
            raise TerminalError("مشخصات SSH معتبر نیست.")
        if not re.fullmatch(r"[a-z0-9-]+ [a-zA-Z0-9+/=]{40,1400}", key):
            raise TerminalError("کلید میزبان SSH معتبر نیست.")
        use_key = password is None
        if use_key:
            if not re.fullmatch(r"[0-9a-f]{24}", host["id"]):
                raise TerminalError("شناسهٔ سرور معتبر نیست.")
            identity = "/var/lib/monitor-bot/inventory-keys/" + host["id"] + ".shell"
            if not os.path.isfile(identity):
                raise TerminalError("کلید ترمینال پیدا نشد.")
        elif not isinstance(password, str) or not 1 <= len(password.encode()) <= 1024 or any(c in password for c in "\x00\r\n"):
            raise TerminalError("رمز SSH معتبر وارد کنید.")

        with tempfile.NamedTemporaryFile(mode="w", dir=RUNTIME, prefix="host-", delete=False) as known:
            self.known = known.name
            host_field = str(address) if port == 22 else f"[{address}]:{port}"
            known.write(f"{host_field} {key}\n")
        read_fd, write_fd = os.pipe()
        try:
            os.set_inheritable(read_fd, True)
            if not use_key:
                os.write(write_fd, password.encode("utf-8") + b"\n")
            child, master = pty.fork()
        except BaseException:
            os.close(read_fd)
            os.close(write_fd)
            os.unlink(self.known)
            raise
        os.close(write_fd)
        if child == 0:
            try:
                os.environ["TERM"] = "xterm-256color"
                os.environ["SSH_ASKPASS_REQUIRE"] = "never"
                args = [
                    "/usr/bin/ssh", "-F", "/dev/null", "-tt",
                    "-o", "StrictHostKeyChecking=yes", "-o", "GlobalKnownHostsFile=/dev/null",
                    "-o", f"UserKnownHostsFile={self.known}", "-o", "CheckHostIP=no",
                    "-o", "ConnectTimeout=5", "-o", "ConnectionAttempts=1",
                    "-o", "NumberOfPasswordPrompts=1", "-o", "IdentityAgent=none", "-o", "ClearAllForwardings=yes",
                    "-o", "EscapeChar=none",
                    "-o", "ServerAliveInterval=15", "-o", "ServerAliveCountMax=2",
                    "-p", str(port), f"{user}@{address}",
                ]
                if use_key:
                    os.close(read_fd)
                    args[1:1] = ["-o", "BatchMode=yes", "-o", "IdentitiesOnly=yes", "-i", identity]
                    os.execv(args[0], args)
                else:
                    args[1:1] = ["-o", "PreferredAuthentications=password,keyboard-interactive", "-o", "PubkeyAuthentication=no"]
                    os.execv("/usr/bin/sshpass", ["sshpass", "-d", str(read_fd), *args])
            except BaseException:
                os._exit(126)
        os.close(read_fd)
        self.child = child
        self.master = master
        os.set_blocking(master, False)
        self.resize(80, 24)

    def resize(self, columns, rows):
        size = (max(8, min(140, rows)), max(20, min(300, columns)))
        if size != self.size:
            fcntl.ioctl(self.master, termios.TIOCSWINSZ, struct.pack("HHHH", *size, 0, 0))
            self.size = size

    def exchange(self, request):
        self.last = time.monotonic()
        chunk = base64.b64decode(request.get("input", ""), validate=True)
        if len(self.pending) + len(chunk) > 65536:
            raise TerminalError("حجم ورودی ترمینال بیش از حد است.")
        self.pending.extend(chunk)
        try:
            self.resize(int(request["cols"]), int(request["rows"]))
            if self.pending:
                count = os.write(self.master, self.pending)
                del self.pending[:count]
        except BlockingIOError:
            pass
        except OSError as error:
            if error.errno != errno.EIO:
                raise

        output = bytearray()
        while len(output) < 65536:
            try:
                data = os.read(self.master, min(8192, 65536 - len(output)))
            except BlockingIOError:
                break
            except OSError as error:
                if error.errno != errno.EIO:
                    raise
                data = b""
            if not data:
                self.done = True
                break
            output.extend(data)
        return {"output": base64.b64encode(output).decode("ascii"), "closed": self.done}

    def close(self):
        os.close(self.master)
        if self.child is not None:
            try:
                os.kill(self.child, signal.SIGHUP)
            except ProcessLookupError:
                pass
        os.unlink(self.known)


def close(session_id):
    session = SESSIONS.pop(session_id, None)
    if session:
        session.close()


def handle(request):
    owner = request.get("owner", "")
    if not isinstance(owner, str) or not re.fullmatch(r"[a-f0-9]{64}", owner):
        raise TerminalError("نشست داشبورد معتبر نیست.")
    action = request.get("action")
    if action == "reset":
        for session_id, terminal in list(SESSIONS.items()):
            if terminal.owner == owner:
                close(session_id)
        return {"closed": True}
    if action == "open":
        if len(SESSIONS) >= MAX_SESSIONS:
            raise TerminalError("ظرفیت نشست‌های SSH پر است.")
        session_id = secrets.token_hex(16)
        SESSIONS[session_id] = Terminal(owner, request["host"], request["password"])
        return {"session": session_id}
    session_id = request.get("session", "")
    terminal = SESSIONS.get(session_id)
    if terminal is None or terminal.owner != owner:
        return {"closed": True, "output": ""}
    if action == "close":
        close(session_id)
        return {"closed": True}
    if action == "exchange":
        response = terminal.exchange(request)
        if response["closed"]:
            close(session_id)
        return response
    raise TerminalError("درخواست ترمینال معتبر نیست.")


def sweep():
    children = {terminal.child: terminal for terminal in SESSIONS.values()}
    try:
        while True:
            pid, _ = os.waitpid(-1, os.WNOHANG)
            if pid == 0:
                break
            if pid in children:
                children[pid].child = None
    except ChildProcessError:
        pass
    now = time.monotonic()
    for session_id, terminal in list(SESSIONS.items()):
        if now - terminal.last >= 45 or now - terminal.created >= 3600:
            close(session_id)


def serve():
    path = f"{RUNTIME}/bridge.sock"
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as listener:
        if os.path.exists(path):
            os.unlink(path)
        listener.bind(path)
        os.chmod(path, 0o600)
        listener.listen(8)
        listener.settimeout(1)
        while True:
            sweep()
            try:
                client, _ = listener.accept()
            except TimeoutError:
                continue
            with client:
                client.settimeout(1)
                try:
                    with client.makefile("rb") as reader:
                        data = reader.readline(65001)
                    if not data.endswith(b"\n"):
                        continue
                    result = handle(json.loads(data))
                except TerminalError as error:
                    result = {"error": str(error)}
                except (OSError, ValueError, KeyError, TypeError, binascii.Error):
                    result = {"error": "ارتباط با ترمینال SSH برقرار نشد."}
                try:
                    client.sendall(json.dumps(result, ensure_ascii=False).encode("utf-8") + b"\n")
                except OSError:
                    pass


if __name__ == "__main__":
    serve()
