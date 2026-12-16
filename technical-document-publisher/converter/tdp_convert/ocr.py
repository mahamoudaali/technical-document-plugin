"""Local OCR via the Tesseract CLI (no network, no external services)."""
import csv
import io
import os
import shutil
import subprocess
import tempfile

import pypdfium2 as pdfium

LANG_MAP = {"en": "eng", "el": "ell"}


def available():
    return shutil.which("tesseract") is not None


def installed_langs():
    if not available():
        return []
    try:
        out = subprocess.run(["tesseract", "--list-langs"], capture_output=True, text=True, timeout=20).stdout
        return [l.strip() for l in out.splitlines()[1:] if l.strip()]
    except Exception:
        return []


def langs_for(language_hint):
    inst = set(installed_langs())
    want = ["ell", "eng"] if language_hint in (None, "auto", "el") else ["eng", "ell"]
    if language_hint == "en":
        want = ["eng"] + (["ell"] if "ell" in inst else [])
    return [l for l in want if l in inst]


def ocr_page(pdf_path, page_index, language_hint, timeout=180, dpi=300):
    """Return list of raw 'line' blocks (points, top-left origin) for one page, plus page size."""
    langs = langs_for(language_hint)
    if not langs:
        raise RuntimeError("OCR_LANG_MISSING")
    pdf = pdfium.PdfDocument(pdf_path)
    page = pdf[page_index]
    w_pt, h_pt = page.get_size()
    img = page.render(scale=dpi / 72.0).to_pil().convert("L")
    scale = 72.0 / dpi
    with tempfile.TemporaryDirectory() as td:
        ip = os.path.join(td, "p.png")
        img.save(ip)
        proc = subprocess.run(["tesseract", ip, "stdout", "-l", "+".join(langs), "--psm", "3", "--dpi", str(dpi), "tsv"],
                              capture_output=True, text=True, timeout=timeout)
        if proc.returncode != 0:
            raise RuntimeError("OCR_FAILED: " + proc.stderr[:200])
    rows = list(csv.DictReader(io.StringIO(proc.stdout), delimiter="\t", quoting=csv.QUOTE_NONE))
    lines = {}
    for r in rows:
        if r.get("level") != "5" or not (r.get("text") or "").strip():
            continue
        try:
            conf = float(r["conf"])
        except (ValueError, TypeError):
            conf = -1
        key = (r["block_num"], r["par_num"], r["line_num"])
        L = lines.setdefault(key, {"words": [], "x0": 1e9, "t": 1e9, "x1": 0, "b": 0, "conf": []})
        x, y, w, h = (int(r[k]) for k in ("left", "top", "width", "height"))
        L["words"].append(r["text"])
        L.setdefault("hs", []).append(h)
        L["x0"], L["t"] = min(L["x0"], x), min(L["t"], y)
        L["x1"], L["b"] = max(L["x1"], x + w), max(L["b"], y + h)
        if conf >= 0:
            L["conf"].append(conf)
    out = []
    for key, L in lines.items():
        text = " ".join(L["words"])
        hs = sorted(L.get("hs") or [L["b"] - L["t"]])
        hpx = hs[len(hs) // 2]  # median word height: robust against ascender/descender-only words
        out.append({"kind": "line", "page": page_index + 1,
                    "bbox": [L["x0"] * scale, L["t"] * scale, L["x1"] * scale, L["b"] * scale],
                    "runs": [{"text": text, "bold": False, "italic": False, "sup": False, "href": None}],
                    "size": round(hpx * scale / 1.0, 1), "bold_ratio": 0.0, "italic_ratio": 0.0,
                    "in_footnote_zone": False, "ocr": True,
                    "ocr_conf": (sum(L["conf"]) / len(L["conf"])) if L["conf"] else None})
    out.sort(key=lambda b: (b["bbox"][1], b["bbox"][0]))
    return out, (w_pt, h_pt)
