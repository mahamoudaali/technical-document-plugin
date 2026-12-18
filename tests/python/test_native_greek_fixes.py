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
