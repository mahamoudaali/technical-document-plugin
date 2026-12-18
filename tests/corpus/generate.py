#!/usr/bin/env python3
"""Acceptance corpus generator. Every document is SYNTHETIC (original text written here, nothing copied).
Each PDF is accompanied by expected/<name>.json: the ground truth is emitted by THIS script from the same source data
used to draw the PDF, so it is independent of the converter under test.
usage: generate.py <out_dir>"""
import json, os, random, sys
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle
from reportlab.lib.units import mm
from reportlab.lib import colors
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import BaseDocTemplate, PageTemplate, Frame, Paragraph, Spacer, Table, TableStyle, Image, PageBreak, FrameBreak, NextPageTemplate
from reportlab.lib import pdfencrypt
from PIL import Image as PI, ImageDraw
FD = "/usr/share/fonts/truetype/liberation/"
for n, f in (("DV", "Regular"), ("DV-B", "Bold"), ("DV-I", "Italic"), ("DV-BI", "BoldItalic")): pdfmetrics.registerFont(TTFont(n, FD + "LiberationSans-%s.ttf" % f))
pdfmetrics.registerFontFamily("DV", normal="DV", bold="DV-B", italic="DV-I", boldItalic="DV-BI")
OUT = sys.argv[1]; os.makedirs(OUT + "/expected", exist_ok=True)
random.seed(20261216)
B = ParagraphStyle("b", fontName="DV", fontSize=10.5, leading=14.5, spaceAfter=7)
H = {i: ParagraphStyle("h%d" % i, fontName="DV-B", fontSize=max(11, 21 - 2.5 * i), leading=24 - 2.5 * i, spaceBefore=12, spaceAfter=6, textColor=colors.HexColor("#202020")) for i in range(1, 6)}
TITLE = ParagraphStyle("t", fontName="DV-B", fontSize=24, leading=28, spaceAfter=10)
CAP = ParagraphStyle("c", fontName="DV-I", fontSize=9, leading=12, spaceAfter=8)
FN = ParagraphStyle("fn", fontName="DV", fontSize=8, leading=10)
def esc(s): return s.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")
WORDS_EN = "service team record decision review dependency source code publish standard open licence version release test build plan evidence criterion requirement table figure section guideline process owner policy quality security access risk control audit".split()
WORDS_EL = "υπηρεσία ομάδα καταγραφή απόφαση ανασκόπηση εξάρτηση κώδικας δημοσίευση πρότυπο άδεια έκδοση δοκιμή σχέδιο τεκμήριο απαίτηση πίνακας ενότητα οδηγός διαδικασία πολιτική ποιότητα ασφάλεια πρόσβαση κίνδυνος έλεγχος".split()
def sent(words, n=14):
    w = [random.choice(words) for _ in range(n)]; w[0] = w[0].capitalize(); return " ".join(w) + "."
def para(words, k=3): return " ".join(sent(words, random.randint(9, 16)) for _ in range(k))
class Doc:
    def __init__(self, name, pages_tmpl=None):
        self.name = name; self.story = []; self.exp = {"name": name, "units": [], "pages_min": 1}
    def title(self, t): self.story.append(Paragraph(esc(t), TITLE)); self.exp["units"].append({"kind": "title", "text": t})
    def h(self, lvl, t): self.story.append(Paragraph(esc(t), H[lvl])); self.exp["units"].append({"kind": "heading", "level": lvl, "text": t})
    def p(self, t, markup=None): self.story.append(Paragraph(markup or esc(t), B)); self.exp["units"].append({"kind": "para", "text": t})
    def table(self, rows, widths=None, style=None, merged=None, header=True):
        data = [[Paragraph(esc(c), B) if c else "" for c in r] for r in rows]
        t = Table(data, colWidths=widths, repeatRows=1 if header else 0)
        st = [("GRID", (0, 0), (-1, -1), 0.5, colors.grey), ("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#e8e8e8")), ("VALIGN", (0, 0), (-1, -1), "TOP")] + (style or [])
        t.setStyle(TableStyle(st)); self.story.append(t); self.story.append(Spacer(1, 8))
        self.exp["units"].append({"kind": "table", "rows": rows, "merged": merged or []})
    def build(self, cols=1, encrypt=None, pagenum=True):
        path = "%s/%s.pdf" % (OUT, self.name)
        d = BaseDocTemplate(path, pagesize=A4, leftMargin=20 * mm, rightMargin=20 * mm, topMargin=22 * mm, bottomMargin=22 * mm, encrypt=encrypt)
        w = A4[0] - 40 * mm; hgt = A4[1] - 44 * mm
        frames = [Frame(20 * mm, 22 * mm, w, hgt, id="f", leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)] if cols == 1 else \
            [Frame(20 * mm + i * (w / cols), 22 * mm, w / cols - 6 * mm, hgt, id="c%d" % i, leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0) for i in range(cols)]
        def foot(c, doc):
            if pagenum: c.setFont("DV", 8); c.drawString(20 * mm, 12 * mm, "Corpus document %s" % self.name); c.drawRightString(A4[0] - 20 * mm, 12 * mm, "Page %d" % doc.page)
        d.addPageTemplates([PageTemplate(frames=frames, onPage=foot)]); d.build(self.story)
        json.dump(self.exp, open("%s/expected/%s.json" % (OUT, self.name), "w"), ensure_ascii=False, indent=1)
# c01 English+Greek mixed
d = Doc("c01_mixed_en_el"); d.title("Mixed language service guide / Οδηγός υπηρεσιών δύο γλωσσών")
d.h(1, "1 Overview / Επισκόπηση"); d.p(para(WORDS_EN)); d.p(para(WORDS_EL))
d.h(2, "1.1 Greek requirements / Ελληνικές απαιτήσεις"); d.p("Η ομάδα πρέπει να καταγράφει κάθε απόφαση. The team must record every decision."); d.p(para(WORDS_EL, 4))
d.h(2, "1.2 English requirements"); d.p(para(WORDS_EN, 4)); d.build()
# c02 deep headings
d = Doc("c02_deep_headings"); d.title("Deeply structured specification")
for a in range(1, 4):
    d.h(1, "%d A very long first level heading that wraps over more than one line to test heading detection %d" % (a, a)); d.p(para(WORDS_EN))
    for b in range(1, 3):
        d.h(2, "%d.%d Second level heading" % (a, b)); d.p(para(WORDS_EN, 2))
        d.h(3, "%d.%d.1 Third level heading" % (a, b)); d.p(para(WORDS_EN, 2))
        d.h(4, "%d.%d.1.1 Fourth level heading" % (a, b)); d.p(para(WORDS_EN, 2))
d.build()
# c03 two columns
d = Doc("c03_two_column"); d.title("Two column bulletin")
for i in range(1, 7): d.h(2, "Item %d heading" % i); d.p(para(WORDS_EN, 5))
d.build(cols=2)
# c04 multipage table
d = Doc("c04_table_multipage"); d.title("Register of controls")
rows = [["Ref", "Control", "Owner", "Status"]] + [["C-%03d" % i, sent(WORDS_EN, 6).rstrip("."), random.choice(["Team A", "Team B", "Team C"]), random.choice(["Open", "Closed", "In review"])] for i in range(1, 71)]
d.table(rows, widths=[22 * mm, 80 * mm, 32 * mm, 28 * mm]); d.build()
# c05 merged cells
d = Doc("c05_table_merged"); d.title("Responsibility matrix")
rows = [["Area", "Q1 plan", "", "Notes"], ["Network", "Draft", "Final", "Shared"], ["Storage", "Draft", "Final", ""], ["Identity", "Draft", "Final", "Pending"]]
d.table(rows, widths=[35 * mm, 30 * mm, 30 * mm, 60 * mm], style=[("SPAN", (1, 0), (2, 0)), ("SPAN", (3, 1), (3, 2))], merged=[{"r": 0, "c": 1, "colspan": 2}, {"r": 1, "c": 3, "rowspan": 2}]); d.build()
# c06 images and diagram
im = PI.new("RGB", (900, 300), "#f4f7fb"); dr = ImageDraw.Draw(im)
for i in range(5): dr.rectangle([30 + i * 170, 90, 170 + i * 170, 210], outline="#1a5ea8", width=4, fill="#dbe8f7"); dr.text((60 + i * 170, 140), "Stage %d" % (i + 1), fill="#0b2a4a")
im.save(OUT + "/_img.png")
d = Doc("c06_images"); d.title("Process diagrams"); d.p(para(WORDS_EN)); d.story.append(Image(OUT + "/_img.png", width=150 * mm, height=50 * mm)); d.story.append(Paragraph("Figure 1: Delivery stages", CAP))
d.exp["units"].append({"kind": "image", "caption": "Figure 1: Delivery stages"}); d.p(para(WORDS_EN)); d.story.append(Image(OUT + "/_img.png", width=120 * mm, height=40 * mm)); d.story.append(Paragraph("Figure 2: Same stages, smaller", CAP))
d.exp["units"].append({"kind": "image", "caption": "Figure 2: Same stages, smaller"}); d.build()
# c07 footnotes and links
d = Doc("c07_footnotes_links"); d.title("Notes and references")
d.p("Open standards matter.1 Read more at the standards page and mail the team.", markup='Open standards matter.<super>1</super> Read more at <a href="https://example.org/standards" color="#1a5ea8">the standards page</a> and <a href="mailto:team@example.org" color="#1a5ea8">mail the team</a>.')
d.exp["units"].append({"kind": "link", "text": "the standards page", "href": "https://example.org/standards"}); d.exp["units"].append({"kind": "link", "text": "mail the team", "href": "mailto:team@example.org"})
d.p(para(WORDS_EN)); d.p("Second claim.2 See the register.", markup='Second claim.<super>2</super> See <a href="https://example.org/register" color="#1a5ea8">the register</a>.'); d.exp["units"].append({"kind": "link", "text": "the register", "href": "https://example.org/register"})
d.story.append(Spacer(1, 90 * mm))
d.story.append(Paragraph("1 Open standards are published specifications anyone may implement.", FN)); d.exp["units"].append({"kind": "footnote", "marker": "1", "text": "Open standards are published specifications anyone may implement."})
d.story.append(Paragraph("2 A register is the authoritative list of controls.", FN)); d.exp["units"].append({"kind": "footnote", "marker": "2", "text": "A register is the authoritative list of controls."}); d.build()
# c08 special characters
d = Doc("c08_special_chars"); d.title("Symbols and typography")
for t in ["Limits: x ≤ 10, y ≥ 5, tolerance ± 0,5 µm at 20 °C, price € 1.250 and § 4 ¶ 2.", "“Smart quotes”, ‘single’ and an ellipsis… plus an en–dash and em—dash.", "Ligatures: official, affluent, flow, first. Accents: café, naïve, Ελληνικά, ΆΈΉΊΌΎΏ, ὕδωρ.", "Non breaking space and a soft­hyphen in infrastructure."]: d.p(t)
d.build()
# c09 long (120 pages)
d = Doc("c09_long_120p"); d.title("Handbook of long documents")
for ch in range(1, 31):
    d.h(1, "Chapter %d title" % ch)
    for s in range(1, 4): d.h(2, "%d.%d Section" % (ch, s)); [d.p(para(WORDS_EN, 6)) for _ in range(6)]
d.build()
# c10 large (images, ~25 MB)
d = Doc("c10_large_file"); d.title("Large scan-free report with embedded photographs")
for i in range(12):
    n = PI.frombytes("RGB", (1400, 1000), os.urandom(1400 * 1000 * 3)); n.save("%s/_n%d.jpg" % (OUT, i), quality=97)
    d.p(sent(WORDS_EN, 12)); d.story.append(Image("%s/_n%d.jpg" % (OUT, i), width=120 * mm, height=85 * mm)); d.story.append(Paragraph("Figure %d: noise sample" % (i + 1), CAP)); d.exp["units"].append({"kind": "image", "caption": "Figure %d: noise sample" % (i + 1)})
d.build()
# c11 password protected, c12 corrupt
d = Doc("c11_password_protected"); d.title("Protected"); d.p(para(WORDS_EN)); d.build(encrypt=pdfencrypt.StandardEncryption("user-pass", ownerPassword="owner-pass")); d.exp["expect_reject"] = "ENCRYPTED"
json.dump({"name": "c11_password_protected", "expect_reject": "ENCRYPTED", "units": []}, open(OUT + "/expected/c11_password_protected.json", "w"))
raw = open(OUT + "/c01_mixed_en_el.pdf", "rb").read(); open(OUT + "/c12_corrupt_truncated.pdf", "wb").write(raw[: len(raw) // 2])
json.dump({"name": "c12_corrupt_truncated", "expect_reject": "CORRUPT_PDF", "units": []}, open(OUT + "/expected/c12_corrupt_truncated.json", "w"))
# c13 scanned: render a page to an image then embed (no text layer)
from reportlab.pdfgen import canvas
im = PI.new("L", (1240, 1754), 255); dr = ImageDraw.Draw(im)
from PIL import ImageFont
f = ImageFont.truetype(FD + "LiberationSans-Regular.ttf", 36)
for i in range(18): dr.text((120, 140 + i * 70), "Scanned line %d of an image-only page without a text layer" % i, fill=0, font=f)
im.save(OUT + "/_scan.png"); c = canvas.Canvas(OUT + "/c13_scanned_image_only.pdf", pagesize=A4); c.drawImage(OUT + "/_scan.png", 0, 0, A4[0], A4[1]); c.save()
json.dump({"name": "c13_scanned_image_only", "expect_reject": "OCR_UNAVAILABLE", "units": []}, open(OUT + "/expected/c13_scanned_image_only.json", "w"))
for f in os.listdir(OUT):
    if f.startswith("_"): os.unlink(os.path.join(OUT, f))
print("corpus written to", OUT)
