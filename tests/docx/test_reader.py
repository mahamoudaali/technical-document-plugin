#!/usr/bin/env python3
"""Reader-level tests: run the PHP reader on every fixture and assert on the resulting IR. Exit code 1 on any failure.
Nothing is mocked except the few WordPress helper functions the reader calls (see harness.php). Every PASS below was executed."""
import json, os, shutil, subprocess, sys, tempfile
HERE = os.path.dirname(os.path.abspath(__file__)); FIX = os.path.join(HERE, '..', 'fixtures', 'docx')
res = {'pass': 0, 'fail': 0}; rows = []

def t(name, ok, detail=''):
    res['pass' if ok else 'fail'] += 1; rows.append((name, ok, detail)); print(('PASS ' if ok else 'FAIL ') + name + ('' if ok else ' :: ' + str(detail)), flush=True)

def run(path):
    out = tempfile.mkdtemp(prefix='dx_')
    try:
        p = subprocess.run(['php', os.path.join(HERE, 'harness.php'), path, out], capture_output=True, text=True, timeout=300)
        try: j = json.loads(p.stdout)
        except Exception: return {'stage': 'crash', 'stderr': p.stderr[-800:], 'stdout': p.stdout[-300:]}, out
        if p.stderr.strip(): j['_stderr'] = p.stderr[-500:]
        return j, out
    except subprocess.TimeoutExpired:
        return {'stage': 'timeout'}, out

def txt(runs): return ''.join(' ' if x.get('br') else x['text'] for x in runs)
def blocks(ir, ty): return [b for b in ir['blocks'] if b['type'] == ty]
def flags(ir): return {f['code'] for f in ir['flags']}
def clean(out): shutil.rmtree(out, ignore_errors=True)
F = lambda n: os.path.join(FIX, n)

# ----------------------------------------------------------------------------- d01 technical document
j, out = run(F('d01_technical.docx')); ir = j.get('ir')
t('d01 reads without error', j['stage'] == 'ok', j)
if ir:
    md = ir['metadata']
    t('d01 title from Title style', md['title']['text'] == 'Network Security Guidelines' and md['title']['source'] == 'title_style')
    t('d01 description from Subtitle', md['description']['text'] == 'Requirements for protecting government network services.')
    t('d01 version extracted', md['version']['text'] == '2.1')
    t('d01 date extracted', md['date']['text'] == '15/03/2024')
    heads = [(b['level'], txt(b['runs'])) for b in blocks(ir, 'heading')]
    t('d01 heading levels + auto-numbering replayed', heads[:4] == [(1, '1. Introduction'), (2, '1.1 Scope'), (3, '1.1.1 Zones'), (1, '2. Requirements')], heads)
    t('d01 un-numbered style keeps plain text', ('Appendix A' in [h[1] for h in heads]) and (1, 'Appendix A') in heads, heads)
    t('d01 title/version/date are NOT duplicated in the body', not any('Version 2.1' in txt(b.get('runs', [])) or '15/03/2024' in txt(b.get('runs', [])) or 'Network Security Guidelines' == txt(b.get('runs', [])) for b in ir['blocks']))
    para = [b for b in blocks(ir, 'paragraph') if txt(b['runs']).startswith('This guideline')][0]
    rs = para['runs']
    t('d01 bold/italic runs', any(x['bold'] and x['text'] == 'mandatory' for x in rs) and any(x['italic'] and x['text'] == 'all' for x in rs))
    t('d01 subscript + superscript', any(x.get('sub') and x['text'] == '2' for x in rs) and any(x['sup'] and x['text'] == '2' for x in rs))
    t('d01 hyperlink from relationship (& decoded)', any(x['href'] == 'https://example.org/spec?a=1&b=2' and x['text'] == 'the specification' for x in rs))
    lists = blocks(ir, 'list')
    t('d01 three lists found', len(lists) == 3, len(lists))
    if len(lists) == 3:
        b = lists[0]
        t('d01 bullet list nests 3 levels', not b['ordered'] and [txt(i['runs']) for i in b['items']] == ['first bullet', 'second bullet', 'third bullet'] and txt(b['items'][1]['children'][0]['runs']) == 'nested bullet' and txt(b['items'][1]['children'][0]['children'][0]['runs']) == 'deep bullet')
        o = lists[1]
        t('d01 ordered list starts at 1, nests', o['ordered'] and o['start'] == 1 and len(o['items']) == 2 and len(o['items'][1]['children']) == 1)
        o2 = lists[2]
        t('d01 startOverride respected (starts at 5)', o2['ordered'] and o2['start'] == 5 and len(o2['items']) == 2, o2.get('start'))
    t('d01 hard line break kept as br run', any(x.get('br') for b in blocks(ir, 'paragraph') for x in b['runs']))
    t('d01 header/footer recorded as removed, not in body', {'running_header', 'running_footer'} <= {r['kind'] for r in ir['removed']} and not any('CONFIDENTIAL' in txt(b.get('runs', [])) for b in ir['blocks']))
    t('d01 coverage 100%', ir['verification']['coverage'] == 1 and ir['verification']['missing_count'] == 0, ir['verification'])
    t('d01 language en', ir['source']['language'] == 'en' and ir['source']['kind'] == 'docx')
    t('d01 sha256 recorded', len(ir['source']['sha256']) == 64)
clean(out)

# ----------------------------------------------------------------------------- d02 tables
j, out = run(F('d02_tables.docx')); ir = j.get('ir'); t('d02 reads', j['stage'] == 'ok', j)
if ir:
    tb = blocks(ir, 'table'); t('d02 four tables', len(tb) == 4, len(tb))
    m = tb[0]
    t('d02 header row from tblHeader', m['header_rows'] == 1 and all(c['header'] for c in m['rows'][0]) and not any(c['header'] for c in m['rows'][1]))
    t('d02 colspan from gridSpan', m['rows'][0][1]['colspan'] == 2 and txt(m['rows'][0][1]['runs']) == 'Description')
    t('d02 rowspan from vMerge', m['rows'][1][0]['rowspan'] == 2 and txt(m['rows'][1][0]['runs']) == 'C-1', m['rows'][1][0])
    t('d02 merged-continuation cell is omitted from row 2', len(m['rows'][2]) == 3, [txt(c['runs']) for c in m['rows'][2]])
    t('d02 full-width span of 4', m['rows'][3][0]['colspan'] == 4)
    t('d02 caption attached to table (not a stray paragraph)', m['caption'] and txt(m['caption']) == 'Table 1. Merged cells' and not any(txt(b['runs']) == 'Table 1. Merged cells' for b in blocks(ir, 'paragraph')))
    n = tb[1]
    t('d02 nested table flattened WITH a warning flag', 'nested_table_flattened' in flags(ir) and 'inner a' in txt(n['rows'][0][1]['runs']) and 'inner b' in txt(n['rows'][0][1]['runs']), txt(n['rows'][0][1]['runs']))
    t('d02 unmarked header row flagged only when Word look says so (not here)', tb[2]['header_rows'] == 0 and 'table_header_assumed' not in flags(ir))
    t('d02 list inside a cell keeps its text and labels', '•' in txt(tb[3]['rows'][0][0]['runs']) and 'second para' in txt(tb[3]['rows'][0][0]['runs']) and 'third para' in txt(tb[3]['rows'][0][0]['runs']))
    t('d02 coverage 100%', ir['verification']['coverage'] == 1, ir['verification'])
clean(out)

# ----------------------------------------------------------------------------- d03 notes
j, out = run(F('d03_notes.docx')); ir = j.get('ir'); t('d03 reads', j['stage'] == 'ok', j)
if ir:
    fns = blocks(ir, 'footnote')
    t('d03 4 notes (2 referenced footnotes, 1 endnote, 1 unreferenced)', len(fns) == 4, len(fns))
    order = [txt(b['runs']) for b in fns]
    t('d03 numbered in order of FIRST reference', order[0].startswith('The second note') and order[1].startswith('The first note') and order[2].startswith('The endnote'), order)
    t('d03 unreferenced note is kept and flagged', order[3].startswith('Never referenced') and 'footnote_unreferenced' in flags(ir))
    pr = blocks(ir, 'paragraph')[0]
    refs = [x for x in pr['runs'] if x.get('fnref')]
    t('d03 fnref runs reference footnote blocks', len(refs) == 3 and all(any(f['id'] == x['fnref'] for f in fns) for x in refs))
    t('d03 Greek note text intact', 'Σημείωση' in order[1])
    t('d03 coverage 100%', ir['verification']['coverage'] == 1, ir['verification'])
clean(out)

# ----------------------------------------------------------------------------- d04 images
j, out = run(F('d04_images.docx')); ir = j.get('ir'); t('d04 reads', j['stage'] == 'ok', j)
if ir:
    im = blocks(ir, 'image'); t('d04 two usable images (png + jpeg)', len(im) == 2, [(i['file']) for i in im])
    if len(im) == 2:
        t('d04 png keeps alt text, jpeg has none', im[0]['alt'] == 'A red square used as a test picture' and im[1]['alt'] is None)
        t('d04 file names use real format', im[0]['file'] == 'img-0001.png' and im[1]['file'] == 'img-0002.jpg')
        t('d04 caption attached to first image', im[0]['caption'] and txt(im[0]['caption']) == 'Figure 1. Red square')
        t('d04 image files written', os.path.getsize(os.path.join(out, 'images', 'img-0001.png')) > 50 and os.path.getsize(os.path.join(out, 'images', 'img-0002.jpg')) > 50)
    fl = flags(ir)
    t('d04 missing alt flagged', 'image_alt_missing' in fl)
    t('d04 EMF / huge-pixel images flagged, not silently dropped', 'image_unsupported_format' in fl and sum(1 for r in ir['removed'] if r['kind'] == 'image_unsupported') == 2, [r['kind'] for r in ir['removed']])
    t('d04 linked (external) and missing images flagged', 'image_external' in fl and 'image_unreadable' in fl, fl)
clean(out)

# ----------------------------------------------------------------------------- d05 review traps
j, out = run(F('d05_review.docx')); ir = j.get('ir'); t('d05 reads', j['stage'] == 'ok', j)
if ir:
    alltext = ' '.join(txt(b.get('runs', [])) for b in ir['blocks'])
    fl = flags(ir)
    t('d05 inserted text kept, deleted text dropped', 'inserted text' in alltext and 'deleted text' not in alltext)
    t('d05 tracked changes warned', 'tracked_changes' in fl and next(f for f in ir['flags'] if f['code'] == 'tracked_changes')['severity'] == 'warning')
    t('d05 hidden text included and warned', 'hidden words' in alltext and 'hidden_text_included' in fl)
    t('d05 text box becomes a paragraph exactly ONCE (Choice, not Fallback)', alltext.count('Text inside a box') == 1 and 'text_box' in fl, alltext.count('Text inside a box'))
    t('d05 chart reported as unsupported object', 'unsupported_object' in fl and any(r['kind'] == 'unsupported_object' for r in ir['removed']))
    t('d05 equation text kept + flagged', 'E=mc2' in alltext and 'equation_text_only' in fl)
    t('d05 TOC paragraphs removed to `removed`, not body', 'source_toc_replaced' in fl and not any(txt(b.get('runs', [])).startswith('Contents') for b in ir['blocks']) and any(r['kind'] == 'source_toc' for r in ir['removed']))
    t('d05 HYPERLINK field result linked', any(x['href'] == 'https://example.net/x' and x['text'] == 'click here' for b in blocks(ir, 'paragraph') for x in b['runs']))
    t('d05 field instruction text NOT in output', 'HYPERLINK' not in alltext)
    t('d05 comments ignored with info flag', 'comments_ignored' in fl and 'reviewer comment' not in alltext)
    t('d05 coverage 100%', ir['verification']['coverage'] == 1, ir['verification'])
clean(out)

# ----------------------------------------------------------------------------- d06 Greek
j, out = run(F('d06_greek.docx')); ir = j.get('ir'); t('d06 reads', j['stage'] == 'ok', j)
if ir:
    md = ir['metadata']
    t('d06 language detected el', ir['source']['language'] == 'el')
    t('d06 Greek version label', md['version']['text'] == '3.2', md['version'])
    t('d06 Greek month date -> dd/mm/yyyy', md['date']['text'] == '15/03/2024', md['date'])
    t('d06 Greek title/description', md['title']['text'] == 'Οδηγίες Ασφάλειας Δικτύου' and md['description']['text'].startswith('Απαιτήσεις'))
    body = ' '.join(txt(b.get('runs', [])) for b in ir['blocks'])
    t('d06 accents/guillemets byte-exact', '«Εισαγωγικά» και τόνοι: ά έ ή ί ό ύ ώ ΐ ΰ.' in body)
    t('d06 coverage 100%', ir['verification']['coverage'] == 1)
clean(out)

# ----------------------------------------------------------------------------- d07..d10
j, out = run(F('d07_inferred_title.docx')); ir = j.get('ir')
t('d07 single first Heading1 becomes the title (flagged)', j['stage'] == 'ok' and ir['metadata']['title']['text'] == 'Single Top Heading' and 'title_inferred' in flags(ir), j.get('message'))
clean(out)
j, out = run(F('d08_empty.docx')); t('d08 empty document refused (EMPTY_DOCUMENT)', j['stage'] == 'build' and j['code'] == 'EMPTY_DOCUMENT', j); clean(out)
j, out = run(F('d09_no_headings.docx')); ir = j.get('ir')
t('d09 properties title used (flagged), no-heading warning', j['stage'] == 'ok' and ir['metadata']['title']['text'] == 'Title From Properties' and {'title_from_metadata', 'no_headings_found'} <= flags(ir), j.get('message'))
clean(out)
j, out = run(F('d10_styles.docx')); ir = j.get('ir')
t('d10 character style Strong is bold; Quote style is italic-free paragraph kept', j['stage'] == 'ok' and any(x['bold'] and x['text'] == 'character style bold' for b in blocks(ir, 'paragraph') for x in b['runs']) and any('A quote' in txt(b['runs']) for b in ir['blocks'] if 'runs' in b), j.get('message'))

# ----------------------------------------------------------------------------- d11..d13 headings made by formatting only
def outline(ir): return [(b['level'], txt(b['runs'])) for b in blocks(ir, 'heading')]
def meta(ir, k): return (ir['metadata'].get(k) or {}).get('text')

j, out = run(F('d11_visual_lettered.docx')); ir = j['ir']
t('d11 two bold lines at the top become one title', meta(ir, 'title') == 'ΟΔΗΓΟΣ ΣΥΜΠΛΗΡΩΣΗΣ ΑΙΤΗΣΗΣ ΕΠΙΣΚΕΥΗΣ' and 'title_inferred' in flags(ir), ir['metadata'])
t('d11 Greek lettered sections below numbered chapters; gaps in the letters are kept, Ι after Θ is a letter', outline(ir) == [(1, '1. Εισαγωγή'), (1, '2. Πεδία')] + [(2, x) for x in ('Α: Στοιχεία αιτούντος', 'Β: Στοιχεία κτιρίου', 'Ζ. Χρονοδιάγραμμα', 'Η. Κόστος', 'Θ: Δόσεις', 'Ι: Συνημμένα', 'Κ: Υπογραφή')], outline(ir))
t('d11 other bold lines stay paragraphs and are pointed out', 'heading_possible' in flags(ir) and sum(txt(b['runs']) == 'Σύντομη έντονη γραμμή' for b in blocks(ir, 'paragraph')) == 7)
t('d11 version and form number from the page footer', meta(ir, 'version') == '2.1' and meta(ir, 'identifier') == 'Χ9_Οδ.1', ir['metadata'])
t('d11 nothing lost', ir['verification']['coverage'] == 1 and ir['verification']['extra_count'] == 0, ir['verification']); clean(out)

j, out = run(F('d14_visual_under_plain_style.docx')); ir = j['ir']; h = outline(ir)
t('d14 lettered sections go one level below a styled heading without a number', [x[1] for x in h] == ['Πεδία', 'Α. Πρώτο', 'Β. Δεύτερο'] and h[1][0] == h[2][0] == h[0][0] + 1, h); clean(out)

j, out = run(F('d12_visual_form.docx')); ir = j['ir']
t('d12 title on the page beats an old template name in the properties', meta(ir, 'title') == 'ΛΙΣΤΑ ΕΛΕΓΧΟΥ ΕΡΓΑΣΙΩΝ', ir['metadata'])
t('d12 section rows of a form become headings, numbered form fields do not', outline(ir) == [(1, 'Α. ΣΤΟΙΧΕΙΑ ΕΡΓΟΥ'), (1, 'Β. ΕΛΕΓΧΟΣ ΤΩΝ ΕΡΓΑΣΙΩΝ'), (2, 'I. ΠΡΙΝ ΤΗΝ ΕΝΑΡΞΗ'), (2, 'ΙΙ. ΚΑΤΑ ΤΗ ΔΙΑΡΚΕΙΑ'), (2, 'IΙΙ. ΜΕΤΑ ΤΟ ΤΕΛΟΣ'), (2, 'ΙV. ΠΑΡΑΛΑΒΗ')], outline(ir))
parts = [b for b in blocks(ir, 'table') if txt(b['rows'][0][0]['runs']) == 'Α/Α' and len(b['rows']) > 1]
t('d12 the divided table repeats its column headings', len(parts) == 4 and all(b['header_rows'] == 1 for b in parts) and 'table_split' in flags(ir), len(parts))
t('d12 every question still present once', all(sum(f'Ερώτηση ελέγχου {k};' == txt(c['runs']) for b in blocks(ir, 'table') for r_ in b['rows'] for c in r_) == 1 for k in range(1, 5)))
t('d12 nothing lost, repeated headings not counted as source text', ir['verification']['coverage'] == 1 and ir['verification']['extra_count'] == 0, ir['verification']); clean(out)

j, out = run(F('d13_visual_decision.docx')); ir = j['ir']
t('d13 title in a layout table', meta(ir, 'title') == 'ΣΧΕΔΙΟ ΑΠΟΦΑΣΗΣ ΕΠΙΣΚΕΥΗΣ', ir['metadata'])
t('d13 lead-in line, table caption and signature are not headings; the annex returns to the top level', outline(ir) == [(1, 'Α. ΑΝΤΙΚΕΙΜΕΝΟ'), (2, 'Αναλυτική περιγραφή εργασιών'), (1, 'Β. ΚΟΣΤΟΣ'), (1, 'ΠΑΡΑΡΤΗΜΑ Α: ΠΙΝΑΚΕΣ')], outline(ir))
t('d13 different version numbers in the footers are flagged', 'version_conflict' in flags(ir) and ir['metadata']['version']['confidence'] <= 0.5, flags(ir))
t('d13 the caption is attached to its table', any(b.get('caption') and txt(b['caption']).startswith('Πίνακας Α.1') for b in blocks(ir, 'table'))); clean(out)
clean(out)

j, out = run(F('d15_act_name.docx')); ir = j['ir']
t('d15 the name of the act above the numbered sections is not a section', [x[1] for x in outline(ir)] == ['Α. ΑΝΤΙΚΕΙΜΕΝΟ', 'Β. ΚΟΣΤΟΣ'], outline(ir))
t('d15 it stays in the text and is pointed out to the editor', any(txt(b['runs']) == 'ΕΓΚΡΙΣΗ' for b in blocks(ir, 'paragraph')) and 'heading_possible' in flags(ir) and ir['verification']['coverage'] == 1, flags(ir)); clean(out)
j, out = run(F('d16_real_intro.docx')); ir = j['ir']
t('d16 an introduction before the numbered sections stays a heading, and so does a title word after them', [x[1] for x in outline(ir)] == ['Περίληψη', 'Α. ΑΝΤΙΚΕΙΜΕΝΟ', 'Β. ΚΟΣΤΟΣ', 'Οδηγός'], outline(ir)); clean(out)
j, out = run(F('d17_no_numbers.docx')); ir = j['ir']
t('d17 without numbered sections the same line stays a heading', [x[1] for x in outline(ir)] == ['ΕΓΚΡΙΣΗ', 'Κόστος'], outline(ir)); clean(out)
j, out = run(F('d18_contract.docx')); ir = j['ir']
t('d18 running text with an outline level is not a heading; annex, part, A.1 and articles are nested; a letterhead is no section', [tuple(x) for x in outline(ir)] == [(1, '1. Αντικείμενο'), (3, '1.1.1: Φυσικό αντικείμενο'), (1, 'ΠΑΡΑΡΤΗΜΑ Ι: Περιγραφή'), (2, 'ΜΕΡΟΣ Α - ΦΥΣΙΚΟ ΑΝΤΙΚΕΙΜΕΝΟ'), (3, 'Α.1 Σκοπός'), (4, 'Α.1.1 Ανάγκες'), (1, 'ΠΑΡΑΡΤΗΜΑ ΙΙ: Σχέδιο'), (2, 'Άρθρο 1 Διάρκεια'), (2, 'Άρθρο 2 Τιμή')], outline(ir))
t('d18 no text is lost', ir['verification']['coverage'] == 1, ir['verification']); clean(out)
j, out = run(F('d19_boxes.docx')); ir = j['ir']
t('d19 coloured lines are headings, and boxes that restart the numbering are the outer level', [tuple(x) for x in outline(ir)] == [y for b in 'ΑΒ' for y in [(1, b + '’ τάξη')] + [z for k in (1, 2) for z in [(2, 'Ενότητα %d. Θέμα' % k), (3, 'Οδηγίες')]]], outline(ir)); clean(out)

# ----------------------------------------------------------------------------- malicious / broken files
def refused(name, codes, extra=None):
    j, out = run(F(name)); ok = j.get('stage') in ('inspect', 'build') and j.get('code') in codes and not os.path.exists(os.path.join(out, 'ir.json'))
    t(f'{name} refused with {"/".join(codes)}', ok, j if not ok else '')
    if extra: extra(j)
    clean(out)
refused('m01_xxe.docx', {'DOCX_UNSAFE', 'NOT_DOCX'})
refused('m02_billion_laughs.docx', {'DOCX_UNSAFE', 'NOT_DOCX'})
refused('m03_zip_bomb.docx', {'DOCX_UNSAFE'})
refused('m04_macro.docx', {'MACROS'})
refused('m05_docm_type.docx', {'MACROS'})
refused('m06_traversal.docx', {'DOCX_UNSAFE'})
refused('m07_strict.docx', {'UNSUPPORTED_FORMAT'})
refused('m08_truncated.docx', {'NOT_DOCX', 'DOCX_UNSAFE'})
refused('m09_legacy.docx', {'NOT_DOCX'})
refused('m10_text.docx', {'NOT_DOCX'})
refused('m11_pdf_as.docx', {'NOT_DOCX'})
refused('m14_dupes.docx', {'DOCX_UNSAFE'})
refused('m15_xlsx.docx', {'NOT_DOCX'})
# traversal member must never be written anywhere
t('m06 no file escaped to the working area', not os.path.exists('/home/user/evil.php') and not os.path.exists('/home/evil.php'))
j, out = run(F('m13_rel_escape.docx')); ir = j.get('ir')
t('m13 relationship escaping the package: no read outside, flagged unreadable', j['stage'] == 'ok' and 'image_unreadable' in flags(ir) and not blocks(ir, 'image'), j.get('message')); clean(out)
j, out = run(F('m16_deep.docx')); t('m16 300-deep nesting does not crash', j['stage'] in ('ok', 'build', 'inspect') and j['stage'] != 'crash', j.get('stderr')); clean(out)
j, out = run(F('m17_many_blocks.docx')); ir = j.get('ir')
t('m17 20 500 paragraphs reads within limits (validator enforces the 20 000 block cap later)', j['stage'] == 'ok' and len(ir['blocks']) == 20500 and ir['_peak_mb'] < 400, (j.get('message'), ir and ir['_peak_mb'])); clean(out)

# ----------------------------------------------------------------------------- independent generators (not written by us)
def have(cmd): return shutil.which(cmd) is not None
tmp = tempfile.mkdtemp(prefix='gen_')
md_src = os.path.join(tmp, 'doc.md')
open(md_src, 'w', encoding='utf-8').write('''---
title: Pandoc Generated
---

# Alpha

Text with **bold**, *italic*, `code`, a [link](https://example.com/a) and a note.[^n]

## Beta

1. one
2. two
   - nested

| H1 | H2 |
|----|----|
| a  | b  |

Ελληνικό κείμενο: «δοκιμή».

[^n]: Footnote body.
''')
if have('pandoc'):
    outp = os.path.join(tmp, 'pandoc.docx'); subprocess.run(['pandoc', md_src, '-o', outp], check=True)
    j, out = run(outp); ir = j.get('ir')
    t('pandoc docx reads, coverage 100%', j['stage'] == 'ok' and ir['verification']['coverage'] == 1, j)
    if ir:
        t('pandoc docx: headings, table, footnote, link, nested list', len(blocks(ir, 'heading')) == 2 and len(blocks(ir, 'table')) == 1 and len(blocks(ir, 'footnote')) == 1 and any(x['href'] == 'https://example.com/a' for b in blocks(ir, 'paragraph') for x in b['runs']) and blocks(ir, 'list'))
    clean(out)
if have('soffice'):
    odt = os.path.join(tmp, 'doc.html')
    open(odt, 'w', encoding='utf-8').write('<html><head><meta charset="utf-8"><title>LibreOffice Generated</title></head><body><h1>Chapter One</h1><p>Plain <b>bold</b> <i>italic</i> text. Ελληνικά: ά έ ή.</p><h2>Part</h2><ul><li>a</li><li>b<ul><li>c</li></ul></li></ul><table border="1"><tr><th>X</th><th>Y</th></tr><tr><td colspan="2">span</td></tr></table></body></html>')
    p = subprocess.run(['soffice', '--headless', '--convert-to', 'docx:MS Word 2007 XML', '--outdir', tmp, odt], capture_output=True, text=True, timeout=180)
    lo = os.path.join(tmp, 'doc.docx')
    if os.path.exists(lo):
        j, out = run(lo); ir = j.get('ir')
        t('LibreOffice docx reads, coverage 100%', j['stage'] == 'ok' and ir['verification']['coverage'] == 1, j.get('message') or (ir and ir['verification']))
        if ir:
            t('LibreOffice docx: heading levels, list, merged cell, Greek', [b['level'] for b in blocks(ir, 'heading')][:2] == [1, 2] and blocks(ir, 'list') and any(c['colspan'] == 2 for b in blocks(ir, 'table') for r_ in b['rows'] for c in r_) and any('ά έ ή' in txt(b['runs']) for b in blocks(ir, 'paragraph')), [(b['type']) for b in ir['blocks']])
        clean(out)
    else:
        t('LibreOffice produced a docx', False, p.stderr[-300:])
# One style for every heading, and the outline only in the numbering.
sys.path.insert(0, HERE); import generate_docx as g
one = os.path.join(tmp, 'one-style.docx')
g.build(one, ''.join([g.para('Policy', 'Title')] + [x for n, h in ((0, 'Purpose'), (1, 'Scope'), (2, 'Offices'), (0, 'Rules'), (1, 'Access')) for x in (g.para(h, 'HeadingNoNum', num=(1, n)), g.para(f'Text about {h}.'))]))
j, out = run(one); ir = j.get('ir')
t('one heading style, outline in the numbering: levels follow the numbers', ir and [(b['level'], txt(b['runs'])) for b in blocks(ir, 'heading')] == [(1, '1. Purpose'), (2, '1.1 Scope'), (3, '1.1.1 Offices'), (1, '2. Rules'), (2, '2.1 Access')], ir and [(b['level'], txt(b['runs'])) for b in blocks(ir, 'heading')])
clean(out)
shutil.rmtree(tmp, ignore_errors=True)

print(f"\nRESULT pass={res['pass']} fail={res['fail']}")
json.dump({'pass': res['pass'], 'fail': res['fail'], 'rows': rows}, open(os.path.join(HERE, 'last_reader_results.json'), 'w'), ensure_ascii=False, indent=1, default=str)
sys.exit(1 if res['fail'] else 0)
