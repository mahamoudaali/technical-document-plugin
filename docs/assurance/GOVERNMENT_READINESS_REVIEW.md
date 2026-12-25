# Government-sector readiness review (1.3.0-rc2)

> **Later note, 24 December 2026.** Finding A-1 is closed on the branch of PR 17: `tests/wp/run.php` passes 84 of 84 and `tests/e2e/e2e.js` 32 of 32. The text below describes the state when the review was written.

Defensive security assurance, remediation and regression testing carried out offline against an isolated
WordPress 7.2 test installation and a local converter process. No live or government infrastructure was
touched, and no real document or credential left the test workspace.

## Concept: what this kind of review can and cannot establish

Three different activities are often all called "a security review", and they prove different things:

* **Static analysis** (PHPCS, Bandit, CodeQL) reads code without running it. It is good at finding *shapes*
  known to be dangerous — unescaped output, string-built SQL, a subprocess with a shell. It cannot see a flaw
  that depends on *who* is calling, because it does not know your authorisation model. Every finding below
  that matters was invisible to all four static tools.
* **Dependency scanning** (pip-audit, Gitleaks, SBOM/licence review) answers "is anything we import already
  known to be broken, and may we lawfully ship it?" It says nothing about the code we wrote.
* **Control verification** is a human reading the code against a control list (OWASP ASVS, the WordPress
  plugin guidelines) and then *proving* each conclusion by running an exploit against a real install. This is
  where the findings came from, and why every one of them below has a reproduction and a regression test.

A security test asserts a **negative** outcome — the attacker does *not* get X. A passing happy path proves
nothing. Each fix therefore ships with a test that was first shown to **fail** against the unfixed code
(the negative control column in the remediation register).

---

## 1. Executive security summary

The plugin was already built to a high standard: DOCX parsing is hardened against zip-slip, zip bombs, XXE
and entity expansion; PDF preflight rejects encrypted files and active content; the converter channel is
HMAC-signed; private storage, nonces, capability checks and output escaping are applied consistently. No
critical finding was found, and no finding was found by the static tools in shipped plugin code.

Six defects were confirmed by reproduction on a real installation and fixed: one **high** (the converter
could be exhausted by unauthenticated callers), two **medium** (one import job could be read, run, retried
and cancelled by a different user; and the import worker replaced the global current-user identity and never
restored it), two **low** (an archive-expansion cap that was fixed rather than derived, with each entry held
whole in memory; and nested `prepare()` calls), and one **functional integrity** defect found by running the
project's own suite: a withdrawn current version could not be restored, leaving a document family with no
live edition and no route back.

Two assurance gaps are reported but deliberately **not** code-fixed, because they are maintainer product
decisions rather than defects: five acceptance assertions in `tests/wp/run.php` still encode the pre-RC1
superseded-page layout (and `TEST_REPORT.md` still records that suite as 79/79 when it is 74/79 on main), and
the SBOMs carry no licence fields.

**Recommendation: GO for staging, conditional** — see section 7.

## 2. Confirmed findings by severity

| ID | Severity | Control | Finding | How it was proved |
|---|---|---|---|---|
| F-1 | **High** | ASVS V12.1 (resource consumption), OWASP A04 | `server.py` read the whole request body (up to `TDP_MAX_BYTES`, default 100 MB) into memory **before** verifying the HMAC signature, took the concurrency permit only afterwards, had no socket read timeout, and `ThreadingHTTPServer` spawns an unbounded thread per connection. Any party who can reach the port — no key needed — could pin memory and threads, or hold connections open indefinitely | RSS measured while two unauthenticated callers each held 89 MiB: idle 50,412 KB → **232,832 KB** (+182,420 KB) |
| F-2 | **Medium** | ASVS V4.2.1 (object-level authorisation / IDOR) | The import-job REST routes checked the `tdpub_import` *capability* but never *ownership*. A second holder of that capability could read another person's job row, and run, retry or cancel their import | User B got `200` on `GET /imports/8`, `200` on the full `GET /imports` listing, and `200` on `POST /imports/8/cancel` — the victim's job became `cancelled` |
| F-3 | **Medium** | ASVS V4.1.5 (authorisation decisions on a stable identity) | The import worker called `wp_set_current_user( $job['user_id'] )` and never restored it. Every later capability check in that request — including other queued jobs and anything hooked after — was decided as the job's owner, not the actual actor | `before run: current_user=8` → `after run: current_user=7` |
| F-4 | Low | ASVS V12.1 | The cap on expanding the converter's ZIP response was a fixed 512 MB regardless of the configured upload limit, and each entry was materialised whole in PHP memory via `getFromIndex()` | A 400 MB entry at `memory_limit=256M`: `PHP Fatal error: Allowed memory size of 268435456 bytes exhausted` |
| F-5 | Low | Defence in depth | `Audit::recent()` fed already-prepared SQL back into `$wpdb->prepare()`. Not exploitable today (the only interpolated value is cast with `%d`) but a pattern that re-interprets surviving text as placeholders | Code review; regression test SEC-42 added |
| F-7 | Low (localisation) | "Greek and English support" | The publication table's Comments cell was translated with `__()` at **import** time and the result stored in post meta, so the locale active when the job ran was frozen into the row. Every Greek document showed the English `Published Document`, inside a `lang="el"` region, and no later locale change could affect it. The plugin ships no `languages/` directory, so the string had no Greek translation to resolve to either | Rendered Greek page shows `Σχόλια: Published Document`; stored meta on document #673 is literally `Published Document` |
| F-6 | **Functional integrity** | "Document version integrity", "previous versions" | A version that was current and was then withdrawn could not be published again: the RC1/RC2 conflict guard treated "this family has no current version" as a conflict, which is right for a fresh import whose base page moved but wrong for the documented rollback. The family was left with no live edition and no UI route back | `after re-publishing: v1=superseded v2=draft status=draft current_for=NONE`; explicit call returned `tdpub_conflict` |

### Assurance gaps (reported, not code-fixed)

| ID | Severity | Finding |
|---|---|---|
| A-1 | Medium (process) | `tests/wp/run.php` has not been updated since 1.2.0, while RC1 deliberately replaced the superseded-version page with a GOV.CY archive card. Five assertions (LIF-7, LIF-8, ROLL-5, LAB-1, LAB-4) encode the old layout and fail on main; one browser assertion in `tests/e2e/e2e.js` fails for the same reason. `docs/assurance/TEST_REPORT.md` still records this suite as **79/79**. Current behaviour is correct and is now covered by new assertions in `run_rc2.php`, but the stale assertions and the stale report must be reconciled by the maintainer — a report that overstates its own coverage is the kind of thing a government assurance reviewer will treat as a finding in itself |
| A-2 | Low | Both CycloneDX SBOMs carry names, versions and package URLs but **no `licenses` fields**, and `THIRD_PARTY_NOTICES.md` delegated licence detail to them. Licence compliance was therefore not evidenced anywhere. The nine packages of the default (native) profile have been resolved and tabulated in `THIRD_PARTY_NOTICES.md`; the optional 116-package `docling` profile still needs a licence review before it is enabled |

## 3. Defensive checks run

| Check | Version / scope | Result |
|---|---|---|
| PHPCS, `.github/phpcs-security.xml` (the project's own security gate) | 3.13.6, whole plugin | **clean (exit 0)** before and after remediation |
| PHPCS, `PHPCompatibilityWP`, `testVersion 8.0-` | 2.1.8 | **clean (exit 0)** before and after |
| Bandit `-lll` (the CI gate) | whole converter | **clean** before and after |
| Bandit, all severities | whole converter | 10 LOW, unchanged: `B404`/`B603` are the reviewed fixed-argv `subprocess.run` with no shell; `B110`/`B112` are defensive `try/except` around optional PDF structure probes; `B607` partial path. Triaged, no change |
| pip-audit | `constraints-native.txt` | **No known vulnerabilities** |
| pip-audit | `constraints-docling.txt` | **No known vulnerabilities**; `torch 2.15.0+cpu` and `torchvision 0.29.2+cpu` skipped (local CPU builds, not on PyPI) |
| Gitleaks, full history | 8.21.2, 13 commits, repo's own `.gitleaks.toml` | **no leaks found** before and after |
| CodeQL `javascript-security-extended` | 105 rules | **0 results** |
| CodeQL `python-security-extended` | 49 rules, 24 files | 4 results, **all in test scaffolding and identical before and after**: `py/partial-ssrf` ×2 in the deliberate fault-injecting proxy `tests/failure/faulty_converter.py`, `py/hardcoded-credentials` for the dummy password used to build an encrypted-PDF fixture, `py/overly-permissive-file` for `chmod 0o755` on a throwaway wrapper. None in shipped code |
| SBOM ↔ pinned constraints | both profiles | **exact match**: 9/9 native and 116/116 docling components present, no extras, no version drift |
| Licence review | native profile | All permissive and GPL-compatible: MIT, MIT-0, MIT-CMU, BSD-3-Clause, Apache-2.0 OR BSD-3-Clause. No paid or source-available runtime dependency |

CodeQL has no PHP analysis, which is why the PHP side rests on PHPCS plus manual control verification.

## 4. Remediation register

| ID | Change | Files | Regression test | Negative control (test fails against unfixed code) |
|---|---|---|---|---|
| F-1 | Validate options and take the concurrency permit **before** the body is read; stream the body to a temp file in 1 MiB chunks while hashing, instead of buffering it; add a socket read timeout (`TDP_READ_TIMEOUT`, default 60 s) so a stalled sender cannot hold a permit; reject a body shorter than `Content-Length` before signature checking | `converter/tdp_convert/server.py` | `tests/python/test_server_limits.py` (5 tests, picked up by the existing `pdf-native` CI job) | **4 of 5 fail** against the original `server.py` |
| F-2 | Ownership check on every job route (`owns()`), listing scoped to the caller (`list_scope()`), and a **404 rather than 403** so a job the caller does not own is indistinguishable from one that never existed. `edit_others_posts` keeps supervisory access | `includes/Rest.php`, `includes/Jobs.php`, `includes/Admin.php` | SEC-33 … SEC-37 | **SEC-34/35/36 fail** without the fix |
| F-3 | Removed the global identity switch; the uploader is now passed explicitly to the audit log instead | `includes/Importer.php`, `includes/Audit.php` | SEC-38a, SEC-38, SEC-39 | **SEC-38 fails** without the fix |
| F-4 | Expansion budget derived from the configured upload limit (`max( 64 MB, min( 512 MB, limit × 8 ) )`), and entries streamed through `getStream()` in 256 KiB chunks against that budget, counting **bytes actually read** rather than the size the archive declares | `includes/ConverterClient.php` | SEC-40, SEC-41, SEC-41b | pre-fix fatal reproduced at `memory_limit=256M` |
| F-5 | One `prepare()` per statement | `includes/Audit.php` | SEC-42 | — |
| F-7 | Supply the default at render time in the document's own language through the existing `Labels` table — whose docblock already states the principle, "front-end labels follow the DOCUMENT's language, not the site locale" — and store nothing at import. An editor's own text still wins, and the English literal written by earlier versions is treated as unset, so Greek rows correct themselves with no migration | `includes/Importer.php`, `includes/Labels.php`, `includes/Frontend.php` | L10N-1 … L10N-5 | **L10N-1, L10N-2 and L10N-4 fail** without the fix; L10N-3 and L10N-5 pass both ways by design |
| F-6 | Narrowed the conflict guard: "no current version" is a conflict for a **fresh** import whose base page has gone, but not for a version that was itself current and was withdrawn. A publication stamp distinguishes the two | `includes/Lifecycle.php` | ROLLBACK-1 … ROLLBACK-4 | **ROLLBACK-2 and ROLLBACK-3 fail** without the fix; ROLLBACK-1 and ROLLBACK-4 still pass, proving the guard was *narrowed*, not removed |
| A-1 | Added coverage of the current (RC1) superseded-version behaviour rather than rewriting the five stale assertions, which is a product decision | `tests/wp/run_rc2.php` (SUP-0 … SUP-7) | — | — |
| A-2 | Licence table for the default converter profile | `THIRD_PARTY_NOTICES.md` | — | — |

All changes are additive or narrowing. No existing security check was weakened or disabled, and no runtime
dependency was added.

## 5. Test evidence

Run against WordPress 7.2 on PHP 8.4 with the SQLite integration drop-in, plugin active, `php -S` serving the site.

| Suite | Before remediation | After remediation |
|---|---|---|
| `php -l`, all plugin PHP | clean | clean |
| `node --test tests/js/import.test.cjs` | 5 pass / 0 fail | **5 pass / 0 fail** |
| `pytest tests/python -k 'not test_ocr_scanned'` | 31 passed, 1 skipped | **36 passed, 1 skipped** (the 5 new ones) |
| `tests/docx/test_reader.py` | 92 / 0 | **92 pass / 0 fail** |
| `tests/security/run.php` | 33 / 0 | **45 pass / 0 fail** |
| `tests/wp/run_rc2.php` | 67 / 0 | **84 pass / 0 fail** |
| `tests/wp/run.php` | 72 pass / **7 fail** | **74 pass / 5 fail** — the same assertions; the Lifecycle fix turned ISO-1 and CON-4 green, the remaining 5 are finding A-1 |
| `tests/e2e/e2e.js` (Playwright + axe-core, 3 viewports) | — | **31 pass / 1 fail** — the single failure is A-1: the superseded page returns 200 and *does* link to the current version, via the RC1 archive card rather than the `.tdpub__notice` element the assertion still looks for |
| `tests/e2e/rc2.js` (responsive, WCAG 2.2 A/AA, Greek and English, reflow to 320 px, 200 % zoom, forced colours, CSS isolation) | — | **166 pass / 0 fail** |
| `tests/e2e/admin.js` (import, editor, metabox, publish, REST auth) | — | **15 pass / 0 fail** |
| `tools/build.sh` | — | ZIP built, `unzip -t` OK, checksums OK, **byte-identical across two builds** (reproducible) |
| Clean-site install from that ZIP | — | `run.php` 74/5, `run_rc2.php` 79/0, security 45/0 — identical to the development install |

Functional preservation (user scope item 6) is evidenced by those suites: drag-and-drop DOCX and PDF import
and the automatic table of contents by `admin.js` and `run_rc2.php`; Greek and English by the `el/*`
assertions in `rc2.js`; version recognition, previous versions and original downloads by the lifecycle and
SUP-* assertions; GOV.CY presentation, the site header and footer, and theme CSS isolation by `e2e.js` and
`rc2.js`; local summaries by the import suites — the converter remains a local process and no paid
dependency was introduced.

## 6. Remaining risks

| Risk | Severity | Why it was not changed |
|---|---|---|
| An imported **original file** stays web-reachable at its upload URL. It sits under a 128-bit random token directory, so the URL is unguessable, but anyone holding it can fetch the file without a capability check — including for a document that is still a draft | Medium | Routing published originals through a capability-checked endpoint would break the "original downloads" feature the review was asked to preserve. For a government deployment handling non-public drafts this should be revisited as a product change. The plugin's own `Media.php` docblock already acknowledges it |
| The converter's `GET /v1/health` is unauthenticated and reports engine and version strings | Low | The HMAC design signs a request body and a GET has none. Mitigated by binding the converter to loopback or a private network, which the deployment documentation already requires. Confirm that binding in staging |
| An administrator can set `python_bin` from the settings page | Accepted | A `manage_options` user can already execute code in WordPress; this is not a privilege boundary |
| Five stale acceptance assertions and an overstated `TEST_REPORT.md` (A-1) | Medium (process) | A product decision for the maintainer, not a defect to patch inside a security review |
| The optional `docling` profile has no licence review (A-2) | Low | Not installed by default and not in the plugin ZIP |
| CodeQL cannot analyse PHP | Informational | The PHP side rests on PHPCS plus the manual control verification in section 2 |

## 7. Go / no-go for staging

**GO for staging, conditional on:**

1. Binding the converter to loopback or a private network and confirming it from outside the host.
2. Treating the web-reachable originals risk as accepted for the pilot content, or restricting the pilot to
   documents that may be public once imported.
3. The maintainer reconciling the five stale assertions in `tests/wp/run.php`, the one in `tests/e2e/e2e.js`,
   and the 79/79 figure in `TEST_REPORT.md`, so the published evidence matches observed behaviour.

**No-go for production** until item 3 is closed and an independent penetration test has been run against the
staging environment. This review is an engineering assessment performed offline against a test installation;
it is not a penetration test, not an independent audit, and says nothing about the hosting environment,
the theme, or any other plugin installed alongside this one.
