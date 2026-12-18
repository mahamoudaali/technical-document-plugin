#!/usr/bin/env python3
"""Reproducible ZIP: zipdir.py OUT.zip PREFIX SRC[:SUBPATH] ... ; files sorted, fixed timestamps, no caches/pyc."""
import os, sys, zipfile
out, prefix, *srcs = sys.argv[1:]
SKIP = ("__pycache__", ".pytest_cache", ".DS_Store")
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for s in srcs:
        src, _, sub = s.partition(":")
        entries = []
        if os.path.isdir(src):
            for d, dirs, files in os.walk(src):
                dirs[:] = sorted(x for x in dirs if x not in SKIP)
                for f in sorted(files):
                    if f.endswith(".pyc") or f in SKIP: continue
                    p = os.path.join(d, f); entries.append((p, os.path.relpath(p, src)))
        else:
            entries.append((src, os.path.basename(src)))
        for p, rel in sorted(entries, key=lambda e: e[1]):
            name = "/".join(x for x in (prefix if not sub else prefix, sub, rel) if x) if sub else "/".join(x for x in (prefix, rel) if x)
            i = zipfile.ZipInfo(name, date_time=(2026, 1, 1, 0, 0, 0)); i.compress_type = zipfile.ZIP_DEFLATED; i.external_attr = 0o644 << 16
            z.writestr(i, open(p, "rb").read())
