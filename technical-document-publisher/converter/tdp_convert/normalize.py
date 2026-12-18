"""Engine-independent normalisation: raw units -> IR blocks.

Nothing is summarised or paraphrased. Text that is moved out of the body (title, description, version,
source TOC, running headers/footers, page numbers) is recorded in `metadata` / `removed`.
"""
import math
import re
import statistics
from collections import Counter, defaultdict

from .textutil import clean_ws, fold, merge_runs, runs_text, strip_runs, detect_language

BULLET_RE = re.compile(r"^\s*([•◦▪▫‣●○■□◆◇–—\-*·])\s+(?=\S)")
ORDERED_RE = re.compile(r"^\s*(\(?(?:\d{1,3}|[a-zA-Z]))([.)])\s+(?=\S)")
SEQ_NUM_RE = re.compile(r"^\s*(\d{1,3})\s+(?=\S)")
HEAD_NUM_RE = re.compile(r"^(?P<num>\d+(?:\.\d+)*|[A-Z]\.\d+(?:\.\d+)*)(?P<p>\.)?\s+(?P<rest>\S.*)$")
VERSION_RE = re.compile(r"^\s*(?:version|έκδοση|εκδοση)\s*[:\-]?\s*(?P<v>\d+(?:\.\d+){0,3})\s*$", re.I)
DATE_RE = re.compile(r"^\s*(?:(?:date|ημερομηνία)\s*[:\-]?\s*)?(?P<d>\d{1,2}[/.\-]\d{1,2}[/.\-]\d{2,4})\s*$", re.I)
CAPTION_RE = re.compile(r"^\s*(figure|fig\.?|table|chart|diagram|εικόνα|σχήμα|πίνακας|διάγραμμα|γράφημα)\s*\d+[A-Za-z]?\s*[.:)\-–—]", re.I)
PAGE_NUM_RE = re.compile(r"^\s*(?:page|σελίδα|σελ\.?)?\s*\d{1,4}(?:\s*(?:of|/|από)\s*\d{1,4})?\s*$", re.I)
TOC_TITLE_RE = re.compile(r"^\s*(table of contents|contents|πίνακας περιεχομένων|περιεχόμενα)\s*$", re.I)
LEADER_RE = re.compile(r"(?:\.{3,}|…+|\.\s\.\s\.)\s*\d{1,4}\s*$")
VERSION_TAIL_RE = re.compile(r"^(?P<head>.+?)\s+(?P<raw>(?:version|έκδοση|εκδοση)\s*[:\-]?\s*(?P<v>\d+(?:\.\d+){0,3}))\s*$", re.I)
SENT_END = re.compile(r"[.!?;:·;·)”\"]$")


def _uid():
    n = 0
    while True:
        n += 1
        yield "b%04d" % n


def text_of(u):
    return runs_text(u["runs"])


def full_text(u):
    """Text including a stripped list marker (used when a unit is removed and must be recorded verbatim)."""
    t = runs_text(u["runs"])
    return (u["marker_raw"] + " " + t) if u.get("marker_raw") else t


def mk_unit(role, lines, **kw):
    runs = []
    for i, l in enumerate(lines):
        lr = [dict(r) for r in l["runs"]]
        if i and runs and lr:
            prev = runs[-1]["text"]
            first = lr[0]["text"]
            if prev.endswith("-") and first[:1].islower() and len(prev) > 1 and prev[-2].isalpha():
                kw.setdefault("hyphen_joined", True)
            else:
                runs.append({"text": " ", "bold": False, "italic": False, "sup": False, "href": None})
        runs.extend(lr)
    u = {"kind": "text", "role": role, "page": lines[0]["page"], "bbox": [
        min(l["bbox"][0] for l in lines), min(l["bbox"][1] for l in lines),
        max(l["bbox"][2] for l in lines), max(l["bbox"][3] for l in lines)],
        "runs": strip_runs(runs), "size": statistics.mean(l["size"] for l in lines),
        "bold_ratio": statistics.mean(l["bold_ratio"] for l in lines),
        "italic_ratio": statistics.mean(l["italic_ratio"] for l in lines),
        "zone": lines[0].get("zone")}
    if any(l.get("ocr") for l in lines):
        confs = [l["ocr_conf"] for l in lines if l.get("ocr_conf") is not None]
        u["ocr_conf"] = statistics.mean(confs) if confs else None
    u.update(kw)
    return u


# ------------------------------------------------------------------ native: lines -> units
def body_size_of(pages):
    cnt = Counter()
    for p in pages:
        H = p["height"]
        for b in p["blocks"]:
            if b["kind"] != "line" or b.get("in_footnote_zone"):
                continue
            if b["bbox"][1] < 0.08 * H or b["bbox"][3] > 0.93 * H:
                continue
            cnt[round(b["size"] * 2) / 2] += len(runs_text(b["runs"]))
    return cnt.most_common(1)[0][0] if cnt else 10.0


def line_marker(text):
    m = BULLET_RE.match(text)
    if m:
        return "bullet", m.group(1), m.end()
    m = ORDERED_RE.match(text)
    if m:
        return "ordered", m.group(1).strip("("), m.end()
    return None, None, 0


def strip_prefix_runs(runs, n):
    """Remove the first n characters from a run list."""
    out, left = [], n
    for r in runs:
        t = r["text"]
        if left >= len(t):
            left -= len(t)
            continue
        out.append(dict(r, text=t[left:]))
        left = 0
    return strip_runs(out)


def same_size(a, b, ocr=False):
    return abs(a - b) <= (0.18 * max(a, b) if ocr else 0.6)


def _next_is_seq(seq, k, n):
    """True when the following text line starts with n+1 (unpunctuated numbered list such as '1 Plan', '2 Build')."""
    for b in seq[k + 1:k + 2]:
        if b["kind"] == "line" and re.match(r"^\s*%d\s+\S" % (n + 1), runs_text(b["runs"])):
            return True
    return False


def _isolated_short_line(seq, k, b, text, size, gap, prev_line, body, cur):
    """Concept: many web pages and word processors make a sub-heading look like one only through SPACE: the font is the
    body font, but the line is short, ends without a full stop, has a clearly larger gap above than the normal line
    spacing, and a body-text line follows. Font names carry no 'bold' hint there, so layout is the only evidence.
    Every condition below must hold, because a wrong guess turns a paragraph into a heading (it is flagged for review)."""
    if b.get("ocr") or b.get("zone") or len(text.strip()) > 45 or len(text.strip()) < 3:
        return False
    if abs(size - body) > 0.06 * body or SENT_END.search(text) or PAGE_NUM_RE.match(text.strip()):
        return False
    if prev_line is None or gap < 1.2 * size or gap > 3.5 * size:
        return False
    # the line above must have finished its sentence, otherwise this line is a stray continuation
    if cur and cur["role"] == "paragraph" and not SENT_END.search(runs_text(cur["lines"][-1]["runs"])):
        return False
    if cur and cur["role"] != "paragraph":
        return False
    # the line must start at the paragraph's left edge (not an indented quote or a list continuation)
    if cur and abs(b["bbox"][0] - cur["x0"]) > 0.5 * size:
        return False
    nxt = seq[k + 1] if k + 1 < len(seq) else None
    if not nxt or nxt["kind"] != "line" or nxt.get("zone"):
        return False
    ntext = runs_text(nxt["runs"])
    ngap = nxt["bbox"][1] - b["bbox"][3]
    if not ntext.strip() or ngap > 3.5 * size or ngap < 0 or abs(nxt["size"] - size) > 0.06 * size:
        return False
    # the next line must be real body text, long enough to start a paragraph
    return len(ntext.strip()) >= 25 and line_marker(ntext)[0] is None


def group_lines(pages, body, flags):
    units = []
    for p in pages:
        H, W = p["height"], p["width"]
        seq = []  # items in vertical order
        for b in p["blocks"]:
            seq.append(b)
        seq.sort(key=lambda b: (b["bbox"][1], b["bbox"][0]))
        cur = None  # current open unit being accumulated: dict(role, lines, ...)
        prev_line = None

        def flush():
            nonlocal cur
            if cur:
                units.append(finish(cur))
                cur = None

        def finish(c):
            u = mk_unit(c["role"], c["lines"], **c.get("kw", {}))
            return u

        for k, b in enumerate(seq):
            if b["kind"] in ("table", "image"):
                flush()
                prev_line = None
                units.append(dict(b))
                continue
            text = runs_text(b["runs"])
            if not text.strip():
                continue
            top, bot = b["bbox"][1], b["bbox"][3]
            zone = "top" if bot < 0.085 * H else ("bottom" if top > 0.915 * H else None)
            b = dict(b, zone=zone)
            size, bold = b["size"], b["bold_ratio"]
            kind, mark, mend = line_marker(text)
            seqnum = SEQ_NUM_RE.match(text) if kind is None else None
            gap = (top - prev_line["bbox"][3]) if prev_line else 999
            same_zone = prev_line is not None and prev_line.get("zone") == zone
            # role of this line on its own
            if zone:
                role = "paragraph"
            elif b.get("in_footnote_zone") and size < body * 0.97:
                role = "footnote"
            elif size >= body * 1.12 and len(text) <= 220 and (bold >= 0.5 or size >= body * 1.3 or HEAD_NUM_RE.match(text)):
                role = "heading"
            elif bold >= 0.8 and HEAD_NUM_RE.match(text) and len(text) <= 160 and size >= body * 0.97:
                role = "heading"
            elif kind is not None and size < body * 1.12:
                role = "list_item"
            elif seqnum and bold < 0.5 and size < body * 1.12 and (cur is None or cur["role"] != "list_item") and _next_is_seq(seq, k, int(seqnum.group(1))):
                role = "list_item"
                kind, mark, mend = "ordered", seqnum.group(1), seqnum.end()
            elif seqnum and cur and cur["role"] == "list_item" and cur.get("seq") is not None and int(seqnum.group(1)) == cur["seq"] + 1:
                role = "list_item"
                kind, mark, mend = "ordered", seqnum.group(1), seqnum.end()
            elif bold >= 0.8 and len(text) <= 100 and not SENT_END.search(text) and gap > 0.6 * size and not b.get("ocr"):
                role = "heading"
                b["_bold_heading"] = True
            elif _isolated_short_line(seq, k, b, text, size, gap, prev_line, body, cur):
                role = "heading"
                b["_gap_heading"] = True
            else:
                role = "paragraph"
            if b.get("ocr") and role == "paragraph" and size >= body * 1.12 and len(text) <= 160:
                role = "heading"
            # continuation / merge decisions
            # Concept: "zones" (top/bottom 8.5% of the page) exist to spot running headers and footers. A web page printed to
            # PDF has almost no margins, so ordinary body text runs INTO those zones, and a paragraph was cut at the zone
            # boundary mid-sentence. A line in or next to a zone may therefore continue the open paragraph, but only with
            # strong evidence that it is body text and not furniture: body-sized (footers are usually smaller), tight
            # line gap, the previous line did not finish a sentence, not a page number, and aligned with the paragraph.
            if cur and (zone or not same_zone) and role == "paragraph" and cur["role"] == "paragraph" \
                    and size >= body * 0.97 and cur["size"] >= body * 0.97 and gap <= 0.8 * size \
                    and same_size(size, cur["size"], b.get("ocr")) \
                    and not SENT_END.search(runs_text(cur["lines"][-1]["runs"])) \
                    and not PAGE_NUM_RE.match(text.strip()) and abs(b["bbox"][0] - cur["x0"]) <= 1.5 * size:
                cur["lines"].append(b)
                prev_line = b
                continue
            if cur and same_zone and not zone:
                c = cur
                if role == "heading" and c["role"] == "heading" and same_size(size, c["size"], b.get("ocr")) and gap < 0.9 * size \
                        and not HEAD_NUM_RE.match(text) and abs(bold - c["bold"]) < 0.3:
                    c["lines"].append(b)
                    prev_line = b
                    continue
                if role == "paragraph" and c["role"] == "paragraph" and gap <= 0.8 * size and same_size(size, c["size"], b.get("ocr")) \
                        and not (b["bbox"][0] > c["x0"] + 1.2 * size and SENT_END.search(runs_text(c["lines"][-1]["runs"]))):
                    c["lines"].append(b)
                    prev_line = b
                    continue
                if role == "paragraph" and c["role"] == "list_item" and gap <= 0.8 * size and b["bbox"][0] >= c["tx0"] - 3 \
                        and same_size(size, c["size"], b.get("ocr")):
                    c["lines"].append(b)
                    prev_line = b
                    continue
                if role == "footnote" and c["role"] == "footnote" and not re.match(r"^(\d{1,3}|[*†‡§])[\s.)]", text) and gap <= 0.8 * size:
                    c["lines"].append(b)
                    prev_line = b
                    continue
            if role == "footnote" and not (re.match(r"^(\d{1,3}|[*†‡§])[\s.)]", text)) and not (cur and cur["role"] == "footnote"):
                role = "paragraph"
            flush()
            cur = {"role": role, "lines": [b], "size": size, "bold": bold, "x0": b["bbox"][0], "kw": {}}
            if role == "list_item":
                cur["kw"].update(marker_type=kind, marker=mark, depth_x=b["bbox"][0], marker_raw=text[:mend].strip())
                cur["seq"] = int(mark) if kind == "ordered" and str(mark).isdigit() else None
                cur["tx0"] = b["bbox"][0] + 0
                # strip the marker from the first line's runs
                first = dict(b, runs=strip_prefix_runs(b["runs"], mend))
                cur["lines"] = [first]
                # text x0 for hanging-indent continuation: approximate with marker width
                cur["tx0"] = b["bbox"][0] + min(mend * size * 0.55, 3 * size)
            if role == "footnote":
                m = re.match(r"^(\d{1,3}|[*†‡§])[\s.)]+", text)
                cur["kw"]["marker"] = m.group(1) if m else None
                if m:
                    cur["lines"] = [dict(b, runs=strip_prefix_runs(b["runs"], m.end()))]
            if role == "heading" and b.get("_bold_heading"):
                cur["kw"]["bold_heading"] = True
            if role == "heading" and b.get("_gap_heading"):
                cur["kw"]["gap_heading"] = True
            prev_line = b
        flush()
    # post: propagate hyphen flag
    for u in units:
        if u.get("hyphen_joined"):
            flags.append({"code": "hyphenation_joined", "severity": "info", "page": u["page"],
                          "message": "A line-end hyphen was kept while joining lines; check for a split word."})
    return units


# ------------------------------------------------------------------ shared normalisation
def zone_of(u, pages_by_no):
    if u.get("zone"):
        return u["zone"]
    p = pages_by_no.get(u["page"])
    if not p or "bbox" not in u:
        return None
    H = p["height"]
    if u["bbox"][3] < 0.085 * H:
        return "top"
    if u["bbox"][1] > 0.915 * H:
        return "bottom"
    return None


def key_of(text):
    return re.sub(r"\d+", "#", fold(clean_ws(text)))


def strip_furniture(units, pages, body, removed, flags):
    by_no = {p["page"]: p for p in pages}
    n_pages = len(pages)
    cand = []
    for i, u in enumerate(units):
        if u["kind"] != "text":
            continue
        z = zone_of(u, by_no)
        if u.get("role") == "furniture":
            z = z or "top"
        if z or u.get("role") == "furniture":
            cand.append((i, z, u))
    groups = defaultdict(list)
    for i, z, u in cand:
        groups[(z, key_of(full_text(u)))].append((i, u))
    drop = {}
    for (z, key), items in groups.items():
        pgs = sorted({u["page"] for _, u in items})
        sample = full_text(items[0][1])
        is_pn = bool(PAGE_NUM_RE.match(sample))
        engine_marked = all(u.get("role") == "furniture" for _, u in items)
        repeated = len(pgs) >= max(2, math.ceil(0.4 * n_pages)) and n_pages >= 2
        big = items[0][1]["size"] >= body * 1.2 and items[0][1].get("role") != "furniture"
        if len(sample.split()) > 25 and not engine_marked:
            flags.append({"code": "long_margin_text_kept", "severity": "info", "page": pgs[0],
                          "message": "Long text in the page margin repeats but was kept because it looks substantive."})
            continue
        if (is_pn and z) or engine_marked or (repeated and not big):
            kind = "page_number" if is_pn else ("running_header" if z == "top" else "running_footer")
            for i, u in items:
                drop[i] = (kind, u)
    # page numbers whose digits-normalised key differs by wording (e.g. Page 1 of 5) are covered by is_pn.
    agg = {}
    for i, (kind, u) in sorted(drop.items()):
        k = (kind, key_of(full_text(u)))
        e = agg.setdefault(k, {"kind": kind, "text": full_text(u), "pages": [], "instances": [],
                               "reason": "Repeated on %s in the page margin; replaced by the page template." % ("several pages")})
        e["pages"].append(u["page"])
        e["instances"].append({"page": u["page"], "text": full_text(u)})
    for e in agg.values():
        e["pages"] = sorted(set(e["pages"]))
        removed.append(e)
    return [u for i, u in enumerate(units) if i not in drop]


def parse_heading_number(text):
    m = HEAD_NUM_RE.match(text)
    if not m:
        return None, None
    num = m.group("num")
    return num, len(num.split("."))


def detect_toc(units, removed, flags):
    """Drop the PDF's own table of contents; the WordPress template generates it from the headings."""
    out, i, n = [], 0, len(units)
    toc_done = False
    while i < n:
        u = units[i]
        if not toc_done and u["kind"] == "text":
            t = full_text(u)
            title_hit = TOC_TITLE_RE.match(t) and u.get("role") in ("heading", "paragraph", "furniture")
            leaders = len(re.findall(r"(?:\.{4,}|…{2,})\s*\d{1,4}", t))
            if title_hit or leaders >= 3:
                j = i + 1 if title_hit else i
                taken = [u]
                if not title_hit:
                    j = i + 1
                while j < n and units[j]["kind"] == "text" and units[j].get("page") - u["page"] <= 1:
                    tj = full_text(units[j])
                    garbled = len(re.findall(r"[^\w\s]{3,}|(?:\.\s?){3,}", tj)) >= 2 and re.search(r"\d", tj)
                    is_entry = garbled or LEADER_RE.search(tj) or len(re.findall(r"(?:\.{4,}|…{2,})\s*\d{1,4}", tj)) >= 2 \
                        or (units[j].get("role") == "list_item" and re.search(r"\s\d{1,4}$", tj)) \
                        or (units[j].get("ocr_conf") is not None and re.search(r"\s\d{1,3}$", tj) and len(tj) < 140)
                    if is_entry:
                        taken.append(units[j])
                        j += 1
                    else:
                        break
                if len(taken) >= (2 if title_hit else 1) and (len(taken) > 1 or leaders >= 3):
                    txt = "\n".join(full_text(x) for x in taken)
                    removed.append({"kind": "source_toc", "text": txt, "pages": sorted({x["page"] for x in taken}),
                                    "instances": [{"page": x["page"], "text": full_text(x)} for x in taken],
                                    "reason": "The PDF's own table of contents is replaced by the generated, editable table of contents."})
                    flags.append({"code": "source_toc_replaced", "severity": "info", "page": u["page"],
                                  "message": "The PDF's table of contents was not copied; the generated table of contents replaces it."})
                    toc_done = True
                    i = j
                    continue
        out.append(u)
        i += 1
    return out


def assign_heading_levels(units, flags):
    heads = [u for u in units if u["kind"] == "text" and u.get("role") == "heading"]
    size_level = {}
    for u in heads:
        num, depth = parse_heading_number(text_of(u))
        u["number"], u["depth"] = num, depth
        if depth:
            size_level.setdefault(round(u["size"] * 2) / 2, Counter())[depth] += 1
    # unnumbered heading sizes ranked after numbered ones
    sizes_desc = sorted({round(u["size"] * 2) / 2 for u in heads}, reverse=True)
    rank_level = {s: i + 1 for i, s in enumerate(sizes_desc)}
    for u in heads:
        s = round(u["size"] * 2) / 2
        if u["depth"]:
            u["level"] = min(u["depth"], 5)
            u["conf"] = 0.95
        elif s in size_level:
            u["level"] = size_level[s].most_common(1)[0][0]
            u["conf"] = 0.8
        else:
            u["level"] = min(rank_level.get(s, 1), 5)
            u["conf"] = 0.6 if not u.get("bold_heading") else 0.5
            flags.append({"code": "heading_level_inferred", "severity": "warning", "page": u["page"],
                          "message": "Heading level for '%s' was inferred from font size; verify the hierarchy." % clean_ws(text_of(u))[:80]})
        if u.get("gap_heading"):
            flags.append({"code": "heading_inferred_from_layout", "severity": "warning", "page": u["page"],
                          "message": "'%s' was treated as a heading because it is a short line set apart by extra space above it and closely followed by body text (its font is not bold); confirm it is a heading." % clean_ws(text_of(u))[:80]})
        if u.get("bold_heading"):
            flags.append({"code": "heading_inferred_from_bold", "severity": "warning", "page": u["page"],
                          "message": "'%s' was treated as a heading because it is a short bold line; confirm it is a heading." % clean_ws(text_of(u))[:80]})
    # numbering gaps
    last = {}
    for u in heads:
        if not u["number"]:
            continue
        parts = [int(x) if x.isdigit() else x for x in u["number"].split(".")]
        key = tuple(parts[:-1])
        prev = last.get(key)
        if isinstance(parts[-1], int) and prev is not None and isinstance(prev, int) and parts[-1] != prev + 1 and parts[-1] > prev:
            flags.append({"code": "numbering_gap", "severity": "warning", "page": u["page"],
                          "message": "Heading numbers jump from %s to %s; a heading may be missing." % (prev, parts[-1])})
        last[key] = parts[-1]
        for k in [k for k in last if len(k) > len(parts) - 1 and k != key and k[:len(key)] == key + (parts[-1],)]:
            del last[k]
    return heads


def trim_tail(runs, n):
    """Remove the last n characters from a run list."""
    out, left = [], n
    for r in reversed(runs):
        t = r["text"]
        if left >= len(t):
            left -= len(t)
            continue
        out.append(dict(r, text=t[:len(t) - left]))
        left = 0
    return strip_runs(list(reversed(out)))


def extract_front_matter(units, flags, pdf_title):
    """Title / description / version / date from page-1 units that precede the first heading."""
    md = {"title": None, "description": None, "version": None, "date": None}
    heads = [u for u in units if u["kind"] == "text" and u.get("role") == "heading"]
    first_idx = next((i for i, u in enumerate(units) if u["kind"] == "text" and u["page"] == 1), None)
    removed_idx = set()
    if first_idx is None:
        md["title"] = {"text": pdf_title, "page": 1, "confidence": 0.3, "source": "pdf_metadata"} if pdf_title else None
        return md, set()
    # candidate title: the largest-size heading-role unit on page 1 within the front matter
    p1 = [(i, u) for i, u in enumerate(units) if u["kind"] == "text" and u["page"] == 1 and u.get("role") == "heading"
          and not u.get("gap_heading")]  # a body-size line set apart by space is a sub-heading, never the document title
    title_idx = None
    if p1:
        i0, u0 = max(p1, key=lambda t: (t[1]["size"], -t[0]))
        other_sizes = [h["size"] for h in heads if h is not u0]
        u0_numbered = bool(parse_heading_number(text_of(u0))[0])
        distinct = not other_sizes or u0["size"] > max(other_sizes) + 0.4
        first_block = all(not (x["kind"] == "text" and x.get("role") in ("heading", "paragraph")) for x in units[:i0])
        if distinct or (first_block and not u0_numbered):
            title_idx = i0
            md["title"] = {"text": clean_ws(text_of(u0)), "page": 1, "confidence": 0.9 if distinct else 0.65, "source": "page_text"}
            if not distinct:
                flags.append({"code": "title_inferred", "severity": "warning", "page": 1,
                              "message": "The title was inferred from the first heading on page 1; verify it."})
            removed_idx.add(i0)
    if title_idx is None and pdf_title and len(pdf_title) > 3 and not re.match(r"^[\w\-. ]+\.(pdf|docx?)$", pdf_title, re.I):
        md["title"] = {"text": pdf_title, "page": 1, "confidence": 0.4, "source": "pdf_metadata"}
        flags.append({"code": "title_from_metadata", "severity": "warning", "page": 1,
                      "message": "No title was found on page 1; the PDF metadata title was used. Verify it."})
    # units after the title, before the first remaining heading
    start = (title_idx + 1) if title_idx is not None else 0
    for i in range(start, len(units)):
        u = units[i]
        if u["kind"] != "text" or u["page"] != 1:
            break
        t = clean_ws(text_of(u))
        if u.get("role") == "heading":
            # Engines may label a long italic description (optionally fused with the version line) as a heading.
            if parse_heading_number(t)[0] or not (VERSION_TAIL_RE.match(t) or (len(t) > 60 and not md["description"])):
                break
            u = dict(u, role="paragraph")
        vm = VERSION_RE.match(t)
        tm = VERSION_TAIL_RE.match(t) if not vm else None
        was_split = False
        if tm and not md["version"]:
            was_split = True
            md["version"] = {"text": tm.group("v"), "raw": tm.group("raw"), "page": 1, "confidence": 0.8}
            cut = len(t) - len(tm.group("head"))
            u = dict(u, runs=trim_tail(u["runs"], len(text_of(u)) - len(tm.group("head").rstrip())))
            t = clean_ws(text_of(u))
            flags.append({"code": "front_matter_split", "severity": "info", "page": 1,
                          "message": "A version number was split from the description line; verify the front matter."})
        dm = DATE_RE.match(t)
        if vm and not md["version"]:
            md["version"] = {"text": vm.group("v"), "raw": t, "page": 1, "confidence": 0.95}
            removed_idx.add(i)
            continue
        if dm and not md["date"]:
            md["date"] = {"text": dm.group("d"), "raw": t, "page": 1, "confidence": 0.8}
            removed_idx.add(i)
            continue
        if not md["description"] and u.get("role") == "paragraph" and len(t) <= 420 and title_idx is not None:
            nxt = units[i + 1] if i + 1 < len(units) else None
            nxt_is_meta = nxt and nxt["kind"] == "text" and (VERSION_RE.match(clean_ws(text_of(nxt))) or DATE_RE.match(clean_ws(text_of(nxt))))
            if u.get("italic_ratio", 0) >= 0.6 or nxt_is_meta or was_split:
                md["description"] = {"text": t, "page": 1, "confidence": 0.85 if u.get("italic_ratio", 0) >= 0.6 else 0.6}
                if u.get("italic_ratio", 0) < 0.6:
                    flags.append({"code": "description_inferred", "severity": "warning", "page": 1,
                                  "message": "The description was inferred from page-1 text; verify it."})
                md["description_runs"] = u["runs"]
                removed_idx.add(i)
                continue
        break
    return md, removed_idx


def attach_captions(units, flags):
    out = list(units)
    used = set()
    for idx, u in enumerate(out):
        if u["kind"] not in ("table", "image"):
            continue
        best = None
        for j in (idx - 1, idx + 1, idx - 2, idx + 2):
            if j < 0 or j >= len(out) or j in used:
                continue
            c = out[j]
            if c["kind"] != "text" or c["page"] != u["page"] or not (CAPTION_RE.match(text_of(c)) or c.get("role") == "caption"):
                continue
            above = c["bbox"][3] <= u["bbox"][1] + 2
            dist = (u["bbox"][1] - c["bbox"][3]) if above else (c["bbox"][1] - u["bbox"][3])
            if -2 <= dist <= 48:
                if u["kind"] == "image" and abs(j - idx) > 1:
                    continue
                if best is None or dist < best[0]:
                    best = (dist, j)
        if best:
            used.add(best[1])
            u["caption"] = out[best[1]]["runs"]
            u["caption_page"] = out[best[1]]["page"]
    # docling-provided captions
    return [u for i, u in enumerate(out) if i not in used]


def build_lists(units, flags):
    out = []
    i, n = 0, len(units)
    while i < n:
        u = units[i]
        if u["kind"] == "text" and u.get("role") == "list_item":
            items = []
            while i < n and units[i]["kind"] == "text" and units[i].get("role") == "list_item":
                items.append(units[i])
                i += 1
            # split on change of marker type at the same depth
            groups, cur = [], [items[0]]
            for it in items[1:]:
                if (it.get("marker_type") == "ordered") != (cur[0].get("marker_type") == "ordered") and \
                        abs(it.get("depth_x", 0) - cur[0].get("depth_x", 0)) < 4:
                    groups.append(cur)
                    cur = [it]
                else:
                    cur.append(it)
            groups.append(cur)
            for g in groups:
                out.append(make_list(g, flags))
            continue
        out.append(u)
        i += 1
    return out


def make_list(items, flags):
    # Engines that cannot tell numbered from bulleted lists: detect '1 x', '2 y', '3 z' text and convert.
    if len(items) >= 2 and items[0].get("marker_type") != "ordered":
        nums = []
        for it in items:
            m = re.match(r"^(\d{1,3})[.)]?\s+\S", runs_text(it["runs"]))
            nums.append(int(m.group(1)) if m else None)
        if all(n is not None for n in nums) and all(b == a + 1 for a, b in zip(nums, nums[1:])):
            for it, n in zip(items, nums):
                it["runs"] = strip_prefix_runs(it["runs"], len(re.match(r"^\d{1,3}[.)]?\s+", runs_text(it["runs"])).group(0)))
                it["marker_type"], it["marker"] = "ordered", str(n)
    xs = sorted({round(it.get("depth_x", 0)) for it in items})
    base = xs[0]
    indent = max(6.0, 0.9 * items[0]["size"])

    def depth(it):
        return int(round((it.get("depth_x", base) - base) / (indent * 1.3))) if it.get("depth_x") is not None else it.get("depth", 0)

    root = {"children": []}
    stack = [(-1, root)]
    for it in items:
        d = max(0, min(depth(it), len(stack)))
        while stack and stack[-1][0] >= d:
            stack.pop()
        parent = stack[-1][1] if stack else root
        node = {"runs": it["runs"], "children": [], "page": it["page"]}
        parent["children"].append(node)
        stack.append((d, node))
    first = items[0]
    ordered = first.get("marker_type") == "ordered"
    ltype, start = "1", 1
    if ordered:
        m = str(first.get("marker") or "1")
        if m.isdigit():
            start = int(m)
        elif m.isalpha() and len(m) == 1:
            ltype = "a" if m.islower() else "A"
            start = ord(m.lower()) - 96
        else:
            ordered = False
    return {"kind": "list", "page": first["page"], "bbox": first["bbox"], "ordered": ordered, "type": ltype, "start": start,
            "items": root["children"]}


def link_footnotes(units, flags):
    notes = [u for u in units if u["kind"] == "text" and u.get("role") == "footnote"]
    if not notes:
        return units
    by_page = defaultdict(dict)
    for n in notes:
        if n.get("marker"):
            by_page[n["page"]].setdefault(n["marker"], n)
    for u in units:
        if u["kind"] == "text" and u.get("role") != "footnote":
            for r in u["runs"]:
                if r.get("sup") and r["text"].strip() in by_page.get(u["page"], {}):
                    note = by_page[u["page"]][r["text"].strip()]
                    note["_ref"] = True
                    r["fnref"] = id(note)
    for n in notes:
        if not n.get("_ref"):
            flags.append({"code": "footnote_unreferenced", "severity": "warning", "page": n["page"],
                          "message": "Footnote '%s' has no matching marker in the body text." % (n.get("marker") or "?")})
    return units


# ------------------------------------------------------------------ main entry
def normalize(pages, engine_units, body, pdf_title, flags, native=True):
    """pages: page dicts (sizes). engine_units: ordered raw units (kind text/table/image)."""
    removed = []
    units = strip_furniture(engine_units, pages, body, removed, flags)
    units = detect_toc(units, removed, flags)
    md, rem_idx = extract_front_matter(units, flags, pdf_title)
    units = [u for i, u in enumerate(units) if i not in rem_idx]
    assign_heading_levels(units, flags)
    units = attach_captions(units, flags)
    units = link_footnotes(units, flags)
    # footnotes leave the flow; they are emitted last (their position is page-bound in print only)
    notes = [u for u in units if u["kind"] == "text" and u.get("role") == "footnote"]
    flow = [u for u in units if not (u["kind"] == "text" and u.get("role") == "footnote")]
    flow = build_lists(flow, flags)
    gid = _uid()
    blocks, note_ids = [], {}
    for u in flow:
        b = {"id": next(gid), "page": u["page"], "bbox": [round(x, 1) for x in u.get("bbox", [0, 0, 0, 0])], "flags": []}
        if u["kind"] == "text" and u.get("role") == "heading":
            b.update(type="heading", level=u["level"], number=u.get("number"), runs=u["runs"], confidence=u["conf"])
        elif u["kind"] == "text":
            b.update(type="paragraph", runs=u["runs"], confidence=0.9)
        elif u["kind"] == "list":
            b.update(type="list", ordered=u["ordered"], list_type=u["type"], start=u["start"], items=u["items"], confidence=0.85)
        elif u["kind"] == "table":
            rows = u["rows"]
            hdr = 0
            if rows and rows[0] and all(c.get("bold") or c.get("header") for c in rows[0] if c["runs"]) and any(c["runs"] for c in rows[0]):
                hdr = 1
            elif rows:
                hdr = 1
                flags.append({"code": "table_header_assumed", "severity": "warning", "page": u["page"],
                              "message": "The first table row was assumed to be the header row; verify."})
            for ri, row in enumerate(rows):
                for c in row:
                    c["header"] = ri < hdr
                    c.pop("bold", None)
                    c.pop("_empty_merge", None)
            b.update(type="table", rows=rows, header_rows=hdr, caption=u.get("caption"), confidence=0.85)
        elif u["kind"] == "image":
            b.update(type="image", file=u["file"], width=u.get("width"), height=u.get("height"), alt=None,
                     caption=u.get("caption"), confidence=0.9)
            flags.append({"code": "image_alt_missing", "severity": "warning", "page": u["page"], "block": b["id"],
                          "message": "Image has no alternative text; add a description before publishing (accessibility)."})
        else:
            continue
        blocks.append(b)
    # footnotes
    fn_blocks = []
    for n in notes:
        nb = {"id": next(gid), "type": "footnote", "page": n["page"], "marker": n.get("marker"), "runs": n["runs"],
              "bbox": [round(x, 1) for x in n["bbox"]], "flags": [], "confidence": 0.8}
        note_ids[id(n)] = nb["id"]
        fn_blocks.append(nb)
    for b in blocks:
        def fix(runs):
            for r in runs or []:
                if "fnref" in r:
                    r["fnref"] = note_ids.get(r["fnref"])
                    if r["fnref"] is None:
                        r.pop("fnref")
        if b["type"] in ("heading", "paragraph"):
            fix(b["runs"])
        elif b["type"] == "list":
            def w(items):
                for it in items:
                    fix(it["runs"]); w(it["children"])
            w(b["items"])
    blocks += fn_blocks
    if not [b for b in blocks if b["type"] == "heading"]:
        flags.append({"code": "no_headings_found", "severity": "warning", "page": 1,
                      "message": "No headings were detected; the table of contents will be empty. Check heading styles."})
    return blocks, md, removed
