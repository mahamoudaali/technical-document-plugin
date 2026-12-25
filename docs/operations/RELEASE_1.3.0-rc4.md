# Release candidate 1.3.0-rc4

24 December 2026. **Not published and not approved for production.** For demonstration, user acceptance testing and technical review.

| Item | Value |
| --- | --- |
| Package | `technical-document-publisher.zip`, 2837271 bytes, built with `bash tools/build.sh` |
| SHA-256 | `ae1777cc09739a4dfa285ab2937371109acd4f214d74e19a684e5849db27ad6c` |
| Plugin code | commit `e5b38836e9d41fd436e4b9223387498ad7a15024` |
| Requires | WordPress 6.2, PHP 8.0. Tested on WordPress 7.2 with PHP 8.3 |
| Software list | [sbom/](../../sbom/) (CycloneDX), [notices](../../THIRD_PARTY_NOTICES.md) |
| Changes | [CHANGELOG](../../CHANGELOG.md) |

## Install, upgrade, go back

New site: [installation](INSTALLATION.md), then [give editors the rights](RUNBOOK.md#give-an-editor-the-rights). Existing site: [update to rc4 and going back](UPGRADE_AND_ROLLBACK.md#updating-to-130-rc4). Back up private storage with the database and `uploads`.

## Playground

`blueprint.json` and `demo/blueprint.json` install the plugin code commit above. **The links work only after that commit is on GitHub**, without squash or rebase. Print a link with `node tools/playground-link.mjs demo/blueprint.json` ([guide](PLAYGROUND.md)).

## Tests

Run on the plugin code commit above, with AI assistance and no human witness.

| Check | Result |
| --- | --- |
| WordPress suites `run`, `run_rc2`, `run_docx`, `run_browser`, `run_remediation`, `security` | 84, 85, 63, 88, 72, 45 pass, 0 fail |
| Browser import and publication, invented files | Chromium 79/79, released Firefox 162 63/63 |
| Same with the twelve supplied documents (not in the repository) | Chromium 79/79, Firefox 63/63 |
| Headings and levels of the twelve documents against the supplied list (Chromium) | 112/112. The rules were tuned on these files |
| Import screen; Word reader | 5 and 115 pass |

Run on `79a4e0d` or just after it. Since then only the help block of `wp tdpub publish` (which made the command work), language files, guides and notes changed.

| Check | Result |
| --- | --- |
| Browser converter, ESLint, `check-build`, `npm audit`; Python (1 skipped, 2 deselected) | 20 pass, clean; 36 pass |
| Responsive and accessibility (axe), public pages, admin accessibility, admin journey | 167, 32, 16, 16 pass |
| Multisite; failure injection; compatibility smoke | 10, 53, 16 pass |
| Upgrade, deactivation and rollback from the public rc3 build and the first remediation build | Published pictures and originals kept; unpublished ones private |
| PHPCS security rules, PHP 8.0 compatibility, bandit (high) | Clean |
| **pip-audit, both constraint files** | **FAIL**: Pillow 13.0.0, [GHSA-rr9w-vmjp-9cg9](https://github.com/advisories/GHSA-rr9w-vmjp-9cg9) (CVE-2026-137940) |

**Not run:** CI on these commits, Safari, the file dialog by hand, `tests/upgrade/upgrade_test.sh` (RC1 packages are not in the repository), `tests/http/private_exposure.py` (needs nginx and Apache with PHP-FPM; a trial on PHP's built-in server was not valid), Docker, OCR tests, Playground with this code, WPML, the real theme and hosting, assistive technology, editors.

## Accuracy: Word and PDF

Use the Word file with heading styles when there is one. On unseen files the last independent round found: PDF precision 0.09, recall 0.17, levels 0.64 (**release-blocking for automatic contents lists**, [details](../assurance/PDF_HEADINGS_LIMITATION.md)); Word 1.00, 0.80, 0.74. A PDF import cannot be published or scheduled until an editor confirms the headings; a later change to title or text cancels the confirmation. The control records a statement; it does not measure accuracy.

## Risk register

| ID | Risk | Severity | Action and owner | Closed when |
| --- | --- | --- | --- | --- |
| R-1 | PDF headings of new files mostly wrong or missing | Critical for that function | Mandatory review (in place); product owner | [Closing conditions](../assurance/PDF_HEADINGS_LIMITATION.md#when-the-blocker-can-be-closed) |
| R-2 | Word headings: about one in five missed | High | Editors check; content owner | Accepted after ten real documents |
| R-3 | Real theme, hosting, WPML untested | High | [Staging plan](STAGING_DEPLOYMENT.md); infrastructure | Staging evidence |
| R-4 | No accessibility or usability test by people | High | [Manual tests](../assurance/MANUAL_ACCESSIBILITY_TESTS.md); accessibility lead | Report without serious findings |
| R-5 | Tests, fixes and review are AI-assisted; no independent human review or penetration test | High | [Reviewer guide](../REVIEWER_GUIDE.md); enterprise architecture | Review closed |
| R-6 | Pillow advisory, no fixed release on PyPI. Only the optional Python engine uses it; the plugin does not call `ImageMath` (use inside Docling not verified) | Medium | Keep that engine off; plugin maintainer updates to 13.1.0 when released | pip-audit passes |
| R-7 | A user with WordPress edit rights but no publish right can edit or withdraw a **published** document | Medium | Decide; product owner | Decision recorded |
| R-8 | Public picture responses are cached up to 5 minutes; while the plugin is off, published pictures are ordinary files | Low | Set cache rules; infrastructure | Accepted |
| R-9 | Files an editor chose from the Media Library stay public; image-editor copies are new public files | Medium | Editor guidance; data protection officer | Rule approved |
| R-10 | Old originals stay public; original PDFs may not be accessible | Medium | Retention rule and accessibility statement; site owner | Published |
| R-11 | Code that writes directly to the database is outside the publication controls | Low | Accept | Accepted |
| R-12 | Safari not run on the current code | Low to medium | CI or a person on a Mac; test lead | Pass recorded |
| R-13 | No named deputy maintainer; `main` is unprotected | Medium | Name a person, protect the branch; solution owner | Done |
