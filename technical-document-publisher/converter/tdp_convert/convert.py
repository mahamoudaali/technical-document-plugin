"""Orchestrator: preflight -> engine -> normalise -> verify -> IR (ir.json + images/)."""
import json
import os
import shutil
import time

from . import CONVERTER_VERSION, IR_SCHEMA_VERSION
from . import native, normalize, ocr, preflight, verify
from .textutil import detect_language, runs_text, tokens


class ConvertError(Exception):
    def __init__(self, code, message, retryable=False):
        super().__init__(message)
        self.code, self.message, self.retryable = code, message, retryable


def docling_available():
    try:
        import docling  # noqa: F401
        return True
    except Exception:
        return False


def engine_status():
    ver = None
    if docling_available():
        try:
            from importlib.metadata import version
            ver = version("docling")
        except Exception:
            ver = "unknown"
    return {"converter": CONVERTER_VERSION, "ir_schema": IR_SCHEMA_VERSION, "docling": ver,
            "native": True, "tesseract": ocr.available(), "tesseract_langs": ocr.installed_langs()}


def _native_units(pdf, outdir, opts, flags, info):
    pages, ninfo = native.read(pdf, outdir, opts, flags)
    mode = opts.get("ocr", "off")
    ocr_pages = [p for p in pages if p.get("needs_ocr")]
    if ocr_pages:
        if mode == "off" or not ocr.available():
            raise ConvertError("OCR_UNAVAILABLE",
                               "Pages %s have no usable text layer and OCR is %s." % (
                                   [p["page"] for p in ocr_pages][:10], "disabled" if mode == "off" else "not installed on the conversion service"))
        for p in ocr_pages:
            try:
                lines, (w, h) = ocr.ocr_page(pdf, p["page"] - 1, opts.get("language"), timeout=opts.get("ocr_page_timeout", 180))
            except RuntimeError as e:
                raise ConvertError("OCR_FAILED", str(e), retryable=True)
            p["blocks"], p["width"], p["height"] = lines, w, h
            low = [l for l in lines if l.get("ocr_conf") is not None and l["ocr_conf"] < 70]
            if low:
                flags.append({"code": "low_ocr_confidence", "severity": "warning", "page": p["page"],
                              "message": "%d OCR line(s) on this page have confidence below 70%%; proofread this page." % len(low)})
        info["ocr"] = {"used": True, "engine": "tesseract", "pages": [p["page"] for p in ocr_pages],
                       "langs": ocr.langs_for(opts.get("language"))}
        flags.append({"code": "ocr_used", "severity": "warning", "page": ocr_pages[0]["page"],
                      "message": "OCR was used for page(s) %s. OCR text must be proofread against the original PDF." % ", ".join(str(p["page"]) for p in ocr_pages)})
    body = normalize.body_size_of(pages)
    units = normalize.group_lines(pages, body, flags)
    return pages, units, body


def _convert_once(pdf, outdir, opts, engine):
    t0 = time.time()
    os.makedirs(outdir, exist_ok=True)
    imgdir = os.path.join(outdir, "images")
    shutil.rmtree(imgdir, ignore_errors=True)
    os.makedirs(imgdir)
    try:
        pre = preflight.inspect(pdf, max_pages=int(opts.get("max_pages", 500)), max_bytes=int(opts.get("max_bytes", 100 * 1024 * 1024)))
    except preflight.PreflightError as e:
        raise ConvertError(e.code, e.message)
    flags, info = [], {"ocr": {"used": False, "engine": None, "pages": [], "langs": []}}
    if engine == "docling" and not docling_available():
        raise ConvertError("ENGINE_UNAVAILABLE", "Docling is not installed in the conversion service.")
    engine_version = None
    if engine == "docling":
        from . import docling_engine
        pages, units, body, engine_version = docling_engine.run(pdf, imgdir, opts, flags, info)
    else:
        pages, units, body = _native_units(pdf, imgdir, opts, flags, info)
        engine_version = "pdfplumber"
    blocks, md, removed = normalize.normalize(pages, units, body, pre["pdf_title"], flags)
    all_text = " ".join(
        runs_text(b.get("runs", [])) for b in blocks if b["type"] in ("heading", "paragraph")
    ) or (md.get("title") or {}).get("text", "")
    lang, mixed = detect_language(all_text + " " + ((md.get("title") or {}).get("text", "")))
    if opts.get("language") in ("en", "el") and opts["language"] != lang:
        flags.append({"code": "language_mismatch", "severity": "warning", "page": 1,
                      "message": "The selected language is '%s' but the text looks like '%s'." % (opts["language"], lang)})
    if mixed:
        flags.append({"code": "mixed_language", "severity": "info", "page": 1,
                      "message": "The document mixes Greek and Latin text; confirm the document language."})
    md_out = {k: md.get(k) for k in ("title", "description", "version", "date")}
    if md.get("description_runs"):
        md_out["description_runs"] = md["description_runs"]
    ir = {
        "schema_version": IR_SCHEMA_VERSION,
        "generator": {"converter": CONVERTER_VERSION, "engine": engine, "engine_version": engine_version,
                      "ocr": info["ocr"], "seconds": round(time.time() - t0, 2)},
        "source": {"sha256": pre["sha256"], "bytes": pre["bytes"], "pages": pre["pages"], "pdf_title": pre["pdf_title"],
                   "language": lang, "language_mixed": mixed, "scanned": bool(info["ocr"]["used"] and len(info["ocr"]["pages"]) == pre["pages"])},
        "metadata": md_out,
        "blocks": blocks,
        "removed": removed,
        "flags": flags,
    }
    # Independent coverage verification (skipped for OCR pages: no independent text layer exists)
    if info["ocr"]["used"]:
        ir["verification"] = {"method": "unavailable_ocr", "coverage": None,
                              "note": "OCR text has no independent text layer to verify against; proofread against the PDF."}
        if len(info["ocr"]["pages"]) < pre["pages"]:
            ir["verification"]["partial"] = True
    else:
        v = verify.verify(pdf, ir)
        ir["verification"] = v
        if v["coverage"] < 0.995 and v["missing_count"] > 0:
            flags.append({"code": "possible_omission", "severity": "error" if v["coverage"] < 0.97 else "warning", "page": 1,
                          "message": "Coverage check: %d source word(s) were not found in the converted text (coverage %.1f%%). Sample: %s" % (
                              v["missing_count"], v["coverage"] * 100, ", ".join(v["missing_sample"][:12]))})
    if not info["ocr"]["used"] and ir["verification"].get("typography_lost"):
        tl = ir["verification"]["typography_lost"]
        flags.append({"code": "typography_normalised", "severity": "warning", "page": 1,
                      "message": "The conversion engine replaced typographic punctuation with plain ASCII (%s). Wording is intact; "
                                 "compare quotation marks, dashes and ellipses against the PDF during editorial review." % ", ".join("%s x%d" % kv for kv in sorted(tl.items()))})
    ir["summary"] = {"headings": sum(1 for b in blocks if b["type"] == "heading"),
                     "paragraphs": sum(1 for b in blocks if b["type"] == "paragraph"),
                     "lists": sum(1 for b in blocks if b["type"] == "list"),
                     "tables": sum(1 for b in blocks if b["type"] == "table"),
                     "images": sum(1 for b in blocks if b["type"] == "image"),
                     "footnotes": sum(1 for b in blocks if b["type"] == "footnote"),
                     "flags": {s: sum(1 for f in flags if f["severity"] == s) for s in ("error", "warning", "info")}}
    with open(os.path.join(outdir, "ir.json"), "w", encoding="utf-8") as f:
        json.dump(ir, f, ensure_ascii=False, indent=1)
    return ir


COVERAGE_OK = 0.995


def _poor(ir):
    v = ir.get("verification") or {}
    return v.get("coverage") is not None and v["coverage"] < COVERAGE_OK and v.get("missing_count", 0) > 0


def convert(pdf, outdir, opts=None):
    """Engine policy. A conversion that silently drops text is worse than one that fails, so the independent coverage
    verifier is authoritative: 'auto' tries Docling and re-runs with the native engine if Docling lost content (or crashed);
    an explicitly requested engine that loses content is a hard, retryable failure instead of a quiet partial draft."""
    opts = dict(opts or {})
    engine = opts.get("engine", "auto")
    if engine != "auto":
        ir = _convert_once(pdf, outdir, opts, engine)
        if _poor(ir):
            raise ConvertError("PARTIAL_RESULT", "The %s engine lost content (coverage %.1f%%); the draft was not created." % (engine, ir["verification"]["coverage"] * 100), retryable=True)
        return ir
    if not docling_available():
        return _convert_once(pdf, outdir, opts, "native")
    reason = None
    try:
        ir = _convert_once(pdf, outdir, opts, "docling")
        if not _poor(ir):
            return ir
        reason = "Docling coverage was %.1f%%" % (ir["verification"]["coverage"] * 100)
    except ConvertError as e:
        if e.code in preflight_codes():
            raise
        reason = "Docling failed (%s)" % e.code
    except MemoryError:
        reason = "Docling ran out of memory"
    ir = _convert_once(pdf, outdir, opts, "native")
    ir["flags"].append({"code": "engine_fallback", "severity": "warning", "page": 1,
                        "message": "%s; the document was converted with the native engine instead. Check lists, tables and reading order." % reason})
    ir["summary"]["flags"] = {sv: sum(1 for f in ir["flags"] if f["severity"] == sv) for sv in ("error", "warning", "info")}
    with open(os.path.join(outdir, "ir.json"), "w", encoding="utf-8") as f:
        json.dump(ir, f, ensure_ascii=False, indent=1)
    return ir


def preflight_codes():
    return {"NOT_A_PDF", "CORRUPT_PDF", "EMPTY_FILE", "NO_PAGES", "ENCRYPTED", "ACTIVE_CONTENT", "FILE_TOO_LARGE", "TOO_MANY_PAGES", "OCR_UNAVAILABLE", "ENGINE_UNAVAILABLE"}
