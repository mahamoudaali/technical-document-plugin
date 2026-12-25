#!/usr/bin/env python3
"""Score IR files against reference headings and the source documents. Definitions: README.md in this folder.

usage: evaluate.py --docs DIR --ir DIR --headings Headings.csv --inventory Inventory.csv [--out results.json]
The IR of "Document_01_Old.pdf" is expected at DIR/01_Old.json.
"""
import argparse, collections, csv, json, os, re, sys, unicodedata, zipfile


def norm(s):
    s = unicodedata.normalize('NFKC', s or '')
    return re.sub(r'\s+', ' ', re.sub('[\u00ad\u200b-\u200d\ufeff\u2060]', '', s)).strip()


def text(runs):
    return ''.join(' ' if r.get('br') else r['text'] for r in runs or [] if not r.get('fnref'))


def same(ref, out):
    """'exact', 'first line' or ''."""
    if ref == out:
        return 'exact'
    if re.sub(r'(?<=[^\W\d_])\d{1,2}(?=\s|$|[:.])', '', ref) == out:
        return 'footnote'
    return 'first line' if out.startswith(ref) and not out[len(ref):len(ref) + 1].isalnum() else ''


def align(ref, out):
    """Longest common subsequence in document order."""
    n, m = len(ref), len(out)
    t = [[0] * (m + 1) for _ in range(n + 1)]
    for i in range(n - 1, -1, -1):
        for j in range(m - 1, -1, -1):
            t[i][j] = max(t[i + 1][j], t[i][j + 1], (1 + t[i + 1][j + 1]) if same(ref[i][1], out[j][1]) else 0)
    i = j = 0
    pairs = []
    while i < n and j < m:
        if same(ref[i][1], out[j][1]) and t[i][j] == 1 + t[i + 1][j + 1]:
            pairs.append((i, j)); i += 1; j += 1
        elif t[i + 1][j] >= t[i][j + 1]:
            i += 1
        else:
            j += 1
    return pairs


def ir_text(ir):
    body = []
    for b in ir['blocks']:
        body.append(text(b.get('runs')))
        body.append(text(b.get('caption')))
        if b['type'] == 'list':
            stack = list(b['items'])
            while stack:
                it = stack.pop()
                body.append(text(it['runs'])); stack += it['children']
        for row in b.get('rows', []) if b['type'] == 'table' else []:
            body += [text(c['runs']) for c in row]
    for k, v in ir['metadata'].items():
        if isinstance(v, dict):
            body.append(v.get('raw') or v.get('text') or '')
    # a running header is listed once with the pages it was printed on
    return ' '.join(body), ' '.join(' '.join([r['text']] * max(1, len(r.get('pages') or []))) for r in ir.get('removed', []))


def source_text(path):
    if path.endswith('.pdf'):
        import pypdfium2
        pdf = pypdfium2.PdfDocument(path)
        # PDFium marks a hyphen at a line end as U+FFFE or U+0002; it is a hyphen on the page
        return ' '.join(p.get_textpage().get_text_range() for p in pdf).replace('\ufffe', '-').replace('\x02', '-')
    from lxml import etree
    w = '{http://schemas.openxmlformats.org/wordprocessingml/2006/main}'
    z = zipfile.ZipFile(path)
    out = []
    for part in ('word/document.xml', 'word/footnotes.xml', 'word/endnotes.xml'):
        if part not in z.namelist():
            continue
        root = etree.fromstring(z.read(part), etree.XMLParser(resolve_entities=False, no_network=True))
        for fb in list(root.iter('{http://schemas.openxmlformats.org/markup-compatibility/2006}Fallback')):
            fb.getparent().remove(fb)
        for p in root.iter(w + 'p'):
            line = ''
            for e in p.iter(w + 't', w + 'tab', w + 'br', w + 'noBreakHyphen'):
                if next(e.iterancestors(w + 'p')) is not p or any(a.tag in (w + 'del', w + 'tabs') for a in e.iterancestors()):
                    continue
                line += (e.text or '') if e.tag == w + 't' else '-' if e.tag == w + 'noBreakHyphen' else ' '
            out.append(line)
    return '\n'.join(out)


MARKER = r'^\s*(?:[•●○◦▪■✓✔➢➔\uf0a7\uf0b7\uf0fc]|[-–](?=\s+\D)|(?:\d{1,2}|[ivx]{1,5}|[α-ω]|στ|[a-z])[.)])\s'


def items(ir):
    n = 0
    for b in ir['blocks']:
        stack = list(b['items']) if b['type'] == 'list' else []
        while stack:
            n += 1
            stack += stack.pop()['children']
    return n


def kept(source, output, markers=0):
    """Shares of words and characters found again. `markers`: list labels that may have become list structure."""
    text_, became = [], 0
    for line in source.splitlines():
        if became < markers and re.match(MARKER, line):
            line, became = re.sub(MARKER, '', line, count=1), became + 1
        text_.append(line)
    out = norm(output)
    src = collections.Counter(norm('\n'.join(text_)).split())
    left = src - collections.Counter(out.split())
    if markers:  # the two libraries may put a space in different places
        solid = out.replace(' ', '')
        left = collections.Counter({w: n for w, n in left.items() if len(w) < 4 or w not in solid})
    chars = collections.Counter(re.sub(r'\s', '', norm('\n'.join(text_))))
    lost = chars - collections.Counter(re.sub(r'\s', '', out))
    return (1 - sum(left.values()) / max(1, sum(src.values())), 1 - sum(lost.values()) / max(1, sum(chars.values())), [f'{w} x{n}' for w, n in left.most_common(8)], ''.join(sorted(lost.elements()))[:40], became)


def main():
    a = argparse.ArgumentParser()
    for x in ('docs', 'ir', 'headings', 'inventory'):
        a.add_argument('--' + x, required=True)
    a.add_argument('--out')
    a = a.parse_args()
    ref = collections.defaultdict(list)
    for r in csv.DictReader(open(a.headings, encoding='utf-8-sig')):
        ref[os.path.basename(r['File'])].append((int(r['Level']), norm(r['Text or first line'])))
    inv = {os.path.basename(r['File']): r for r in csv.DictReader(open(a.inventory, encoding='utf-8-sig'))}
    res, tot = {}, collections.Counter()
    for f in sorted(ref):
        ir = json.load(open(os.path.join(a.ir, re.sub(r'^Document_|\.\w+$', '', f) + '.json')))
        out = [(b['level'], norm(text(b['runs']))) for b in ir['blocks'] if b['type'] == 'heading']
        pairs = align(ref[f], out)
        lv = sum(ref[f][i][0] == out[j][0] for i, j in pairs)
        body, removed = ir_text(ir)
        src = source_text(os.path.join(a.docs, f))
        w, c, miss, miss_c, became = kept(src, body + ' ' + removed, max(1, items(ir)) if f.endswith('.pdf') else 0)
        strict = kept(src, body + ' ' + ' '.join(r['text'] for r in ir.get('removed', [])))[:2]
        w_body = kept(src, body)[0]
        meta = {k: norm((ir['metadata'].get(k) or {}).get('text')) for k in ('title', 'version', 'identifier')}
        i_, j_ = {i for i, _ in pairs}, {j for _, j in pairs}
        n = inv.get(f, {})
        res[f] = dict(reference=len(ref[f]), output=len(out), matched=len(pairs), level_ok=lv,
                      precision=len(pairs) / max(1, len(out)), recall=len(pairs) / len(ref[f]), level_accuracy=lv / max(1, len(pairs)),
                      missed=[t for i, (_, t) in enumerate(ref[f]) if i not in i_], extra=[t for j, (_, t) in enumerate(out) if j not in j_],
                      words_kept=w, words_in_body=w_body, list_labels_as_structure=became, strict_words=strict[0], strict_chars=strict[1], chars_kept=c, words_missing=miss, chars_missing=miss_c, metadata=meta,
                      version_ok=meta['version'] == n.get('Version', '').strip(), title_ok=meta['title'].casefold() == norm(n.get('Title')).casefold(), title_reference=norm(n.get('Title')))
        tot.update(reference=len(ref[f]), output=len(out), matched=len(pairs), level_ok=lv, version_ok=res[f]['version_ok'], title_ok=res[f]['title_ok'])
    agg = dict(files=len(res), **tot, precision=tot['matched'] / tot['output'], recall=tot['matched'] / tot['reference'], level_accuracy=tot['level_ok'] / tot['matched'],
               lowest_words_kept=min(r['words_kept'] for r in res.values()), lowest_chars_kept=min(r['chars_kept'] for r in res.values()))
    for f, r in res.items():
        print(f"{f:22} H {r['matched']}/{r['reference']} ref, {r['output']} out  P {r['precision']:.3f} R {r['recall']:.3f} L {r['level_accuracy']:.3f}  words {r['words_kept']:.4f} chars {r['chars_kept']:.4f} (strict {r['strict_words']:.4f}/{r['strict_chars']:.4f})  v {r['metadata']['version']} {'ok' if r['version_ok'] else 'DIFF'}  title {'ok' if r['title_ok'] else 'DIFF: ' + r['metadata']['title'] + ' <> ' + r['title_reference']}")
        for k in ('missed', 'extra', 'words_missing', 'chars_missing'):
            if r[k]:
                print('      ', k, r[k])
    print(json.dumps(agg, indent=1))
    if a.out:
        json.dump({'files': res, 'aggregate': agg}, open(a.out, 'w'), ensure_ascii=False, indent=1)
    ok = min(agg['precision'], agg['recall'], agg['level_accuracy']) >= .95 and min(agg['lowest_words_kept'], agg['lowest_chars_kept']) >= .99
    print('targets met' if ok else 'targets NOT met')
    return 0 if ok else 1


if __name__ == '__main__':
    sys.exit(main())
