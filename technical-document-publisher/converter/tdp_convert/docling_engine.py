"""Docling adapter (preferred engine). Imported lazily; absent Docling => native engine is used.

Docling provides layout analysis (headings, lists, tables via TableFormer, pictures, captions, footnotes, furniture).
It does NOT provide heading depth, inline hyperlinks, or superscript markers, so those are recovered here from the
PDF's own text layer/annotations (pdfplumber) and from the numbering, then handed to the shared normaliser.
"""
import os
import re

from .textutil import clean_ws, strip_runs, plain_run
from . import ocr as ocrmod

HEAD_SIZE_BASE = 1.6


def _bbox_tl(item, doc):
    p = item.prov[0]
    H = doc.pages[p.page_no].size.height
    bb = p.bbox.to_top_left_origin(page_height=H)
    return [float(bb.l), float(bb.t), float(bb.r), float(bb.b)], p.page_no


def _mk_run(text, item):
    fmt = getattr(item, "formatting", None)
    return {"text": text, "bold": bool(getattr(fmt, "bold", False)), "italic": bool(getattr(fmt, "italic", False)),
            "sup": False, "href": None}


def run(pdf, imgdir, opts, flags, info):
    from docling.document_converter import DocumentConverter, PdfFormatOption
    from docling.datamodel.base_models import InputFormat
    from docling.datamodel.pipeline_options import PdfPipelineOptions, TesseractCliOcrOptions
    from docling_core.types.doc import DocItemLabel, ContentLayer, TableItem, PictureItem, ListItem, SectionHeaderItem
    from importlib.metadata import version

    mode = opts.get("ocr", "off")
    po = PdfPipelineOptions()
    po.do_table_structure = True
    po.generate_picture_images = True
    po.images_scale = 2.0
    langs = ocrmod.langs_for(opts.get("language"))
    # Decide whether OCR is needed: pdfium text layer empty on some page.
    import pypdfium2 as pdfium
    d = pdfium.PdfDocument(pdf)
    weak = [i + 1 for i in range(len(d)) if len(d[i].get_textpage().get_text_range().strip()) < 20]
    if weak and (mode == "off" or not langs):
        from .convert import ConvertError
        raise ConvertError("OCR_UNAVAILABLE", "Pages %s have no text layer and OCR is %s." % (weak[:10], "disabled" if mode == "off" else "not available"))
    if weak:
        po.do_ocr = True
        po.ocr_options = TesseractCliOcrOptions(lang=langs, force_full_page_ocr=True)
        info["ocr"] = {"used": True, "engine": "tesseract (via docling)", "pages": weak, "langs": langs}
        flags.append({"code": "ocr_used", "severity": "warning", "page": weak[0],
                      "message": "OCR was used for page(s) %s. OCR text must be proofread against the original PDF." % ", ".join(map(str, weak))})
    else:
        po.do_ocr = False
    conv = DocumentConverter(format_options={InputFormat.PDF: PdfFormatOption(pipeline_options=po)})
    res = conv.convert(pdf, raises_on_error=True)
    doc = res.document
    pages = [{"page": n, "width": float(p.size.width), "height": float(p.size.height), "blocks": []} for n, p in sorted(doc.pages.items())]

    units, sizes_for_body = [], []
    img_n = 0
    first_text_size = 10.0
    body = 10.0
    last_table = None
    for item, level in doc.iterate_items(included_content_layers={ContentLayer.BODY, ContentLayer.FURNITURE}, traverse_pictures=False):
        if not getattr(item, "prov", None):
            continue
        bb, pno = _bbox_tl(item, doc)
        label = item.label
        layer = getattr(item, "content_layer", ContentLayer.BODY)
        if isinstance(item, TableItem):
            data = item.data
            nrows, ncols = data.num_rows, data.num_cols
            grid = {}
            for c in data.table_cells:
                grid.setdefault(c.start_row_offset_idx, []).append(c)
            rows, any_header = [], False
            for r in range(nrows):
                cells = sorted(grid.get(r, []), key=lambda c: c.start_col_offset_idx)
                row = []
                for c in cells:
                    hdr = bool(getattr(c, "column_header", False))
                    any_header = any_header or hdr
                    row.append({"runs": strip_runs([plain_run(clean_ws(c.text))]) if clean_ws(c.text) else [], "header": hdr, "bold": hdr,
                                "colspan": max(1, c.end_col_offset_idx - c.start_col_offset_idx),
                                "rowspan": max(1, c.end_row_offset_idx - c.start_row_offset_idx)})
                rows.append(row)
            u = {"kind": "table", "page": pno, "bbox": bb, "rows": rows, "engine_header": any_header}
            units.append(u)
            continue
        if isinstance(item, PictureItem):
            img_n += 1
            name = "img-%04d.png" % img_n
            try:
                im = item.get_image(doc)
                if im is None:
                    raise ValueError("no image")
                im.convert("RGB").save(os.path.join(imgdir, name), "PNG")
                w, h = im.size
            except Exception as e:
                flags.append({"code": "image_extract_failed", "severity": "error", "page": pno,
                              "message": "A picture on this page could not be extracted (%s)." % type(e).__name__})
                continue
            units.append({"kind": "image", "page": pno, "bbox": bb, "file": name, "width": w, "height": h})
            continue
        text = clean_ws(getattr(item, "text", "") or "")
        if not text:
            continue
        runs = strip_runs([_mk_run(text, item)])
        hl = getattr(item, "hyperlink", None)
        if hl and runs:
            runs[0]["href"] = str(hl)
        h_px = bb[3] - bb[1]
        u = {"kind": "text", "page": pno, "bbox": bb, "runs": runs, "size": 0.0, "bold_ratio": 1.0 if runs[0]["bold"] else 0.0,
             "italic_ratio": 1.0 if runs[0]["italic"] else 0.0, "zone": None}
        if layer == ContentLayer.FURNITURE or label in (DocItemLabel.PAGE_HEADER, DocItemLabel.PAGE_FOOTER):
            u["role"] = "furniture"
        elif label == DocItemLabel.TITLE or isinstance(item, SectionHeaderItem):
            lv = int(getattr(item, "level", 1) or 1)
            u["role"] = "heading"
            u["size"] = -lv  # placeholder; resolved below once body size is known
            u["_lv"] = lv
            u["_is_title"] = label == DocItemLabel.TITLE
        elif isinstance(item, ListItem) or label == DocItemLabel.LIST_ITEM:
            u["role"] = "list_item"
            marker = clean_ws(getattr(item, "marker", "") or "")
            enumerated = bool(getattr(item, "enumerated", False))
            u["marker_type"] = "ordered" if enumerated else "bullet"
            u["marker"] = marker.strip(".)") if enumerated else None
            u["depth_x"] = float(max(level - 2, 0)) * 24.0
            u["marker_raw"] = marker or None
            if enumerated and re.match(r"^\d+[.)]?\s+", text):
                m = re.match(r"^(\d+)[.)]?\s+", text)
                u["marker"] = m.group(1)
                u["runs"] = strip_runs([dict(runs[0], text=text[m.end():])])
        elif label == DocItemLabel.FOOTNOTE:
            u["role"] = "footnote"
            m = re.match(r"^(\d{1,3}|[*†‡§])[\s.)]+", text)
            u["marker"] = m.group(1) if m else None
            if m:
                u["runs"] = strip_runs([dict(runs[0], text=text[m.end():])])
        elif label == DocItemLabel.CAPTION:
            u["role"] = "caption"
        else:
            u["role"] = "paragraph"
        units.append(u)
    # size model: body = 10 units; headings scaled by docling level so ranking logic in normalize works
    for u in units:
        if u["kind"] == "text":
            if u["role"] == "heading":
                lv = u.pop("_lv")
                u["size"] = round(body * (HEAD_SIZE_BASE - 0.12 * (lv - 1)), 1)
                if u.pop("_is_title", False):
                    u["size"] = round(body * 2.0, 1)
                u["bold_ratio"] = max(u["bold_ratio"], 1.0)
            else:
                u["size"] = body
    _overlay_pdf_layer(pdf, units, pages, flags)
    return pages, units, body, version("docling")


def _overlay_pdf_layer(pdf, units, pages, flags):
    """Recover hyperlinks and superscript footnote markers from the PDF's own text layer."""
    import pdfplumber
    by_page = {}
    for u in units:
        if u["kind"] == "text":
            by_page.setdefault(u["page"], []).append(u)
        elif u["kind"] == "table":
            for r in u["rows"]:
                for c in r:
                    if c["runs"]:
                        by_page.setdefault(u["page"], []).append({"runs": c["runs"], "role": "cell", "_cell": c})
    notes_pages = {u["page"] for u in units if u["kind"] == "text" and u.get("role") == "footnote"}
    with pdfplumber.open(pdf) as doc:
        for pno, page in enumerate(doc.pages, 1):
            targets = by_page.get(pno, [])
            for h in page.hyperlinks or []:
                uri = h.get("uri")
                if not uri or not re.match(r"^(https?:|mailto:|tel:)", uri, re.I):
                    continue
                words = [c["text"] for c in page.chars
                         if h["x0"] - 1 <= (c["x0"] + c["x1"]) / 2 <= h["x1"] + 1 and h["top"] - 1 <= (c["top"] + c["bottom"]) / 2 <= h["bottom"] + 1]
                ltxt = clean_ws("".join(words))
                placed = False
                for u in targets:
                    for i, r in enumerate(u["runs"]):
                        if r.get("href"):
                            continue
                        k = r["text"].find(ltxt) if ltxt else -1
                        if k >= 0:
                            parts = [dict(r, text=r["text"][:k]), dict(r, text=ltxt, href=uri), dict(r, text=r["text"][k + len(ltxt):])]
                            u["runs"][i:i + 1] = [p for p in parts if p["text"]]
                            placed = True
                            break
                    if placed:
                        break
                if not placed:
                    flags.append({"code": "link_not_placed", "severity": "warning", "page": pno,
                                  "message": "A hyperlink (%s) on this page could not be matched to its text; re-add it manually." % uri[:80]})
            if pno in notes_pages:
                chars = [c for c in page.chars if c["text"].strip()]
                if not chars:
                    continue
                import statistics
                dom = statistics.mode([round(c["size"] * 2) / 2 for c in chars])
                for i, c in enumerate(chars):
                    if c["size"] <= 0.85 * dom and c["text"].isdigit() and i > 0:
                        ctx = "".join(x["text"] for x in chars[max(0, i - 14):i])
                        ctx = ctx.strip()[-10:]
                        if not ctx or chars[i - 1]["bottom"] <= c["bottom"]:
                            continue
                        for u in by_page.get(pno, []):
                            if u.get("role") in ("footnote", "furniture", "cell"):
                                continue
                            for j, r in enumerate(u["runs"]):
                                k = r["text"].find(ctx + c["text"])
                                if k < 0:
                                    k = r["text"].find(ctx + " " + c["text"])
                                if k >= 0:
                                    st = k + len(ctx)
                                    seg = r["text"][st:].lstrip(" ")
                                    skip = len(r["text"][st:]) - len(seg)
                                    parts = [dict(r, text=r["text"][:st]), dict(r, text=c["text"], sup=True), dict(r, text=" " + seg[len(c["text"]):].lstrip(" ") if seg[len(c["text"]):][:1] not in (" ", "") else seg[len(c["text"]):])]
                                    u["runs"][j:j + 1] = [p for p in parts if p["text"]]
                                    break
