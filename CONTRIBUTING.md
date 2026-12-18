# Contributing
1. Branch from the default branch; one change per branch.
2. Run before every push: `python3 tests/docx/generate_docx.py && python3 tests/docx/test_reader.py` (offline), and on a test WordPress site `wp eval-file tests/wp/run_docx.php`, `tests/wp/run.php`, `tests/security/run.php` (see `tests/compat/make_site.sh`).
3. Keep PHP 8.0-compatible (no `readonly`, enums, `array_is_list`). Escape late, prepare all SQL, check capabilities and nonces.
4. Never claim a test passed that was not executed; add new hostile inputs to `tests/docx/generate_docx.py`.
5. **Never commit** real documents, personal data, credentials or production URLs. Test credentials in `tests/` are throw-away local values.
6. Security issues: follow SECURITY.md, not a public issue.
