#!/usr/bin/env python3
"""Signed client for the converter HTTP API (test tool). usage: sign_post.py URL SECRET PDF [out.zip] [--ts OFFSET] [--bad]"""
import hashlib, hmac, sys, time, urllib.request, urllib.error, json, secrets
url, secret, pdf = sys.argv[1:4]
out = sys.argv[4] if len(sys.argv) > 4 and not sys.argv[4].startswith("--") else None
off = int(sys.argv[sys.argv.index("--ts") + 1]) if "--ts" in sys.argv else 0
engine = sys.argv[sys.argv.index("--engine") + 1] if "--engine" in sys.argv else "auto"
body = open(pdf, "rb").read()
ts = sys.argv[sys.argv.index("--at") + 1] if "--at" in sys.argv else str(int(time.time()) + off)
legacy = "--legacy" in sys.argv   # RC1-style signature (no nonce)
nonce = None if legacy else (sys.argv[sys.argv.index("--nonce") + 1] if "--nonce" in sys.argv else secrets.token_hex(8))
base = "%s.%s" % (ts, hashlib.sha256(body).hexdigest()) if legacy else "%s.%s.%s" % (ts, nonce, hashlib.sha256(body).hexdigest())
sig = hmac.new(secret.encode(), base.encode(), hashlib.sha256).hexdigest()
if "--bad" in sys.argv: sig = "0" * 64
req = urllib.request.Request(url + "/v1/convert", data=body, method="POST", headers={
    "X-TDP-Timestamp": ts, "X-TDP-Signature": sig, **({"X-TDP-Nonce": nonce} if nonce else {}), "X-TDP-Language": "auto", "X-TDP-Engine": engine, "X-TDP-OCR": "off"})
try:
    r = urllib.request.urlopen(req, timeout=600); data = r.read()
    if out: open(out, "wb").write(data)
    print(json.dumps({"http": r.status, "type": r.headers.get("Content-Type"), "bytes": len(data)}))
except urllib.error.HTTPError as e:
    print(json.dumps({"http": e.code, "body": e.read().decode()[:300]}))
