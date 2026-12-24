# Documentation

Start with the [installation guide](operations/INSTALLATION.md), [administrator guide](operations/ADMINISTRATOR_GUIDE.md) and [GOV.CY release checklist](../GOVCY-CHECKLIST.md).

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

The [Playground blueprint](../tests/playground/blueprint.json) pins a reviewed source revision. Update its Git reference and all raw fixture URLs together for future release tests. Never use real source documents in public fixtures.
