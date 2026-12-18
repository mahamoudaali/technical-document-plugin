"""Minimal authenticated HTTP wrapper around the converter (stdlib only).

POST /v1/convert   body = raw PDF bytes; headers: X-TDP-Timestamp, X-TDP-Signature (HMAC-SHA256 hex of
                   "<timestamp>.<sha256(body)>" with the shared secret), X-TDP-Language, X-TDP-Engine, X-TDP-OCR
                   -> 200 application/zip (ir.json + images/*) | 4xx/5xx application/json {code,message,retryable}
GET  /v1/health    -> engine status (no secret material)
Each conversion runs in a fresh worker *process* (rlimits + wall-clock timeout); the server never parses PDFs itself.

The signature covers the body, so the body must be read before it can be authenticated. An UNAUTHENTICATED caller
therefore decides how much work the read costs, which is why the read is bounded on three axes: the concurrency
permit is taken BEFORE the first byte is read (so at most TDP_CONCURRENCY requests are ever in flight), the body is
streamed to a temporary file in fixed-size chunks (so memory use is constant, not proportional to Content-Length),
and the socket carries a read timeout (so a sender that stalls cannot hold a permit open).
"""
import hashlib
import hmac
import io
import json
import os
import signal
import socket
import subprocess
import sys
import tempfile
import threading
import time
import zipfile
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from .convert import engine_status

SECRET = os.environ.get("TDP_CONVERTER_SECRET", "")
MAX_BYTES = int(os.environ.get("TDP_MAX_BYTES", str(100 * 1024 * 1024)))
TIMEOUT = int(os.environ.get("TDP_TIMEOUT", "900"))
CONCURRENCY = threading.BoundedSemaphore(int(os.environ.get("TDP_CONCURRENCY", "2")))
SKEW = 300
GRACE = int(os.environ.get("TDP_SHUTDOWN_GRACE", "120"))  # seconds in-flight conversions may finish after SIGTERM
READ_TIMEOUT = int(os.environ.get("TDP_READ_TIMEOUT", "60"))  # seconds a client may stall while sending the body
READ_CHUNK = 1 << 20
_SEEN = {}  # signature -> expiry. Replay protection: a valid signed request is accepted ONCE inside the skew window.
_SEEN_LOCK = threading.Lock()
_SEEN_MAX = 20000


def _remember(sig):
    """True if the signature is new (and records it); False if it was already used (replay)."""
    now = time.time()
    with _SEEN_LOCK:
        if len(_SEEN) > _SEEN_MAX // 2:
            for k in [k for k, v in _SEEN.items() if v < now]:
                del _SEEN[k]
        if sig in _SEEN or len(_SEEN) >= _SEEN_MAX:  # full table fails closed rather than disabling the check
            return False
        _SEEN[sig] = now + 2 * SKEW
        return True


def verify_sig(ts, sig, body_sha, nonce=None):
    """HMAC over "<ts>.<sha256(body)>" (RC1 clients) or "<ts>.<nonce>.<sha256(body)>" when a nonce is sent (RC2 clients).
    The nonce is part of the signed string, so it cannot be swapped to dodge the replay cache."""
    if not SECRET or not ts or not sig:
        return False
    try:
        if abs(time.time() - int(ts)) > SKEW:
            return False
    except ValueError:
        return False
    if nonce is not None and not (8 <= len(nonce) <= 64 and nonce.isalnum()):
        return False
    base = "%s.%s.%s" % (ts, nonce, body_sha) if nonce else "%s.%s" % (ts, body_sha)
    want = hmac.new(SECRET.encode(), base.encode(), hashlib.sha256).hexdigest()
    if not hmac.compare_digest(want, sig):
        return False
    return _remember(want)  # only AFTER the MAC verified, so unauthenticated traffic cannot fill the table


class H(BaseHTTPRequestHandler):
    server_version = "tdp-convert"
    sys_version = ""
    timeout = READ_TIMEOUT

    def log_message(self, fmt, *a):
        sys.stderr.write("%s - %s\n" % (self.address_string(), fmt % a))

    def _json(self, code, obj, extra=None):
        b = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(b)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(b)

    def do_GET(self):
        if self.path == "/v1/health":
            return self._json(200, {"ok": True, "status": engine_status()})
        self._json(404, {"code": "NOT_FOUND", "message": "Not found"})

    def do_POST(self):
        if self.path != "/v1/convert":
            return self._json(404, {"code": "NOT_FOUND", "message": "Not found"})
        try:
            n = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            n = -1
        if n <= 0 or n > MAX_BYTES:
            return self._json(413 if n > MAX_BYTES else 400, {"code": "BAD_SIZE", "message": "Missing or oversized body", "retryable": False})
        lang = self.headers.get("X-TDP-Language", "auto")
        eng = self.headers.get("X-TDP-Engine", "auto")
        ocr = self.headers.get("X-TDP-OCR", "off")
        if lang not in ("auto", "en", "el") or eng not in ("auto", "docling", "native") or ocr not in ("auto", "off"):
            return self._json(400, {"code": "BAD_OPTIONS", "message": "Invalid options", "retryable": False})
        # The permit is taken before the body is read: reading is the first point at which an unauthenticated
        # caller can make this process spend memory, file handles and time.
        if not CONCURRENCY.acquire(blocking=False):
            return self._json(503, {"code": "BUSY", "message": "Converter is busy", "retryable": True})
        try:
            with tempfile.TemporaryDirectory(prefix="tdp-") as td:
                src = os.path.join(td, "in.pdf")
                h = hashlib.sha256()
                left = n
                try:
                    with open(src, "wb") as f:
                        while left > 0:
                            chunk = self.rfile.read(min(READ_CHUNK, left))
                            if not chunk:
                                break
                            left -= len(chunk)
                            h.update(chunk)
                            f.write(chunk)
                except (socket.timeout, TimeoutError, OSError):
                    return self._json(408, {"code": "BODY_TIMEOUT", "message": "The request body was not delivered in time", "retryable": False})
                if left > 0:
                    return self._json(400, {"code": "BAD_SIZE", "message": "The request body was shorter than Content-Length", "retryable": False})
                sha = h.hexdigest()
                if not verify_sig(self.headers.get("X-TDP-Timestamp"), self.headers.get("X-TDP-Signature"), sha, self.headers.get("X-TDP-Nonce")):
                    return self._json(401, {"code": "UNAUTHORIZED", "message": "Bad, expired or replayed signature", "retryable": False})
                out = os.path.join(td, "out")
                cmd = [sys.executable, "-s", "-B", "-m", "tdp_convert.cli", "convert", "--input", src, "--output-dir", out,
                       "--language", lang, "--engine", eng, "--ocr", ocr, "--max-bytes", str(MAX_BYTES)]
                env = {"PATH": os.environ.get("PATH", ""), "PYTHONPATH": os.path.dirname(os.path.dirname(os.path.abspath(__file__))),
                       "HOME": td, "TMPDIR": td, "OMP_NUM_THREADS": "2", "HF_HOME": os.environ.get("HF_HOME", ""),
                       "DOCLING_ARTIFACTS_PATH": os.environ.get("DOCLING_ARTIFACTS_PATH", ""), "HF_HUB_OFFLINE": os.environ.get("HF_HUB_OFFLINE", "")}
                try:
                    p = subprocess.run(cmd, capture_output=True, text=True, timeout=TIMEOUT, env=env)
                except subprocess.TimeoutExpired:
                    return self._json(504, {"code": "TIMEOUT", "message": "Conversion timed out", "retryable": True})
                try:
                    status = json.loads(p.stdout.strip().splitlines()[-1])
                except Exception:
                    return self._json(500, {"code": "INTERNAL_ERROR", "message": "Worker produced no result (exit %s)" % p.returncode, "retryable": True})
                if not status.get("ok"):
                    return self._json(422 if p.returncode == 2 else 500, status)
                buf = io.BytesIO()
                with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
                    z.write(os.path.join(out, "ir.json"), "ir.json")
                    imgs = os.path.join(out, "images")
                    for fn in sorted(os.listdir(imgs)) if os.path.isdir(imgs) else []:
                        z.write(os.path.join(imgs, fn), "images/" + fn)
                data = buf.getvalue()
                self.send_response(200)
                self.send_header("Content-Type", "application/zip")
                self.send_header("Content-Length", str(len(data)))
                self.send_header("Cache-Control", "no-store")
                self.end_headers()
                self.wfile.write(data)
        finally:
            CONCURRENCY.release()


def main():
    if not SECRET or len(SECRET) < 24:
        sys.exit("TDP_CONVERTER_SECRET must be set (>= 24 characters)")
    host = os.environ.get("TDP_BIND", "127.0.0.1")
    port = int(os.environ.get("TDP_PORT", "8765"))
    srv = ThreadingHTTPServer((host, port), H)
    srv.daemon_threads = False  # server_close() joins in-flight handlers

    def _term(signum, _frame):
        # Stop accepting, let in-flight conversions finish (bounded by GRACE), then exit 0. shutdown() must not run
        # on the serving thread, so hand it to a helper thread.
        sys.stderr.write("signal %s: draining\n" % signum)

        def _stop():
            srv.shutdown()
        threading.Thread(target=_stop, daemon=True).start()

    signal.signal(signal.SIGTERM, _term)
    signal.signal(signal.SIGINT, _term)
    srv.serve_forever()
    closer = threading.Thread(target=srv.server_close)
    closer.start()
    closer.join(GRACE)
    if closer.is_alive():
        sys.stderr.write("grace period %ss exceeded; abandoning in-flight work\n" % GRACE)
        os._exit(1)
    sys.stderr.write("clean shutdown\n")


if __name__ == "__main__":
    main()
