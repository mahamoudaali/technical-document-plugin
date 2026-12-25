#!/usr/bin/env python3
"""Builds the editor guides as DOCX and tagged PDF from the text files in en/ and el/.

usage: python3 docs/guides/source/build.py          (needs python-docx, pypdf and LibreOffice)

Markup: "= title", "~ subtitle", "# " and "## " headings, "1. " steps, "- " bullets, "> " expected result, "! " warning,
"[ ] " tick box, "| a | b |" table (first row is the header, unless a cell is empty), "![name] description | caption".
"""
import datetime, os, re, subprocess, sys, tempfile
from docx import Document
from docx.enum.text import WD_ALIGN_PARAGRAPH, WD_TAB_ALIGNMENT, WD_TAB_LEADER
from docx.image.image import Image
from docx.oxml import OxmlElement, parse_xml
from docx.oxml.ns import nsdecls, qn
from docx.shared import Emu, Mm, Pt, RGBColor
from pypdf import PdfReader

HERE = os.path.dirname(os.path.abspath(__file__))
VERSION, DATE = '1.1', datetime.date(2026, 12, 24)
FONT, DARK, RED, GREEN = 'Arial', RGBColor(0x1F, 0x3A, 0x5F), RGBColor(0x9C, 0x1C, 0x16), RGBColor(0x1E, 0x5B, 0x3A)
WIDTH = Mm(210 - 2 * 22)
W = {
    'en': dict(lang='en-GB', toc='Contents', fig='Figure', note='Important: ', res='Result: ', page='Page', of='of', ver='Version', control='Document control',
               rows=[('Version', 'Date', 'Status', 'Change'), (VERSION, '24/12/2026', 'Draft for user acceptance testing', 'For 1.3.0-rc4: a change after the heading confirmation cancels it')],
               owner=[('Applies to', 'Technical Document Publisher 1.3.0'), ('Owner', 'To be named by the organisation'), ('Next review', 'After user acceptance testing, and after every change to the screens')], cols=('Item', 'Value')),
    'el': dict(lang='el-GR', toc='Περιεχόμενα', fig='Εικόνα', note='Προσοχή: ', res='Αποτέλεσμα: ', page='Σελίδα', of='από', ver='Έκδοση', control='Στοιχεία του εγγράφου',
               rows=[('Έκδοση', 'Ημερομηνία', 'Κατάσταση', 'Αλλαγή'), (VERSION, '24/12/2026', 'Προσχέδιο για δοκιμή αποδοχής από χρήστες', 'Για την 1.3.0-rc4: μια αλλαγή μετά την επιβεβαίωση των επικεφαλίδων την ακυρώνει')],
               owner=[('Αφορά', 'Technical Document Publisher 1.3.0'), ('Υπεύθυνος', 'Ορίζεται από τον οργανισμό'), ('Επόμενος έλεγχος', 'Μετά τη δοκιμή αποδοχής και μετά από κάθε αλλαγή στις οθόνες')], cols=('Στοιχείο', 'Τιμή')),
}
NAMES = {
    'en': {'user-guide': 'Content-Editor-User-Guide', 'quick-reference': 'Quick-Reference', 'troubleshooting': 'Troubleshooting-and-FAQ', 'checklist': 'Pre-publication-Checklist'},
    'el': {'user-guide': 'Odigos-Syntakti', 'quick-reference': 'Syntomos-Odigos', 'troubleshooting': 'Provlimata-kai-Erotiseis', 'checklist': 'Lista-Elegchou'},
}


def el(tag, **attrs):
    e = OxmlElement(tag)
    for k, v in attrs.items():
        e.set(qn('w:' + k), str(v))
    return e


class Guide:
    def __init__(self, lang, name, pages):
        self.t, self.lang, self.name, self.pages = W[lang], lang, name, pages or {}
        self.full = name == 'user-guide'
        self.small = name in ('quick-reference', 'checklist')
        self.d = Document()
        self.fig = self.sec = self.sub = self.mark = 0
        self.steps = None
        self.heads = []
        self.setup()

    def setup(self):
        d, s = self.d, self.d.sections[0]
        s.page_width, s.page_height = Mm(210), Mm(297)
        s.left_margin = s.right_margin = Mm(22)
        s.top_margin, s.bottom_margin = (Mm(18), Mm(17)) if self.small else (Mm(22), Mm(20))
        size = 11
        n = d.styles['Normal']
        n.font.size = Pt(size)
        n.paragraph_format.space_after = Pt(3 if self.small else 6)
        n.paragraph_format.line_spacing = 1.05 if self.small else 1.15
        for name, pt, before, after in (('Title', 24, 0, 4), ('Subtitle', 13, 0, 10), ('Heading 1', 14 if self.small else 18, 9 if self.small else 20, 4 if self.small else 8), ('Heading 2', 13, 12, 4), ('Caption', 10, 2, 10), ('List Number', size, 0, 3), ('List Bullet', size, 0, 3)):
            st = d.styles[name]
            st.font.size, st.font.italic = Pt(pt), False
            st.font.bold = name in ('Title', 'Heading 1', 'Heading 2')
            st.font.color.rgb = DARK if st.font.bold else RGBColor(0x33, 0x33, 0x33)
            st.paragraph_format.space_before, st.paragraph_format.space_after = Pt(before), Pt(after)
            st.paragraph_format.keep_with_next = name.startswith('Heading')
            for b in st.element.xpath('.//w:pBdr'):
                b.getparent().remove(b)
        for name in ('Normal', 'Title', 'Subtitle', 'Heading 1', 'Heading 2', 'Caption', 'List Number', 'List Bullet'):
            rpr = d.styles[name].element.get_or_add_rPr()
            for f in rpr.findall(qn('w:rFonts')):
                rpr.remove(f)
            rpr.insert(0, el('w:rFonts', ascii=FONT, hAnsi=FONT, cs=FONT, eastAsia=FONT))
        for lang in d.styles.element.xpath('.//w:lang'):
            lang.set(qn('w:val'), self.t['lang'])
        num = d.part.numbering_part.element
        num.insert(0, parse_xml(f'<w:abstractNum {nsdecls("w")} w:abstractNumId="90"><w:multiLevelType w:val="singleLevel"/><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="454" w:hanging="454"/></w:pPr><w:rPr><w:b/></w:rPr></w:lvl></w:abstractNum>'))
        for tabs in d.styles['Footer'].element.xpath('.//w:tabs'):
            tabs.getparent().remove(tabs)
        for zoom in d.settings.element.findall(qn('w:zoom')):
            zoom.set(qn('w:percent'), '100')
        p = s.footer.paragraphs[0]
        p.paragraph_format.tab_stops.add_tab_stop(WIDTH, WD_TAB_ALIGNMENT.RIGHT)
        self.foot = p

    def text(self, p, s, color=None):
        for i, part in enumerate(re.split(r'\*\*(.+?)\*\*', s)):
            if part:
                r = p.add_run(part)
                r.bold = bool(i % 2) or None
                if color:
                    r.font.color.rgb = color
        return p

    def field(self, p, code, shown):
        for kind in ('begin', None, 'separate', 'text', 'end'):
            r = p.add_run()
            if kind is None:
                t = el('w:instrText')
                t.set(qn('xml:space'), 'preserve')
                t.text = f' {code} '
                r._r.append(t)
            elif kind == 'text':
                r.text = shown
            else:
                r._r.append(el('w:fldChar', fldCharType=kind))

    def footer(self, title):
        t, p = self.t, self.foot
        p.add_run(f"{title} · {t['ver']} {VERSION}\t{t['page']} ")
        self.field(p, 'PAGE', '1')
        p.add_run(f" {t['of']} ")
        self.field(p, 'NUMPAGES', '1')
        for r in p.runs:
            r.font.size = Pt(9)

    def heading(self, s, level):
        if level == 1:
            self.sec, self.sub = self.sec + 1, 0
            label = f'{self.sec}. {s}' if self.full else s
        else:
            self.sub += 1
            label = f'{self.sec}.{self.sub} {s}' if self.full else s
        h = self.d.add_heading(label, level)
        self.mark += 1
        name = f'_Toc{9000 + self.mark}'
        h._p.insert(1, el('w:bookmarkStart', id=self.mark, name=name))
        h._p.append(el('w:bookmarkEnd', id=self.mark))
        self.heads.append((level, label, name))

    def step(self, s, n):
        if n == 1 or self.steps is None:
            num = self.d.part.numbering_part.element
            nid = 100 + len(num.findall(qn('w:num')))
            num.append(parse_xml(f'<w:num {nsdecls("w")} w:numId="{nid}"><w:abstractNumId w:val="90"/><w:lvlOverride w:ilvl="0"><w:startOverride w:val="{n}"/></w:lvlOverride></w:num>'))
            self.steps = nid
        p = self.text(self.d.add_paragraph(style='List Number'), s)
        ppr = p._p.get_or_add_pPr()
        ppr.append(parse_xml(f'<w:numPr {nsdecls("w")}><w:ilvl w:val="0"/><w:numId w:val="{self.steps}"/></w:numPr>'))

    def box(self, label, s, color, fill):
        p = self.d.add_paragraph()
        r = p.add_run(label)
        r.bold, r.font.color.rgb = True, color
        self.text(p, s)
        p.paragraph_format.left_indent = p.paragraph_format.right_indent = Mm(3)
        p.paragraph_format.space_before, p.paragraph_format.space_after = Pt(6), Pt(8)
        p.paragraph_format.keep_together = True
        ppr = p._p.get_or_add_pPr()
        ppr.append(parse_xml(f'<w:pBdr {nsdecls("w")}><w:left w:val="single" w:sz="24" w:space="6" w:color="{color}"/></w:pBdr>'))
        ppr.append(el('w:shd', val='clear', color='auto', fill=fill))

    def picture(self, name, alt, caption):
        path = os.path.join(HERE, '..', 'images', self.lang, name + '.png')
        img = Image.from_file(path)
        natural = img.px_width / 2 / 96 * 25.4  # taken at twice the size of the screen
        w = min(WIDTH, Mm(natural))
        h = w * img.px_height / img.px_width
        if h > Mm(125):
            w, h = w * Mm(125) / h, Mm(125)
        p = self.d.add_paragraph()
        p.paragraph_format.keep_with_next = True
        p.paragraph_format.space_before, p.paragraph_format.space_after = Pt(6), Pt(2)
        shape = p.add_run().add_picture(path, width=Emu(int(w)))
        shape._inline.docPr.set('descr', alt)
        shape._inline.docPr.set('title', caption)
        self.fig += 1
        self.d.add_paragraph(f"{self.t['fig']} {self.fig}. {caption}", style='Caption')

    def table(self, rows, widths=None):
        rows = [list(r) for r in rows]
        n = len(rows[0])
        head = '' not in rows[0]
        tb = self.d.add_table(rows=0, cols=n)
        tb.style = 'Table Grid'
        tb.autofit = False
        share = widths or {2: (0.34, 0.66), 3: (0.38, 0.26, 0.36), 4: (0.13, 0.18, 0.41, 0.28)}[n]
        if not widths and n == 2 and all(len(r[0]) < 12 for r in rows):
            share = (0.2, 0.8)
        if self.name == 'quick-reference':
            share = (0.5, 0.5)
        for g, x in zip(tb._tbl.tblGrid.findall(qn('w:gridCol')), share):
            g.set(qn('w:w'), str(int(WIDTH * x / 635)))
        for i, r in enumerate(rows):
            row = tb.add_row()
            row._tr.get_or_add_trPr().append(el('w:cantSplit'))
            if head and i == 0:
                row._tr.trPr.append(el('w:tblHeader'))
            for j, s in enumerate(r):
                c = row.cells[j]
                c.width = Emu(int(WIDTH * share[j]))
                p = c.paragraphs[0]
                p.paragraph_format.space_before = p.paragraph_format.space_after = Pt(3)
                self.text(p, s)
                if head and i == 0 or not head and j == 0:
                    for run in p.runs:
                        run.bold = True
                    c._tc.get_or_add_tcPr().append(el('w:shd', val='clear', color='auto', fill='E4EBF3'))
        self.d.add_paragraph().paragraph_format.space_after = Pt(2)

    def contents(self, heads):
        """A real Word contents field that already holds the entries and page numbers of the PDF, so nothing has to be updated first."""
        h = self.d.add_paragraph()
        r = h.add_run(self.t['toc'])
        r.bold, r.font.size, r.font.color.rgb = True, Pt(18), DARK
        h.paragraph_format.space_after = Pt(6)
        for i, (level, label, name) in enumerate(heads):
            p = self.d.add_paragraph()
            p.paragraph_format.left_indent = Mm(6 * (level - 1))
            p.paragraph_format.space_after = Pt(1.5 if level == 2 else 3)
            p.paragraph_format.space_before = Pt(0)
            p.paragraph_format.line_spacing = 1
            p.paragraph_format.tab_stops.add_tab_stop(WIDTH, WD_TAB_ALIGNMENT.RIGHT, WD_TAB_LEADER.DOTS)
            if i == 0:
                for kind, code in (('begin', None), (None, ' TOC \\o "1-2" \\h \\z \\u '), ('separate', None)):
                    run = p.add_run()
                    if kind:
                        run._r.append(el('w:fldChar', fldCharType=kind))
                    else:
                        t = el('w:instrText')
                        t.set(qn('xml:space'), 'preserve')
                        t.text = code
                        run._r.append(t)
            link = el('w:hyperlink', anchor=name, history='1')
            run = p.add_run(f'{label}\t{self.pages.get(label, 0)}')
            run.font.size = Pt(11 if level == 1 else 10.5)
            link.append(run._r)
            p._p.append(link)
        p.add_run()._r.append(el('w:fldChar', fldCharType='end'))

    def build(self, out):
        lines = open(os.path.join(HERE, self.lang, self.name + '.md'), encoding='utf-8').read().splitlines()
        title, sub = lines[0][2:], lines[1][2:]
        self.title = title
        c = self.d.core_properties
        c.title, c.subject, c.language, c.author, c.comments = title, sub, self.t['lang'], 'Technical Document Publisher', ''
        c.created = c.modified = datetime.datetime(2026, 12, 24)
        self.footer(title)
        self.d.add_paragraph(title, style='Title')
        self.d.add_paragraph(sub, style='Subtitle')
        if not self.small:
            if self.full:
                p = self.d.add_paragraph()
                p.add_run(self.t['control']).bold = True
            self.table(self.t['rows'])
            if self.full:
                self.table([self.t['cols']] + self.t['owner'], (0.3, 0.7))
                self.d.add_page_break()
                n = [0, 0]
                heads = []
                for i, l in enumerate(x for x in lines if x.startswith('#')):
                    level = 2 if l.startswith('## ') else 1
                    n = [n[0] + 1, 0] if level == 1 else [n[0], n[1] + 1]
                    heads.append((level, (f'{n[0]}. ' if level == 1 else f'{n[0]}.{n[1]} ') + l.lstrip('# '), f'_Toc{9001 + i}'))
                self.contents(heads)
                self.d.add_page_break()
        rows = []
        for l in lines[2:] + ['']:
            if l.startswith('![') and self.d.paragraphs:
                self.d.paragraphs[-1].paragraph_format.keep_with_next = True  # the sentence that introduces a picture stays with it
            if rows and not l.startswith('|'):
                self.table(rows)
                rows = []
            m = re.match(r'(\d+)\. (.+)', l)
            if m:
                self.step(m[2], int(m[1]))
            elif l.startswith('## '):
                self.heading(l[3:], 2)
            elif l.startswith('# '):
                self.heading(l[2:], 1)
            elif l.startswith('- '):
                self.text(self.d.add_paragraph(style='List Bullet'), l[2:])
            elif l.startswith('> '):
                self.box(self.t['res'], l[2:], GREEN, 'EDF5F0')
            elif l.startswith('! '):
                self.box(self.t['note'], l[2:], RED, 'FBEFEE')
            elif l.startswith('[ ] '):
                p = self.text(self.d.add_paragraph(), '☐  ' + l[4:])
                p.paragraph_format.left_indent, p.paragraph_format.first_line_indent = Mm(7), Mm(-7)
            elif l.startswith('|'):
                rows.append([x.strip() for x in l.strip().strip('|').split('|')] if l.strip() != '|' else [''])
            elif l.startswith('!['):
                m = re.match(r'!\[(.+?)\] (.+?) \| (.+)', l)
                self.picture(*m.groups())
            elif l.strip():
                self.text(self.d.add_paragraph(), l)
        order = [qn('w:' + x) for x in 'pStyle keepNext keepLines pageBreakBefore widowControl numPr pBdr shd tabs spacing ind contextualSpacing jc rPr'.split()]
        for ppr in self.d.element.body.iter(qn('w:pPr')):
            ppr[:] = sorted(ppr, key=lambda x: order.index(x.tag))  # Word is strict about the order of these elements
        self.d.save(out)


def pdf(path):
    opts = 'pdf:writer_pdf_Export:{"UseTaggedPDF":{"type":"boolean","value":"true"},"PDFUACompliance":{"type":"boolean","value":"true"},"ExportBookmarks":{"type":"boolean","value":"true"}}'
    with tempfile.TemporaryDirectory() as home:
        subprocess.run(['soffice', f'-env:UserInstallation=file://{home}', '--headless', '--convert-to', opts, '--outdir', os.path.dirname(path), path], check=True, capture_output=True)
    return path[:-5] + '.pdf'


def outline(path):
    r, out = PdfReader(path), {}
    def walk(items):
        for x in items:
            if isinstance(x, list):
                walk(x)
            else:
                out.setdefault(x.title.strip(), r.get_destination_page_number(x) + 1)
    walk(r.outline)
    return out


def main():
    for lang in sys.argv[1:] or ('en', 'el'):
        out = os.path.join(HERE, '..', lang)
        os.makedirs(out, exist_ok=True)
        for name, target in NAMES[lang].items():
            path, pages = os.path.abspath(os.path.join(out, target + '.docx')), None
            for _ in range(2 if name == 'user-guide' else 1):
                Guide(lang, name, pages).build(path)
                subprocess.run(['zip', '-qd', path, '*/'], capture_output=True)
                pages = outline(pdf(path))
            print(f"{lang}/{target}: {len(PdfReader(path[:-5] + '.pdf').pages)} pages")


if __name__ == '__main__':
    main()
