"""Regression tests for three native-engine defects found on a real Greek news article printed from a web page:
  1. MICRO SIGN (U+00B5) used instead of GREEK SMALL LETTER MU (U+03BC) inside Greek words
  2. a decorative drop cap interleaved the letters of the paragraph's first lines
  3. framed boxes (ads, footers) became empty one-column "tables"
plus guards: a unit like "5 µm" and a large multi-letter title must NOT be changed.
Every PDF here is generated from scratch (synthetic text), so nothing is copied from a real document."""
import os, sys, tempfile
import pytest
from reportlab.lib.pagesizes import A4
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen import canvas

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
sys.path.insert(0, os.path.join(ROOT, "technical-document-publisher", "converter"))
from tdp_convert import native  # noqa: E402

FONT = "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"
pytestmark = pytest.mark.skipif(not os.path.exists(FONT), reason="DejaVu font not installed")
MICRO, MU = "\u00b5", "\u03bc"
BODY = ["Η εθνική ομάδα έπαιξε καλά στο πρώτο ημίχρονο και δημιούργησε αρκετές ευκαιρίες.",
        "Ο τερ%sατοφύλακας απέκρουσε τρεις προσπάθειες μέσα στα πρώτα είκοσι λεπτά του αγώνα." % MICRO,
        "Το δεύτερο ημίχρονο ξεκίνησε με περισσότερη πίεση και καλύτερη κυκλοφορία της μπάλας.",
        "Στο τέλος, οι παίκτες χαιρέτησαν το κοινό που τους στήριξε σε όλη τη διάρκεια της σεζόν."]


def make_pdf(path, dropcap=False, title=False, box=False, unit=False):
    pdfmetrics.registerFont(TTFont("DV", FONT))
    c = canvas.Canvas(path, pagesize=A4)
    y = 780
    if title:
        c.setFont("DV", 30); c.drawString(60, y, "Deeply structured"); y -= 60
    left = 60
    if dropcap:
        c.setFont("DV", 54); c.drawString(60, y - 40, "Μ"); left = 114
        c.setFont("DV", 11)
        for i, line in enumerate(["οιραία αποδείχθηκε η πρώτη φορά που η Ελλάδα κλήθηκε",
                                  "να διεκδικήσει πρόκριση στην διαδικασία των πέναλτι,",
                                  "χάνοντας με 5-3 από την Κόστα Ρίκα στο Ρεσίφε."]):
            c.drawString(left, y - 12 * i, line)
        y -= 50; left = 60
    c.setFont("DV", 11)
    for line in BODY:
        c.drawString(left, y, line); y -= 16
    if unit:
        c.drawString(60, y, "Το μέγεθος του κόκκου είναι 5 %sm στο δείγμα." % MICRO); y -= 16
    for _ in range(4):  # enough body text so the page counts as a real article
        c.drawString(60, y, "Συνεχίζουμε με ένα ακόμη κείμενο για να υπάρχει αρκετό περιεχόμενο στη σελίδα."); y -= 16
    if box:
        c.rect(60, 120, 400, 60); c.line(60, 150, 460, 150)  # an empty framed box, two empty rows, ONE column
    c.save()


def convert_text(**kw):
    with tempfile.TemporaryDirectory() as d:
        p = os.path.join(d, "t.pdf"); make_pdf(p, **kw)
        flags = []
        pages, _ = native.read(p, os.path.join(d, "img"), {}, flags)
    blocks = [b for pg in pages for b in pg["blocks"]]
    text = "\n".join("".join(r["text"] for r in b["runs"]) for b in blocks if b["kind"] == "line")
    return text, blocks


def test_micro_sign_becomes_greek_mu_inside_greek_words():
    text, _ = convert_text()
    assert "τερ%sατοφύλακας" % MU in text and MICRO not in text


def test_unit_micro_sign_is_left_alone():
    text, _ = convert_text(unit=True)
    assert "5 %sm" % MICRO in text          # a real unit keeps the micro sign
    assert "τερ%sατοφύλακας" % MU in text    # while the Greek word is still repaired


def test_drop_cap_does_not_scramble_the_first_lines():
    text, _ = convert_text(dropcap=True)
    assert "Μοιραία αποδείχθηκε η πρώτη φορά που η Ελλάδα κλήθηκε" in text
    assert "να διεκδικήσει πρόκριση στην διαδικασία των πέναλτι," in text


def test_large_multi_letter_title_is_not_treated_as_drop_cap():
    text, _ = convert_text(title=True)
    assert "Deeply structured" in text and "D e e p l y" not in text


def test_empty_single_column_box_is_not_a_table():
    _, blocks = convert_text(box=True)
    assert not [b for b in blocks if b["kind"] == "table"]


# ---- paragraphs that run into the top/bottom margin zones (web pages printed with almost no page margin) -------------
from tdp_convert import convert as cv  # noqa: E402


def make_margin_pdf(path, footer=True):
    """Two pages. Each has ONE long paragraph that runs down into the bottom margin zone (last 8.5% of the page).
    With footer=True each page also has a small-print footer, which must NOT be merged into the paragraph."""
    pdfmetrics.registerFont(TTFont("DV", FONT))
    c = canvas.Canvas(path, pagesize=A4)
    words = "η εθνική ομάδα έπαιξε καλά και δημιούργησε αρκετές ευκαιρίες στο πρώτο ημίχρονο του αγώνα".split()
    for pg in range(2):
        c.setFont("DV", 11)
        y = 228  # 14 lines of 16pt: the last lines end near y=20, i.e. inside the bottom 8.5% of the A4 page
        for i in range(14):  # 14 lines, no full stop until the very end; the last 4 lines fall in the bottom zone
            line = " ".join(words[(i + j) % len(words)] for j in range(9))
            c.drawString(60, y, line + (" τέλος." if i == 13 else "")); y -= 16
        if footer:
            c.setFont("DV", 8); c.drawString(60, 6, "Εμπιστευτικό έγγραφο footer-line"); c.drawString(300, 6, "Σελίδα %d" % (pg + 1))
        c.showPage()
    c.save()


def convert_margin(tmp_path, footer=True):
    p = str(tmp_path / "m.pdf"); make_margin_pdf(p, footer)
    ir = cv.convert(p, str(tmp_path / "o"), {"engine": "native", "language": "el", "ocr": "off"})
    return ["".join(r["text"] for r in b["runs"]) for b in ir["blocks"] if b["type"] in ("paragraph", "heading")]


def test_paragraph_running_into_bottom_margin_zone_stays_one_paragraph(tmp_path):
    paras = convert_margin(tmp_path)
    big = [t for t in paras if "τέλος." in t]
    assert len(big) == 2                                   # one paragraph per page, not cut at the zone boundary
    assert all(len(t.split()) == 14 * 9 + 1 for t in big)   # all 14 lines (9 words each) plus "τέλος." are present
    assert not any("footer-line" in t for t in big)         # the small-print footer was NOT glued to the paragraph


def test_small_footer_is_not_merged_into_the_last_paragraph(tmp_path):
    paras = convert_margin(tmp_path)
    assert not any("τέλος." in t and "Σελίδα" in t for t in paras)


# --- sub-headings that are only set apart by space (same font as the body) ---------------------------------------
def make_subheading_pdf(path, short_last_line=False):
    """Concept: a heading is not always bold. Here the sub-heading uses the BODY font and size; only the extra space
    around it and its shortness mark it. With short_last_line=True the short line ends a sentence-less paragraph
    tail instead (no extra space above it), which must stay ordinary text."""
    pdfmetrics.registerFont(TTFont("DV", FONT))
    c = canvas.Canvas(path, pagesize=A4)
    c.setFont("DV", 12)
    body = ["Η εθνική ομάδα έπαιξε καλά και δημιούργησε ευκαιρίες στο ημίχρονο.",
            "Οι παίκτες πίεσαν ψηλά και κέρδισαν πολλές μπάλες στο κέντρο."]
    y = 700
    for ln in body:
        c.drawString(60, y, ln); y -= 15
    y -= 20 if not short_last_line else 0
    c.drawString(60, y, "Ψυχρολουσία" if not short_last_line else "Ψυχρολουσία δεν")
    y -= 15 if short_last_line else 35
    for ln in body:
        c.drawString(60, y, ln); y -= 15
    c.showPage(); c.save()


def convert_sub(tmp_path, **kw):
    p = str(tmp_path / "s.pdf"); make_subheading_pdf(p, **kw)
    ir = cv.convert(p, str(tmp_path / "o"), {"engine": "native", "language": "el", "ocr": "off"})
    return [(b["type"], "".join(r["text"] for r in b["runs"])) for b in ir["blocks"] if b["type"] in ("paragraph", "heading")]


def test_short_line_set_apart_by_space_becomes_a_heading(tmp_path):
    out = convert_sub(tmp_path)
    assert ("heading", "Ψυχρολουσία") in out


def test_short_line_inside_a_paragraph_is_not_a_heading(tmp_path):
    out = convert_sub(tmp_path, short_last_line=True)
    assert not any(t == "heading" for t, _ in out)
