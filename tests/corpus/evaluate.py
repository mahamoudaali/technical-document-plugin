#!/usr/bin/env python3
"""Compare converter output with the corpus ground truth. usage: evaluate.py <corpus_dir> <engine native|docling> <python> <out.json> [names...]"""
import json, os, re, subprocess, sys, time, unicodedata, shutil, tempfile
C, ENG, PY, OUTJ = sys.argv[1:5]; ONLY = sys.argv[5:]
REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
ENV = {**os.environ, "PYTHONPATH": REPO + "/technical-document-publisher/converter"}
def norm(s):
    s = unicodedata.normalize("NFKC", s).replace("­", "").replace(" ", " ")
    return re.sub(r"\s+", " ", s).strip()
def runs(rs): return "".join(r.get("text", "") for r in rs or [])
def flat(ir):
    seq = []
    for b in ir["blocks"]:
        t = b["type"]
        if t in ("heading", "paragraph", "footnote"): seq.append((t, norm(runs(b["runs"])), b))
        elif t == "list":
            def walk(items):
                for it in items: seq.append(("li", norm(runs(it["runs"])), it)); walk(it.get("children", []))
            walk(b["items"])
        elif t == "table":
            for r in b["rows"]:
                for c in r: seq.append(("cell", norm(runs(c["runs"])), c))
        elif t == "image": seq.append(("caption", norm(runs(b.get("caption"))), b))
    return seq
def tables(ir): return [b for b in ir["blocks"] if b["type"] == "table"]
def grid(tb): return [[norm(runs(c["runs"])) for c in r] for r in tb["rows"]]
results = []
for jf in sorted(os.listdir(C + "/expected")):
    name = jf[:-5]
    if ONLY and name not in ONLY: continue
    exp = json.load(open(C + "/expected/" + jf)); pdf = C + "/" + name + ".pdf"; out = tempfile.mkdtemp(prefix="corp-")
    t0 = time.time()
    p = subprocess.run([PY, "-s", "-B", "-m", "tdp_convert.cli", "convert", "--input", pdf, "--output-dir", out, "--engine", ENG, "--max-pages", "300", "--memory-mb", "12288", "--cpu-seconds", "1500"], env=ENV, capture_output=True, text=True)
    dt = time.time() - t0; last = (p.stdout.strip().splitlines() or ["{}"])[-1]
    try: st = json.loads(last)
    except Exception: st = {"ok": False, "code": "NO_RESULT", "message": p.stderr[-200:]}
    row = {"doc": name, "engine": ENG, "seconds": round(dt, 1), "ok": bool(st.get("ok")), "code": st.get("code"), "pages": None, "notes": []}
    if exp.get("expect_reject"):
        row["expected"] = "reject " + exp["expect_reject"]; row["verdict"] = "PASS" if (not st.get("ok") and st.get("code") == exp["expect_reject"]) else "FAIL"
        row["notes"].append("rejected with %s" % st.get("code")); results.append(row); shutil.rmtree(out, ignore_errors=True); print(row["doc"], row["verdict"], row["notes"]); continue
    if not st.get("ok"):
        row["verdict"] = "FAIL"; row["notes"].append("conversion failed: %s %s" % (st.get("code"), st.get("message"))); results.append(row); shutil.rmtree(out, ignore_errors=True); print(row["doc"], "FAIL", row["notes"]); continue
    ir = json.load(open(out + "/ir.json")); seq = flat(ir); full = " ".join(s[1] for s in seq)
    row["coverage"] = ir["verification"].get("coverage"); row["flags"] = sorted({f["code"] for f in ir["flags"]})
    row["images_out"] = len([b for b in ir["blocks"] if b["type"] == "image"]); row["pages"] = max([b.get("page", 0) for b in ir["blocks"]] or [0])
    miss = []; order_bad = []; pos = -1; lvl_bad = []; unit_total = 0; unit_ok = 0
    hs = [(norm(s[1]), s[2]) for s in seq if s[0] == "heading"]
    for u in exp["units"]:
        k = u["kind"]
        if k == "title":
            unit_total += 1; mt = norm((ir["metadata"].get("title") or {}).get("text", ""))
            if mt == norm(u["text"]) or norm(u["text"]) in full: unit_ok += 1
            else: miss.append("title: " + norm(u["text"])[:50] + " | got metadata title: " + mt[:50])
        elif k in ("heading", "para"):
            unit_total += 1; t = norm(u["text"]); i = full.find(t, max(pos, 0)) if pos >= 0 else full.find(t)
            if i < 0:
                j = full.find(t)
                if j >= 0: order_bad.append(t[:60])
                else: miss.append(t[:60])
            else: unit_ok += 1; pos = i + len(t)
            if k == "heading":
                got = [b for (tx, b) in hs if tx == t or tx.endswith(t) or t.endswith(tx) and len(tx) > 5]
                if got and got[0]["level"] != u["level"]: lvl_bad.append("%s: want h%d got h%d" % (t[:40], u["level"], got[0]["level"]))
                if not got and i >= 0: lvl_bad.append("%s: not detected as heading" % t[:40])
        elif k == "table":
            unit_total += 1; want = [[norm(c) for c in r] for r in u["rows"]]; cands = tables(ir); ok = False; why = "no table in output"
            for tb in cands:
                g = grid(tb); flat_want = {c for r in want for c in r if c}; flat_got = {c for r in g for c in r if c}
                if len(flat_want & flat_got) / max(1, len(flat_want)) > 0.6:
                    # tables may be split across pages: gather every candidate with overlapping header
                    why = "shape %dx%d vs expected %dx%d" % (len(g), max(len(r) for r in g), len(want), len(want[0]))
                    if len(g) == len(want) and all(len(r) == len(want[0]) for r in g) or u["merged"]: ok = True; why = "shape ok"
                    break
            if not ok and cands:
                # multi-page table split into several blocks: sum rows of tables that contain data rows from the expected set
                tot = sum(len(grid(tb)) for tb in cands); cells = {c for tb in cands for r in grid(tb) for c in r}
                if abs(tot - len(want)) <= 3 and len({c for r in want for c in r if c} & cells) / max(1, len({c for r in want for c in r if c})) > 0.95: ok = True; why = "table split over %d blocks, %d rows (header repeats counted)" % (len(cands), tot)
            wantcells = [c for r in want for c in r if c]; gotcells = [c for tb in tables(ir) for r in grid(tb) for c in r]
            lost = [c for c in wantcells if c not in gotcells]
            row["notes"].append("table: %s; cell text missing: %d/%d" % (why, len(lost), len(wantcells)))
            if u["merged"]:
                spans = [(c.get("colspan", 1), c.get("rowspan", 1)) for tb in tables(ir) for r in tb["rows"] for c in r]
                have_col = any(cs > 1 for cs, rs in spans); have_row = any(rs > 1 for cs, rs in spans)
                row["notes"].append("merged cells: colspan %s, rowspan %s" % ("kept" if have_col else "LOST", "kept" if have_row else "LOST")); ok = ok and have_col and have_row
            if ok and not lost: unit_ok += 1
            elif lost: miss.append("table cells: " + ", ".join(lost[:3]))
        elif k == "link":
            unit_total += 1; hrefs = {r.get("href") for b in ir["blocks"] for r in (b.get("runs") or []) if r.get("href")} | {r.get("href") for tx, _, b in seq if isinstance(b, dict) for r in (b.get("runs") or []) if r.get("href")}
            if u["href"] in hrefs: unit_ok += 1
            else: miss.append("link " + u["href"])
        elif k == "footnote":
            unit_total += 1; t = norm(u["text"]); fn = [s for s in seq if s[0] == "footnote" and t in s[1]]
            if fn: unit_ok += 1
            elif t in full: row["notes"].append("footnote text kept as body text (not typed as footnote)"); unit_ok += 1
            else: miss.append("footnote " + t[:40])
        elif k == "image": unit_total += 1; unit_ok += 1 if row["images_out"] >= 1 else 0
    exp_img = len([u for u in exp["units"] if u["kind"] == "image"])
    if exp_img and row["images_out"] != exp_img: row["notes"].append("images: expected %d, found %d" % (exp_img, row["images_out"]))
    row.update({"units": unit_total, "units_ok": unit_ok, "missing": miss[:8], "order_defects": order_bad[:8], "heading_level_defects": lvl_bad[:8]})
    row["verdict"] = "PASS" if unit_ok == unit_total and not order_bad and not lvl_bad and (not exp_img or row["images_out"] == exp_img) else ("REVIEW" if row["coverage"] and row["coverage"] >= 0.995 and not miss else "FAIL")
    results.append(row); shutil.rmtree(out, ignore_errors=True)
    print(row["doc"], ENG, row["verdict"], "units %d/%d" % (unit_ok, unit_total), "cov", row["coverage"], "%.0fs" % dt, "| miss", miss[:2], "| order", order_bad[:2], "| lvl", lvl_bad[:2], "|", row["notes"][:3], flush=True)
json.dump(results, open(OUTJ, "w"), indent=1, ensure_ascii=False)
