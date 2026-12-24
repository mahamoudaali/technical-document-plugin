# Repository governance

## Branch protection for `main`

Recommended ruleset (Settings → Rules → Rulesets). It is not enforced by anything in this file.

- Require a pull request. Require conversation resolution.
- Require review from code owners once a second maintainer exists. A sole maintainer cannot approve their own pull request.
- Require branches to be up to date before merging.
- Block force pushes and branch deletion.
- Enable automatic deletion of head branches after merge.
- Enable secret scanning with push protection, Dependabot alerts and security updates, and private vulnerability reporting.

### Required checks

`php-lint (8.0)` to `php-lint (8.4)`, `php-static`, `python-static`, `secrets`, `codeql (python)`, `codeql (javascript-typescript)`, `docx-reader`, `import-ui`, `pdf-native`, `package`.

Update this list when a workflow job is added or renamed.

## Releases

1. Versions follow `MAJOR.MINOR.PATCH`, with `-rcN` for candidates.
2. Prepare on `release/<version>`: plugin header, version constant and `CHANGELOG.md` agree.
3. Merge through a pull request with all required checks passing.
4. After maintainer approval, tag the merge commit `v<version>` and publish a GitHub release. Mark candidates as pre-releases.
5. Attach the ZIP from `bash tools/build.sh` and `SHA256SUMS.txt`.

A release candidate is for demonstration, staging and acceptance testing. Production use needs a recorded approval against the [deployment checklist](../../GOVCY-CHECKLIST.md). Publishing a tag does not grant it.

## Dependencies

Dependabot proposes updates weekly. Before merging a converter update, resolve the full constraint set:

```sh
pip install --dry-run -r technical-document-publisher/converter/requirements-docling.txt -c technical-document-publisher/converter/constraints-docling.txt --extra-index-url https://download.pytorch.org/whl/cpu
```

CI audits the Docling constraints for known vulnerabilities but does not install them, so passing checks do not show that they resolve. Update the matching file in `sbom/` when a pinned version changes.
