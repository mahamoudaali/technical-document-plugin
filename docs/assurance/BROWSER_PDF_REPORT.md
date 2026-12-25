# Browser PDF conversion: test report and requirements matrix

Status words: PASS, PARTIAL, FAIL, BLOCKED, NOT TESTED. Measured on 24 December 2026.

These figures are for documents the rules were tuned on. On new PDF files only 17 % of the headings were found, which [blocks the release](PDF_HEADINGS_LIMITATION.md) of automatic contents lists from PDF. The latest totals of all suites are in the [release notes](../operations/RELEASE_1.3.0-rc4.md).

## The document set

Twelve Greek administrative documents: six procedures or forms, each in two editions, three pairs as PDF and three as Word. They were supplied by the project owner. Permission to redistribute them was not verified, so they are not in this repository and are named by number here. Automated tests in CI use invented documents (`demo/files`, `tests/fixtures`).

| Document | Editions | Headings found / expected | Precision | Recall | Levels | Words kept | Characters kept | Contents entries |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 01 PDF | 1.2 → 1.3 | 10/10, 10/10 | 1.00 | 1.00 | 1.00 | 99.65 %, 99.66 % | 99.96 % | 10, 10 |
| 02 PDF | 1.3 → 1.4 | 7/7, 7/7 | 1.00 | 1.00 | 1.00 | 99.49 %, 99.55 % | 99.90 %, 99.91 % | 7, 7 |
| 03 PDF | 1.3 → 1.4 | 10/10, 10/10 | 1.00 | 1.00 | 1.00 | 99.19 %, 99.22 % | 99.90 % | 10, 10 |
| 04 Word | 1.1 → 1.3 | 18/18, 11/11 | 1.00 | 1.00 | 1.00 | 100 % | 100 % | 18, 11 |
| 05 Word | 1.1 → 1.2 | 6/6, 6/6 | 1.00 | 1.00 | 1.00 | 100 % | 100 % | 6, 6 |
| 06 Word | 1.3 → 1.4 | 9/9, 8/8 | 1.00 | 1.00 | 1.00 | 100 % | 100 % | 9, 8 |
| **All** | | 112 found, 112 expected, 112 matched | **1.00** | **1.00** | **1.00** | lowest 99.19 % | lowest 99.90 % | |

- Document 05 was at 0.857 in the first version of this report. The extra heading was the name of the act ("decision", "approval") that some documents repeat between the title and the first numbered section. A general rule now keeps such a line as text and tells the editor. It applies only when every word of the line is already in the title, the line has no Word heading style, and at least two numbered sections follow. Three invented files test the rule, two of them with similar lines that must stay headings (`d15` to `d17` in `tests/docx`). The rule was written after seeing Document 05, so these figures do not show how it does on documents nobody has looked at.
- Document 03 skips section 3.3 in the original. The page keeps the printed numbers.
- **The text measure was changed after its first run.** The strict first run, which compared raw character streams, gave 88.9 to 96.6 % of words and 96.4 to 97.5 % of characters for PDF. The differences were bullets, list numbers that HTML writes itself, page numbers and footnote marks. These are now normalised or counted separately. [The evaluation guide](../../tests/evaluation/README.md) lists every rule and prints both figures. What remains is listed per file and consists of such marks.

## End-to-end results

| Target | Result | Status |
| --- | --- | --- |
| 12 of 12 originals imported through the import screen, reviewed in the editor and published | 12/12 on WordPress in Chromium, and 12/12 in one public Playground session (44 to 47 s) | PASS |
| PDF in the browser, Word | 6/6, 6/6 | PASS |
| Title, version, Greek text | 12/12, 12/12, 12/12 | PASS |
| Edition matched to its document, order | 6/6, 6/6 | PASS |
| Current and previous editions | 6 and 6; no document with two current editions | PASS |
| Downloads and checksums | 12/12 identical to the file supplied | PASS |
| Editor recovery warnings, broken contents links, unhandled script errors | 0, 0, 0 | PASS |
| Requests to outside conversion services | 0 | PASS |
| Automated accessibility findings on public pages (axe, WCAG 2.0 to 2.2 A and AA) | 0 | PASS |
| Refusals: empty, wrong type, renamed, damaged, password, scan, scripts, too many pages, too much text, too large, old browser, missing worker, lost connection | 13/13 with a plain message and no draft left behind | PASS |
| Cancel, retry, older edition added late | Work as described in the editor guide | PASS |
| Export from Playground, import into a new Playground | Documents and history reopen | PASS |
| Firefox 162 | 51 of 51 checks with the twelve originals and 51 of 51 with the invented set | PASS |
| WebKit 27.2 as built by Playwright, on Linux | Invented set, refusals and recovery pass in CI. This is not Safari | PASS |
| Safari 27.2 on macOS, invented set | 63 of 63 checks in CI, with the confirmation of PDF headings. The originals were not tried in Safari | PASS |
| Screen reader by a person | | NOT TESTED |
| Site running the Cyprus government theme, WPML | | NOT TESTED |

Checks in one run: 63 of 63 with the twelve originals (12 of them for the confirmation of PDF headings), 63 of 63 with the invented set in Safari, 19 of 19 for refusals and recovery.

## Test suites

| Suite | Result |
| --- | --- |
| Converter unit tests, lint, build matches source | 19 pass; clean; match |
| `tests/wp/run_browser.php` (engine, tokens, hostile results, matching, dates, tables, confirmation of headings) | 88 pass |
| `tests/wp/run_rc2.php`, `run_docx.php`, `tests/security/run.php` | 85, 63 and 45 pass |
| `tests/wp/run.php` | 84 pass. Seven of these failed before, here and on `main`; see below |
| Word reader, Python converter, import screen | 111 pass; 31 pass and 1 skipped; 5 pass |
| PHP security rules, PHP 8.0 compatibility, Bandit, npm audit | No findings |
| pip-audit | **Fails**: Pillow 13.0.0, [CVE-2026-137940](https://security-tracker.debian.org/tracker/CVE-2026-137940). The fix, 13.1.0, is not on PyPI yet. It also fails on `main`. The affected function (`ImageMath`) is not used here, and the browser engine contains no Python |

All WordPress suites now run in CI on MySQL. Before, four of them ran only by hand.

**The seven earlier failures.** ROLL-7 was a fault in the plugin: a current version that had been withdrawn could not be published again. ISO-1 and CON-4 failed because of it. LIF-7, LIF-8, ROLL-5 and LAB-1 still described the page of an earlier edition as it was before it became a summary page. They were updated, except for one thing they were right about: the page no longer said that the edition was superseded. It says so again.

**Found by the new CI jobs.** Two imports at the same moment could fail with "Publication lock", because System Health tried its lock under one fixed name. Each check now uses its own name.

## Performance

Intel Xeon 2.30 GHz, 4 cores, 16 GB, headless Chromium, WordPress on the same machine. An ordinary laptop will differ.

| Measure | Before | After |
| --- | --- | --- |
| Installable ZIP | 294,449 bytes | 2,816,598 bytes at commit 81d33f1 |
| PDF.js and its data, unpacked | none | 4.86 MB in 203 files, loaded only when a PDF is read |
| Scripts loaded with the import screen | | 12 KB |
| Import screen load | | 249 to 311 ms |
| Converter alone, 6 to 7 pages | not possible in Playground | 328 to 497 ms, about 50 to 80 ms a page |
| File chosen to draft ready, PDF / Word | | 1.4 to 2.1 s / 0.9 s |
| Longest pause of the page during conversion | | 37 ms |
| Extra memory at the peak | | 14 to 52 MB |
| Clean / populated Playground ready | | about 11 s / 17 s |

## Requirements matrix

Moved to the [compliance matrix](COMPLIANCE_MATRIX.md).

## Readiness

| Area | Status |
| --- | --- |
| PDF in the browser | PASS in Chromium, Firefox and Safari |
| Word import | PASS |
| Playground demonstration | PASS |
| User acceptance testing | PARTIAL: ready to start. |
| Production | NOT TESTED: needs a staging run on the real theme and hosting, a manual accessibility audit and the owner's approvals |
