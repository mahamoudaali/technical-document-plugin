# Security test report (RC2)

**Verdict:** no confirmed critical or high finding is open. Two hardening defects and one availability defect were found during RC2 and fixed (table below). This is an *engineering* security review performed offline against a test installation. It is **not** a penetration test, a code audit by an independent party, or an assessment of the client production environment.

## Concept: threat model in one page

A plugin that converts uploaded files has three **trust boundaries**:

1. **Browser → WordPress.** Anyone on the internet (anonymous), a low-privilege logged-in user, or an editor tries to do something they should not (read an unpublished document, publish without permission, forge a request through another user's browser). Defence: *capabilities* (who may), *nonces* (is this request really from the page the user was on) and *escaping* (never let data become markup).
2. **WordPress → converter.** The converter parses attacker-influenced bytes (a PDF) with large native libraries, so it is treated as **hostile-input-facing** and **less trusted than WordPress**: separate process, resource limits, a fixed result format (ZIP with exactly `ir.json` and `images/img-NNNN.png`), and WordPress **re-validates everything it receives**. The signed HTTP channel stops a third party from impersonating either side.
3. **WordPress → the web.** Files WordPress writes must not become public by accident. This is the RC1 defect KI-2.

A test here always asserts a **negative outcome** ("the attacker does *not* get X"). Passing the happy path proves nothing about security.

## Tools and what each can and cannot tell us

| Tool | Version | Scope | Result |
|---|---|---|---|
| PHP_CodeSniffer + **WordPress-Extra** (WPCS 3.4.1) | 3.13.6 | whole plugin PHP | 0 findings in the *security* sniff families `EscapeOutput`, `NonceVerification`, `ValidatedSanitizedInput`. 25 `PreparedSQL` findings, all reviewed: every one is a **table name** built from `$wpdb->prefix` (identifiers cannot be bound as parameters); every *value* goes through `prepare()`. The remaining ~460 findings are formatting/naming style (array alignment, file-name convention) and were not changed |
| **PHPCompatibilityWP** | 2.1.8, `testVersion 8.0-` | whole plugin PHP | Clean for PHP 8.0 – 8.4. One reported error ("extension `fam` removed") is a false positive: the sniff matches the substring in `family_url` |
| **PHPStan** level 5 with wordpress-stubs 7.2 | 1.12.34 | `includes/`, main file | No defects. Reported items were unknown WP-CLI classes (no stubs loaded) and three always-true conditions (one is a deliberate `|| true`; two are artefacts of defining `WP_CLI` in the analysis bootstrap) |
| **WordPress Plugin Check** | 2.2.0 | installed plugin | 0 security errors. Findings accepted: text-domain `tdpub` ≠ folder slug (132, i18n convention, plugin is not distributed through wordpress.org), `proc_open` flagged as a forbidden function (it is the converter transport and is used with an argument array, no shell), the same `PreparedSQL` table-name items, `suppress_filters` in a version lookup (intentional, WPML), no `readme.txt` (not a wordpress.org plugin). The invalid `Network:` header was **fixed** |
| **pip-audit** | 2.x | `constraints-native.txt`, `constraints-docling.txt` (the exact pins shipped in the Docker image) | **No known vulnerabilities.** `torch` and `torchvision` are CPU wheels (`+cpu`) not hosted on PyPI and **could not be audited** — UNVERIFIED |
| **npm audit** | npm | `tests/e2e` (test tooling only, not shipped) | 0 vulnerabilities |
| composer audit | — | n/a | The plugin has **no PHP dependencies** (no `composer.json`, no vendored code) |
| Container image scan (Trivy/Grype) | — | — | **Not run**: no scanner or vulnerability database reachable. The image is built from `python:3.13-slim-bookworm` with pinned Python packages; OS-package CVEs in the base image are UNVERIFIED |

## Executed security tests

`tests/security/run.php` (33 checks, real WordPress, real REST dispatcher, real filesystem) — **33 / 33 pass on SQLite and on MariaDB**; the final matrix also runs it on every installed combination (see TEST_REPORT.md). Plus `tests/http/private_exposure.py` (37 checks over real nginx and Apache), the converter's pytest preflight tests, and the Docker run (25 checks).

| Area | Test IDs | What is asserted |
|---|---|---|
| **Capabilities / REST authorisation** | SEC-1..SEC-5 | Anonymous, subscriber and *editor-without-plugin-capabilities* are refused (401/403) on **every** plugin REST route × method. A user who may import but not publish **cannot publish**. No plugin route lacks a `permission_callback` or uses `__return_true`. The core REST API does not expose an unpublished draft to anonymous users |
| **CSRF** | SEC-6..SEC-10 | The download handler, the metabox save and the health-report download reject a missing or forged nonce. A **valid nonce without `edit_post` is still refused** (a nonce proves intent, not permission) |
| **XSS** | SEC-11..SEC-14 | A hostile string (`<script>`, `<img onerror>`) in the title, heading, paragraph, table cell and list item is escaped. `javascript:` and `data:` link targets are dropped; a quote-injection in a URL cannot add an event-handler attribute. After `do_blocks()` the rendered page has no live script or handler. The System Health report contains no document text |
| **SQL injection** | SEC-15, SEC-16 | Payloads (`' OR '1'='1`, stacked `DROP TABLE`, `UNION SELECT user_pass…`) through route ids, family and language are inert: 404/400, no rows, tables intact; a payload written through the audit log reads back as literal data |
| **Path traversal / zip-slip / bombs** | SEC-17..SEC-20 | A hostile converter response containing `../`, absolute paths, nested paths, backslashes or a `.php` member is rejected and nothing is written outside the job directory. A **600 MB-of-zeros** archive of ≈ 600 KB is refused before expansion. An IR image name `../../../../etc/passwd` never validates. Recursive cleanup **removes a symlink without following it** |
| **Command injection** | SEC-21..SEC-23 | Uploaded file names containing `;`, `$(…)`, backticks, `|`, a newline and a leading `--` execute nothing (checked by the absence of a marker file). `python_bin` and `engine` settings are allow-listed. The converter is started with `proc_open(array)` (no shell) and the plugin contains no `exec/system/shell_exec/passthru/popen` |
| **SSRF / service URL** | SEC-24, SEC-25 | `file:`, `gopher:`, `ftp:`, `dict:`, `javascript:` cannot be stored as the service URL; only administrators can change it. **Residual risk (accepted, documented):** an administrator can point the service URL at any `http(s)` host, including internal ones. This is a trusted administrator setting; the plugin never takes a URL from an editor or from a PDF |
| **Secret storage** | SEC-26..SEC-28 | The shared secret never appears in the Health report, REST responses or the settings array. It is **no longer autoloaded** (new in RC2). A `wp-config.php` constant is supported so the secret can stay out of the database |
| **Signature, replay** | Docker D6–D9, pytest | Bad signature → 401; expired timestamp → 401; **replayed request → 401**; the RC1 format is accepted once for compatibility. The replay cache is filled only after the MAC verifies, so an unauthenticated flood cannot evict legitimate entries |
| **Private file access** | SEC-29 + HTTP-EXPOSURE | Private storage is outside the web root and not group/world accessible; over real nginx and Apache the IR, unpublished media folders and RC1 paths are unreachable; media folders are unguessable (32 hex) and unindexed; the download handler refuses anonymous requests (see SECURITY.md, "What is and is not protected") |
| **Multisite isolation** | MS-1..MS-10 | Per-site tables, per-site private directory, family URLs resolve only on the owning site |
| **Resource exhaustion** | SEC-30..SEC-32 + FI-* + Docker D22 | An 80 MB upload against a 50 MB limit is refused before work starts; a file named `.pdf` containing a script is rejected by content; no job remains `running` after the attack battery; a 300 MB container memory cap fails cleanly; retries are bounded (3) |
| **Malicious PDF** | pytest preflight, SEC-30/31 | JavaScript / Launch / embedded-file objects, polyglot, truncated, encrypted and image-only files are rejected with coded errors. A 29 MB image PDF whose *binary stream bytes* happen to contain the byte sequence `/JS` is **not** a false positive (RC2 fix, below) |

## Findings and resolution

| # | Severity | Finding | Status |
|---|---|---|---|
| F-1 | **High (RC1, KI-2)** | RC1 protected its private folder with `.htaccess`, which **nginx ignores**: the IR (full text of unpublished documents) was retrievable at a guessable URL on nginx. Reproduced over real HTTP (`private_exposure.py` A1) | **Fixed**: storage outside the web root, loopback-probe-gated fallback, fail closed, migration of RC1 files. Verified on nginx and Apache |
| F-2 | **Medium** | Unpublished source PDFs / images were in the predictable `uploads/YYYY/MM/` path | **Mitigated**: unguessable per-file folders + authenticated download. Not access control (see residual risk R-1) |
| F-3 | **Medium** | The converter container had no SIGTERM handler: `docker stop` killed in-flight conversions after 10 s | **Fixed**: graceful drain (default grace 120 s) |
| F-4 | Low | The shared secret option was autoloaded on every request | **Fixed** (`wp_set_option_autoload(false)` on save) |
| F-5 | Low | No request-level replay protection (a captured signed request could be replayed within ±300 s) | **Fixed**: nonce in the signed string + replay cache |
| F-6 | Low (availability) | A large image-only PDF was rejected as "active content" because random stream bytes matched `/JS`; and `size` was overwritten, reporting 42 bytes | **Fixed** with regression test |
| F-7 | Low | The wrapper's foreground colour contrast depended on the theme's page background (WCAG 1.4.3) | **Fixed**: wrapper sets its own background |
| F-8 | Info | Block themes: the header block rendered after `wp_head()` produced a JavaScript error (`@wordpress/interactivity` could not be resolved) | **Fixed** (not a security issue; found by the browser suite) |
| F-9 | Medium (correctness) | The stable family URL of a document with a **Greek (non-ASCII) slug returned 404** | **Fixed** (rewrite rule, regression tests FAM-1..FAM-4) |

## Residual risks and limits (read these)

* **R-1 Unlisted ≠ protected.** Source PDFs of *unpublished* documents are unguessable but anyone who obtains the exact URL can fetch them. Deployments that need real access control for source files should place the uploads folder behind the web server's own authorisation or use a protected-uploads plugin.
* **R-2 Trusted service URL** (SSRF) as above.
* **R-3 The converter is a large native-code attack surface** (Docling, PyTorch, pdfium). RC2 reduces blast radius (non-root, read-only root filesystem, all capabilities dropped, memory/PID limits, no egress needed after model preload) but it is not a sandbox against a native-code exploit. Keep it on a network segment that cannot reach internal services.
* **R-4 No independent review.** No third-party penetration test and no fuzzing campaign was performed. The malicious-PDF set is a handful of hand-built files.
* **R-5 Not verified** against the real government theme, the real hosting stack, a WAF, or SELinux/AppArmor profiles.

## Reproduce

```
wp eval-file tests/security/run.php --user=admin          # 33 checks, inside any test install
python3 tests/http/private_exposure.py <wp_dir>           # needs tests/http/servers.sh (nginx + Apache + PHP-FPM)
php phpcs.phar --standard=WordPress-Extra,PHPCompatibilityWP --runtime-set testVersion 8.0- technical-document-publisher
```

## Static analysis and supply chain (1.2.0) — executed in the authoring environment
| Check | Tool | Result |
|---|---|---|
| WordPress security sniffs (output escaping, nonce, capability, input sanitising, `extract`, discouraged system functions) | PHPCS 3.x + WPCS | **0 violations**, except 1 reviewed: `proc_open` in `ConverterClient` (intentional, argument array, no shell, fixed interpreter path) |
| SQL preparation | WPCS `PreparedSQL` | 25 findings, **all reviewed**: constant plugin table name concatenated, every value bound (`%s`/`%d`); `Audit::recent` interpolates a fragment already built by `prepare()` with an integer. No injection |
| PHP 8.0 compatibility | PHPCompatibilityWP | 2 "errors" = **false positive** (`Lifecycle::family_url(` matched as a removed PHP extension named `fam`); no real incompatibility |
| Python static security | Bandit 1.9 | 0 high, 0 medium, 10 low: `subprocess` use (B404/B603/B607, arguments are arrays, no shell, the interpreter/tool names are fixed), and 3 deliberate `try/except/pass` in the preflight (best-effort probing). Accepted |
| Dependency vulnerabilities | pip-audit (PyPI advisory data) | 9 native + 116 Docling pinned packages: **0 known vulnerabilities** at the time of the run. Not covered: OS packages, container base image, PyTorch wheels outside PyPI advisories |
| Secrets | detect-secrets | 5 files flagged, all false positives: documentation placeholders, throw-away local test DB credentials in `tests/compat/make_site.sh`, test canary strings. Generated hash file removed from the repo |
| SBOM | cyclonedx-bom | `sbom/converter-native.cdx.json` (9), `sbom/converter-docling.cdx.json` (116). PHP side has **no third-party runtime dependencies** (WordPress core only) |
| DOCX attack corpus | `tests/docx/test_reader.py`, `tests/wp/run_docx.php` | 17 hostile/broken files refused or contained (see SECURITY.md table) |
**Not done:** CodeQL/gitleaks/Actions on GitHub, container image scan, DAST against a deployed site, fuzzing, third-party penetration test.

