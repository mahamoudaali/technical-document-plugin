"""Converter tests. Run with the native env (python3) and again with the Docling venv (engine=docling)."""
import hashlib, hmac, json, os, subprocess, sys, threading, time, urllib.request, zipfile, io
import pytest

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
CONV = os.path.join(ROOT, "technical-document-publisher", "converter")
sys.path.insert(0, CONV)
FIX = os.path.join(ROOT, "tests", "fixtures", "pdf")

from tdp_convert import preflight, ocr, convert as cv  # noqa: E402
from tdp_convert.textutil import runs_text  # noqa: E402

ENGINES = ["native"] + (["docling"] if cv.docling_available() else [])


def rt(rs):
    return runs_text(rs)


@pytest.fixture(scope="module")
def conv(tmp_path_factory):
    cache = {}

    def run(name, engine, lang="auto", ocr_mode="off"):
        key = (name, engine, lang, ocr_mode)
        if key not in cache:
            out = tmp_path_factory.mktemp("o")
            cache[key] = (cv.convert(os.path.join(FIX, name), str(out), {"engine": engine, "language": lang, "ocr": ocr_mode}), out)
        return cache[key]
    return run


# ---------------------------------------------------------------- preflight (hostile / invalid input)
@pytest.mark.parametrize("name,code", [
    ("not_a_pdf.pdf", "NOT_A_PDF"), ("image_as_pdf.pdf", "NOT_A_PDF"), ("polyglot_script.pdf", "NOT_A_PDF"),
    ("truncated.pdf", "CORRUPT_PDF"), ("encrypted.pdf", "ENCRYPTED"), ("javascript.pdf", "ACTIVE_CONTENT")])
def test_preflight_rejects(name, code):
    with pytest.raises(preflight.PreflightError) as e:
        preflight.inspect(os.path.join(FIX, name))
    assert e.value.code == code


def test_preflight_page_and_size_limits():
    with pytest.raises(preflight.PreflightError) as e:
        preflight.inspect(os.path.join(FIX, "guidelines_en_long.pdf"), max_pages=10)
    assert e.value.code == "TOO_MANY_PAGES"
    with pytest.raises(preflight.PreflightError) as e:
        preflight.inspect(os.path.join(FIX, "guidelines_en.pdf"), max_bytes=1000)
    assert e.value.code == "FILE_TOO_LARGE"


def test_preflight_checksum():
    p = os.path.join(FIX, "guidelines_en.pdf")
    assert preflight.inspect(p)["sha256"] == hashlib.sha256(open(p, "rb").read()).hexdigest()


# ---------------------------------------------------------------- structure & fidelity (both engines)
@pytest.mark.parametrize("engine", ENGINES)
@pytest.mark.parametrize("name,lang", [("guidelines_en.pdf", "en"), ("guidelines_el.pdf", "el")])
def test_text_pdf_fidelity(conv, engine, name, lang):
    ir, out = conv(name, engine, lang)
    assert ir["source"]["language"] == lang
    assert ir["verification"]["coverage"] == 1.0, ir["verification"]
    heads = [b for b in ir["blocks"] if b["type"] == "heading"]
    nums = [b["number"] for b in heads]
    assert nums == ["1", "2", "3", "4", "4.1", "4.2", "4.3", "5", "5.1"] or nums[-6:] == ["4", "4.1", "4.2", "4.3", "5", "5.1"]
    lv = {b["number"]: b["level"] for b in heads if b["number"]}
    assert lv["1"] == 1 and lv["4.1"] == 2 and lv["5.1"] == 2
    assert ir["metadata"]["title"]["text"]
    assert ir["metadata"]["version"]["text"] == "1.0"
    kinds = {r["kind"] for r in ir["removed"]}
    assert {"running_header", "page_number", "source_toc"} <= kinds
    assert all(r["pages"] for r in ir["removed"])
    tables = [b for b in ir["blocks"] if b["type"] == "table"]
    assert len(tables) == 1 and tables[0]["header_rows"] == 1 and len(tables[0]["rows"]) == 4 and len(tables[0]["rows"][0]) == 3
    assert tables[0]["caption"] and rt(tables[0]["caption"]).startswith(("Table 1", "Πίνακας 1"))
    imgs = [b for b in ir["blocks"] if b["type"] == "image"]
    assert len(imgs) == 1 and os.path.getsize(os.path.join(str(out), "images", imgs[0]["file"])) > 1000
    assert rt(imgs[0]["caption"]).startswith(("Figure 1", "Εικόνα 1"))
    assert any(f["code"] == "image_alt_missing" for f in ir["flags"])
    notes = [b for b in ir["blocks"] if b["type"] == "footnote"]
    assert len(notes) == 1 and notes[0]["marker"] == "1"
    hrefs = [r["href"] for b in ir["blocks"] if b["type"] == "paragraph" for r in b["runs"] if r.get("href")]
    assert hrefs == ["https://example.org/standards"]


@pytest.mark.parametrize("engine", ENGINES)
def test_footnote_marker_is_linked(conv, engine):
    ir, _ = conv("guidelines_en.pdf", engine, "en")
    note = next(b for b in ir["blocks"] if b["type"] == "footnote")
    refs = [r for b in ir["blocks"] if b["type"] == "paragraph" for r in b["runs"] if r.get("fnref")]
    assert refs and refs[0]["fnref"] == note["id"]


@pytest.mark.parametrize("engine", ENGINES)
def test_no_prologue_or_invented_content(conv, engine):
    """No artificial pre-introduction heading; first heading must be the source's first numbered heading."""
    ir, _ = conv("guidelines_en.pdf", engine, "en")
    first = next(b for b in ir["blocks"] if b["type"] == "heading")
    assert rt(first["runs"]).startswith("1 Introduction")
    assert ir["verification"]["extra_count"] == 0


def test_native_lists_and_levels(conv):
    ir, _ = conv("guidelines_en.pdf", "native", "en")
    lists = [b for b in ir["blocks"] if b["type"] == "list"]
    assert [l["ordered"] for l in lists] == [False, True]
    assert [rt(i["runs"]) for i in lists[1]["items"]] == ["Plan the work", "Build the service", "Test the service", "Release the service"]
    assert any(r["sup"] for b in ir["blocks"] if b["type"] == "paragraph" for r in b["runs"])


def test_no_hf_no_header_variant(conv):
    ir, _ = conv("guidelines_en_notoc_nohf.pdf", "native", "en")
    assert ir["removed"] == []
    assert ir["verification"]["coverage"] == 1.0


def test_new_version_fixture_differs(conv):
    a, _ = conv("guidelines_en.pdf", "native", "en")
    b, _ = conv("guidelines_en_v2.pdf", "native", "en")
    assert a["source"]["sha256"] != b["source"]["sha256"] and b["metadata"]["version"]["text"] == "1.1"


# ---------------------------------------------------------------- OCR (OUT OF SCOPE per product owner: dormant opt-in, default off)
@pytest.mark.skipif(not ocr.available(), reason="tesseract not installed")
@pytest.mark.parametrize("engine", ENGINES)
@pytest.mark.parametrize("name,needle", [("scanned_en.pdf", "synthetic document"), ("scanned_el.pdf", "συνθετικό έγγραφο")])
def test_ocr_scanned(conv, engine, name, needle):
    ir, _ = conv(name, engine, "auto", "auto")
    assert ir["generator"]["ocr"]["used"] is True
    assert any(f["code"] == "ocr_used" for f in ir["flags"])
    body = " ".join(rt(b["runs"]) for b in ir["blocks"] if b["type"] in ("paragraph", "heading") and "runs" in b).lower()
    assert needle.lower() in body.replace("µ", "μ")
    assert ir["verification"]["method"] == "unavailable_ocr"


@pytest.mark.parametrize("engine", ENGINES)
def test_scanned_pdf_rejected_by_default(tmp_path, engine):
    """OCR is not a requirement: image-only PDFs are rejected with a clear code, never half-converted."""
    with pytest.raises(cv.ConvertError) as e:
        cv.convert(os.path.join(FIX, "scanned_en.pdf"), str(tmp_path), {"engine": engine})
    assert e.value.code == "OCR_UNAVAILABLE"


# ---------------------------------------------------------------- CLI + HTTP service
def test_cli_error_contract(tmp_path):
    p = subprocess.run([sys.executable, "-s", "-m", "tdp_convert.cli", "convert", "--input", os.path.join(FIX, "encrypted.pdf"),
                        "--output-dir", str(tmp_path), "--engine", "native"], capture_output=True, text=True, env={**os.environ, "PYTHONPATH": CONV})
    assert p.returncode == 2
    assert json.loads(p.stdout.strip().splitlines()[-1])["code"] == "ENCRYPTED"


@pytest.fixture(scope="module")
def server():
    secret = "s" * 32
    env = {**os.environ, "TDP_CONVERTER_SECRET": secret, "TDP_PORT": "18766", "PYTHONPATH": CONV}
    p = subprocess.Popen([sys.executable, "-s", "-m", "tdp_convert.server"], env=env, stderr=subprocess.DEVNULL)
    for _ in range(40):
        try:
            urllib.request.urlopen("http://127.0.0.1:18766/v1/health", timeout=1)
            break
        except Exception:
            time.sleep(0.25)
    yield secret
    p.terminate()


def _post(secret, data, ts=None, sig=None, headers=None):
    ts = ts or str(int(time.time()))
    sha = hashlib.sha256(data).hexdigest()
    sig = sig or hmac.new(secret.encode(), f"{ts}.{sha}".encode(), hashlib.sha256).hexdigest()
    req = urllib.request.Request("http://127.0.0.1:18766/v1/convert", data=data, method="POST",
                                 headers={"X-TDP-Timestamp": ts, "X-TDP-Signature": sig, "X-TDP-Engine": "native", **(headers or {})})
    try:
        r = urllib.request.urlopen(req, timeout=120)
        return r.status, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.read()


def test_http_service_signed_roundtrip(server):
    st, body = _post(server, open(os.path.join(FIX, "guidelines_en.pdf"), "rb").read())
    assert st == 200
    z = zipfile.ZipFile(io.BytesIO(body))
    assert "ir.json" in z.namelist() and any(n.startswith("images/") for n in z.namelist())
    assert json.loads(z.read("ir.json"))["verification"]["coverage"] == 1.0


def test_http_service_rejects_bad_auth(server):
    d = open(os.path.join(FIX, "guidelines_en.pdf"), "rb").read()
    assert _post(server, d, sig="00")[0] == 401
    assert _post(server, d, ts=str(int(time.time()) - 4000))[0] == 401          # replay window
    assert _post("x" * 32, d)[0] == 401                                          # wrong secret


def test_http_service_error_mapping(server):
    st, body = _post(server, open(os.path.join(FIX, "javascript.pdf"), "rb").read())
    assert st == 422 and json.loads(body)["code"] == "ACTIVE_CONTENT"


@pytest.mark.skipif(not cv.docling_available(), reason="Docling not installed in this interpreter")
def test_docling_memory_starvation_never_yields_a_silent_partial_draft(tmp_path):
    """Regression: under a tight address-space limit Docling skipped pages yet reported success (4 of 9 headings, 0 tables).
    'auto' must fall back to native with a visible flag and full coverage; an explicit docling run must fail, not emit a partial."""
    pdf = os.path.join(FIX, "guidelines_en.pdf")
    def run(engine, out):
        return subprocess.run([sys.executable, "-s", "-B", "-m", "tdp_convert.cli", "convert", "--input", pdf, "--output-dir", str(out),
                               "--engine", engine, "--memory-mb", "4096"],
                              capture_output=True, text=True, env={**os.environ, "PYTHONPATH": CONV}, timeout=600)
    a = json.loads(run("auto", tmp_path / "auto").stdout.strip().splitlines()[-1])
    ir = json.load(open(tmp_path / "auto" / "ir.json"))
    assert a["ok"] and ir["verification"]["coverage"] >= 0.995
    # either Docling coped within the limit, or the fallback flag must explain the switch
    assert ir["generator"]["engine"] == "docling" or any(f["code"] == "engine_fallback" for f in ir["flags"])
    d = json.loads(run("docling", tmp_path / "doc").stdout.strip().splitlines()[-1])
    assert d["ok"] or d["code"] == "PARTIAL_RESULT"
    if d["ok"]:
        assert json.load(open(tmp_path / "doc" / "ir.json"))["verification"]["coverage"] >= 0.995


def test_preflight_reports_true_file_size_and_ignores_binary_stream_bytes(tmp_path):
    """RC2 regression: (1) 'bytes' must be the file size; (2) random bytes inside a stream body that spell '/JS' are not active content."""
    import os
    from tdp_convert import preflight
    src = os.path.join(os.path.dirname(__file__), "..", "fixtures", "pdf", "guidelines_en.pdf")
    data = open(src, "rb").read()
    r = preflight.inspect(src, 300, 10 * 1024 * 1024)
    assert r["bytes"] == len(data)
    # append a harmless stream object whose BINARY BODY contains the byte sequences /JS and /XFA, after the xref (incremental-style tail)
    body = data + b"\n%% tail\n1000 0 obj\n<< /Length 20 >>\nstream\n/JS /XFA /Launch ...\nendstream\nendobj\n"
    p = tmp_path / "binstream.pdf"; p.write_bytes(body)
    assert preflight.inspect(str(p), 300, 10 * 1024 * 1024)["bytes"] == len(body)


@pytest.mark.parametrize("engine", ENGINES)
def test_typographic_punctuation_is_preserved_or_flagged_never_silently_flattened(tmp_path, engine):
    """RC2 regression found by the corpus: Docling flattens curly quotes/dashes to ASCII. Word coverage ignores punctuation, so it was silent.
    Contract: the output either keeps the typography, or the IR carries a `typography_normalised` warning (editorial review)."""
    reportlab = pytest.importorskip("reportlab")
    from reportlab.lib.pagesizes import A4
    from reportlab.pdfgen import canvas
    pdf = tmp_path / "typo.pdf"
    c = canvas.Canvas(str(pdf), pagesize=A4)
    c.setFont("Helvetica-Bold", 20); c.drawString(72, 780, "Typography check")
    c.setFont("Helvetica", 12)
    c.drawString(72, 740, "“Smart quotes” and an en–dash, plus an em—dash and ‘single’ marks in one sentence.")
    c.drawString(72, 720, "A second plain sentence follows so the document has more than one line of text content.")
    c.save()
    ir = cv.convert(str(pdf), str(tmp_path / "o"), {"engine": engine, "language": "en", "ocr": "off"})
    text = json.dumps(ir["blocks"], ensure_ascii=False)
    lost = ir["verification"].get("typography_lost") or {}
    flagged = any(f["code"] == "typography_normalised" for f in ir["flags"])
    kept = "“" in text and "–" in text and "—" in text
    assert kept or (lost and flagged), f"typography silently altered: lost={lost} flagged={flagged}"
    if kept:
        assert not lost
