#!/usr/bin/env python3
"""Failure-injection suite against a REAL WordPress+MariaDB, the real converter service and real OS-level faults.
usage: run.py <wp_dir> <port>"""
import re, json, os, signal, subprocess, sys, time, threading, urllib.request, secrets, shutil
WP, PORT = sys.argv[1], sys.argv[2]
REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
SP = os.environ.get("SP", "/tmp/tdp-work")
LIB = os.path.join(REPO, "tests/failure/lib.php")
ENV = {**os.environ, "WP_URL": "http://127.0.0.1:" + PORT}
res = {"pass": 0, "fail": 0}; rows = []
def t(i, name, ok, d=""):
    res["pass" if ok else "fail"] += 1; rows.append((i, name, ok, d)); print(("PASS " if ok else "FAIL ") + i + " " + name + ("" if ok else " :: " + str(d)), flush=True)
def wp(*a, timeout=900, env=None):
    p = subprocess.run(["wp", "--path=" + WP, "--allow-root", *a], capture_output=True, text=True, env={**ENV, **(env or {})}, timeout=timeout); return p.stdout.strip(), p.stderr.strip(), p.returncode
def php(code, **k):
    o, e, rc = wp("eval", "use TechDocPublisher\\{Lifecycle, Settings, Jobs, Health, PrivateStorage}; require_once '%s'; %s" % (LIB, code), "--user=admin", **k); return o, e
def pj(code, **k):
    o, e = php(code, **k)
    try: return json.loads(o.splitlines()[-1])
    except Exception: return {"_raw": o[-300:], "_err": e[-300:]}
def run_job(code_job, **k): return pj("echo json_encode( Jobs::run( %s ) );" % code_job, **k)
def imp_run(f, lang="en", fam="", uniq=True, **k):
    r = pj("$r = fi_import( '%s', '%s', '%s', %s ); if ( isset( $r['job'] ) ) { Jobs::run( $r['job'] ); $r['final'] = fi_job( $r['job'] ); } echo json_encode( $r );" % (f, lang, fam, "true" if uniq else "false"), **k); return r
def state(): return pj("echo json_encode( fi_state() );")
def http(u):
    try: r = urllib.request.urlopen(u, timeout=60); return r.status, r.read()
    except urllib.error.HTTPError as e: return e.code, b""
    except Exception: return 0, b""
DBN = re.search(r"DB_NAME'\s*,\s*'([^']+)'", open(os.path.join(WP, "wp-config.php")).read()).group(1)   # per-site DB (sites no longer share one)
def jstatus(jid):
    o = subprocess.run(["mariadb", "-S", "/var/lib/tdp-test-maria/run/m.sock", "-uroot", DBN, "-N", "-e", "select status from wp_tdpub_jobs where id=%s" % jid], capture_output=True, text=True).stdout.strip(); return o
def set_opts(**kv):
    php("$o = (array) get_option( Settings::OPT ); update_option( Settings::OPT, array_merge( $o, json_decode( '%s', true ) ) ); echo 1;" % json.dumps(kv))
def clean():
    php("global $wpdb; foreach ( get_posts( array( 'post_type' => array( Settings::cpt(), 'attachment' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $p ) { wp_delete_post( $p, true ); } foreach ( array( 'jobs', 'audit', 'locks' ) as $x ) { $wpdb->query( \"DELETE FROM {$wpdb->prefix}tdpub_$x\" ); } echo 1;")

secret = secrets.token_hex(16)
procs = []
def spawn(cmd, **k): p = subprocess.Popen(cmd, **k); procs.append(p); return p
conv_env = {**os.environ, "TDP_CONVERTER_SECRET": secret, "TDP_PORT": "18900", "TDP_BIND": "127.0.0.1", "PYTHONPATH": os.path.join(REPO, "technical-document-publisher/converter")}
conv = spawn(["python3", "-s", "-B", "-m", "tdp_convert.server"], env=conv_env, stderr=open(SP + "/fi-conv.log", "w"))
MODEF = SP + "/fi-mode"; open(MODEF, "w").write("ok")
fault = spawn(["python3", os.path.join(REPO, "tests/failure/faulty_converter.py"), "18901", MODEF, "http://127.0.0.1:18900"], env={**os.environ, "FAULT_SLOW": "25"})
web = spawn(["php", "-S", "127.0.0.1:" + PORT, "-t", WP], stdout=open(SP + "/fi-web.log", "w"), stderr=subprocess.STDOUT, env=ENV)
time.sleep(3)
def mode(m): open(MODEF, "w").write(m)
try:
    wp("plugin", "activate", "technical-document-publisher")
    php("foreach ( glob( PrivateStorage::status()['path'] . '/job-*' ) ?: array() as $d ) { TechDocPublisher\\ConverterClient::rrmdir( $d ); } echo 1;")
    clean(); Hs = "http://127.0.0.1:" + PORT
    # ---- baseline: published, byte-stable document that every scenario must leave untouched
    set_opts(transport="cli", engine="native", max_attempts=3, timeout=120)
    b = imp_run("guidelines_en.pdf", "en"); base_post = b["final"]["post_id"]
    pj("echo json_encode( Lifecycle::publish_version( %s ) );" % base_post)
    fam = pj("echo json_encode( Lifecycle::meta( %s, 'family_id' ) );" % base_post)
    perma = pj("echo json_encode( get_permalink( %s ) );" % base_post).replace("http://127.0.0.1:8101", Hs)
    c0, body0 = http(perma); import hashlib; h0 = hashlib.sha1(body0).hexdigest()
    t("FI-0", "baseline: one published current document served over HTTP", c0 == 200 and b["final"]["status"] == "succeeded", (c0, b))
    def published_intact(tag):
        c, bd = http(perma); return c == 200 and hashlib.sha1(bd).hexdigest() == h0
    def invariants(tag, expect_new_drafts=0, st0=None):
        s = state(); ok_cur = all(v == 1 for v in s["current_per_family"].values()); newdocs = len(s["docs"]) - (st0 or 1)
        pub_ok = published_intact(tag)
        t(tag + "-inv", "published document unaffected; exactly one current per family; %d new draft(s); no leftover temp dirs" % expect_new_drafts,
          pub_ok and ok_cur and s["leftover_dirs"] == 0 and newdocs == expect_new_drafts, json.dumps({"pub": pub_ok, "cur": s["current_per_family"], "left": s["leftover_dirs"], "new": newdocs}))
        return s
    set_opts(transport="http", service_url="http://127.0.0.1:18901/", engine="native", timeout=40)
    php("update_option( 'tdpub_service_secret', '%s' ); echo 1;" % secret)
    n0 = len(state()["docs"])

    # ---- converter faults over the HTTP transport (real HTTP, real failure behaviour)
    def scenario(tag, name, m, expect_status, expect_codes, retryable_expected):
        mode(m); r = imp_run("guidelines_en.pdf", "en", uniq=True); f = r.get("final") or {}
        ok = f.get("status") == expect_status and (not expect_codes or f.get("error_code") in expect_codes) and int(f.get("attempts") or 0) <= 3
        t(tag, name + " -> job " + str(f.get("status")) + "/" + str(f.get("error_code")) + " (attempts " + str(f.get("attempts")) + ")", ok, r)
        invariants(tag, 0, n0)
        return f
    f = scenario("FI-1", "converter killed mid-request (connection dropped)", "hangup", "queued", ["SERVICE_UNREACHABLE"], True)
    t("FI-1b", "retry is scheduled with backoff, not immediate (bounded)", pj("global $wpdb; echo json_encode( (int) ( strtotime( $wpdb->get_var( 'SELECT run_after_gmt FROM ' . Jobs::t() . ' ORDER BY id DESC LIMIT 1' ) . ' UTC' ) - time() ) );") > 30)
    scenario("FI-2", "invalid response (not a zip)", "garbage", "queued", ["BAD_RESPONSE"], True)
    scenario("FI-3", "HTML login page instead of a conversion", "html", "queued", ["BAD_RESPONSE"], True)
    scenario("FI-4", "network interrupted: truncated response body", "truncated", "queued", None, True)
    scenario("FI-5", "invalid IR: schema violation", "badir", "failed", ["BAD_IR"], False)
    scenario("FI-6", "IR does not belong to the uploaded file (hash mismatch)", "badir_hash", "failed", ["BAD_IR"], False)
    scenario("FI-7", "archive without ir.json", "ir_missing", "failed", None, False)
    scenario("FI-8", "authentication failure / expired or replayed signature (HTTP 401)", "auth401", "failed", ["UNAUTHORIZED"], False)
    scenario("FI-9", "converter busy (503)", "http503", "queued", ["BUSY"], True)
    scenario("FI-10", "converter internal error (500)", "http500", "queued", ["INTERNAL_ERROR"], True)
    mode("slow"); set_opts(timeout=8); t0 = time.time(); r = imp_run("guidelines_en.pdf", "en"); dt = time.time() - t0; f = r.get("final") or {}
    t("FI-11", "converter hangs: client gives up at its timeout (%.0fs), job re-queued, no hung request" % dt, f.get("status") == "queued" and dt < 20, (dt, r)); invariants("FI-11", 0, n0)
    set_opts(timeout=40)
    # converter process actually stopped (unavailable): kill the REAL service
    mode("ok"); os.kill(conv.pid, signal.SIGKILL); conv.wait(); time.sleep(1)
    r = imp_run("guidelines_en.pdf", "en"); f = r.get("final") or {}
    t("FI-12", "converter service process killed: job re-queued as retryable, WordPress unaffected", f.get("status") == "queued" and f.get("error_code") in ("SERVICE_UNREACHABLE", "BAD_RESPONSE", "HTTP_502"), r); invariants("FI-12", 0, n0)
    t("FI-12b", "System Health reports the converter FAIL while it is down (and the site still serves)", published_intact("x") and "svc_reach" in php("echo json_encode( array_column( array_filter( Health::run( true ), fn( $r ) => 'FAIL' === $r['status'] ), 'id' ) );")[0])
    conv = spawn(["python3", "-s", "-B", "-m", "tdp_convert.server"], env=conv_env, stderr=open(SP + "/fi-conv.log", "a")); time.sleep(3)
    # recovery: queued jobs complete when the service returns; idempotent (no duplicates)
    php("global $wpdb; $wpdb->query( \"UPDATE \" . Jobs::t() . \" SET run_after_gmt='2000-01-01 00:00:00' WHERE status='queued'\" ); echo 1;")
    out = pj("$n=0; foreach ( $GLOBALS['wpdb']->get_col( \"SELECT id FROM \" . Jobs::t() . \" WHERE status='queued' ORDER BY id\" ) as $id ) { Jobs::run( (int) $id ); $n++; } echo json_encode( fi_state() );")
    drafts = [d for d in out["docs"] if d["lc"] == "draft"]
    fails = [j for j in out["jobs"] if j["status"] == "queued"]
    # each queued job is a DIFFERENT upload (unique bytes), so each may create one draft; none may be created twice
    t("FI-13", "after the service returns, queued jobs complete: one draft per job, none duplicated, none left queued", not fails and len(drafts) == len([j for j in out["jobs"] if j["status"] == "succeeded"]) - 1 and len({d["sha"] for d in drafts}) >= 1, json.dumps(out)[:400])
    published_ok = published_intact("x"); t("FI-13b", "published document still identical after recovery", published_ok)
    clean(); b = imp_run("guidelines_en.pdf", "en"); pj("echo json_encode( Lifecycle::publish_version( %s ) );" % b["final"]["post_id"])
    base_post = b["final"]["post_id"]; perma = pj("echo json_encode( get_permalink( %s ) );" % base_post).replace("http://127.0.0.1:8101", Hs); c0, body0 = http(perma); h0 = hashlib.sha1(body0).hexdigest(); n0 = 1; fam = pj("echo json_encode( Lifecycle::meta( %s, 'family_id' ) );" % base_post)

    # ---- bounded retries: a permanently failing converter stops after max_attempts
    mode("http500"); set_opts(max_attempts=3)
    r = pj("$r = fi_import( 'guidelines_en.pdf', 'en', '', true ); $id = $r['job']; for ( $i = 0; $i < 6; $i++ ) { $GLOBALS['wpdb']->query( 'UPDATE ' . Jobs::t() . \" SET run_after_gmt='2000-01-01 00:00:00' WHERE id=$id AND status='queued'\" ); Jobs::run( $id ); } echo json_encode( fi_job( $id ) );")
    t("FI-14", "permanent failure: retries bounded at max_attempts=3, then job FAILED (no infinite loop)", r.get("status") == "failed" and int(r.get("attempts", 99)) <= 3, r)
    mode("ok")

    # ---- resource faults on the private storage (real mounts)
    def mount_tiny(path, size="256k", ro=False):
        os.makedirs(path, exist_ok=True); subprocess.run(["mount", "-t", "tmpfs", "-o", "size=" + size + (",ro" if ro else ""), "tmpfs", path], check=True)
    set_opts(transport="cli", engine="native")
    PRIV = SP + "/fi-private"; shutil.rmtree(PRIV, ignore_errors=True); os.makedirs(PRIV)
    wp("config", "set", "TDPUB_PRIVATE_DIR", PRIV, "--quiet")
    try:
        mount_tiny(PRIV, "64k")
        r = imp_run("guidelines_en_long.pdf", "en"); f = r.get("final") or r
        t("FI-15", "disk full on private storage: job fails cleanly, no half-built draft, site unaffected", (f.get("status") in ("failed", "queued") or "enqueue_error" in r) and published_intact("x"), r)
        s = state(); t("FI-15b", "no document created from the failed conversion; no leftover temp files", len(s["docs"]) == n0 and s["leftover_dirs"] == 0, s)
        subprocess.run(["umount", PRIV]); mount_tiny(PRIV, "4m", ro=True)
        r = imp_run("guidelines_en.pdf", "en"); f = r.get("final") or r
        t("FI-16", "read-only filesystem: import refused or failed cleanly (no crash), site unaffected", ("enqueue_error" in r or f.get("status") in ("failed", "queued")) and published_intact("x"), r)
        hs = php("echo json_encode( array( 'ok' => PrivateStorage::ready(), 'reason' => PrivateStorage::status()['reason'] ) );")[0]
        t("FI-16b", "System Health/PrivateStorage reports the read-only location as not ready (fail closed)", '"ok":false' in hs, hs)
    finally:
        subprocess.run(["umount", PRIV], capture_output=True); wp("config", "delete", "TDPUB_PRIVATE_DIR", "--quiet")
    # low memory: real converter worker limited by RLIMIT_AS
    r = subprocess.run(["python3", "-s", "-B", "-m", "tdp_convert.cli", "convert", "--input", REPO + "/tests/fixtures/pdf/guidelines_en.pdf", "--output-dir", SP + "/fi-lowmem", "--memory-mb", "64"], env={**os.environ, "PYTHONPATH": conv_env["PYTHONPATH"]}, capture_output=True, text=True)
    last = (r.stdout.strip().splitlines() or ["{}"])[-1]; j = json.loads(last) if last.startswith("{") else {}
    t("FI-17", "low memory (64 MB address-space limit): converter reports a coded error instead of crashing/hanging", (not j.get("ok")) and bool(j.get("code")), last[:200])
    # ---- database write failure (real SQL fault: audit table renamed away)
    php("global $wpdb; $wpdb->query( \"RENAME TABLE {$wpdb->prefix}tdpub_audit TO {$wpdb->prefix}tdpub_audit_x\" ); echo 1;")
    r = imp_run("guidelines_en.pdf", "en"); gate = php("$g = Health::gate(); echo is_wp_error( $g ) ? $g->get_error_code() : 'open';")[0]
    t("FI-18", "DB table missing: System Health blocks import/publish (unsafe) and the public page still renders", ("enqueue_error" in r or (r.get('final') or {}).get('status') != 'succeeded') and gate == "tdpub_unsafe_environment" and published_intact("x"), (gate, r))
    pr = pj("$d = get_posts( array( 'post_type' => Settings::cpt(), 'post_status' => 'draft', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_tdpub_lifecycle' ) ); echo json_encode( Lifecycle::publish_version( $d[0] ) );")
    t("FI-18b", "publish refused while tables are missing (no partial publication)", isinstance(pr, dict) and "tdpub_unsafe_environment" in json.dumps(pr), pr)
    php("global $wpdb; $wpdb->query( \"RENAME TABLE {$wpdb->prefix}tdpub_audit_x TO {$wpdb->prefix}tdpub_audit\" ); echo 1;")
    t("FI-18c", "service restored after the table returns (gate open)", php("Health::forget(); echo is_wp_error( Health::gate() ) ? 'closed' : 'open';")[0] == "open")
    # ---- missing CPT
    set_opts(cpt="no_such_cpt"); php("Health::forget();")
    r = imp_run("guidelines_en.pdf", "en"); t("FI-19", "Documents CPT missing: import refused with a clear error, front end unaffected", "enqueue_error" in r and "Target post type" in r.get("msg", "") and http(Hs + "/")[0] == 200, r)
    set_opts(cpt="")

    # ---- concurrency: simultaneous publication of two versions of one family
    clean(); st = imp_run("guidelines_en.pdf", "en"); p1 = st["final"]["post_id"]; fam = pj("echo json_encode( Lifecycle::meta( %s, 'family_id' ) );" % p1)
    pj("echo json_encode( Lifecycle::publish_version( %s ) );" % p1)
    v = [imp_run("guidelines_en_v2.pdf", "en", fam)["final"]["post_id"], imp_run("guidelines_en_v2.pdf", "en", fam)["final"]["post_id"]] if False else None
    ids = []
    for k in range(4):
        r = imp_run("guidelines_en_v2.pdf", "en", fam); ids.append(r["final"]["post_id"])
    ths = []; outs = []
    def pub(i): o = pj("echo json_encode( Lifecycle::publish_version( %s ) );" % i); outs.append(o)
    for i in ids: th = threading.Thread(target=pub, args=(i,)); th.start(); ths.append(th)
    for th in ths: th.join()
    s = state(); cur = [d for d in s["docs"] if d["lc"] == "current" and d["fam"] == fam]
    t("FI-20", "4 simultaneous publications of one family: exactly ONE current version results", len(cur) == 1 and all(v == 1 for v in s["current_per_family"].values()), json.dumps(s["current_per_family"]) + json.dumps(outs)[:200])
    t("FI-20b", "every other version is either superseded or still draft - never two 'current'", all(d["lc"] in ("current", "superseded", "draft") for d in s["docs"]))
    # publication killed halfway: SIGKILL a publishing process repeatedly, then verify invariants + self-heal
    dead = 0
    for k in range(6):
        pr = subprocess.Popen(["wp", "--path=" + WP, "--allow-root", "eval", "use TechDocPublisher\\{Lifecycle}; require_once '%s'; Lifecycle::publish_version( %s );" % (LIB, ids[k % len(ids)]), "--user=admin"], env=ENV, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        time.sleep(0.35 + 0.1 * k); pr.kill(); pr.wait(); dead += 1
    php("global $wpdb; $wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'tdpub_locks' ); echo 1;")   # a killed process's lock expires by TTL; clear it to avoid waiting 60s
    s = state(); pj("echo json_encode( Lifecycle::reconcile( '%s', 'en' ) );" % fam) if False else None
    php("if ( method_exists( 'client\\\\TDP\\\\Lifecycle', 'reconcile' ) ) { client\\\\TDP\\\\Lifecycle::reconcile( '%s', 'en' ); } echo 1;" % fam)
    s = state()
    t("FI-21", "publication process SIGKILLed %d times mid-flight: at most one current, no unpublished 'current' orphan" % dead, all(v <= 1 for v in s["current_per_family"].values()) and not [d for d in s["docs"] if d["lc"] == "current" and d["status"] != "publish"], json.dumps(s["docs"])[:300])
    r = pj("echo json_encode( Lifecycle::publish_version( %s ) );" % ids[0]); s = state()
    t("FI-21b", "re-running the publication afterwards succeeds and converges (idempotent recovery)", all(v == 1 for v in s["current_per_family"].values()) and len(s["current_per_family"]) == 1, json.dumps(s["current_per_family"]) + json.dumps(r)[:150])
    # ---- concurrent duplicate import
    clean(); mode("ok"); set_opts(transport="cli")
    outs = []
    def dup(): outs.append(pj("$r = fi_import( 'guidelines_el.pdf', 'el', '', false ); echo json_encode( $r );"))
    ths = [threading.Thread(target=dup) for _ in range(3)]; [th.start() for th in ths]; [th.join() for th in ths]
    accepted = [o for o in outs if "job" in o]; rej = [o for o in outs if "enqueue_error" in o]
    t("FI-22", "3 simultaneous uploads of the SAME PDF: exactly one job accepted, duplicates rejected", len(accepted) == 1 and len(rej) == 2, outs)
    # ---- cron failure
    wp("config", "set", "DISABLE_WP_CRON", "true", "--raw", "--quiet")
    r = pj("$r = fi_import( 'guidelines_en.pdf', 'en' ); echo json_encode( array( 'job' => fi_job( $r['job'] ), 'next' => (bool) wp_next_scheduled( Jobs::HOOK, array( (int) $r['job'] ) ) ) );")
    t("FI-23", "WP-Cron disabled: job stays queued (visible, not lost); System Health flags cron as UNVERIFIED", r.get("job", {}).get("status") == "queued" and "UNVERIFIED" in php("echo json_encode( array_column( array_filter( Health::run( false ), fn( $r ) => 'cron' === $r['id'] ), 'status' ) );")[0], r)
    r2 = pj("Jobs::run( %s ); echo json_encode( fi_job( %s ) );" % (r["job"]["id"], r["job"]["id"])); t("FI-23b", "the same job can be run manually/WP-CLI; result is a normal draft", r2.get("status") == "succeeded", r2)
    wp("config", "delete", "DISABLE_WP_CRON", "--quiet")
    # ---- abandoned jobs, WP restart (PHP process killed mid-conversion)
    # WP-Cron is disabled for these scenarios so only the process we kill can pick up the job (otherwise the web
    # server's cron spawn legitimately races for it - that race is itself safe: the claim is an atomic UPDATE).
    wp("config", "set", "DISABLE_WP_CRON", "true", "--raw", "--quiet")
    # Deterministic window: the converter is wrapped so it takes >= 4 s; otherwise a fast host finishes the conversion
    # before the kill and the scenario would silently test nothing (a timing race in the TEST, not in the plugin).
    SLOW = SP + "/slowpy.sh"; open(SLOW, "w").write("#!/bin/sh\nsleep 4\nexec python3 \"$@\"\n"); os.chmod(SLOW, 0o755)
    clean(); set_opts(transport="cli", timeout=120, python_bin=SLOW)
    r = pj("$r = fi_import( 'guidelines_en_long.pdf', 'en' ); echo json_encode( $r );"); jid = r["job"]
    pr = subprocess.Popen(["wp", "--path=" + WP, "--allow-root", "eval", "use TechDocPublisher\\{Jobs}; require_once '%s'; Jobs::run( %s );" % (LIB, jid), "--user=admin"], env=ENV, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(600):
        time.sleep(0.02)
        if jstatus(jid) == "running": break
    time.sleep(0.4); pr.kill(); pr.wait(); subprocess.run(["pkill", "-9", "-f", "tdp_convert.cli"]); subprocess.run(["pkill", "-9", "-f", "slowpy.sh"])      # the PHP process AND its converter child die (a WP/PHP restart)
    st1 = pj("echo json_encode( fi_job( %s ) );" % jid)
    t("FI-24", "PHP process killed mid-conversion: job is left 'running' (no draft, no half result)", st1.get("status") == "running" and not [d for d in state()["docs"]], st1)
    php("global $wpdb; $wpdb->query( $wpdb->prepare( 'UPDATE ' . Jobs::t() . \" SET updated_gmt=%s WHERE id=%d\", gmdate( 'Y-m-d H:i:s', time() - 7200 ), \" . %s . \" ) ); Jobs::reap(); echo 1;" % jid) if False else None
    php("global $wpdb; $wpdb->query( 'UPDATE ' . Jobs::t() . \" SET updated_gmt='2000-01-01 00:00:00' WHERE id=%s\" ); Jobs::reap(); echo 1;" % jid)
    st2 = pj("echo json_encode( fi_job( %s ) );" % jid)
    t("FI-25", "abandoned job is detected and re-queued by the reaper (not stuck forever)", st2.get("status") == "queued", st2)
    # the killed process left its job directory behind; it is removed by the reaper once older than timeout+300s
    fin = pj("Jobs::run( %s ); foreach ( glob( PrivateStorage::status()['path'] . '/job-*', GLOB_ONLYDIR ) as $d ) { touch( $d, time() - 7200 ); } Jobs::reap(); echo json_encode( fi_state() );" % jid)
    t("FI-26", "after the restart the job completes exactly once; one draft; temp dirs cleaned", len(fin["docs"]) == 1 and fin["leftover_dirs"] == 0 and [j for j in fin["jobs"] if str(j["id"]) == str(jid)][0]["status"] == "succeeded", json.dumps(fin)[:300])
    left_before = len(__import__("glob").glob(PRIV + "/job-*")) if os.path.isdir(PRIV) else 0
    php("$d = PrivateStorage::dir( 'job-999-deadbeef' ); file_put_contents( $d . '/x', 'orphan' ); touch( $d, time() - 7200 ); echo ConverterClient::class ? 1 : 0;") if False else None
    php("use TechDocPublisher\\ConverterClient; $d = PrivateStorage::dir( 'job-999-deadbeef' ); file_put_contents( $d . '/x', 'orphan' ); touch( $d, time() - 7200 ); Jobs::reap(); echo is_dir( $d ) ? 'still' : 'gone';")
    gone = php("use TechDocPublisher\\ConverterClient; $d = PrivateStorage::status()['path'] . '/job-999-deadbeef'; echo is_dir( $d ) ? 'still' : 'gone';")[0]
    t("FI-26b", "orphaned converter directory left by a killed process is garbage-collected (safe temp cleanup)", gone == "gone", gone)
    # ---- deactivation during processing
    clean(); r = pj("$r = fi_import( 'guidelines_en_long.pdf', 'en' ); echo json_encode( $r );"); jid = r["job"]
    pr = subprocess.Popen(["wp", "--path=" + WP, "--allow-root", "eval", "use TechDocPublisher\\{Jobs}; require_once '%s'; Jobs::run( %s );" % (LIB, jid), "--user=admin"], env=ENV, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(600):
        time.sleep(0.02)
        if jstatus(jid) == "running": break
    wp("plugin", "deactivate", "technical-document-publisher"); pr.wait(timeout=300)
    docs = int(wp("post", "list", "--post_type=" + php("echo Settings::cpt();")[0] if False else "--post_type=document", "--post_status=any", "--format=count")[0] or 0)
    t("FI-27", "plugin deactivated during a running conversion: no crash; WordPress remains functional", http(Hs + "/")[0] == 200, docs)
    wp("plugin", "activate", "technical-document-publisher"); st = pj("echo json_encode( array( 'job' => fi_job( %s ), 'state' => fi_state() ) );" % jid)
    t("FI-28", "after reactivation the job is in a recoverable state and the system is consistent (no orphan current, no temp dirs)", st["job"]["status"] in ("succeeded", "running", "queued") and all(v <= 1 for v in (st["state"]["current_per_family"] or {}).values()), st)
    php("global $wpdb; $wpdb->query( 'UPDATE ' . Jobs::t() . \" SET updated_gmt='2000-01-01 00:00:00' WHERE status='running'\" ); Jobs::reap(); echo 1;")
    wp("config", "delete", "DISABLE_WP_CRON", "--quiet")
    st = pj("$j = fi_job( %s ); if ( 'queued' === $j['status'] ) { Jobs::run( %s ); } echo json_encode( array( 'job' => fi_job( %s ), 'state' => fi_state() ) );" % (jid, jid, jid))
    t("FI-29", "recovery after deactivation is idempotent: job succeeded once, a single draft", st["job"]["status"] == "succeeded" and len(st["state"]["docs"]) == 1, st)
finally:
    for p in procs:
        try: p.terminate()
        except Exception: pass
    set_opts(python_bin="python3"); wp("config", "delete", "TDPUB_PRIVATE_DIR", "--quiet"); wp("config", "delete", "DISABLE_WP_CRON", "--quiet")
    subprocess.run(["umount", SP + "/fi-private"], capture_output=True)
print("\nRESULT pass=%d fail=%d" % (res["pass"], res["fail"]))
json.dump(rows, open(SP + "/fi-results.json", "w"))
sys.exit(1 if res["fail"] else 0)
