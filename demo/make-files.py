#!/usr/bin/env python3
"""Writes demo/files from demo/content.json. PDF files are printed by Chromium, Word files are written directly.

usage: demo/make-files.py            (needs Node with Playwright; NODE_PATH must reach it)
"""
import html, json, os, subprocess, sys, tempfile
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', 'tests', 'docx'))
import generate_docx as d

VERSION = {'el': 'Έκδοση', 'en': 'Version'}
OWNER = {'el': 'Υπηρεσία Υποδειγμάτων (φανταστική)', 'en': 'Sample Office (fictional)'}
PRINT = '''const {chromium}=require('playwright');(async()=>{const b=await chromium.launch();const p=await b.newPage();
for(const j of JSON.parse(require('fs').readFileSync(process.argv[2]))){await p.setContent(j.html);await p.pdf({path:j.out,format:'A4',tagged:true,displayHeaderFooter:true,headerTemplate:j.head,footerTemplate:j.foot,margin:{top:'28mm',bottom:'25mm',left:'22mm',right:'22mm'}});}
await b.close();})();'''


def main():
    jobs, out = [], os.path.join(HERE, 'files')
    for doc in json.load(open(os.path.join(HERE, 'content.json')))['documents']:
        for age in ('old', 'new'):
            version, date = doc[age]
            parts = doc['sections'] + ([doc['changed']] if age == 'new' else [])
            path = os.path.join(out, f"{doc['id']}-{version}.{doc['format']}")
            label = f"{VERSION[doc['lang']]} {version}"
            if doc['format'] == 'pdf':
                body = [f"<h1>{html.escape(doc['title'])}</h1><p>{label}</p><p>{date}</p>"]
                for head, content in parts:
                    level = 2 + head.split(' ')[0].rstrip('.').count('.')
                    body.append(f'<h{level}>{html.escape(head)}</h{level}>')
                    for c in content:
                        if isinstance(c, str):
                            body.append(f'<p>{html.escape(c)}</p>')
                        elif 'list' in c:
                            body.append('<ul>' + ''.join(f'<li>{html.escape(x)}</li>' for x in c['list']) + '</ul>')
                        else:
                            row = lambda r, t: '<tr>' + ''.join(f'<{t}>{html.escape(x)}</{t}>' for x in r) + '</tr>'
                            body.append('<table>' + row(c['table'][0], 'th') + ''.join(row(r, 'td') for r in c['table'][1:]) + '</table>')
                small = 'font:9px DejaVu Sans;width:100%;padding:0 22mm;color:#333'
                jobs.append({'out': path, 'head': f'<div style="{small}">{html.escape(OWNER[doc["lang"]])}</div>', 'foot': f'<div style="{small}">{doc["code"]} · {label} · <span class="pageNumber"></span></div>',
                             'html': f'<!doctype html><html lang="{doc["lang"]}"><title>{html.escape(doc["title"])}</title><style>body{{font:11pt/1.55 "DejaVu Sans"}}h1{{font-size:20pt;line-height:1.25}}h2{{font-size:15pt;margin-top:9mm}}h3{{font-size:12.5pt}}table{{border-collapse:collapse;width:100%}}th,td{{border:1px solid #444;padding:2mm;text-align:left}}th{{background:#e8eef4}}</style>' + ''.join(body)})
                continue
            body = [d.para(doc['title'], 'Title'), d.para(label), d.para(date)]
            for head, content in parts:
                body.append(d.para(d.r(head, b=True)))  # bold line without a Heading style, as many real templates have
                for c in content:
                    if isinstance(c, str):
                        body.append(d.para(c))
                    elif 'list' in c:
                        body += [d.para(x, num=(2, 0)) for x in c['list']]
                    else:
                        body.append(d.table([d.row([d.cell(d.para(d.r(x, b=True))) for x in c['table'][0]], header=True)] + [d.row([d.cell(x) for x in r]) for r in c['table'][1:]]))
            d.build(path, ''.join(body), core_title=doc['title'], headers=[OWNER[doc['lang']]], footers=[('Έντυπο ' if doc['lang'] == 'el' else 'Form ') + doc['code'], label])
    with tempfile.TemporaryDirectory() as t:
        open(t + '/p.cjs', 'w').write(PRINT)
        json.dump(jobs, open(t + '/j.json', 'w'))
        subprocess.run(['node', t + '/p.cjs', t + '/j.json'], check=True)


if __name__ == '__main__':
    main()
