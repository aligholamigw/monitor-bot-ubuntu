import errno
import importlib.util
from pathlib import Path
import socket
import struct


script = Path(__file__).resolve().parents[1] / "deploy" / "haproxy-retired-sockets.py"
spec = importlib.util.spec_from_file_location("retired_sockets", script)
guard = importlib.util.module_from_spec(spec)
spec.loader.exec_module(guard)

old = socket.inet_aton("192.0.2.1")
new = socket.inet_aton("192.0.2.2")


def row(inode, address=old, port=443, sent=10_000, received=10_000, cookie=None, state=guard.ESTABLISHED):
    identity = struct.pack("!HH", port, inode + 1000) + address + bytes(32)
    identity += struct.pack("=Q", inode if cookie is None else cookie)
    body = bytes([socket.AF_INET, state, 0, 0]) + identity + bytes(16) + struct.pack("=I", inode)
    info = bytearray(56)
    struct.pack_into("=I", info, 44, sent)
    struct.pack_into("=I", info, 52, received)
    return guard.socket_row(body + struct.pack("=HH", 60, 2) + info)


class MockDiag:
    def __init__(self):
        self.rows = [
            row(1), row(2, new), row(3, port=22), row(4, sent=9_999), row(5, received=9_999),
            row(6), row(7, cookie=2**64 - 1), row(8, state=guard.CLOSE_WAIT), row(9), row(10),
        ]
        self.live = {item[1]: item for item in self.rows}
        self.live[self.rows[5][1]] = row(6, cookie=123)  # tuple was reused
        self.live[self.rows[8][1]] = row(9, received=10)  # data arrived after sampling
        self.closed = []

    def dump(self, *states):
        if states == (guard.LISTEN,):
            return [row(99, bytes(4), state=guard.LISTEN), row(98, port=22, state=guard.LISTEN)]
        return self.rows

    def current(self, identity):
        return self.live[identity]

    def destroy(self, identity):
        if identity == self.rows[9][1]:
            raise OSError(errno.ENOENT, "already closed")
        self.closed.append(identity)


diag = MockDiag()
owned = {1, 2, 3, 4, 5, 6, 7, 9, 10, 99}
results = guard.drain(diag, owned, old)
assert diag.closed == [diag.rows[0][1]]
assert results == {"matched": 7, "eligible": 4, "closed": 1, "skipped": 3, "listeners": 1}
diag = MockDiag()
guard.MAX_CLOSE = 1
assert guard.drain(diag, owned | {8}, old)["closed"] == 1
assert guard.eligible(row(8, state=guard.CLOSE_WAIT))
assert not guard.eligible(row(11, state=3))
print("PASS socket age, listener, IP, inode, exact cookie, races and bounded closure")
