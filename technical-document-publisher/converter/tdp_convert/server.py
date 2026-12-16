"""Minimal authenticated HTTP wrapper around the converter (stdlib only).

POST /v1/convert   body = raw PDF bytes; headers: X-TDP-Timestamp, X-TDP-Signature (HMAC-SHA256 hex of
                   "<timestamp>.<sha256(body)>" with the shared secret), X-TDP-Language, X-TDP-Engine, X-TDP-OCR
                   -> 200 application/zip (ir.json + images/*) | 4xx/5xx application/json {code,message,retryable}
GET  /v1/health    -> engine status (no secret material)
Each conversion runs in a fresh worker *process* (rlimits + wall-clock timeout); the server never parses PDFs itself.
"""
import hashlib
import hmac
import io
import json
import os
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


def verify_sig(ts, sig, body_sha):
    if not SECRET or not ts or not sig:
        return False
    try:
        if abs(time.time() - int(ts)) > SKEW:
            return False
    except ValueError:
        return False
    want = hmac.new(SECRET.encode(), ("%s.%s" % (ts, body_sha)).encode(), hashlib.sha256).hexdigest()
    return hmac.compare_digest(want, sig)


class H(BaseHTTPRequestHandler):
    server_version = "tdp-convert"
    sys_version = ""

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
        body = self.rfile.read(n)
        sha = hashlib.sha256(body).hexdigest()
        if not verify_sig(self.headers.get("X-TDP-Timestamp"), self.headers.get("X-TDP-Signature"), sha):
            return self._json(401, {"code": "UNAUTHORIZED", "message": "Bad signature", "retryable": False})
        lang = self.headers.get("X-TDP-Language", "auto")
        eng = self.headers.get("X-TDP-Engine", "auto")
        ocr = self.headers.get("X-TDP-OCR", "off")
        if lang not in ("auto", "en", "el") or eng not in ("auto", "docling", "native") or ocr not in ("auto", "off"):
            return self._json(400, {"code": "BAD_OPTIONS", "message": "Invalid options", "retryable": False})
        if not CONCURRENCY.acquire(blocking=False):
            return self._json(503, {"code": "BUSY", "message": "Converter is busy", "retryable": True})
        try:
            with tempfile.TemporaryDirectory(prefix="tdp-") as td:
                src = os.path.join(td, "in.pdf")
                with open(src, "wb") as f:
                    f.write(body)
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
    ThreadingHTTPServer((host, port), H).serve_forever()


if __name__ == "__main__":
    main()
