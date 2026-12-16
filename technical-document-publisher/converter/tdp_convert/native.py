"""Native layout engine (pdfplumber + pypdfium2). Produces *raw blocks* for normalize.py.

Raw block: {kind, page, bbox[x0,top,x1,bottom], runs[], size, bold_ratio, ...}
kinds: line_group (heading/paragraph candidate), table, image, footnote_line, ocr_line
This engine is deliberately conservative: when it cannot be sure it flags rather than guesses.
"""
import os
import re
import statistics
from collections import Counter

import pdfplumber

from .textutil import clean_ws, merge_runs, strip_runs, nfc

BOLD_RE = re.compile(r"bold|black|heavy|semibold|demi", re.I)
ITALIC_RE = re.compile(r"italic|oblique", re.I)
CID_RE = re.compile(r"\(cid:\d+\)")


class Line:
    __slots__ = ("chars", "top", "bottom", "x0", "x1")

    def __init__(self, c):
        self.chars = [c]
        self.top, self.bottom, self.x0, self.x1 = c["top"], c["bottom"], c["x0"], c["x1"]

    def add(self, c):
        self.chars.append(c)
        self.top = min(self.top, c["top"])
        self.bottom = max(self.bottom, c["bottom"])
        self.x0 = min(self.x0, c["x0"])
        self.x1 = max(self.x1, c["x1"])


def _is_bold(c):
    return bool(BOLD_RE.search(c.get("fontname", "") or ""))


def _is_italic(c):
    return bool(ITALIC_RE.search(c.get("fontname", "") or ""))


def cluster_lines(chars):
    lines = []
    for c in sorted(chars, key=lambda c: (round(c["top"], 1), c["x0"])):
        h = max(c["bottom"] - c["top"], 0.1)
        placed = False
        for ln in reversed(lines[-4:]):
            ov = min(ln.bottom, c["bottom"]) - max(ln.top, c["top"])
            if ov >= 0.5 * min(h, ln.bottom - ln.top):
                ln.add(c)
                placed = True
                break
        if not placed:
            lines.append(Line(c))
    return lines


def dominant_size(chars):
    cnt = Counter(round(c["size"] * 2) / 2 for c in chars if c["text"].strip())
    if not cnt:
        return 0.0
    return cnt.most_common(1)[0][0]


def build_runs(chars, links, dom=None):
    """Turn x-ordered chars of one line into formatted runs (bold/italic/sup/href)."""
    chars = sorted(chars, key=lambda c: c["x0"])
    dom = dom or dominant_size(chars) or 10
    runs, prev = [], None
    for idx, c in enumerate(chars):
        t = c["text"]
        if idx == 0 and CID_RE.fullmatch(t) and len(chars) > 1 and (chars[1]["text"] == " " or chars[1]["x0"] - c["x1"] > 0.2 * dom):
            t = "•"  # bullet glyph with no Unicode mapping (common with subset TrueType fonts)
        if prev is not None and t != " " and prev["text"] != " " and c["x0"] - prev["x1"] > 0.22 * dom:
            runs.append({"text": " ", "bold": False, "italic": False, "sup": False, "href": None, "_sp": True})
        small = c["size"] <= 0.85 * dom
        raised = (c["bottom"] < max(x["bottom"] for x in chars if x["size"] >= 0.9 * dom) - 0.15 * dom) if small else False
        href = None
        cx, cy = (c["x0"] + c["x1"]) / 2, (c["top"] + c["bottom"]) / 2
        for (lx0, lt, lx1, lb, uri) in links:
            if lx0 - 0.5 <= cx <= lx1 + 0.5 and lt - 1 <= cy <= lb + 1:
                href = uri
                break
        runs.append({"text": t, "bold": _is_bold(c), "italic": _is_italic(c), "sup": bool(small and raised), "href": href})
        prev = c
    # whitespace inherits formatting of the neighbours so runs don't fragment
    for i, r in enumerate(runs):
        if r["text"] == " " and 0 < i < len(runs) - 1:
            a, b = runs[i - 1], runs[i + 1]
            if (a["bold"], a["italic"], a["sup"], a["href"]) == (b["bold"], b["italic"], b["sup"], b["href"]):
                r.update(bold=a["bold"], italic=a["italic"], sup=a["sup"], href=a["href"])
    for r in runs:
        r.pop("_sp", None)
    return strip_runs(runs)


def ratio(chars, pred):
    vis = [c for c in chars if c["text"].strip()]
    return sum(1 for c in vis if pred(c)) / len(vis) if vis else 0.0


def page_links(page):
    out = []
    for h in page.hyperlinks or []:
        uri = h.get("uri")
        if uri and re.match(r"^(https?:|mailto:|tel:)", uri, re.I):
            out.append((h["x0"], h["top"], h["x1"], h["bottom"], uri))
    return out


def inside(bbox, c, pad=1.0):
    cx, cy = (c["x0"] + c["x1"]) / 2, (c["top"] + c["bottom"]) / 2
    return bbox[0] - pad <= cx <= bbox[2] + pad and bbox[1] - pad <= cy <= bbox[3] + pad


def extract_tables(page, links, flags, pno):
    out = []
    try:
        found = page.find_tables({"vertical_strategy": "lines", "horizontal_strategy": "lines"})
    except Exception:
        return out
    for t in found:
        bb = t.bbox
        if (bb[2] - bb[0]) < 40 or (bb[3] - bb[1]) < 15:
            continue
        rows = []
        merged = False
        for r in t.rows:
            row = []
            for cb in r.cells:
                if cb is None:
                    merged = True
                    row.append({"runs": [], "header": False, "colspan": 1, "rowspan": 1, "_empty_merge": True})
                    continue
                cchars = [c for c in page.chars if inside(cb, c, 0.5)]
                ls = cluster_lines(cchars)
                ls.sort(key=lambda l: l.top)
                runs = []
                for i, l in enumerate(ls):
                    lr = build_runs(l.chars, links)
                    if i and runs and lr:
                        runs.append({"text": " ", "bold": False, "italic": False, "sup": False, "href": None})
                    runs.extend(lr)
                bold = ratio(cchars, _is_bold) >= 0.8 if cchars else False
                row.append({"runs": strip_runs(runs), "header": False, "bold": bold, "colspan": 1, "rowspan": 1})
            rows.append(row)
        if len(rows) < 2 and (not rows or len(rows[0]) < 2):
            continue
        if merged:
            flags.append({"code": "table_merged_cells", "severity": "warning", "page": pno,
                          "message": "A table on this page has merged cells; spans were not reconstructed. Check the table."})
        out.append({"kind": "table", "page": pno, "bbox": list(bb), "rows": rows})
    return out


def extract_images(page, outdir, pno, counter, flags, dpi=150):
    out = []
    for im in page.images or []:
        w, h = im["x1"] - im["x0"], im["bottom"] - im["top"]
        if w < 24 or h < 24:
            continue
        bb = (max(im["x0"], 0), max(im["top"], 0), min(im["x1"], page.width), min(im["bottom"], page.height))
        if (bb[2] - bb[0]) > 0.92 * page.width and (bb[3] - bb[1]) > 0.92 * page.height:
            continue  # full-page raster: handled by the OCR path
        counter[0] += 1
        name = "img-%04d.png" % counter[0]
        try:
            page.crop(bb).to_image(resolution=dpi).original.convert("RGB").save(os.path.join(outdir, name), "PNG")
        except Exception as e:  # pragma: no cover - rendering failure must be visible, never silent
            flags.append({"code": "image_extract_failed", "severity": "error", "page": pno,
                          "message": "An image on this page could not be extracted (%s)." % type(e).__name__})
            continue
        out.append({"kind": "image", "page": pno, "bbox": list(bb), "file": name,
                    "width": int((bb[2] - bb[0]) * dpi / 72), "height": int((bb[3] - bb[1]) * dpi / 72)})
    return out


def footnote_rule(page):
    """y of a short horizontal rule in the lower half of the page (typical footnote separator)."""
    best = None
    for l in list(page.lines or []) + list(page.rects or []):
        w, h = l["x1"] - l["x0"], l["bottom"] - l["top"]
        if h <= 1.5 and 0.05 * page.width < w < 0.45 * page.width and l["top"] > 0.55 * page.height and l["x0"] < 0.3 * page.width:
            best = l["top"] if best is None else max(best, l["top"])
    return best


def read(path, outdir, opts, flags):
    """Return (pages, info). pages: [{page, width, height, blocks[]}]"""
    os.makedirs(outdir, exist_ok=True)
    counter = [0]
    pages = []
    info = {"ocr_pages": [], "engine": "native"}
    with pdfplumber.open(path) as pdf:
        for pno, page in enumerate(pdf.pages, 1):
            chars = [c for c in page.chars if 0 <= c["x0"] <= page.width + 2 and -2 <= c["top"] <= page.height + 2]
            vis = [c for c in chars if c["text"].strip()]
            text_len = len(vis)
            cid = sum(len(m) for m in CID_RE.findall("".join(c["text"] for c in vis)))
            needs_ocr = text_len < 20 or (text_len and cid / max(text_len, 1) > 0.2)
            if needs_ocr:
                info["ocr_pages"].append(pno)
                pages.append({"page": pno, "width": float(page.width), "height": float(page.height), "blocks": [], "needs_ocr": True})
                continue
            if not all(c.get("upright", True) for c in vis[:200]):
                flags.append({"code": "rotated_text", "severity": "warning", "page": pno,
                              "message": "Rotated text found on this page; reading order may be wrong."})
            links = page_links(page)
            blocks = []
            tables = extract_tables(page, links, flags, pno)
            blocks += tables
            blocks += extract_images(page, outdir, pno, counter, flags)
            rest = [c for c in chars if not any(inside(t["bbox"], c) for t in tables)]
            rule = footnote_rule(page)
            lines = cluster_lines(rest)
            lines.sort(key=lambda l: (l.top, l.x0))
            wide = 0
            for ln in lines:
                xs = sorted(ln.chars, key=lambda c: c["x0"])
                size = dominant_size(ln.chars)
                gaps = [b["x0"] - a["x1"] for a, b in zip(xs, xs[1:]) if b["text"].strip() and a["text"].strip()]
                if gaps and max(gaps) > max(0.12 * page.width, 4 * size):
                    wide += 1
                runs = build_runs(ln.chars, links, size)
                if not runs:
                    continue
                blocks.append({
                    "kind": "line", "page": pno, "bbox": [ln.x0, ln.top, ln.x1, ln.bottom], "runs": runs, "size": size,
                    "bold_ratio": ratio(ln.chars, _is_bold), "italic_ratio": ratio(ln.chars, _is_italic),
                    "in_footnote_zone": bool(rule is not None and ln.top > rule - 1),
                })
            if wide >= 3:
                flags.append({"code": "possible_columns_or_tabular_text", "severity": "warning", "page": pno,
                              "message": "Wide horizontal gaps suggest multi-column or borderless tabular text; reading order may be wrong."})
            left = sum(len(CID_RE.findall(r["text"])) for b in blocks if b["kind"] == "line" for r in b["runs"])
            if left:
                flags.append({"code": "unmapped_glyphs", "severity": "warning", "page": pno,
                              "message": "%d character(s) on this page have no Unicode mapping and appear as (cid:N); correct them manually." % left})
            if cid and cid > left:
                flags.append({"code": "bullet_glyph_assumed", "severity": "info", "page": pno,
                              "message": "Unmapped glyphs at line starts were interpreted as list bullets."})
            pages.append({"page": pno, "width": float(page.width), "height": float(page.height), "blocks": blocks})
    return pages, info
