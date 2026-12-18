#!/usr/bin/env python3
"""KI-2 verification over REAL unauthenticated HTTP against nginx (:8090) and Apache (:8091), both PHP-FPM.
usage: private_exposure.py <wp_dir> <plugin_dir>"""
import json, os, shutil, subprocess, sys, urllib.request, urllib.error, secrets, glob
WP, PLUG = sys.argv[1], sys.argv[2]
FIX = os.path.join(PLUG, "..", "tests", "fixtures", "pdf", "guidelines_en.pdf")
FIX = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "fixtures", "pdf", "guidelines_en.pdf"))
SERVERS = {"nginx": "http://127.0.0.1:8090", "apache": "http://127.0.0.1:8091"}
res = {"pass": 0, "fail": 0}
def t(i, name, ok, d=""):
    res["pass" if ok else "fail"] += 1; print(("PASS " if ok else "FAIL ") + i + " " + name + ("" if ok else " :: " + str(d)), flush=True)
def get(url, follow=False):
    class NoRedir(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *a, **k): return None
    op = urllib.request.build_opener(*([] if follow else [NoRedir]))
    try:
        r = op.open(urllib.request.Request(url, headers={"User-Agent": "unauth-probe"}), timeout=60); return r.status, r.read(400000)
    except urllib.error.HTTPError as e: return e.code, e.read()
    except Exception as e: return 0, str(e).encode()
def wp(*a):
    return subprocess.run(["wp", "--path=" + WP, "--allow-root", *a], capture_output=True, text=True, env={**os.environ, "WP_URL": "http://127.0.0.1:8090"}).stdout.strip()
uploads = wp("eval", "echo wp_upload_dir()['basedir'];")
tok = secrets.token_hex(16); tokfile = os.path.join(WP, ".webctx-token"); open(tokfile, "w").write(tok)
shutil.copy(os.path.join(os.path.dirname(__file__), "webctx.php"), os.path.join(WP, "webctx.php"))
try:
    for name, base in SERVERS.items():
        print("=== " + name)
        # A. RC1 layout: IR in uploads/tdpub-private protected only by .htaccess
        old = os.path.join(uploads, "tdpub-private"); os.makedirs(old + "/ir", exist_ok=True)
        marker = "RC1-IR-" + secrets.token_hex(6)
        open(old + "/ir/job-901.json", "w").write(json.dumps({"text": marker}))
        open(old + "/.htaccess", "w").write("Require all denied\nDeny from all\n")  # exactly what RC1 wrote
        c, b = get(base + "/wp-content/uploads/tdpub-private/ir/job-901.json")
        leaked = marker.encode() in b
        t(name + "-A1", "RC1 layout (.htaccess only): " + ("LEAKS on nginx - confirms KI-2" if name == "nginx" else "blocked on Apache by .htaccess"), leaked if name == "nginx" else not leaked, (c,))
        out = wp("tdpub", "migrate_private", "--user=admin")
        c, b = get(base + "/wp-content/uploads/tdpub-private/ir/job-901.json")
        t(name + "-A2", "after RC2 migration the same URL no longer serves the IR", marker.encode() not in b and c in (403, 404), (c, out[-80:]))
        # B. real web-server PHP context
        c, b = get(base + "/webctx.php?a=status&t=" + tok); j = json.loads(b) if c == 200 else {}
        t(name + "-B1", "private storage resolved inside FPM (" + j.get("sapi", "?") + "), outside web root", j.get("sapi") == "fpm-fcgi" and j["status"]["ok"] and j["status"]["mode"] == "outside_webroot", b[:200])
        c, b = get(base + "/webctx.php?a=import&t=" + tok + "&f=" + FIX); j = json.loads(b) if c == 200 else {}
        t(name + "-B2", "import through the real web server context succeeds", j.get("status") == "succeeded", b[:300])
        post, pdf = j.get("post", 0), j.get("pdf", 0)
        irs = glob.glob(os.path.join(uploads, "**", "*.json"), recursive=True)
        t(name + "-B3", "no IR/JSON file written under uploads by that import", not [f for f in irs if "job-" in os.path.basename(f)], irs[:3])
        # C. unauthenticated attempts on an unpublished document and its files
        url = wp("eval", "echo get_permalink(%d);" % post).replace("http://127.0.0.1:8090", base)
        c, b = get(url); t(name + "-C1", "draft permalink is not served to anonymous users", c in (301, 302, 404), c)
        c, b = get(base + "/?p=%d&post_type=document" % post); t(name + "-C2", "?p=ID on the draft is not served", c in (301, 302, 404), c)
        c, b = get(base + "/wp-json/wp/v2/document/%d" % post); t(name + "-C3", "REST: draft document not readable anonymously", c in (401, 403, 404), c)
        c, b = get(base + "/wp-json/wp/v2/media/%d" % pdf); t(name + "-C4", "REST: draft's source-PDF attachment not readable anonymously", c in (401, 403, 404), c)
        rel = wp("eval", "echo get_post_meta(%d,'_wp_attached_file',true);" % pdf)
        t(name + "-C5", "source PDF lives in an unguessable folder", "tdpub-media/" in rel and len(rel.split("/")[1]) == 32, rel)
        c, b = get(base + "/wp-content/uploads/web.pdf"); c2, _ = get(base + "/wp-content/uploads/%s/web.pdf" % __import__("time").strftime("%Y/%m"))
        t(name + "-C6", "guessing the conventional upload URLs for the PDF fails", c == 404 and c2 == 404, (c, c2))
        c, b = get(base + "/wp-content/uploads/tdpub-media/"); t(name + "-C7", "media root has no directory listing", b"Index of" not in b and c in (200, 403, 404) and b"tdp-" not in b, c)
        c, b = get(base + "/wp-content/uploads/" + os.path.dirname(rel) + "/"); t(name + "-C8", "token folder has no directory listing", b"Index of" not in b and c in (200, 403, 404) and b"web.pdf" not in b, c)
        c, b = get(base + "/wp-admin/admin-post.php?action=tdpub_download&post=%d" % post); t(name + "-C9", "authorised-download handler refuses anonymous requests", c != 200 or not b.startswith(b"%PDF"), c)
        c, b = get(base + "/wp-content/uploads/tdpub-private/"); t(name + "-C10", "legacy private folder URL is gone", c in (403, 404), c)
        # D. fail closed over HTTP (default location unusable => uploads fallback must be PROVEN by a probe)
        c, b = get(base + "/webctx.php?a=fallback&t=" + tok); j = json.loads(b) if c == 200 else {"status": {}}
        s = j["status"]
        if name == "nginx":
            t(name + "-D1", "uploads fallback is REFUSED on nginx (probe reads the canary: .htaccess ignored)", s.get("ok") is False, b[:300])
            c, b = get(base + "/webctx.php?a=import&fb=1&t=" + tok + "&f=" + FIX); j = json.loads(b) if c == 200 else {}
            t(name + "-D2", "import is refused with PRIVATE_STORAGE_UNSAFE (fails closed)", j.get("error") in ("tdpub_private_storage_unsafe", "tdpub_unsafe_environment"), b[:300])
        else:
            t(name + "-D1", "uploads fallback is ACCEPTED on Apache only because the probe got a refusal", s.get("ok") is True and s.get("mode") == "uploads_verified" and s["probe"]["http"] in (401, 403, 404), b[:300])
        c, b = get(base + "/webctx.php?a=health&t=" + tok); j = json.loads(b) if c == 200 else {}
        t(name + "-E1", "System Health runs in the web context (no fatal)", "summary" in j, b[:200])
        t(name + "-E2", "ordinary front page request is unaffected", get(base + "/")[0] == 200)
        for f in glob.glob(os.path.join(uploads, "tdpub-private*")): shutil.rmtree(f, ignore_errors=True)
        wp("option", "delete", "tdpub_storage_probe")
finally:
    for f in (tokfile, os.path.join(WP, "webctx.php")):
        if os.path.exists(f): os.unlink(f)
print("\nRESULT pass=%d fail=%d" % (res["pass"], res["fail"])); sys.exit(1 if res["fail"] else 0)
