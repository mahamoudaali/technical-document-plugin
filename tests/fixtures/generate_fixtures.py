#!/usr/bin/env python3
"""Generate synthetic, non-sensitive PDF fixtures (English, Greek, scanned, invalid).
All text is original synthetic content written for testing; nothing is copied from a real document.
Usage: python3 generate_fixtures.py <output_dir>
"""
import os, sys, io
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle
from reportlab.lib.units import mm
from reportlab.lib import colors
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import (BaseDocTemplate, PageTemplate, Frame, Paragraph, Spacer, Table,
                                TableStyle, Image, PageBreak, ListFlowable, ListItem, KeepTogether)
from PIL import Image as PILImage, ImageDraw

FD = "/usr/share/fonts/truetype/liberation/"
pdfmetrics.registerFont(TTFont("DV", FD + "LiberationSans-Regular.ttf"))
pdfmetrics.registerFont(TTFont("DV-B", FD + "LiberationSans-Bold.ttf"))
pdfmetrics.registerFont(TTFont("DV-I", FD + "LiberationSans-Italic.ttf"))
pdfmetrics.registerFont(TTFont("DV-BI", FD + "LiberationSans-BoldItalic.ttf"))
pdfmetrics.registerFontFamily("DV", normal="DV", bold="DV-B", italic="DV-I", boldItalic="DV-BI")

CONTENT = {
 "en": dict(
  running="Sample Technical Guidelines for Service Teams", page="Page", of="of",
  title="Sample Technical Guidelines for Service Teams",
  desc="Synthetic technical guidelines used to test automated PDF conversion.",
  version="Version 1.0",
  toc_title="Table of contents",
  h=[("1","Introduction"),("2","How to use this guide"),("3","Technology Selection"),
     ("4","Source Code and Dependency Management"),("4.1","Source Code Ownership and Delivery"),
     ("4.2","External Packages"),("4.3","Dependency Management and Security Scanning"),("5","URL Standards"),("5.1","Naming Conventions")],
  p_intro=["This guide explains how teams select technology, manage source code and publish services. It is a synthetic document created only for automated testing of the converter.",
           "Teams should read the guide from the start. Each section builds on the previous one, and decisions are recorded so that they can be reviewed later."],
  p_how=["Use the numbered sections as a checklist. Where a section contains a table, the table lists the required evidence for each step.",
         "For more information visit the <a href=\"https://example.org/standards\" color=\"#1a5ea8\">example standards page</a> before you begin."],
  list_title="Teams must:", bullets=["record every technology decision","review dependencies every month","publish the source code under an open licence"],
  steps_title="The delivery steps are:", steps=["Plan the work","Build the service","Test the service","Release the service"],
  p_tech=["Technology choices should favour open standards.<super>1</super> Avoid proprietary lock-in unless the decision is justified and documented.",
          "The table below summarises the selection criteria."],
  tbl_head=["Criterion","Requirement","Evidence"],
  tbl_rows=[["Openness","Open standards preferred","Decision record"],["Security","Supported and patched","Scan report"],["Cost","Total cost understood","Business case"]],
  tbl_cap="Table 1: Selection criteria",
  fig_cap="Figure 1: Delivery pipeline overview",
  p_src=["Source code is owned by the service owner and delivered through a shared repository."],
  p_41=["Every repository must name an owner. Ownership is reviewed whenever a team changes, and handover notes are stored alongside the code."],
  p_42=["External packages must be pinned to exact versions. Packages without maintenance for twelve months must be replaced or adopted by the team, ensuring that long-term mainten-ance is possible."],
  p_43=["Dependencies are scanned on every change. High severity findings block the release until they are resolved or formally accepted."],
  p_url=["Public services use stable, human-readable addresses."],
  p_51=["Use lowercase words separated by hyphens. Do not include dates or version numbers in the address of a current service."],
  fn="1  Open standards are published specifications that anyone can implement without fees.",
 ),
 "el": dict(
  running="Δείγμα Τεχνικών Οδηγιών για Ομάδες Υπηρεσιών", page="Σελίδα", of="από",
  title="Δείγμα Τεχνικών Οδηγιών για Ομάδες Υπηρεσιών",
  desc="Συνθετικές τεχνικές οδηγίες για τη δοκιμή της αυτόματης μετατροπής PDF.",
  version="Έκδοση 1.0",
  toc_title="Πίνακας περιεχομένων",
  h=[("1","Εισαγωγή"),("2","Πώς να χρησιμοποιήσετε τον οδηγό"),("3","Επιλογή τεχνολογίας"),
     ("4","Διαχείριση πηγαίου κώδικα και εξαρτήσεων"),("4.1","Κυριότητα και παράδοση πηγαίου κώδικα"),
     ("4.2","Εξωτερικά πακέτα"),("4.3","Διαχείριση εξαρτήσεων και έλεγχος ασφάλειας"),("5","Πρότυπα διευθύνσεων URL"),("5.1","Κανόνες ονοματοδοσίας")],
  p_intro=["Ο οδηγός αυτός εξηγεί πώς οι ομάδες επιλέγουν τεχνολογία, διαχειρίζονται τον πηγαίο κώδικα και δημοσιεύουν υπηρεσίες. Πρόκειται για συνθετικό έγγραφο που δημιουργήθηκε μόνο για αυτόματες δοκιμές.",
           "Οι ομάδες πρέπει να διαβάζουν τον οδηγό από την αρχή. Κάθε ενότητα βασίζεται στην προηγούμενη και οι αποφάσεις καταγράφονται."],
  p_how=["Χρησιμοποιήστε τις αριθμημένες ενότητες ως λίστα ελέγχου. Όπου υπάρχει πίνακας, αυτός απαριθμεί τα απαιτούμενα τεκμήρια.",
         "Για περισσότερες πληροφορίες επισκεφθείτε τη <a href=\"https://example.org/standards\" color=\"#1a5ea8\">σελίδα προτύπων</a> πριν ξεκινήσετε."],
  list_title="Οι ομάδες πρέπει να:", bullets=["καταγράφουν κάθε τεχνολογική απόφαση","ελέγχουν τις εξαρτήσεις κάθε μήνα","δημοσιεύουν τον πηγαίο κώδικα με ανοικτή άδεια"],
  steps_title="Τα βήματα παράδοσης είναι:", steps=["Σχεδιασμός της εργασίας","Ανάπτυξη της υπηρεσίας","Δοκιμή της υπηρεσίας","Διάθεση της υπηρεσίας"],
  p_tech=["Οι τεχνολογικές επιλογές πρέπει να προτιμούν ανοικτά πρότυπα.<super>1</super> Αποφύγετε την εξάρτηση από ιδιόκτητες λύσεις εκτός αν η απόφαση τεκμηριώνεται.",
          "Ο παρακάτω πίνακας συνοψίζει τα κριτήρια επιλογής."],
  tbl_head=["Κριτήριο","Απαίτηση","Τεκμήριο"],
  tbl_rows=[["Ανοικτότητα","Προτιμώνται ανοικτά πρότυπα","Αρχείο απόφασης"],["Ασφάλεια","Υποστηριζόμενο και ενημερωμένο","Αναφορά ελέγχου"],["Κόστος","Κατανοητό συνολικό κόστος","Επιχειρηματική μελέτη"]],
  tbl_cap="Πίνακας 1: Κριτήρια επιλογής",
  fig_cap="Εικόνα 1: Επισκόπηση της διαδικασίας παράδοσης",
  p_src=["Ο πηγαίος κώδικας ανήκει στον υπεύθυνο της υπηρεσίας και παραδίδεται μέσω κοινού αποθετηρίου."],
  p_41=["Κάθε αποθετήριο πρέπει να έχει ορισμένο υπεύθυνο. Η κυριότητα επανεξετάζεται όταν αλλάζει η ομάδα."],
  p_42=["Τα εξωτερικά πακέτα πρέπει να καθορίζονται σε συγκεκριμένες εκδόσεις. Πακέτα χωρίς συντήρηση για δώδεκα μήνες πρέπει να αντικαθίστανται."],
  p_43=["Οι εξαρτήσεις ελέγχονται σε κάθε αλλαγή. Ευρήματα υψηλής σοβαρότητας μπλοκάρουν τη διάθεση."],
  p_url=["Οι δημόσιες υπηρεσίες χρησιμοποιούν σταθερές, ευανάγνωστες διευθύνσεις."],
  p_51=["Χρησιμοποιήστε πεζά γράμματα χωρισμένα με παύλες. Μην συμπεριλαμβάνετε ημερομηνίες στη διεύθυνση."],
  fn="1  Τα ανοικτά πρότυπα είναι δημόσιες προδιαγραφές που μπορεί να υλοποιήσει οποιοσδήποτε χωρίς τέλη.",
 )}

def make_figure(path, label):
    im = PILImage.new("RGB", (900, 360), (237, 241, 245))
    d = ImageDraw.Draw(im)
    for i, x in enumerate((40, 250, 460, 670)):
        d.rectangle([x, 120, x + 190, 240], outline=(47, 88, 112), width=5, fill=(255, 255, 255))
        d.text((x + 70, 170), f"Step {i+1}", fill=(33, 37, 41))
        if i < 3: d.line([x + 190, 180, x + 210, 180], fill=(245, 166, 35), width=6)
    im.save(path)

def build(lang, out, version="1.0", with_toc=True, tweak=False, pages_extra=0, with_header_footer=True):
    c = CONTENT[lang]
    fb, fn_, fi = ("DV-B", "DV", "DV-I")
    base = ParagraphStyle("b", fontName=fn_, fontSize=10.5, leading=15, spaceAfter=7)
    st = dict(
      title=ParagraphStyle("t", parent=base, fontName=fb, fontSize=24, leading=30, spaceAfter=10),
      desc=ParagraphStyle("d", parent=base, fontName=fi, fontSize=12, leading=17, spaceAfter=6),
      ver=ParagraphStyle("v", parent=base, fontSize=11, spaceAfter=16),
      h1=ParagraphStyle("h1", parent=base, fontName=fb, fontSize=17, leading=22, spaceBefore=12, spaceAfter=8),
      h2=ParagraphStyle("h2", parent=base, fontName=fb, fontSize=13.5, leading=18, spaceBefore=9, spaceAfter=6),
      cap=ParagraphStyle("c", parent=base, fontName=fi, fontSize=9.5, leading=13, spaceAfter=10),
      toc=ParagraphStyle("toc", parent=base, fontSize=10.5, leading=15, spaceAfter=2))
    fig = os.path.join(os.path.dirname(out), "_fig.png"); make_figure(fig, lang)
    ver_txt = c["version"].replace("1.0", version)
    def deco(canv, doc):
        canv.saveState()
        if with_header_footer:
            canv.setFont(fn_, 8.5); canv.setFillColor(colors.HexColor("#555555"))
            canv.drawString(20*mm, A4[1]-12*mm, c["running"])
            canv.drawRightString(A4[0]-20*mm, 12*mm, f'{c["page"]} {doc.page} {c["of"]} {{TOTAL}}')
            canv.setStrokeColor(colors.HexColor("#999999")); canv.line(20*mm, A4[1]-14*mm, A4[0]-20*mm, A4[1]-14*mm)
        if doc.page == 3:   # footnote on the page that carries the marker
            canv.setFont(fn_, 8); canv.setFillColor(colors.black)
            canv.line(20*mm, 30*mm, 60*mm, 30*mm)
            canv.drawString(20*mm, 26*mm, c["fn"])
        canv.restoreState()
    doc = BaseDocTemplate(out, pagesize=A4, leftMargin=20*mm, rightMargin=20*mm, topMargin=22*mm, bottomMargin=32*mm,
                          title=c["title"], author="Synthetic Fixture Generator", lang=lang)
    doc.addPageTemplates([PageTemplate(id="p", frames=[Frame(20*mm, 32*mm, A4[0]-40*mm, A4[1]-54*mm, id="f")], onPage=deco)])
    S = []
    S += [Paragraph(c["title"], st["title"]), Paragraph(c["desc"], st["desc"]), Paragraph(ver_txt, st["ver"])]
    if with_toc:
        S.append(Paragraph(c["toc_title"], st["h2"]))
        for n, t in c["h"]:
            S.append(Paragraph(f'{n} {t} {"." * 30} {2 + (int(n.split(".")[0]) // 2)}', st["toc"]))
        S.append(PageBreak())
    H = lambda n, t: Paragraph(f"{n} {t}", st["h1"] if "." not in n else st["h2"])
    hs = dict(c["h"])
    S += [H("1", hs["1"])] + [Paragraph(p, base) for p in c["p_intro"]]
    S += [H("2", hs["2"])] + [Paragraph(p, base) for p in c["p_how"]]
    S += [Paragraph(c["list_title"], base),
          ListFlowable([ListItem(Paragraph(b, base)) for b in c["bullets"]], bulletType="bullet", start="•", leftIndent=14)]
    S += [Paragraph(c["steps_title"], base),
          ListFlowable([ListItem(Paragraph(b, base)) for b in c["steps"]], bulletType="1", leftIndent=16)]
    S.append(PageBreak())
    S += [H("3", hs["3"])] + [Paragraph(p, base) for p in c["p_tech"]]
    S.append(Paragraph(c["tbl_cap"], st["cap"]))
    t = Table([c["tbl_head"]] + c["tbl_rows"], colWidths=[45*mm, 65*mm, 60*mm])
    t.setStyle(TableStyle([("FONT", (0,0), (-1,0), fb, 10), ("FONT", (0,1), (-1,-1), fn_, 10),
                           ("GRID", (0,0), (-1,-1), 0.6, colors.black), ("BACKGROUND", (0,0), (-1,0), colors.HexColor("#edf1f5")),
                           ("VALIGN", (0,0), (-1,-1), "MIDDLE"), ("TOPPADDING", (0,0), (-1,-1), 5), ("BOTTOMPADDING", (0,0), (-1,-1), 5)]))
    S += [t, Spacer(1, 12), Image(fig, width=150*mm, height=60*mm), Paragraph(c["fig_cap"], st["cap"])]
    S.append(PageBreak())
    S += [H("4", hs["4"])] + [Paragraph(p, base) for p in c["p_src"]]
    S += [H("4.1", hs["4.1"])] + [Paragraph(p, base) for p in c["p_41"]]
    S += [H("4.2", hs["4.2"])] + [Paragraph(p + (" Updated in this revision." if tweak and lang=='en' else ""), base) for p in c["p_42"]]
    S += [H("4.3", hs["4.3"])] + [Paragraph(p, base) for p in c["p_43"]]
    S.append(PageBreak())
    S += [H("5", hs["5"])] + [Paragraph(p, base) for p in c["p_url"]]
    S += [H("5.1", hs["5.1"])] + [Paragraph(p, base) for p in c["p_51"]]
    for i in range(pages_extra):
        S += [PageBreak(), H("6", "Appendix %d" % (i+1))] + [Paragraph(c["p_intro"][0], base)] * 12
    doc.build(list(S))
    return doc.page

def rasterize(src_pdf, dst_pdf, scale=2.0):
    import pypdfium2 as pdfium
    pdf = pdfium.PdfDocument(src_pdf)
    imgs = []
    for i in range(len(pdf)):
        imgs.append(pdf[i].render(scale=scale).to_pil().convert("RGB"))
    imgs[0].save(dst_pdf, "PDF", save_all=True, append_images=imgs[1:], resolution=72*scale)

def main(outdir):
    os.makedirs(outdir, exist_ok=True)
    import re
    # patch drawRightString to substitute a computed total: build twice
    import reportlab.pdfgen.canvas as cv
    for lang in ("en", "el"):
        for name, kw in ((f"guidelines_{lang}.pdf", {}),):
            p = os.path.join(outdir, name)
            for total in (0, 1):
                tot = {"n": "?"}
                orig = cv.Canvas.drawRightString
                def patched(self, x, y, text, *a, _t=tot, _o=orig, **k):
                    return _o(self, x, y, text.replace("{TOTAL}", str(_t["n"])), *a, **k)
                cv.Canvas.drawRightString = patched
                try:
                    n = build(lang, p, **kw); tot["n"] = n
                    if total == 1: build(lang, p, **kw)
                finally:
                    cv.Canvas.drawRightString = orig
    # v2 of the English document (new version, tweaked text, version 1.1)
    build("en", os.path.join(outdir, "guidelines_en_v2.pdf"), version="1.1", tweak=True)
    build("el", os.path.join(outdir, "guidelines_el_v2.pdf"), version="1.1", tweak=False)
    build("en", os.path.join(outdir, "guidelines_en_notoc_nohf.pdf"), with_toc=False, with_header_footer=False)
    build("en", os.path.join(outdir, "guidelines_en_long.pdf"), pages_extra=40)
    rasterize(os.path.join(outdir, "guidelines_en.pdf"), os.path.join(outdir, "scanned_en.pdf"))
    rasterize(os.path.join(outdir, "guidelines_el.pdf"), os.path.join(outdir, "scanned_el.pdf"))
    # invalid inputs
    open(os.path.join(outdir, "not_a_pdf.pdf"), "w").write("This is plain text pretending to be a PDF.\n")
    good = open(os.path.join(outdir, "guidelines_en.pdf"), "rb").read()
    open(os.path.join(outdir, "truncated.pdf"), "wb").write(good[: len(good) // 3])
    open(os.path.join(outdir, "polyglot_script.pdf"), "wb").write(b"<?php echo 1; ?>" + good)
    open(os.path.join(outdir, "image_as_pdf.pdf"), "wb").write(open(os.path.join(outdir, "_fig.png"), "rb").read())
    from pypdf import PdfReader, PdfWriter
    r = PdfReader(os.path.join(outdir, "guidelines_en.pdf")); w = PdfWriter()
    for pg in r.pages: w.add_page(pg)
    w.encrypt("secret", "owner"); w.write(os.path.join(outdir, "encrypted.pdf"))
    r = PdfReader(os.path.join(outdir, "guidelines_en.pdf")); w = PdfWriter()
    for pg in r.pages: w.add_page(pg)
    w.add_js("app.alert('x');"); w.write(os.path.join(outdir, "javascript.pdf"))
    for f in os.listdir(outdir):
        if f.startswith("_"): os.remove(os.path.join(outdir, f))
    print("fixtures:", sorted(os.listdir(outdir)))

if __name__ == "__main__":
    main(sys.argv[1])
