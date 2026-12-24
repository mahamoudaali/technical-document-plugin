# Contributing

Start from `main` and keep each pull request focused on a single change. Include the behaviour before and after the change, a regression test and any migration or rollback steps.

## Branches and commits

Name branches `<type>/<short-description>` in lower case with hyphens.

| Prefix | Use |
| --- | --- |
| `feature/` | New behaviour |
| `fix/` | Defect or security fix that is safe to discuss publicly |
| `docs/` | Documentation only |
| `chore/` | Tooling, dependencies and repository maintenance |
| `release/` | Release preparation, for example `release/1.3.0` |

Tool-generated names such as `claude/…` or `codex/…` should be renamed to this scheme before a pull request is opened. Dependabot keeps its own `dependabot/` prefix. Existing branches are not renamed.

Write a short imperative commit subject that says what changes. Keep author and co-author trailers, including AI assistance, intact.

## Pull requests

- Open against `main`. Use a draft until it is ready for review.
- All required checks must pass. Do not skip or disable a check to merge; fix it or record the decision in the pull request.
- Close or update superseded pull requests and delete merged branches.
- See [repository governance](docs/engineering/REPOSITORY_GOVERNANCE.md) for release and protection rules.

## AI assistance

Parts of the code, tests and documentation were written with AI coding assistants, including Claude and Codex. If you use one, say so in the pull request description. You remain responsible for the change.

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
