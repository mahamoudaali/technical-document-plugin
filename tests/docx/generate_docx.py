#!/usr/bin/env python3
"""Hand-builds .docx test fixtures (benign and malicious) without any Word library.

Concept: a .docx is a ZIP of XML "parts". Writing the XML by hand means each fixture contains EXACTLY the constructs we want to
test (multi-level auto-numbering, merged cells, tracked changes, text boxes ...), and the expected result is known in advance
because we wrote the source. Independent generators (pandoc, LibreOffice) are exercised separately by test_reader.py.

Usage: generate_docx.py <out_dir>
"""
import io, os, struct, sys, zipfile, zlib
from xml.sax.saxutils import escape

W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
NSDECL = (
    'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
    'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
    'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" '
    'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
    'xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" '
    'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
    'xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math" '
    'xmlns:v="urn:schemas-microsoft-com:vml" '
    'xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"'
)
MAIN_CT = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'
REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'


def esc(s):
    return escape(s)


def r(text, b=False, i=False, sup=False, sub=False, rstyle=None, hidden=False, instr=False):
    pr = ''
    if rstyle: pr += f'<w:rStyle w:val="{rstyle}"/>'
    if b: pr += '<w:b/>'
    if i: pr += '<w:i/>'
    if hidden: pr += '<w:vanish/>'
    if sup: pr += '<w:vertAlign w:val="superscript"/>'
    if sub: pr += '<w:vertAlign w:val="subscript"/>'
    rpr = f'<w:rPr>{pr}</w:rPr>' if pr else ''
    tag = 'w:instrText' if instr else 'w:t'
    return f'<w:r>{rpr}<{tag} xml:space="preserve">{esc(text)}</{tag}></w:r>'


def para(content='', style=None, num=None, extra=''):
    if isinstance(content, str) and not content.startswith('<'):
        content = r(content)
    ppr = ''
    if style: ppr += f'<w:pStyle w:val="{style}"/>'
    if num is not None: ppr += f'<w:numPr><w:ilvl w:val="{num[1]}"/><w:numId w:val="{num[0]}"/></w:numPr>'
    ppr += extra
    ppr = f'<w:pPr>{ppr}</w:pPr>' if ppr else ''
    return f'<w:p>{ppr}{content}</w:p>'


def cell(content, span=1, vmerge=None, hmerge=None):
    pr = ''
    if span > 1: pr += f'<w:gridSpan w:val="{span}"/>'
    if vmerge == 'restart': pr += '<w:vMerge w:val="restart"/>'
    elif vmerge == 'cont': pr += '<w:vMerge/>'
    if hmerge == 'restart': pr += '<w:hMerge w:val="restart"/>'
    elif hmerge == 'cont': pr += '<w:hMerge/>'
    if isinstance(content, str):
        content = para(content) if not content.startswith('<w:p') and not content.startswith('<w:tbl') else content
    return f'<w:tc><w:tcPr>{pr}</w:tcPr>{content or para("")}</w:tc>'


def row(cells, header=False):
    pr = '<w:trPr><w:tblHeader/></w:trPr>' if header else ''
    return f'<w:tr>{pr}{"".join(cells)}</w:tr>'


def table(rows, look_first_row=False):
    look = f'<w:tblLook w:firstRow="{1 if look_first_row else 0}"/>'
    return f'<w:tbl><w:tblPr><w:tblStyle w:val="TableGrid"/>{look}</w:tblPr><w:tblGrid/>{"".join(rows)}</w:tbl>'


def link(text, rid):
    return f'<w:hyperlink r:id="{rid}"><w:r><w:rPr><w:rStyle w:val="Hyperlink"/></w:rPr><w:t>{esc(text)}</w:t></w:r></w:hyperlink>'


def fn_ref(i):
    return f'<w:r><w:rPr><w:rStyle w:val="FootnoteReference"/></w:rPr><w:footnoteReference w:id="{i}"/></w:r>'


def en_ref(i):
    return f'<w:r><w:endnoteReference w:id="{i}"/></w:r>'


def drawing(rid, alt=None, name='Picture 1'):
    d = f' descr="{esc(alt)}"' if alt is not None else ''
    return (f'<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="1905000" cy="1270000"/>'
            f'<wp:docPr id="1" name="{name}"{d}/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            f'<pic:pic><pic:nvPicPr><pic:cNvPr id="0" name="{name}"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="{rid}"/></pic:blipFill></pic:pic>'
            f'</a:graphicData></a:graphic></wp:inline></w:drawing></w:r>')


def chart_drawing():
    return ('<w:r><w:drawing><wp:inline><wp:extent cx="100" cy="100"/><wp:docPr id="9" name="Chart 1"/><a:graphic>'
            '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" r:id="rIdChart"/>'
            '</a:graphicData></a:graphic></wp:inline></w:drawing></w:r>')


def textbox(inner_paras):
    return ('<w:r><mc:AlternateContent><mc:Choice Requires="wps"><w:drawing><wp:anchor><wp:docPr id="7" name="Text Box 1"/><a:graphic>'
            '<a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><wps:wsp><wps:txbx><w:txbxContent>'
            f'{inner_paras}</w:txbxContent></wps:txbx></wps:wsp></a:graphicData></a:graphic></wp:anchor></w:drawing></mc:Choice>'
            '<mc:Fallback><w:pict><v:shape><v:textbox><w:txbxContent>'
            f'{inner_paras}</w:txbxContent></v:textbox></v:shape></w:pict></mc:Fallback></mc:AlternateContent></w:r>')


def style(sid, name, based=None, kind='paragraph', ppr='', rpr='', default=False):
    b = f'<w:basedOn w:val="{based}"/>' if based else ''
    d = ' w:default="1"' if default else ''
    return f'<w:style w:type="{kind}"{d} w:styleId="{sid}"><w:name w:val="{name}"/>{b}<w:pPr>{ppr}</w:pPr><w:rPr>{rpr}</w:rPr></w:style>'


STYLES = f'''<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="{W}"><w:docDefaults><w:rPrDefault><w:rPr><w:sz w:val="22"/></w:rPr></w:rPrDefault></w:docDefaults>
{style("Normal", "Normal", default=True)}
{style("Heading1", "heading 1", "Normal", ppr='<w:numPr><w:numId w:val="1"/></w:numPr><w:outlineLvl w:val="0"/>', rpr='<w:b/>')}
{style("Heading2", "heading 2", "Heading1", ppr='<w:numPr><w:ilvl w:val="1"/><w:numId w:val="1"/></w:numPr><w:outlineLvl w:val="1"/>')}
{style("Heading3", "heading 3", "Heading2", ppr='<w:numPr><w:ilvl w:val="2"/><w:numId w:val="1"/></w:numPr><w:outlineLvl w:val="2"/>')}
{style("HeadingNoNum", "Appendix Heading", "Normal", ppr='<w:outlineLvl w:val="0"/>', rpr='<w:b/>')}
{style("Title", "Title", "Normal", rpr='<w:sz w:val="48"/>')}
{style("Subtitle", "Subtitle", "Normal", rpr='<w:i/>')}
{style("Caption", "caption", "Normal", rpr='<w:i/>')}
{style("TOC1", "toc 1", "Normal")}
{style("TOC2", "toc 2", "Normal")}
{style("ListParagraph", "List Paragraph", "Normal")}
{style("Quote", "Quote", "Normal", rpr='<w:i/>')}
{style("Hyperlink", "Hyperlink", kind="character", ppr='', rpr='<w:u w:val="single"/>')}
{style("Strong", "Strong", kind="character", ppr='', rpr='<w:b/>')}
{style("FootnoteReference", "footnote reference", kind="character", ppr='', rpr='<w:vertAlign w:val="superscript"/>')}
{style("TableGrid", "Table Grid", kind="table", ppr='')}
</w:styles>'''

NUMBERING = f'''<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:numbering xmlns:w="{W}">
<w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="multilevel"/>
 <w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/></w:lvl>
 <w:lvl w:ilvl="1"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1.%2"/></w:lvl>
 <w:lvl w:ilvl="2"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1.%2.%3"/></w:lvl>
</w:abstractNum>
<w:abstractNum w:abstractNumId="1"><w:multiLevelType w:val="hybridMultilevel"/>
 <w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="&#8226;"/></w:lvl>
 <w:lvl w:ilvl="1"><w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="o"/></w:lvl>
 <w:lvl w:ilvl="2"><w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="&#9642;"/></w:lvl>
</w:abstractNum>
<w:abstractNum w:abstractNumId="2"><w:multiLevelType w:val="hybridMultilevel"/>
 <w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="lowerLetter"/><w:lvlText w:val="%1)"/></w:lvl>
 <w:lvl w:ilvl="1"><w:start w:val="1"/><w:numFmt w:val="lowerRoman"/><w:lvlText w:val="%2."/></w:lvl>
</w:abstractNum>
<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>
<w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>
<w:num w:numId="3"><w:abstractNumId w:val="2"/></w:num>
<w:num w:numId="4"><w:abstractNumId w:val="2"/><w:lvlOverride w:ilvl="0"><w:startOverride w:val="5"/></w:lvlOverride></w:num>
</w:numbering>'''


def foot(kind, notes):
    tag = kind  # footnote | endnote
    out = [f'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:{tag}s xmlns:w="{W}">']
    out.append(f'<w:{tag} w:type="separator" w:id="-1"><w:p><w:r><w:separator/></w:r></w:p></w:{tag}>')
    out.append(f'<w:{tag} w:type="continuationSeparator" w:id="0"><w:p><w:r><w:continuationSeparator/></w:r></w:p></w:{tag}>')
    for i, t in notes:
        out.append(f'<w:{tag} w:id="{i}"><w:p><w:pPr><w:pStyle w:val="FootnoteText"/></w:pPr><w:r><w:rPr><w:rStyle w:val="FootnoteReference"/></w:rPr><w:{tag}Ref/></w:r>{t if t.startswith("<") else r(" " + t)}</w:p></w:{tag}>')
    out.append(f'</w:{tag}s>')
    return ''.join(out)


def png(w=8, h=8, color=(200, 30, 30)):
    raw = b''.join(b'\x00' + bytes(color) * w for _ in range(h))
    def chunk(t, d):
        c = struct.pack('>I', len(d)) + t + d
        return c + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')


def png_declared(w, h):
    """A PNG whose HEADER claims w x h but whose pixel data is tiny: tests the pixel-count guard without a huge file."""
    def chunk(t, d):
        c = struct.pack('>I', len(d)) + t + d
        return c + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(b'\x00\x00\x00\x00')) + chunk(b'IEND', b'')


def jpeg():
    from PIL import Image
    b = io.BytesIO(); Image.new('RGB', (12, 9), (20, 90, 200)).save(b, 'JPEG'); return b.getvalue()


def build(path, body, *, styles=STYLES, numbering=NUMBERING, footnotes=None, endnotes=None, media=None, extra_rels='', headers=None,
          footers=None, comments=None, core_title=None, main_ct=MAIN_CT, extra_parts=None, doc_ns=NSDECL, comp=zipfile.ZIP_DEFLATED, doc_root_ns=None):
    media = media or {}
    rels = [f'<Relationship Id="rIdStyles" Type="{REL}/styles" Target="styles.xml"/>']
    cts = ['<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>',
           '<Default Extension="xml" ContentType="application/xml"/>', '<Default Extension="png" ContentType="image/png"/>',
           '<Default Extension="jpeg" ContentType="image/jpeg"/>', '<Default Extension="emf" ContentType="image/x-emf"/>',
           f'<Override PartName="/word/document.xml" ContentType="{main_ct}"/>',
           '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>']
    parts = {}
    if numbering:
        rels.append(f'<Relationship Id="rIdNum" Type="{REL}/numbering" Target="numbering.xml"/>'); parts['word/numbering.xml'] = numbering
    if footnotes:
        rels.append(f'<Relationship Id="rIdFn" Type="{REL}/footnotes" Target="footnotes.xml"/>'); parts['word/footnotes.xml'] = footnotes
    if endnotes:
        rels.append(f'<Relationship Id="rIdEn" Type="{REL}/endnotes" Target="endnotes.xml"/>'); parts['word/endnotes.xml'] = endnotes
    if comments:
        rels.append(f'<Relationship Id="rIdCm" Type="{REL}/comments" Target="comments.xml"/>'); parts['word/comments.xml'] = comments
    for k, t in enumerate(headers or []):
        rels.append(f'<Relationship Id="rIdH{k}" Type="{REL}/header" Target="header{k}.xml"/>')
        parts[f'word/header{k}.xml'] = f'<?xml version="1.0"?><w:hdr {NSDECL}>{para(t)}</w:hdr>'
    for k, t in enumerate(footers or []):
        rels.append(f'<Relationship Id="rIdF{k}" Type="{REL}/footer" Target="footer{k}.xml"/>')
        parts[f'word/footer{k}.xml'] = f'<?xml version="1.0"?><w:ftr {NSDECL}>{para(t)}</w:ftr>'
    for name, data in media.items():
        rels.append(f'<Relationship Id="{name[0]}" Type="{REL}/image" Target="{name[1]}"/>'); parts['word/' + name[1]] = data
    rels.append(extra_rels)
    parts['word/document.xml'] = f'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document {doc_ns}><w:body>{body}</w:body></w:document>'
    parts['word/styles.xml'] = styles
    parts['word/_rels/document.xml.rels'] = f'<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">{"".join(rels)}</Relationships>'
    parts['_rels/.rels'] = (f'<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                           f'<Relationship Id="rId1" Type="{REL}/officeDocument" Target="word/document.xml"/>'
                           '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>')
    if core_title is not None:
        parts['docProps/core.xml'] = ('<?xml version="1.0"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
                                      f'xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>{esc(core_title)}</dc:title></cp:coreProperties>')
        cts.append('<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>')
    for k, v in (extra_parts or {}).items():
        parts[k] = v
    parts['[Content_Types].xml'] = f'<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">{"".join(cts)}</Types>'
    with zipfile.ZipFile(path, 'w', comp) as z:
        z.writestr('[Content_Types].xml', parts.pop('[Content_Types].xml'))
        for k, v in parts.items():
            z.writestr(k, v)


def main(out):
    os.makedirs(out, exist_ok=True)
    P = lambda n: os.path.join(out, n)
    LINK = f'<Relationship Id="rIdL1" Type="{REL}/hyperlink" Target="https://example.org/spec?a=1&amp;b=2" TargetMode="External"/>'

    # ---- d01: a full "technical document" the way Word stores it -------------------------------------------------------------
    body = ''.join([
        para('Network Security Guidelines', 'Title'),
        para('Requirements for protecting government network services.', 'Subtitle'),
        para('Version 2.1'),
        para('15/03/2024'),
        para('Introduction', 'Heading1'),
        para(r('This guideline is ') + r('mandatory', b=True) + r(' for ') + r('all', i=True) + r(' services. CO') + r('2', sub=True) + r(' and x') + r('2', sup=True) + r('. See ') + link('the specification', 'rIdL1') + r('.')),
        para('Scope', 'Heading2'),
        para('Applies to every network zone.'),
        para('Zones', 'Heading3'),
        para('Public zone'),
        para('Requirements', 'Heading1'),
        para('Bullets:'),
        para('first bullet', 'ListParagraph', (2, 0)),
        para('second bullet', 'ListParagraph', (2, 0)),
        para('nested bullet', 'ListParagraph', (2, 1)),
        para('deep bullet', 'ListParagraph', (2, 2)),
        para('third bullet', 'ListParagraph', (2, 0)),
        para('Steps:'),
        para('step one', 'ListParagraph', (3, 0)),
        para('step two', 'ListParagraph', (3, 0)),
        para('sub step', 'ListParagraph', (3, 1)),
        para('Restarted at five:'),
        para('five', 'ListParagraph', (4, 0)),
        para('six', 'ListParagraph', (4, 0)),
        para('Appendix A', 'HeadingNoNum'),
        para('Closing text with a hard' + '' ) if False else para(r('line one') + '<w:r><w:br/></w:r>' + r('line two')),
    ])
    build(P('d01_technical.docx'), body, extra_rels=LINK, core_title='Network Security Guidelines (properties)', headers=['CONFIDENTIAL header text'], footers=['Page footer text'])

    # ---- d02: tables ----------------------------------------------------------------------------------------------------------
    t1 = table([
        row([cell('Control', 1), cell('Description', 2), cell('Owner')], header=True),
        row([cell('C-1', vmerge='restart'), cell('Alpha'), cell('Beta'), cell('Gamma')]),
        row([cell('', vmerge='cont'), cell('Delta'), cell('Epsilon'), cell('Zeta')]),
        row([cell('Wide cell spanning all four columns', 4)]),
    ])
    nested = table([row([cell('outer 1'), cell(para('outer 2 intro') + table([row([cell('inner a'), cell('inner b')])]))])])
    body = ''.join([para('Tables', 'HeadingNoNum'), para('Table 1. Merged cells', 'Caption'), t1, para('After the table.'), nested,
                    table([row([cell('no marked header'), cell('second')]), row([cell('x'), cell('y')])]),
                    table([row([cell(para('first para') + para('second para', num=(2, 0)) + para('third para', num=(2, 0))), cell('plain')])])])
    build(P('d02_tables.docx'), body)

    # ---- d03: footnotes and endnotes, referenced out of order, plus one never referenced ---------------------------------------
    body = ''.join([para('Notes', 'HeadingNoNum'), para(r('Second note first') + fn_ref(2) + r(' then the first') + fn_ref(1) + r(' and an endnote') + en_ref(1) + r('.'))])
    build(P('d03_notes.docx'), body, footnotes=foot('footnote', [(1, 'The first note, with Greek: Σημείωση.'), (2, 'The second note.'), (3, 'Never referenced note.')]),
          endnotes=foot('endnote', [(1, 'The endnote.')]))

    # ---- d04: images -----------------------------------------------------------------------------------------------------------
    media = {('rIdP', 'media/image1.png'): png(), ('rIdJ', 'media/image2.jpeg'): jpeg(), ('rIdE', 'media/image3.emf'): b'\x01\x00\x00\x00fakeemf' + b'\x00' * 40,
             ('rIdBig', 'media/image4.png'): png_declared(20000, 20000)}
    ext_img = f'<Relationship Id="rIdX" Type="{REL}/image" Target="https://example.invalid/pic.png" TargetMode="External"/>'
    body = ''.join([para('Images', 'HeadingNoNum'),
                    para(drawing('rIdP', 'A red square used as a test picture')), para('Figure 1. Red square', 'Caption'),
                    para(drawing('rIdJ')), para(drawing('rIdE', 'vector')), para(drawing('rIdBig', 'huge')), para(drawing('rIdX', 'linked')),
                    para(drawing('rIdMissing', 'missing'))])
    build(P('d04_images.docx'), body, media=media, extra_rels=ext_img)

    # ---- d05: revisions and objects that need review ---------------------------------------------------------------------------
    body = ''.join([
        para('Review traps', 'HeadingNoNum'),
        para(r('Kept ') + '<w:ins w:id="1" w:author="A"><w:r><w:t xml:space="preserve">inserted text </w:t></w:r></w:ins>' + '<w:del w:id="2" w:author="A"><w:r><w:delText xml:space="preserve">deleted text </w:delText></w:r></w:del>' + r('end.')),
        para(r('Visible and ') + r('hidden words', hidden=True) + r('.')),
        para(textbox(para('Text inside a box'))),
        para(chart_drawing()),
        para('<m:oMath><m:r><m:t>E=mc2</m:t></m:r></m:oMath>'),
        para('Contents', 'TOC1') ,
        para('Introduction\t3', 'TOC2'),
        para(r('Field link: ') + '<w:r><w:fldChar w:fldCharType="begin"/></w:r>' + r(' HYPERLINK "https://example.net/x" ', instr=True) + '<w:r><w:fldChar w:fldCharType="separate"/></w:r>' + r('click here') + '<w:r><w:fldChar w:fldCharType="end"/></w:r>' + r('.')),
        para('Last paragraph.'),
    ])
    comments = f'<?xml version="1.0"?><w:comments xmlns:w="{W}"><w:comment w:id="0" w:author="A"><w:p><w:r><w:t>a reviewer comment</w:t></w:r></w:p></w:comment></w:comments>'
    build(P('d05_review.docx'), body, comments=comments, extra_parts={'word/charts/chart1.xml': '<c/>'},
          extra_rels=f'<Relationship Id="rIdChart" Type="{REL}/chart" Target="charts/chart1.xml"/>')

    # ---- d06: Greek document with Greek month date and Greek version label ----------------------------------------------------
    body = ''.join([para('Οδηγίες Ασφάλειας Δικτύου', 'Title'), para('Απαιτήσεις για την προστασία των δικτυακών υπηρεσιών.', 'Subtitle'),
                    para('Έκδοση 3.2'), para('15 Μαρτίου 2024'), para('Εισαγωγή', 'Heading1'),
                    para('Το παρόν κείμενο εφαρμόζεται σε όλες τις υπηρεσίες. «Εισαγωγικά» και τόνοι: ά έ ή ί ό ύ ώ ΐ ΰ.'), para('Πεδίο εφαρμογής', 'Heading2'), para('Όλες οι ζώνες.')])
    build(P('d06_greek.docx'), body)

    # ---- d07: only one Heading 1, first, no Title style -> title inferred ------------------------------------------------------
    build(P('d07_inferred_title.docx'), para('Single Top Heading', 'Heading1') + para('Body text.'))

    # ---- d08: nothing but empty paragraphs -------------------------------------------------------------------------------------
    build(P('d08_empty.docx'), para('') + para('   '))

    # ---- d09: no headings, only core-properties title ---------------------------------------------------------------------------
    build(P('d09_no_headings.docx'), para('Just a paragraph.') + para('Another paragraph.'), core_title='Title From Properties')

    # ---- d10: Strong character style, heading with bold direct formatting, list inside heading style fallback -------------------
    build(P('d10_styles.docx'), para('Styled', 'HeadingNoNum') + para(r('character style bold', rstyle='Strong') + r(' and normal.')) + para('A quote', 'Quote'))

    # d11..d13: headings made by formatting only. Invented text; the constructs are the ones official Greek templates use.
    B = lambda t: para(r(t, b=True))
    body = [B('ΟΔΗΓΟΣ ΣΥΜΠΛΗΡΩΣΗΣ'), B('ΑΙΤΗΣΗΣ ΕΠΙΣΚΕΥΗΣ'), para('Εισαγωγή', 'Heading1'), para('Ο οδηγός εξηγεί τα πεδία.'), para('Πεδία', 'Heading1')]
    for name in ('Α: Στοιχεία αιτούντος', 'Β: Στοιχεία κτιρίου', 'Ζ. Χρονοδιάγραμμα', 'Η. Κόστος', 'Θ: Δόσεις', 'Ι: Συνημμένα', 'Κ: Υπογραφή'):
        body += [B(name), para(r(name[0] + '.1 Πεδίο:', b=True) + r(' συμπληρώνεται από τον αιτούντα με τα στοιχεία του.')), B('Σύντομη έντονη γραμμή'), para('Κείμενο που ακολουθεί.')]
    build(P('d11_visual_lettered.docx'), ''.join(body), footers=['Έντυπο Χ9_Οδ.1', 'Έκδοση 2.1', '- 3 -'])
    build(P('d14_visual_under_plain_style.docx'), para('Τίτλος εγγράφου', 'Title') + para('Πεδία', 'HeadingNoNum') + B('Α. Πρώτο') + para('Κείμενο.') + B('Β. Δεύτερο') + para('Κείμενο.'))
    rows = [row([cell(B(t)) for t in ('Α/Α', 'Β. ΕΛΕΓΧΟΣ ΤΩΝ ΕΡΓΑΣΙΩΝ', 'ΝΑΙ', 'ΟΧΙ')], header=True)]
    for k, name in enumerate(('I. ΠΡΙΝ ΤΗΝ ΕΝΑΡΞΗ', 'ΙΙ. ΚΑΤΑ ΤΗ ΔΙΑΡΚΕΙΑ', 'IΙΙ. ΜΕΤΑ ΤΟ ΤΕΛΟΣ', 'ΙV. ΠΑΡΑΛΑΒΗ')):  # Greek and Latin I mixed on purpose
        rows += [row([cell(B(name), span=3), cell('')]), row([cell(f'{k + 1}.'), cell(f'Ερώτηση ελέγχου {k + 1};'), cell(''), cell('')])]
    form = table([row([cell(B('Α. ΣΤΟΙΧΕΙΑ ΕΡΓΟΥ'), span=2)]), row([cell(B('1. ΤΙΤΛΟΣ')), cell('')]), row([cell(B('2. ΤΟΠΟΘΕΣΙΑ')), cell('')])]) + para('') \
        + table([row([cell(B('3. ΚΑΤΗΓΟΡΙΑ ΕΡΓΟΥ'), span=2)]), row([cell('1. Μικρό'), cell('')]), row([cell('2. Μεγάλο'), cell('')])]) + para('') \
        + table([row([cell(B('4. ΤΡΟΠΟΣ ΑΝΑΘΕΣΗΣ'), span=2)]), row([cell('4.1 Ανοιχτός'), cell('')])]) + para('')
    build(P('d12_visual_form.docx'), para(r('ΛΙΣΤΑ ΕΛΕΓΧΟΥ ΕΡΓΑΣΙΩΝ', b=True), extra='<w:outlineLvl w:val="0"/>') + form + table(rows), core_title='Παλιό πρότυπο', footers=['Έκδοση: 1.4 - 2 -'])
    build(P('d13_visual_decision.docx'), table([row([cell(B('ΣΧΕΔΙΟ ΑΠΟΦΑΣΗΣ ΕΠΙΣΚΕΥΗΣ'), span=3)]), row([cell(''), cell(''), cell('')])])
          + para(r('Αποφασίζουμε', b=True), extra='<w:outlineLvl w:val="0"/>') + para('την επισκευή του κτιρίου ως εξής.')
          + B('Α. ΑΝΤΙΚΕΙΜΕΝΟ') + para('Περιγραφή των εργασιών.') + B('Αναλυτική περιγραφή εργασιών') + para('Βάψιμο και στέγη.')
          + B('Β. ΚΟΣΤΟΣ') + para('Το κόστος καλύπτεται από τον προϋπολογισμό.') + B('ΠΑΡΑΡΤΗΜΑ Α: ΠΙΝΑΚΕΣ') + B('Πίνακας Α.1 - Υλικά')
          + table([row([cell(B('Υλικό')), cell(B('Ποσότητα'))]), row([cell('Χρώμα'), cell('10')])]) + para('Ο/Η <ΝΟΜΙΜΟΣ ΕΚΠΡΟΣΩΠΟΣ>'), footers=['Έκδοση 1.1', 'Έκδοση 1.2'])

    outlined = lambda t: para(r(t, b=True), extra='<w:outlineLvl w:val="0"/>')
    sections = B('Α. ΑΝΤΙΚΕΙΜΕΝΟ') + para('Περιγραφή.') + B('Β. ΚΟΣΤΟΣ') + para('Ποσό.')
    # d15: the name of the act, repeated from the title above the numbered sections. d16, d17: lines that look alike and are real headings.
    build(P('d15_act_name.docx'), para('Σχέδιο εγκρίσεως δαπάνης συντήρησης', 'Title') + outlined('ΕΓΚΡΙΣΗ') + para('Έχοντας υπόψη τον κανονισμό:') + sections)
    build(P('d16_real_intro.docx'), para('Οδηγός για την εισαγωγή στοιχείων', 'Title') + outlined('Περίληψη') + para('Σύνοψη του οδηγού.') + sections + outlined('Οδηγός') + para('Το ίδιο όνομα μετά τις ενότητες.'))
    build(P('d17_no_numbers.docx'), para('Σχέδιο εγκρίσεως δαπάνης', 'Title') + outlined('ΕΓΚΡΙΣΗ') + para('Κείμενο.') + outlined('Κόστος') + para('Ποσό.'))
    # d18: outline levels set by hand on running text, numbers with a colon, parts and articles inside an annex, a letterhead inside the document.
    bold = lambda s: para(r(s, b=True))
    build(P('d18_contract.docx'), para('Διακήρυξη διαγωνισμού', 'Title') + outlined('1. Αντικείμενο') + bold('1.1.1: Φυσικό αντικείμενο') + para('Τα πιστοποιητικά εκδίδονται από αρμόδιο φορέα.', extra='<w:outlineLvl w:val="1"/>') + para('α) που είναι εγκατεστημένος στην Κύπρο', extra='<w:outlineLvl w:val="1"/>')
          + outlined('ΠΑΡΑΡΤΗΜΑ Ι: Περιγραφή') + bold('ΜΕΡΟΣ Α - ΦΥΣΙΚΟ ΑΝΤΙΚΕΙΜΕΝΟ') + bold('Α.1 Σκοπός') + bold('Α.1.1 Ανάγκες') + para('Κείμενο.')
          + outlined('ΠΑΡΑΡΤΗΜΑ ΙΙ: Σχέδιο') + bold('ΕΛΛΗΝΙΚΗ ΔΗΜΟΚΡΑΤΙΑ') + bold('ΤΜΗΜΑ Α΄ ΠΡΟΜΗΘΕΙΩΝ') + para('Μεταξύ των μερών.') + bold('Άρθρο 1') + bold('Διάρκεια') + para('Ένα έτος.') + bold('Άρθρο 2') + bold('Τιμή') + para('Ποσό.'))
    # d19: coloured headings, and boxes after which the numbering starts again
    blue = lambda s: para('<w:r><w:rPr><w:b/><w:color w:val="0070C0"/></w:rPr><w:t>%s</w:t></w:r>' % s)
    box = lambda s: table([row([cell(para(r(s, b=True)))])])
    unit = lambda k: blue('Ενότητα %d. Θέμα' % k) + blue('Οδηγίες') + para('Κείμενο ενότητας.')
    build(P('d19_boxes.docx'), para('Οδηγίες διδασκαλίας', 'Title') + box('Α’ τάξη') + unit(1) + unit(2) + box('Β’ τάξη') + unit(1) + unit(2))

    # ============================ malicious / broken files ============================================================================
    # m01: XXE / entity expansion
    xxe = f'<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]><w:document xmlns:w="{W}"><w:body><w:p><w:r><w:t>&x;</w:t></w:r></w:p></w:body></w:document>'
    build(P('m01_xxe.docx'), '', doc_ns=NSDECL)
    with zipfile.ZipFile(P('m01_xxe.docx'), 'a') as z:  # overwrite document.xml by appending a new member is ambiguous; rebuild instead
        pass
    _rebuild_with(P('m01_xxe.docx'), {'word/document.xml': xxe})
    bomb = '<!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;">]>'
    build(P('m02_billion_laughs.docx'), '')
    _rebuild_with(P('m02_billion_laughs.docx'), {'word/document.xml': f'<?xml version="1.0"?>{bomb}<w:document xmlns:w="{W}"><w:body><w:p><w:r><w:t>&lol2;</w:t></w:r></w:p></w:body></w:document>'})
    # m03: zip bomb (one small file that inflates to ~40 MB of spaces)
    build(P('m03_zip_bomb.docx'), para('x'))
    _rebuild_with(P('m03_zip_bomb.docx'), {'word/media/pad.bin': b'\x00' * (60 * 1024 * 1024)})
    # m04: macro-enabled content
    build(P('m04_macro.docx'), para('macro doc'), extra_parts={'word/vbaProject.bin': b'\xD0\xCF\x11\xE0fakevba'})
    build(P('m05_docm_type.docx'), para('macro type'), main_ct='application/vnd.ms-word.document.macroEnabled.main+xml')
    # m06: path traversal member names
    build(P('m06_traversal.docx'), para('traversal'))
    _rebuild_with(P('m06_traversal.docx'), {'../../evil.php': '<?php echo 1;'}, raw_names=True)
    # m07: strict (ISO 29500) namespace
    build(P('m07_strict.docx'), '', doc_ns='xmlns:w="http://purl.oclc.org/ooxml/wordprocessingml/main"')
    # m08: truncated archive
    build(P('m08_truncated_src.docx'), para('truncated ' * 500))
    data = open(P('m08_truncated_src.docx'), 'rb').read(); open(P('m08_truncated.docx'), 'wb').write(data[: len(data) // 2]); os.remove(P('m08_truncated_src.docx'))
    # m09: legacy .doc / encrypted package (both start with the OLE signature)
    open(P('m09_legacy.docx'), 'wb').write(b'\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1' + b'\x00' * 2000)
    # m10: plain text renamed .docx, PDF renamed .docx, docx renamed .pdf
    open(P('m10_text.docx'), 'wb').write(b'just text, not a zip')
    open(P('m11_pdf_as.docx'), 'wb').write(b'%PDF-1.4\n%fake\n')
    build(P('m12_docx_as.pdf'), para('this is really a docx'))
    # m13: relationship target escaping the package + SVG/other external targets
    media = {('rIdEsc', '../../../../etc/passwd'): b'ignored'}
    build(P('m13_rel_escape.docx'), para(drawing('rIdEsc', 'escape')) + para('after'), media=media)
    _rebuild_without(P('m13_rel_escape.docx'), 'word/../../../../etc/passwd')
    # m14: duplicate member names
    build(P('m14_dupes.docx'), para('dupes'))
    with zipfile.ZipFile(P('m14_dupes.docx'), 'a') as z:
        z.writestr('word/document.xml', '<w:document/>')
    # m15: not a Word package at all (valid ZIP with a different main type)
    with zipfile.ZipFile(P('m15_xlsx.docx'), 'w') as z:
        z.writestr('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>')
        z.writestr('xl/workbook.xml', '<workbook/>')
    # m16: extremely deep nesting (stack/parse stress)
    deep = '<w:p><w:r><w:t>deep</w:t></w:r></w:p>'
    for _ in range(300):
        deep = f'<w:sdt><w:sdtContent>{deep}</w:sdtContent></w:sdt>'
    build(P('m16_deep.docx'), deep)
    # m17: huge number of paragraphs hits the block cap rather than exhausting memory
    build(P('m17_many_blocks.docx'), ''.join(para(f'p{i}') for i in range(20500)))


def _rebuild_with(path, replacements, raw_names=False):
    """Rewrite a docx replacing/adding members. raw_names keeps hostile names exactly as given."""
    with zipfile.ZipFile(path) as z:
        items = [(i.filename, z.read(i.filename)) for i in z.infolist()]
    items = [(n, d) for n, d in items if n not in replacements]
    with zipfile.ZipFile(path, 'w', zipfile.ZIP_DEFLATED) as z:
        for n, d in items:
            z.writestr(n, d)
        for n, d in replacements.items():
            z.writestr(zipfile.ZipInfo(n) if raw_names else n, d if isinstance(d, bytes) else d.encode('utf-8'))


def _rebuild_without(path, member):
    with zipfile.ZipFile(path) as z:
        items = [(i.filename, z.read(i.filename)) for i in z.infolist()]
    with zipfile.ZipFile(path, 'w', zipfile.ZIP_DEFLATED) as z:
        for n, d in items:
            if n != member and not n.endswith('passwd'):
                z.writestr(n, d)


if __name__ == '__main__':
    main(sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'fixtures', 'docx'))
    print('fixtures written')
