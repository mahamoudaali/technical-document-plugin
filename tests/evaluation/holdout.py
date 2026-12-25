#!/usr/bin/env python3
"""Score IR files of the holdout set against expected.json, written before the plugin was run. Method: README.md.

usage: holdout.py --docs DIR --ir DIR --expected expected.json [--out results.json]
Bold labels listed as "optional" may be headings or not: they are neither required nor counted as wrong.
A number that Word generates (a list label) is not in the expected text and is ignored in the output.
"""
import argparse, collections, json, os, re, sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from evaluate import align, ir_text, items, kept, norm, source_text, text  # noqa: E402


def key(s):
    """Spacing and letters that look the same in Greek and Latin do not decide whether two headings match."""
    s = norm(s).casefold().translate(str.maketrans('abehikmnoptxyvs', 'αβεηικμνορτχυνσ'))
    return re.sub(r'\s*([.:/,–-])\s*', r'\1', s)


def main():
    a = argparse.ArgumentParser()
    for x in ('docs', 'ir', 'expected'):
        a.add_argument('--' + x, required=True)
    a.add_argument('--out')
    a = a.parse_args()
    exp = json.load(open(a.expected, encoding='utf-8'))
    res, tot = {}, collections.Counter()
    for h, refs in exp['headings'].items():
        f = next(x for x in sorted(os.listdir(a.docs)) if x.rsplit('.', 1)[0] == h)
        ir = json.load(open(os.path.join(a.ir, h + '.json'), encoding='utf-8'))
        ref = [(lv, key(t)) for lv, t in refs]
        opt = [key(t) for t in exp['optional'][h]]
        raw = [(b['level'], norm(text(b['runs']))) for b in ir['blocks'] if b['type'] == 'heading']
        out = [(lv, key(t)) for lv, t in raw]
        bare = {t for _, t in ref if not re.match(r'\d', t)}
        out = [(lv, re.sub(r'^\d+(\.\d+)*[.)]?\s*', '', t) if any(re.sub(r'^\d+(\.\d+)*[.)]?\s*', '', t).startswith(b) for b in bare) else t) for lv, t in out]
        pairs = align(ref, out)
        i_, j_ = {i for i, _ in pairs}, {j for _, j in pairs}
        extra = [j for j in range(len(out)) if j not in j_]
        allowed = [j for j in extra if any(out[j][1].startswith(o[:40]) for o in opt)]
        wrong = [j for j in extra if j not in allowed]
        lv_ok = sum(ref[i][0] == out[j][0] for i, j in pairs)
        body, removed = ir_text(ir)
        # A page number is stored once with the pages it was on, so each page's own number is counted here.
        removed += ''.join(f' {p}' for r in ir.get('removed', []) if r['kind'] == 'page_number' for p in r['pages'] if str(p) != r['text'])
        w, c, miss, miss_c, _ = kept(re.sub(r'(?<!\S)[^\w\s]+(?!\S)', ' ', source_text(os.path.join(a.docs, f))), body + ' ' + removed, max(1, items(ir)) if f.endswith('.pdf') else 0)
        title = norm((ir['metadata'].get('title') or {}).get('text'))
        kinds = collections.Counter(b['type'] for b in ir['blocks'])
        res[h] = dict(file=f, expected=len(ref), output=len(out), matched=len(pairs), optional=len(allowed), wrong=len(wrong), level_ok=lv_ok,
                      missed=[refs[i][1] for i in range(len(ref)) if i not in i_], extra=[raw[j][1] for j in wrong],
                      levels=[[refs[i][1], refs[i][0], out[j][0]] for i, j in pairs if ref[i][0] != out[j][0]],
                      words=w, chars=c, words_missing=miss, chars_missing=miss_c, title=title, title_ok=key(title) == key(exp['title'][h]),
                      language=ir['metadata'].get('language'), version=norm((ir['metadata'].get('version') or {}).get('text')), blocks=dict(kinds))
        r = res[h]
        tot.update({k: r[k] for k in ('expected', 'output', 'matched', 'optional', 'wrong', 'level_ok', 'title_ok')})
        print(f"{h} {f}: {len(pairs)}/{len(ref)} headings found, {len(wrong)} wrong, {len(allowed)} optional; levels {lv_ok}/{len(pairs)}; words {w:.4f} chars {c:.4f}; title {'ok' if r['title_ok'] else 'DIFF: ' + title}; {dict(kinds)}")
        for k in ('missed', 'extra', 'levels', 'words_missing', 'chars_missing'):
            if r[k]:
                print('    ', k, len(r[k]), str(r[k])[:1500])
    agg = dict(files=len(res), **tot, precision=tot['matched'] / max(1, tot['matched'] + tot['wrong']), recall=tot['matched'] / max(1, tot['expected']),
               level_accuracy=tot['level_ok'] / max(1, tot['matched']), lowest_words=min(r['words'] for r in res.values()), lowest_chars=min(r['chars'] for r in res.values()))
    print(json.dumps(agg, indent=1))
    if a.out:
        json.dump({'files': res, 'aggregate': agg}, open(a.out, 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
    ok = min(agg['precision'], agg['recall'], agg['level_accuracy']) >= .95 and agg['lowest_words'] >= .99
    print('targets met' if ok else 'targets NOT met')
    return 0 if ok else 1


if __name__ == '__main__':
    sys.exit(main())
