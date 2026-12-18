"""Bounds on what an UNAUTHENTICATED caller can make the conversion service spend.

The HMAC covers the request body, so the body has to be read before it can be authenticated: an unauthenticated
caller therefore decides how much reading happens. These tests pin the three bounds that keep that affordable --
a concurrency permit taken before the first byte, a chunked read into a file rather than into memory, and a read
timeout on the socket -- plus the short-body case. Each test states what the caller must NOT be able to achieve.
"""
import hashlib
import hmac
import os
import socket
import subprocess
import sys
import time

import pytest

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
CONV = os.path.join(ROOT, "technical-document-publisher", "converter")
PORT = int(os.environ.get("TDP_TEST_PORT", "18771"))
SECRET = "s" * 32
DECLARED = 90 * 1024 * 1024          # what the attacker claims to be sending
CHUNK = 1024 * 1024


@pytest.fixture
def service():
    """A service with two permits and a short read timeout, so the bounds are observable in a few seconds.

    One process per test on purpose: a permit is released when the handler notices its client has gone, which is not
    instant, so a shared process would leak held permits from one test into the next and make the results depend on
    the order they ran in.
    """
    env = {**os.environ, "TDP_CONVERTER_SECRET": SECRET, "TDP_PORT": str(PORT), "PYTHONPATH": CONV,
           "TDP_BIND": "127.0.0.1", "TDP_CONCURRENCY": "2", "TDP_READ_TIMEOUT": "5"}
    p = subprocess.Popen([sys.executable, "-s", "-B", "-m", "tdp_convert.server"], env=env, stderr=subprocess.DEVNULL)
    for _ in range(60):
        try:
            socket.create_connection(("127.0.0.1", PORT), timeout=1).close()
            break
        except OSError:
            time.sleep(0.25)
    else:
        p.kill()
        pytest.fail("the conversion service did not start")
    yield p
    p.kill()
    p.wait()


def _rss_kb(pid):
    out = subprocess.run(["ps", "-o", "rss=", "-p", str(pid)], capture_output=True, text=True).stdout.strip()
    return int(out or 0)


def _open_stalled(declared=DECLARED, deliver=0, signature="0" * 64):
    """Announce `declared` bytes, deliver `deliver` of them, then stop. Returns the open socket."""
    s = socket.create_connection(("127.0.0.1", PORT), timeout=30)
    s.sendall(("POST /v1/convert HTTP/1.1\r\nHost: x\r\nContent-Length: %d\r\n"
               "X-TDP-Timestamp: %d\r\nX-TDP-Signature: %s\r\n\r\n"
               % (declared, int(time.time()), signature)).encode())
    sent = 0
    while sent < deliver:
        n = min(CHUNK, deliver - sent)
        s.sendall(b"A" * n)
        sent += n
    return s


def _status_line(sock, timeout=20):
    sock.settimeout(timeout)
    try:
        return sock.recv(200).split(b"\r\n")[0].decode()
    except socket.timeout:
        return "<no response>"


def test_unauthenticated_body_is_not_buffered_in_memory(service):
    """An unauthenticated caller must not be able to turn Content-Length into resident memory."""
    idle = _rss_kb(service.pid)
    held = [_open_stalled(deliver=89 * CHUNK), _open_stalled(deliver=89 * CHUNK)]
    time.sleep(1.5)
    growth_kb = _rss_kb(service.pid) - idle
    for s in held:
        s.close()
    # 2 x 89 MiB delivered unauthenticated. Buffering it would cost ~178 MB; streaming costs a chunk at a time.
    assert growth_kb < 32 * 1024, "service grew by %d KB while holding 2 x 89 MiB of unauthenticated body" % growth_kb


def test_concurrency_permit_is_taken_before_the_body_is_read(service):
    """With both permits held by stalled unauthenticated callers, the next one is refused rather than served."""
    held = [_open_stalled(deliver=CHUNK), _open_stalled(deliver=CHUNK)]
    time.sleep(0.5)
    third = _open_stalled(deliver=CHUNK)
    line = _status_line(third, timeout=10)
    for s in held + [third]:
        s.close()
    assert "503" in line, "third concurrent unauthenticated request was not refused: %r" % line


def test_a_stalled_sender_cannot_hold_a_permit_open(service):
    """A caller that announces a body and then goes quiet is dropped, so the permit returns to the pool."""
    s = _open_stalled(deliver=CHUNK)
    started = time.monotonic()
    line = _status_line(s, timeout=25)
    elapsed = time.monotonic() - started
    s.close()
    assert "408" in line or "<no response>" == line, "stalled sender was not timed out: %r" % line
    assert elapsed < 20, "the read timeout did not fire promptly (%.1fs)" % elapsed


def test_a_body_shorter_than_content_length_is_rejected_not_authenticated(service):
    """A truncated body must be refused on its own terms; it must never be hashed as if it were complete."""
    s = _open_stalled(declared=4096, deliver=16)
    s.sendall(b"")
    s.shutdown(socket.SHUT_WR)
    line = _status_line(s, timeout=20)
    s.close()
    assert "400" in line or "408" in line, "a short body was not rejected: %r" % line


def test_a_correctly_signed_request_still_authenticates_after_the_streamed_read(service):
    """The hardening must not change the contract: the signature is still over the bytes of the whole body."""
    body = b"TDP-AUTH-PROBE-not-a-pdf"
    ts = str(int(time.time()))
    sha = hashlib.sha256(body).hexdigest()
    sig = hmac.new(SECRET.encode(), ("%s.%s" % (ts, sha)).encode(), hashlib.sha256).hexdigest()
    s = socket.create_connection(("127.0.0.1", PORT), timeout=30)
    s.sendall(("POST /v1/convert HTTP/1.1\r\nHost: x\r\nContent-Length: %d\r\n"
               "X-TDP-Timestamp: %s\r\nX-TDP-Signature: %s\r\nX-TDP-Engine: native\r\n\r\n"
               % (len(body), ts, sig)).encode() + body)
    line = _status_line(s, timeout=60)
    s.close()
    # 401 would mean the streamed read broke signing. The file is not a PDF, so the worker rejects it (4xx/5xx).
    assert "401" not in line, "a correctly signed request was rejected after the streaming change: %r" % line
    assert any(code in line for code in (" 400", " 422", " 500")), line
