#!/usr/bin/env bash
# Builds dist/technical-document-publisher.zip (installable through Plugins > Add New > Upload) and dist/SHA256SUMS.txt.
# Ships only runtime files: no tests, fixtures, caches, VCS data, node_modules, virtualenvs or credentials.
set -euo pipefail
cd "$(dirname "$0")/.."
NAME=technical-document-publisher
rm -rf dist && mkdir -p dist/stage
cp -r "$NAME" "dist/stage/$NAME"
find "dist/stage" \( -name '__pycache__' -o -name '.pytest_cache' -o -name '*.pyc' -o -name '.DS_Store' -o -name '.env*' -o -name '*.pem' -o -name '*.key' \) -prune -exec rm -rf {} +
find "dist/stage" -type d -empty -delete
( cd dist/stage && python3 - "$NAME" <<'PY'
import sys, zipfile, os
root = sys.argv[1]; out = f"../{root}.zip"
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for d, dirs, files in os.walk(root):
        dirs.sort()
        for f in sorted(files):
            p = os.path.join(d, f); i = zipfile.ZipInfo.from_file(p, p); i.date_time = (2026, 1, 1, 0, 0, 0)  # reproducible
            i.compress_type = zipfile.ZIP_DEFLATED; z.writestr(i, open(p, "rb").read())
PY
)
rm -rf dist/stage
( cd dist && sha256sum "$NAME.zip" > SHA256SUMS.txt )
mkdir -p release/rc2 && cp dist/$NAME.zip release/rc2/$NAME-rc2.zip   # RC1 artefacts in release/ are never overwritten
echo "built dist/$NAME.zip"; cat dist/SHA256SUMS.txt
