# Documentation

Start with the [installation guide](operations/INSTALLATION.md), [administrator guide](operations/ADMINISTRATOR_GUIDE.md) and [GOV.CY release checklist](../GOVCY-CHECKLIST.md).

- [Editor guide in English and Greek](operations/EDITOR_GUIDE.md) and [Playground guide](operations/PLAYGROUND.md).
- [PDF conversion in the browser](engineering/BROWSER_PDF.md), its [data format](IR_SCHEMA.md) and its [test report and requirements matrix](assurance/BROWSER_PDF_REPORT.md).
- [Operations](operations/) covers hosting, preflight, deployment and rollback.
- [Engineering](engineering/) includes the [release history](engineering/RELEASE_HISTORY.md) and describes the data model, design decisions, privacy and trust boundaries.
- [Assurance](assurance/) contains acceptance criteria, test plans and historical evidence. Results apply only to the builds and environments named in each report.

## Reproduce the release checks

Run the following from the repository root with Node.js 20+, PHP and Python installed. For PDF tests install the native converter requirements, pytest and ReportLab. The synthetic PDF generator expects Liberation Sans. Greek regression tests use DejaVu Sans.

```sh
node --test tests/js/import.test.cjs
python3 tests/docx/test_reader.py
python3 -m pytest -q tests/python
bash tools/build.sh
```

For the browser converter, use Node.js 22:

```sh
cd browser-converter && npm ci && npm run lint && npm test && npm run check-build
```

`tests/e2e/site.sh` creates a throw-away WordPress site, and `tests/e2e/browser-pdf.cjs` drives its import screen in Chromium. The [Playground guide](operations/PLAYGROUND.md) covers the blueprints. Never use real source documents in public fixtures.
