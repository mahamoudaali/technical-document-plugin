# Test report

# PART 1 — RC2 (current)

All numbers come from runs executed on the **final RC2 code** (plugin directory byte-identical to the tested commit recorded in
`SOURCE_COMMIT.txt`), with the output inspected. Raw logs are in `evidence/rc2/`. Nothing is claimed that was not executed;
what could not be executed is listed in *Not executed* below.

## RC2 result summary
| # | Suite | What it exercises | Result |
|---|---|---|---|
| 1 | `tests/python` — native interpreter | converter: preflight, fidelity checks, footnotes, lists, scanned/encrypted/corrupt rejection, signed HTTP service, replay cache, typography flag | **24 / 24** (1 skipped: Docling-only) |
| 2 | `tests/python` — Docling interpreter | same + Docling engine + memory-starvation regression | **33 / 33** |
| 3 | `tests/wp/run.php` (RC1 regression, 79) | install, import, lifecycle, isolation, concurrency (2 OS processes), failure safety, authorisation, XSS, TOC, rollback, deactivation | **79 / 79** on each of: MariaDB 10.11 + WP 7.2, **MySQL 8.0** + WP 7.2, MariaDB + **WP 6.2** (3 sites, ZIP-installed) |
| 4 | `tests/wp/run_rc2.php` (RC2, 67) | private storage, migration, health, signing/replay, taxonomy, Greek family URL, … | **67 / 67** on the same 3 sites |
| 5 | Docling through WordPress | `run.php` + `run_rc2.php` + security with `TDP_ENGINE=docling` | **79 / 79**, **67 / 67**, **33 / 33** (`run.php`, `run_rc2.php`, security with `TDP_ENGINE=docling`; final ZIP site, MariaDB) |
| 6 | `tests/security/run.php` (33) | see `SECURITY_TEST_REPORT.md` | **33 / 33** on all 6 matrix sites |
| 7 | `tests/compat/smoke.php` (16) | full lifecycle on every combination | **16 / 16** on 6 sites; **16 / 16** on each of PHP 8.0, 8.1, 8.2, 8.4 (signed HTTP) |
| 8 | `tests/e2e/rc2.js` (311) | Chromium: responsive 1280/768/375, EN/GR, long headings, wide tables, version history, TOC, CSS isolation, axe WCAG 2.2 A/AA, keyboard, 200 % zoom, text spacing, forced colours | **311 / 311** on all 6 sites |
| 9 | `tests/e2e/admin_a11y.js` (16) | System Health / Settings / Import: axe, keyboard, report download, no secrets in report | **16 / 16** on all 6 sites |
| 10 | `tests/e2e/e2e.js` (RC1 browser suite) | order, geometry, forbidden elements, overflow, axe, focus, superseded page — Twenty Twenty-Five, ZIP site | **32 / 32** |
| 11 | `tests/e2e/admin.js` | real browser admin journey incl. UI upload, REST 401/403/nonce | **15 / 15** |
| 12 | `tests/e2e/editor.js` | 6 generated documents opened in the real Gutenberg editor | **162 blocks, 0 invalid, 0 freeform/missing** |
| 13 | `tests/failure/run.py` | 29 failure scenarios + invariant re-checks (`FAILURE_INJECTION_REPORT.md`) | **53 / 53** (MariaDB) |
| 14 | `tests/http/private_exposure.py` | unauthenticated HTTP against **real nginx and Apache** | **37 / 37** |
| 15 | `tests/upgrade/upgrade_test.sh` | RC1→RC2 upgrade, blocked migration, interrupted migration, deactivate/reactivate, rollback; pixel diff of plugin-owned region | **19 / 19** |
| 16 | `tests/ms/run.sh` | real 3-site multisite from the ZIP, per-site isolation + private storage (SQLite) | **10 / 10** |
| 17 | `tests/docker/docker_smoke.sh` | real container: fail-closed, health, signed conversion, offline, SIGTERM drain, read-only FS, limits | **25 / 25** (image rebuilt from final converter code) |
| 18 | PDF corpus (13 documents × 2 engines) | `PDF_FIDELITY_REPORT.md` | native 8 PASS / 1 REVIEW / 1 safe refusal / 3 correct rejections; Docling 5 PASS / 3 REVIEW / 2 FAIL / 3 correct rejections |

**Static analysis and audits** (all on the final source; outputs in `evidence/rc2/`): PHPCS (WordPress-Extra) security sniff
families — `EscapeOutput`, `NonceVerification`, `ValidatedSanitizedInput`: **0 findings**; `PreparedSQL`: 25 findings, all
table-name interpolation (`{$wpdb->prefix}…`, which cannot be a placeholder; values are prepared); `PHPCompatibilityWP`
8.0–: only a false positive (a variable named `fam`); PHPStan level 5: 31 messages, all environmental (WP-CLI/WP_SQLite classes
and some constants missing from the stubs) or redundant-condition notes — no type or logic defect; WordPress **Plugin Check
2.2.0**: no security errors (accepted: text-domain, `proc_open`, direct DB queries on the plugin's own tables, no `readme.txt`);
`pip-audit` on both constraint sets: no known vulnerabilities (the `+cpu` torch wheels are not auditable by PyPI tooling);
`npm audit`: 0; no Composer dependencies.

## RC1's "299 test executions" — reconciled
The RC1 report stated 299/299. Recounted from the suites, not from memory: native pytest 22 + Docling pytest 30 + WP native 79 +
WP Docling 79 + e2e (stand-in theme) 32 + e2e (Twenty Twenty-Five) 31 + admin journey 15 + editor documents 4 + multisite 7 =
**299**. They are executions, not distinct tests (the same cases re-run under another engine or theme). The figure is correct
for what it counts. RC2 does **not** reuse it: every RC2 number above was produced afresh, and the totals are not summed
because summing counts of different kinds would suggest a precision they do not have.
The unchanged RC1 suites all still pass (rows 3, 10, 11, 12), so the RC1 baseline is preserved.

## Defects found by RC2 testing (all fixed and re-tested unless stated)
| Found by | Defect | Fix |
|---|---|---|
| KI-1 (known) | Dockerfile `CMD` could not start the service; dependency/model failures were swallowed | rewritten; every step fails loudly; verified by 25 real-container checks |
| KI-2 (known) | private IR/PDF/logs relied on `.htaccess` (ineffective on nginx) | private storage outside the web root, fail-closed, migration of RC1 files; verified over real nginx/Apache |
| Browser suite | **Greek / non-ASCII family URL returned 404** (RC1 bug) — rewrite rule captured only `[a-z0-9-]` | rule captures `[^/]+`; regression tests FAM-0…FAM-4 |
| Browser suite | **Block themes: JS error `@wordpress/interactivity` and an unstyled site header** (RC1 bug) — header/footer template parts were rendered after `wp_head()` | parts are rendered before the document head is printed |
| axe-core (browser) | text contrast 3.95 : 1 on Twenty Twenty-One (green page background) — WCAG 1.4.3 | plugin wrapper sets its own white background |
| Security suite SEC-27 | the HMAC secret option was *autoloaded* into memory on every request | `autoload = no` (hook on add/update) |
| Corpus | **Docling silently flattens curly quotes, dashes, ellipsis** to ASCII (`.orig` is flattened too) | cannot be undone in the engine; now **detected** (`typography_normalised` flag) and tested. *Risk reduced, not removed* |
| Plugin Check | invalid `Network: false` header line | removed |
| Preflight | false positive when scanning PDF streams | stream stripping fixed |
| Known, **not fixed** | the native engine refuses two-column pages (`PARTIAL_RESULT`); neither engine keeps `rowspan` | documented limits with editorial-review flags (`PDF_FIDELITY_REPORT.md`) |

## Tests and harness corrections (disclosed)
Nothing below weakened a plugin assertion; each was a flaw in the *test or harness*, found because a result looked wrong.
- **Upgrade test U5/U9/U9b.** After the block-theme header fix the RC1-vs-RC2 *full-page* comparison differed (RC2's theme header is
  laid out correctly; RC1's was not). The criterion was refined to compare the **plugin-owned region** (`.tdpub` markup and
  pixels). Result: 12/12 plugin-owned screenshots pixel-identical. The full-page comparison is kept as information
  (`evidence/rc2/upgrade-fullpage-chrome-diff.txt`: 0/12 identical — the intended header fix).
- **Failure injection FI-24/FI-25.** The harness queried a hard-coded database name and, once sites had their own databases,
  polled stale data; it now reads the database name from `wp-config.php`. The "kill PHP mid-conversion" window was also made
  deterministic with a converter wrapper that sleeps 4 s, so a fast host cannot finish before the kill.
- **Matrix harness** (details in `COMPATIBILITY_MATRIX.md`): per-site databases; WordPress core auto-update disabled (a "WP 6.2"
  site had silently become 7.2 during its run — the 6.2 and 6.5 rows are re-runs); test web server given 4 workers; browser
  scripts wait for `load` (the sandbox proxy blocks `s.w.org`).
- **RC1/RC2 WP suites on `post` sites** are not applicable (they assume the `document` type); smoke + security + browser cover them.
- **Admin a11y:** WordPress core's own update nag on the deliberately old WP 6.5 site is excluded (core chrome).
- **IMP-11, ROLL-6, CON-6** — adjustments from RC1 are unchanged and still disclosed below.

## Not executed — recorded as UNVERIFIED (RC2)
| Item | Reason |
|---|---|
| **WPML**, **Stackable**, **real government theme** | no legitimate package available; stand-ins are not accepted as verification |
| **Visual parity with the live reference-site pages** | live site returned 403; one screenshot only. RC1-vs-RC2 pixel identity is verified, reference-site parity is not |
| **client infrastructure**, real private path, corporate proxy, non-loopback WordPress↔converter network | not accessed by instruction |
| **Assistive-technology testing** (screen readers, voice control, magnification) | none available. axe + scripted keyboard/zoom/spacing/forced-colours checks ran; `MANUAL_ACCESSIBILITY_TESTS.md` is the procedure for a human to complete. **Full WCAG 2.2 AA is not claimed** |
| Genuine database write failure under load / disk-full at the DB layer | simulated by dropping/locking the plugin's tables, not by a failing storage engine |
| Container-image CVE scan | no scanner available offline |
| Multisite on MySQL/MariaDB | multisite suite ran on SQLite |
| Real reference-site PDFs, scanned documents, OCR | none supplied; OCR descoped |
| Performance / load testing; independent penetration test | not performed |
| wp-admin plugin *Upload* form; media-modal selection of an existing PDF (I-05) | WP-CLI installer and the file input were exercised |
| WordPress 6.3, 6.6–6.8, 7.0–7.1 | not run |

## Reproduce (RC2)
```bash
python3 -m pytest tests/python -q ; <docling-venv>/bin/python -m pytest tests/python -q
tests/compat/final_matrix.sh release/rc2/technical-document-publisher-rc2.zip      # builds 6 real sites from the ZIP, runs everything
tests/compat/php_matrix.sh                                                                # PHP 8.0/8.1/8.2/8.4 over signed HTTP (needs Docker)
python3 tests/failure/run.py <wp_dir> <port>      python3 tests/http/private_exposure.py <wp_dir> <plugin_dir>   # servers: tests/http/servers.sh
tests/upgrade/upgrade_test.sh                     SRC=… WPDIR=… ZIP=… tests/ms/setup.sh && tests/ms/run.sh
tests/docker/docker_smoke.sh tdp-convert:rc2    python3 tests/corpus/generate.py <dir> && python3 tests/corpus/evaluate.py <dir> native python3 out.json
```
(Throw-away credentials used by the harness exist only in the harness and scratch sites, never in a shipped file.)

---

# PART 2 — RC1 baseline (historical; kept unchanged for comparison)


All numbers below come from runs executed on the final code (commit of this report), with results inspected. Nothing is claimed that was not executed.

## Result summary
| # | Suite | What it exercises | Passed / total | Skipped |
|---|---|---|---|---|
| 1 | `tests/python` — native env | converter: preflight, both fidelity checks (native engine), footnotes, lists, scanned rejection, CLI error contract, signed HTTP service | **22 / 22** | 1 (Docling-only test; no Docling in this interpreter) |
| 2 | `tests/python` — Docling env | same suite incl. the Docling engine, plus the memory-starvation regression | **30 / 30** | 0 |
| 3 | `tests/wp/run.php` — native engine | real WordPress 7.2 (SQLite): install, import, lifecycle, isolation, concurrency (2 OS processes), failure safety, authorisation, XSS, TOC, revisions, labels, rollback, deactivation | **79 / 79** | 0 |
| 4 | `tests/wp/run.php` — Docling engine | the same, converting with Docling | **79 / 79** | 0 |
| 5 | `tests/e2e/e2e.js` — stand-in theme | Chromium at 1280/768/375: order, geometry, forbidden elements, overflow, axe-core, focus, TOC anchor, superseded page | **32 / 32** | 0 |
| 6 | `tests/e2e/e2e.js` — Twenty Twenty-Five (block theme), clean site from the ZIP | same checks on a block theme (superseded check not applicable on that site) | **31 / 31** | 1 (n/a) |
| 7 | `tests/e2e/admin.js` | real browser: settings, import page, invalid upload, valid upload via UI, editor load, metabox publish, public reachability, REST 401/403/nonce, JS errors | **15 / 15** | 0 |
| 8 | `tests/e2e/editor.js` | generated documents opened in the real Gutenberg editor; block validity via the editor's own data store | **4 / 4 documents** (627 blocks, 0 invalid, 0 freeform/missing) | 0 |
| 9 | `tests/ms/run.sh` — real 3-site multisite installed from the ZIP | per-site isolation | **7 / 7** | 0 |
| | **Total test executions** | | **299 / 299 passed, 0 failed** | 2 |

"Executions", not distinct tests: suites 1–2, 3–4 and 5–6 deliberately re-run the same cases under a different engine/theme.

Also executed manually (not automated): deactivation check over HTTP (HTTP 200, headings/table/lists present), ZIP content listing, CSS selector scoping scan (91 selectors, 0 unscoped), converter network-call grep.

## Environment
Linux container; PHP 8.3; WordPress 7.2 on SQLite (sqlite-database-integration); WP-CLI; Python 3.13; Docling 2.159 (CPU PyTorch); Chromium via Playwright (axe-core). Test CPT and stand-in theme are in `tests/wp-fixtures/` and are **not** shipped. PDF fixtures are synthetic (generated by `tests/fixtures/generate_fixtures.py`).

## Defects found by testing (all fixed and re-tested)
| Found by | Defect | Fix |
|---|---|---|
| WP-INT SEC-6 | WP-CLI exemption let a user publish without the publish capability | exemption removed |
| WP-INT FAIL-0 | converter spawn failure reported as "invalid PDF" | 503 service-unavailable |
| E2E-ADMIN (browser, real HTTP) | REST route `validate_callback => 'is_numeric'` fatals on PHP 8 (3 args passed) — every import poll returned an HTML error page. PHP-level tests had bypassed HTTP | closure; regression covered by the admin journey |
| WP-INT with Docling | under a 4 GB address-space cap Docling skipped pages yet returned success (coverage 26.7%, 0 tables) | coverage is authoritative: `auto` falls back to native with a flag; explicit engine fails `PARTIAL_RESULT`; default ceiling 12 GB; regression test |
| WP-INT LAB-* | UI chrome in site language, not document language; no `lang` attribute | `Labels` class, `lang` on wrapper |
| WP-INT ROLL-* review | current version unpublished/trashed left a stale `current` flag and a dead link | `version_withdrawn` handling; notice link only when a current exists |
| E2E mobile | table words broken mid-word; block theme overrode table borders | CSS fixes |
| Static review | PHP minimum 7.4 was never executed | header changed to 8.0; 8.3 is the only tested version |

## Tests that were adjusted (disclosed)
- **IMP-11** (Greek footnote back-link): strict for the native engine. For Docling, which drops the Greek superscript marker, the test accepts a visible `footnote_unreferenced` review flag instead of a back-link, because the limitation is documented and the content is not lost (coverage 100%). Native remains strict.
- **ROLL-6**: first asserted a 404 on the family URL when no current version exists; the designed behaviour is a fallback to the newest *published* version. The test was corrected to that contract (200 and no leakage of the withdrawn version).
- **CON-6** (earlier): a stale object-cache read in the test, not a plugin defect.

## Not executed — recorded as unverified
| Item | Reason |
|---|---|
| Visual parity with the live reference-site pages | live site returned HTTP 403; only the supplied screenshot was available. Pixel baselines were not stored |
| Real government theme, production Documents CPT/taxonomies/meta | not available; stand-ins used |
| WPML | commercial plugin unavailable |
| Stackable | not installed |
| MySQL/MariaDB | not available; all DB tests ran on SQLite, which serialises writes — InnoDB concurrency unproven |
| Docker image/compose | no Docker daemon |
| wp-admin plugin *Upload* form; media-modal selection of an existing PDF | only the WP-CLI installer path and the file input were exercised |
| Taxonomy assignment on import | no assertion written |
| Real reference-site PDFs; large/complex layouts | none supplied; fixtures are synthetic, the longest is 45 pages of simple text |
| Manual accessibility audit (keyboard walkthrough, screen reader, contrast review) | only automated axe scanning ran |
| PHP 8.0–8.2, WordPress < 7.2 | not available |
| Performance/load testing | not performed |
| Independent security review / penetration test | not performed |

## Reproduce
```bash
python3 -m pytest tests/python -q                                   # native
<docling-venv>/bin/python -m pytest tests/python -q                 # with Docling
wp eval-file tests/wp/run.php --user=admin                          # (needs the stand-in CPT/theme from tests/wp-fixtures symlinked into a WP site)
TDP_PY=<docling-venv>/bin/python TDP_ENGINE=docling wp eval-file tests/wp/run.php --user=admin
cd tests/e2e && npm ci && node e2e.js && node editor.js && GOOD_PDF=... BAD_PDF=... node admin.js
URL=... WPDIR=... SRC=... ZIP=... tests/ms/setup.sh && tests/ms/run.sh
```
`tests/wp/run.php` deactivates the plugin in its final section (deactivation tests); reactivate it afterwards.
