# Requirements traceability

Release candidate 1.3.0-rc4. Status words: PASS, PARTIAL, FAIL, BLOCKED, NOT TESTED. A requirement is PASS only if a test ran. The earlier matrix for the server engine and RC2 is [TRACEABILITY_MATRIX.md](TRACEABILITY_MATRIX.md).

Test names: **B** `tests/wp/run_browser.php`, **R** `tests/wp/run.php`, **R2** `tests/wp/run_rc2.php`, **D** `tests/wp/run_docx.php`, **S** `tests/security/run.php`, **W** `tests/docx/test_reader.py`, **C** `browser-converter/test`, **UI** `tests/js/import.test.cjs`, **E** `tests/e2e/browser-pdf.cjs`. Manual tests are the cases of the [UAT plan](UAT_PLAN.md); none has been run by a person yet.

| ID | Requirement | Acceptance criterion | Source | Automated test | Manual test | Evidence | Status | Gap |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| F-01 | Import PDF without server software | PDF becomes a draft in the browser | `assets/js/admin.js`, `browser-converter/src/worker.js` | C, E | UAT import | [Report](BROWSER_PDF_REPORT.md) | PASS | |
| F-02 | Import Word | .docx becomes a draft | `Docx/Reader.php` | W, D, E | UAT import | Report | PASS | |
| F-03 | Keep the text | At least 99 % of words | `normalize.js`, `Importer::reconcile` | C, W, evaluation | Compare with the original | [Holdout](HOLDOUT_REPORT.md): lowest 99.19 % | PASS | |
| F-04 | Find headings, acceptance set | Precision and recall 0.95 | `headings.js`, `Docx/VisualHeadings.php`, `Reader::numbered_depth` | Evaluation | | 1.00 on 12 files | PASS | The rules were tuned on these files |
| F-05a | Find headings, new Word files | Precision, recall and levels 0.95 | Same | Holdout | Check every import | 1.00 / 0.80 / 0.74 | FAIL | Editor completes the headings |
| F-05b | Find headings, new PDF files | Precision, recall and levels 0.95 | Same | Holdout | Set headings by hand | 0.09 / 0.17 / 0.64 | FAIL | [Release-blocking](PDF_HEADINGS_LIMITATION.md) for automatic contents lists |
| F-06 | Tables with header cells | Regular tables rebuilt, others kept as text with a warning | `tables.js`, `BlockCompiler::table` | C, W, B | UAT review | Report | PASS | Tables without lines stay text |
| F-05c | PDF headings are confirmed by a person | No publication of an unpublished PDF draft without a confirmation of its current text, on every WordPress route | `Lifecycle::needs_heading_review`, `gate_publish`, `on_transition`, `check_scheduled`, `publish_version` | B, E, X | UAT-23 | B: HEAD-1 to 9; X: F03, F04 | PASS | Records a statement, does not measure. Direct database writes publish without it |
| F-07 | Contents list | Every heading of levels 2 to 4 is linked | `Toc::render` | R, E | Preview | 0 broken links | PASS | |
| F-08 | Title, version, date, identifier | Proposed, editor can change | `Importer`, `Matcher::remember` | B, E | UAT details | 12/12 titles and versions; 3/6 and 2/5 titles on unseen files | PARTIAL | Titles in cover blocks are missed |
| F-09 | Match editions | Right family, never a guess | `Matcher::match` | B, E | UAT versions | 6/6 pairs | PASS | |
| F-10 | One current version | Exactly one after every publication | `Lifecycle::publish_version`, `Lock` | R, B | UAT versions | R: CON, LIF | PASS | |
| F-11 | Older edition added later | Goes to the history, current page stays | `Lifecycle::is_older` | R2, E | | Report | PASS | |
| F-12 | Version history and permanent address | Old pages open, address stays | `Frontend::resolve_family`, `Lifecycle::history` | R, E | UAT public page | Report | PASS | |
| F-13 | Original download | Same bytes as the upload | `Media`, `Frontend::view` | R, E | UAT public page | SHA-256 equal, 12/12 and 19/19 | PASS | |
| F-14 | Editable in Gutenberg | No recovery warning | `BlockCompiler` | E | UAT review | 0 invalid blocks | PASS | |
| F-15 | Clear refusals | Plain message, nothing left behind | `Source::check`, `PdfPreflight`, `PdfEngine::errors` | B, D, E | UAT errors | 19/19 | PASS | |
| F-16 | Cancel and retry | Nothing is saved after cancel | `Jobs::cancel`, `Jobs::retry` | B, E | | Report | PASS | |
| F-17 | Greek and English interface | All plugin texts in the person's language | `languages/`, `admin.js` | B, E | Read by a Greek speaker | Screens in the [guides](../guides/README.md) | PASS | Some WordPress texts stay English |
| F-18 | Guides for editors | Full, quick, FAQ, checklist; two languages; Word and PDF | `docs/guides/source` | Instructions tried by script | Reading by editors | [Guides](../guides/README.md) | PARTIAL | No editor has tried them |
| F-19 | Demonstration in Playground | Empty and populated site work from a fresh browser | `blueprint.json`, `demo/` | CI populate, X: F06-1 | Open the links | [Release notes](../operations/RELEASE_1.3.0-rc4.md) | UNVERIFIED | Needs the release commit on GitHub |
| S-01 | Rights on every route | Refused without right and nonce; scheduling included | `Rest`, `Caps`, `Lifecycle` | S, X | UAT-23 | S: 45 pass; X: F01-0 to 14 | PASS | |
| S-07 | Files of unpublished documents are private | Sources and extracted pictures not listed or readable anonymously in any state except published | `SourceVault` | X | UAT-24, UAT-25 | X: F02-*, IMG-*, UPG-*, DEA-* | PASS | Files chosen from the Media Library are not covered |
| S-02 | Import belongs to its owner | Others cannot see or change it | `Rest::owns`, `Jobs::recent` | S | | S: 45 pass | PASS | People who may edit others' content keep access |
| S-03 | Browser result is untrusted | Hostile results refused or cleaned | `IrSanitizer::clean`, `Jobs::open_waiting` | B | | B: 88 pass | PASS | |
| S-04 | Hostile files | Bombs, traversal, scripts, macros refused | `Docx/Package.php`, `PdfPreflight` | W, D, S | | Suites | PASS | |
| S-05 | No outside service by default | No request to another host | `PdfEngine::automatic` | E | | 0 requests | PASS | |
| S-06 | No known vulnerable dependency | Audits clean | `constraints-*.txt` | npm audit, pip-audit | | pip-audit fails: Pillow 13.0.0, CVE-2026-137940 | BLOCKED | No fixed release exists yet |
| A-01 | WCAG 2.2 AA on public pages | No finding, and manual audit | Template, `Toc`, `Frontend` | E with axe | [Manual tests](MANUAL_ACCESSIBILITY_TESTS.md) | 0 findings | PARTIAL | No test by people |
| Q-01 | Chromium, Firefox | All checks pass | | E | | Chromium 79/79, released Firefox 63/63, both sets of files | PASS | |
| Q-02 | Safari | All checks pass | | E with safaridriver | A person on a Mac | 63/63 before the security changes | UNVERIFIED | No macOS machine |
| Q-03 | Performance | Draft in under 10 s for 10 pages | | Measured | | 1.4 to 2.1 s | PASS | One machine only |
| Q-04 | Reproducible package | Same bytes on two builds | `tools/build.sh` | CI package | | Two builds compared | PASS | |
| Q-05 | Real theme, hosting, WPML | Works on staging | | | [Staging plan](../operations/STAGING_DEPLOYMENT.md) | | NOT TESTED | No access |
| Q-06 | Results agree with the supplied QA report | Compared line by line | | | | | BLOCKED | `QA_Report.md` was not supplied. `Inventory.csv` and `Headings.csv` were used |

`X` = `tests/wp/run_remediation.php` (72 checks).
