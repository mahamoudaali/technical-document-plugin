#!/usr/bin/env python3
"""Fault injector for the HTTP transport (NOT a stand-in for the converter: in mode 'ok' it forwards to the real one).
Mode is read from a file on every request so the harness can switch faults live.
usage: faulty_converter.py PORT MODEFILE UPSTREAM_URL"""
import http.server, io, json, os, socketserver, sys, time, urllib.request, urllib.error, zipfile
PORT, MODEF, UP = int(sys.argv[1]), sys.argv[2], sys.argv[3]
def mode(): return open(MODEF).read().strip() or "ok"
class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_GET(self):
        m = mode()
        if m == "health_down" and self.path == "/v1/health": return self.send_error(503)
        try:
            r = urllib.request.urlopen(UP + self.path, timeout=20); b = r.read(); self.send_response(r.status); self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)
        except Exception: self.send_error(502)
    def do_POST(self):
        n = int(self.headers.get("Content-Length", 0)); body = self.rfile.read(n); m = mode()
        if m == "hangup": return self.connection.close()
        if m == "http500": return self._j(500, {"code": "INTERNAL_ERROR", "message": "boom", "retryable": True})
        if m == "http503": return self._j(503, {"code": "BUSY", "message": "Converter is busy", "retryable": True})
        if m == "auth401": return self._j(401, {"code": "UNAUTHORIZED", "message": "Bad, expired or replayed signature", "retryable": False})
        if m == "slow": time.sleep(float(os.environ.get("FAULT_SLOW", "40"))); return self._j(504, {"code": "TIMEOUT", "message": "late", "retryable": True})
        if m == "garbage": return self._raw(200, "application/zip", b"this is not a zip file at all")
        if m == "html": return self._raw(200, "text/html", b"<html>login required</html>")
        if m == "truncated":
            self.send_response(200); self.send_header("Content-Type", "application/zip"); self.send_header("Content-Length", "50000"); self.end_headers(); self.wfile.write(b"PK\x03\x04" + b"x" * 96); self.wfile.flush(); return self.connection.close()
        if m in ("badir", "badir_hash", "ir_missing"):
            buf = io.BytesIO()
            with zipfile.ZipFile(buf, "w") as z:
                if m == "badir": z.writestr("ir.json", json.dumps({"schema_version": "1.0", "blocks": "not-a-list"}))
                elif m == "badir_hash": z.writestr("ir.json", json.dumps({"schema_version": "1.0", "source": {"sha256": "0" * 64}, "metadata": {}, "blocks": [], "flags": [], "removed": [], "verification": {"coverage": 1.0}}))
                else: z.writestr("readme.txt", "no ir")
            return self._raw(200, "application/zip", buf.getvalue())
        req = urllib.request.Request(UP + self.path, data=body, method="POST", headers={k: v for k, v in self.headers.items() if k.lower() not in ("host", "content-length")})
        try:
            r = urllib.request.urlopen(req, timeout=900); b = r.read(); self._raw(r.status, r.headers.get("Content-Type", "application/zip"), b)
        except urllib.error.HTTPError as e: self._raw(e.code, "application/json", e.read())
        except Exception: self.send_error(502)
    def _j(self, c, o): self._raw(c, "application/json", json.dumps(o).encode())
    def _raw(self, c, t, b):
        self.send_response(c); self.send_header("Content-Type", t); self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)
class S(socketserver.ThreadingMixIn, http.server.HTTPServer): daemon_threads = True; allow_reuse_address = True
S(("127.0.0.1", PORT), H).serve_forever()
