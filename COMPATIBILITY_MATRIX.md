# Compatibility matrix (RC2)

Every row below is a **real install** — real WordPress, real database server, real web server or PHP SAPI, the real
converter — produced from the shipped plugin ZIP. No mocks, no stand-ins for the *integration under test*. Where a
legitimate package was not available the row is **UNVERIFIED** and says so; it is never filled in by inference.

Raw logs: `evidence/rc2/` (per-site results in `evidence/rc2/matrix/<site>/`, driver log
`evidence/rc2/final-matrix-driver.log`). Harness: `tests/compat/`.

## Concept: why a matrix, and why "from the ZIP"

A plugin interacts with its environment through *interfaces*: SQL dialect (MySQL vs MariaDB vs SQLite), PHP language
and extension behaviour, WordPress APIs that change between versions, the way a theme prints a page, and the way a
web server hands a request to PHP. A bug lives at one of those seams, so the only honest way to find it is to vary
one seam at a time on a real system and run the same checks. Installing from the **ZIP** (not from a development
symlink) also proves the package itself contains everything needed — a missing file would not show up in a dev tree.

## Combinations executed (Section A: full RC2 matrix — each site installed from the RC2 ZIP, own database)

Each site ran: **smoke** (16 lifecycle/rendering/health checks) + **RC1 regression** `run.php` (79) + **RC2** `run_rc2.php`
(67) + **security** (33) + **browser suite** `rc2.js` (311 checks, Chromium, desktop/tablet/mobile, EN/GR) +
**admin accessibility** `admin_a11y.js` (16). PHP is 8.3.6 for all of Section A.

| Site | WordPress | Database | Theme | Target post type | Smoke | run.php | run_rc2 | Security | Browser | Admin a11y |
|---|---|---|---|---|---|---|---|---|---|---|
| ma-tt25-doc | 7.2 | **MariaDB** 10.11.14 | Twenty Twenty-Five (block) | custom `document` | 16/16 | 79/79 | 67/67 | 33/33 | 311/311 | 16/16 |
| my-tt25-doc | 7.2 | **MySQL** 8.0.46 | Twenty Twenty-Five (block) | custom `document` | 16/16 | 79/79 | 67/67 | 33/33 | 311/311 | 16/16 |
| ma-62-govtheme | **6.2** (declared minimum) | MariaDB 10.11.14 | government *stand-in* (classic) | custom `document` | 16/16 | 79/79 | 67/67 | 33/33 | 311/311 | 16/16 |
| my-65-post | **6.5** | MySQL 8.0.46 | Twenty Twenty-One (classic) | built-in `post` | 16/16 | n/a¹ | n/a¹ | 33/33 | 311/311 | 16/16 |
| ma-cls-post | 7.2 | MariaDB 10.11.14 | Twenty Twenty-One (classic) | built-in `post` | 16/16 | n/a¹ | n/a¹ | 33/33 | 311/311 | 16/16 |
| sq-tt25-post | 7.2 | **SQLite** (sqlite-database-integration 3.2.1) | Twenty Twenty-Five (block) | built-in `post` | 16/16 | n/a¹ | n/a¹ | 33/33 | 311/311 | 16/16 |

¹ `run.php`/`run_rc2.php` are the RC1/RC2 suites written for the `document` post type (they assert
`Settings::cpt() === 'document'` and rewrite the settings). On a `post` site the equivalent coverage is the **smoke**
suite (full import → publish → supersede → render on the target type), the security suite (run with the `post`
target) and the browser suite. This is a property of the test suites, not a defect; it is stated so nobody reads
"n/a" as "skipped".

The **WordPress version stayed what it was built as**: the harness now records the version at the end of every run
(6.2 → 6.2, 6.5 → 6.5). See *Run provenance* below for why that matters.

## Axis coverage

| Axis | Values executed | Evidence |
|---|---|---|
| WordPress | 6.2, 6.4.1, 6.5, 6.9, 7.2 | Section A + Section B |
| PHP | 8.0.30, 8.1.34, 8.2.36, 8.3.6, 8.4.28 | Section B (signed HTTP, native) and Section A (8.3) |
| Database | **MySQL 8.0.46**, **MariaDB 10.11.14**, SQLite | Section A; failure injection + upgrade on MariaDB; multisite on SQLite |
| Web server | **nginx 1.24 + PHP-FPM**, **Apache 2.4.58 (event MPM + mod_proxy_fcgi) + PHP-FPM**, PHP built-in server | private-file exposure over real HTTP: 37/37; browser/CLI suites use the built-in server |
| Theme | Twenty Twenty-Five (block), Twenty Twenty-One (classic), government stand-in (classic) | Section A |
| Site type | single site; **multisite** (subdirectory, 3 sites, from the ZIP) | multisite 10/10 (SQLite only) |
| Target post type | custom `document`, built-in `post` | Section A |
| Engine | native; Docling 2.159 (CPU) | native everywhere; Docling: pytest 33/33, corpus, Docling WP suites (Section C), Docker image |
| Transport | CLI (`proc_open`) and **signed HTTP** | CLI in Section A; HTTP in Section B, in failure injection, and in the Docker test |
| PHP context | WP-CLI **and** the real web SAPI (built-in server, FPM behind nginx/Apache) | front-end rendering, REST, browser import journey, exposure tests all go through the web SAPI |

## Section B — PHP-version matrix (signed HTTP transport, native engine, MariaDB)

Official `wordpress:phpX-apache` images used as PHP + extension runtimes; each talks to the real converter service
over the HMAC-signed HTTP transport. Smoke suite (16 checks): import → draft → publish → v2 supersedes → rendering →
stable historical URL → Greek document with Greek chrome → System Health has no FAIL → duplicate guard → audit log → deactivation keeps data. `debug.log` scanned for *deprecated*.

| PHP | WordPress | Smoke | Deprecation notices |
|---|---|---|---|
| 8.0.30 | 6.4.1 | 16/16 | 0 |
| 8.1.34 | 6.9 | 16/16 | 0 |
| 8.2.36 | 7.2 | 16/16 | 0 |
| 8.4.28 | 7.2 | 16/16 | 0 |

Static check as well: `PHPCompatibilityWP`, `testVersion 8.0-`, reports only a false positive (a variable named
`fam` mistaken for the removed `fam` extension).

## Section C — engines and containers

| Check | Result |
|---|---|
| Converter pytest, native interpreter | 24 passed, 1 skipped (the Docling-only test) |
| Converter pytest, Docling interpreter | 33 passed, 0 skipped |
| Docling through WordPress (`run.php` + `run_rc2.php` + security on the final ZIP site, MariaDB) | 79 / 79 + 67 / 67 + security 33 / 33 (`TDP_ENGINE=docling`, MariaDB, ZIP site) |
| Docker image `tdp-convert:rc2` (rebuilt from the final converter code) | 25/25: refuses to start without a secret, healthy, signed conversion, offline with preloaded models, graceful SIGTERM drain (exit 0), read-only filesystem, dropped capabilities, memory/CPU/PID limits, 300 MB cap refused cleanly |

## What is explicitly **UNVERIFIED**

| Item | Why | What is needed |
|---|---|---|
| **WPML** | commercial plugin; no licensed package available. The plugin's WPML code paths (language detection, `ICL_SITEPRESS_VERSION` health check) are *inspected*, not executed | a licensed WPML on a staging site |
| **Stackable** | not installed | Stackable on staging; check that its CSS does not leak into `.tdpub` (CSS isolation is verified against *core* themes only) |
| **Real government theme** | not available. `gov-theme-standin` is a stand-in written for the tests; it proves the plugin copes with a classic theme that has its own header/footer and body typography, **not** that it matches government | the real theme on staging |
| **reference-site visual parity** | live reference-site site returned HTTP 403 during the project; only the supplied screenshot exists | side-by-side review against the real reference-site page with the real theme |
| **Multisite on MySQL / MariaDB** | the multisite suite ran on SQLite only | repeat `tests/ms/run.sh` against a MySQL-backed network |
| **client infrastructure** (hosting stack, reverse proxy, real private path, real converter host, corporate proxy) | not accessed, by instruction | the Preflight (`PREFLIGHT_GUIDE.md`) and UAT (`UAT_PLAN.md`) on client staging |
| Non-loopback network between WordPress and the converter | everything ran on one machine (127.0.0.1) | test across the real network, with TLS |
| WordPress 6.3, 6.6–6.8, 7.0–7.1; PHP 8.3 with each theme/DB pair beyond Section A | not run; interpolation between tested neighbours is **not** evidence | add to the matrix when needed |
| Windows hosting / IIS | not available | out of the stated target |

## Run provenance (what went wrong while measuring, and what was done)

A matrix is only worth something if each row is what it claims to be. Four harness problems were found during RC2 and
fixed; none was a plugin defect. They are listed so nobody has to wonder how the numbers were obtained.

1. **Shared database names.** The first matrix harness gave every MariaDB (or MySQL) site the *same* database name, so
   rebuilding one site silently replaced another's data. Fixed: one database per site. Results taken right after each
   build (the earlier runs) remain valid; the final matrix above uses per-site databases.
2. **WordPress core updated itself mid-run.** WordPress auto-updates core from cron / admin requests. A site built as
   "WP 6.2" was observed to become 7.2 *during* its own test run (file timestamps and `auto_core_update_notified`
   prove it), so its first results described the wrong version. Fixed: `AUTOMATIC_UPDATER_DISABLED` and
   `WP_AUTO_UPDATE_CORE=false` on every test site, and the harness prints the WordPress version again at the end of
   each run. The 6.2 and 6.5 rows above are the **re-run** after that fix (version unchanged at the end).
3. **Single-threaded test web server.** PHP's built-in server serves one request at a time. WP-Cron's loopback request
   can start a queued *conversion* and block it for many seconds, so a browser navigation timed out (30 s) on three
   attempts in the driver (ma-62-govtheme browser, ma-cls-post admin, my-65-post browser). The same suites passed when
   re-run against the same installed sites with the server given 4 workers (`PHP_CLI_SERVER_WORKERS=4`, now the harness
   default); those re-run logs are the ones in `evidence/rc2/matrix/`. Earlier, `waitUntil: 'networkidle'` also
   hung in this sandbox because requests to `s.w.org` (WordPress emoji) are blocked by the network proxy; the browser
   scripts now wait for `load`.
4. **Admin accessibility on an outdated core.** On the deliberately old WP 6.5 site, axe flagged WordPress core's own
   "Please update WordPress now" notice (`label-content-name-mismatch`). That is core chrome, not plugin output; the
   scan excludes `.update-nag` and this entry records it as a core finding. The plugin's pages themselves had 0
   violations on every site.

Also disclosed: the RC1 regression and RC2 suites assume the `document` post type, hence the "n/a" cells above;
`tests/security/run.php` honours `TDP_CPT` so it ran on `post` sites.
