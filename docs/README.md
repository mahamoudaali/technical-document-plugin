# Documentation

Start with the [installation guide](operations/INSTALLATION.md), [administrator guide](operations/ADMINISTRATOR_GUIDE.md) and [GOV.CY release checklist](../GOVCY-CHECKLIST.md).

- **Editors:** [illustrated guides in English and Greek](guides/README.md), as Word and PDF.
- **Administrators:** [runbook](operations/RUNBOOK.md), [release notes, known issues and risks](operations/RELEASE_1.3.0-rc4.md), [Playground guide](operations/PLAYGROUND.md).
- **Management:** [executive assessment](EXECUTIVE_ASSESSMENT.md) and the [release blocker for PDF contents lists](assurance/PDF_HEADINGS_LIMITATION.md), [future enhancements](engineering/FUTURE_ENHANCEMENTS.md).
- **Architects and reviewers:** [technical design](engineering/TECHNICAL_DESIGN.md), [decision records](engineering/ADR.md), [requirements traceability](assurance/REQUIREMENTS_TRACEABILITY.md), [compliance matrix](assurance/COMPLIANCE_MATRIX.md), [holdout report](assurance/HOLDOUT_REPORT.md), [reviewer guide](REVIEWER_GUIDE.md).
- **Solution owner:** [guide, 30 questions and demonstration script](knowledge-transfer/SOLUTION_OWNER_GUIDE.md).
- [PDF conversion in the browser](engineering/BROWSER_PDF.md), its [data format](IR_SCHEMA.md) and its [test report and requirements matrix](assurance/BROWSER_PDF_REPORT.md).
- [Operations](operations/) covers hosting, preflight, deployment and rollback.
- [Engineering](engineering/) includes the [release history](engineering/RELEASE_HISTORY.md) and describes the data model, design decisions, privacy and trust boundaries.
- [Assurance](assurance/) contains acceptance criteria, test plans and historical evidence. Results apply only to the builds and environments named in each report. Some reports cite `evidence/` and `release/` artefacts that are not stored in this repository.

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
