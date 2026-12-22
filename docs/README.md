# Documentation

Start with the [installation guide](operations/INSTALLATION.md), [administrator guide](operations/ADMINISTRATOR_GUIDE.md) and [GOV.CY release checklist](../GOVCY-CHECKLIST.md).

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

## Playground revisions

The [blueprint](../tests/playground/blueprint.json) installs the plugin from `main`, uses the latest WordPress release and downloads synthetic fixtures from a fixed commit. A successful demo alone cannot identify the tested build.

For a reproducible review, pin the plugin reference and WordPress version in a separate review blueprint. Record its URL, the plugin commit, the fixture commit and the PHP and WordPress versions with the results. Keep real documents out of public fixtures.
