#!/usr/bin/env python3
"""Synthetic Greek PDF for three layouts met in official documents: a letterhead above the title, contents entries that
run over two lines, and long tables in small print below a bold label. Fictional text. usage: generate_letterhead.py OUTPUT.pdf"""
import sys
from reportlab.lib.pagesizes import A4
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen import canvas

DIR = '/usr/share/fonts/truetype/dejavu/'
pdfmetrics.registerFont(TTFont('S', DIR + 'DejaVuSans.ttf'))
pdfmetrics.registerFont(TTFont('B', DIR + 'DejaVuSans-Bold.ttf'))
W, H = A4
c = canvas.Canvas(sys.argv[1], pagesize=A4, invariant=1)


def line(y, text, font='S', size=11, x=70, centre=False):
    c.setFont(font, size)
    (c.drawCentredString(W / 2, H - y, text) if centre else c.drawString(x, H - y, text))


line(100, 'ΚΥΠΡΙΑΚΗ ΔΗΜΟΚΡΑΤΙΑ', 'B', 12, centre=True)
line(116, 'ΥΠΟΥΡΓΕΙΟ ΠΑΡΑΔΕΙΓΜΑΤΩΝ', 'B', 12, centre=True)
line(260, 'ΚΩΔΙΚΑΣ ΠΡΑΚΤΙΚΗΣ ΓΙΑ ΤΗ ΧΡΗΣΗ ΤΩΝ ΚΗΠΩΝ', 'B', 14, centre=True)
line(420, 'Σεπτέμβριος 2025', 'B', 11, centre=True)
c.showPage()
line(90, 'Περιεχόμενα', 'B', 13)
dots = '.' * 60
for y, t in ((120, f'1. Εισαγωγή {dots} 3'), (140, f'2. Κανόνες χρήσης {dots} 3'), (160, 'Παράρτημα Ι - Συχνές ερωτήσεις για τους επισκέπτες και τις ομάδες /'), (174, f'πρακτικές συμβουλές {dots} 4'), (194, f'Παράρτημα ΙΙ - Στοιχεία επικοινωνίας {dots} 5')):
    line(y, t, size=10)
c.showPage()
text = ['Οι κήποι είναι ανοικτοί σε όλους τους κατοίκους και τους επισκέπτες.', 'Η χρήση τους γίνεται με σεβασμό προς τα φυτά και τους άλλους.', 'Οι ομάδες ενημερώνουν τον υπεύθυνο πριν από κάθε επίσκεψη.']
y = 90
for head in ('1. Εισαγωγή', '2. Κανόνες χρήσης'):
    line(y, head, 'B', 11); y += 26
    for _ in range(5):
        for t in text:
            line(y, t); y += 14
        y += 10
    y += 14
c.showPage()
for head in ('Παράρτημα Ι - Συχνές ερωτήσεις', 'Παράρτημα ΙΙ - Στοιχεία επικοινωνίας'):
    line(90, head, 'B', 11)
    line(112, text[0]); line(130, 'ΖΩΝΕΣ ΚΑΙ ΥΠΕΥΘΥΝΟΙ', 'B', 11)
    top, rows = 140, 60
    for k in range(rows + 1):
        c.line(70, H - top - k * 9.5, 520, H - top - k * 9.5)
    for x in (70, 220, 370, 520):
        c.line(x, H - top, x, H - top - rows * 9.5)
    for k in range(rows):
        for n, x in enumerate((74, 224, 374)):
            line(top + k * 9.5 + 7.4, ('Κήπος', 'Ώρες λειτουργίας', 'Υπεύθυνος')[n] + ('' if not k else f' αριθμός {k}, ζώνη {n + 1}'), 'B' if not k else 'S', 6.5, x)
    c.showPage()
c.save()
