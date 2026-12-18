# Contributing

Start from `main` and keep each pull request focused on a single change. Include the behaviour before and after the change, a regression test and any migration or rollback steps.

## Local checks

Run the checks relevant to the files you changed from the repository root. See [test prerequisites](docs/README.md#reproduce-the-release-checks) and the [test workflow](.github/workflows/tests.yml) for dependencies.

```sh
node --test tests/js/import.test.cjs
python3 tests/docx/test_reader.py
python3 -m pytest -q tests/python
bash tools/build.sh
git diff --check
```

Use a disposable WordPress site for integration tests. Run `wp eval-file tests/wp/run_docx.php` with the test fixtures installed. For changes to rendering or publication, verify English and Greek previews, contents anchors, downloads and version history.

## Review criteria

- Preserve PHP 8.0 compatibility and use WordPress APIs for permissions, escaping and database access.
- Keep production documents, credentials and logs out of the repository. Use synthetic input for regression tests.
- Document changes to the converter schema, post metadata and administrative settings.
- Report security issues through the [private disclosure process](SECURITY.md).
