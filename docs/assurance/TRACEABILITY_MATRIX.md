# Traceability matrix

Requirement → acceptance criterion → implementing area → executed evidence. Evidence suites are described in TEST_REPORT.md.

| Area | Requirement | AC | Status | Evidence |
|---|---|---|---|---|
| Template | Fixed section order | T-01 | PASS | E2E-FRONT 'template order monotonic' x3 viewports; screenshots |
| Template | Reference geometry | T-02 | PASS | E2E-FRONT geometry assertions |
| Template | No decorative UI | T-03 | PASS | E2E-FRONT (computed-style scan, text scan) x3 viewports |
| Template | Front matter styling | T-04 | PASS | E2E-FRONT screenshots reviewed; computed styles |
| Template | Inline hierarchical TOC | T-05 | PASS | WP-INT TOC-1, TOC-2, TOC-3; E2E-FRONT 'TOC link target exists' |
| Template | Version-history sidebar | T-06 | PASS | WP-INT LIF-10, PUB-2, ISO-2; E2E-FRONT 'links underlined' |
| Template | Original PDF | T-07 | PASS | WP-INT LIF-9 |
| Template | Responsive | T-08 | PASS | E2E-FRONT (RC1 geometry) + E2E-RC2: desktop/tablet/mobile/320px reflow, EN+GR, long headings, 73-row table, version history, on 6 real installs (TT25, Twenty Twenty-One, government stand-in) |
| Template | WCAG 2.2 AA | T-09 | PARTIAL | E2E-RC2 axe-core WCAG 2.2 A/AA = 0 violations (plugin region) per page x4 viewports x EN/GR x 6 installs; keyboard Tab traversal, focus visibility, reflow 320px, 200% zoom, text-spacing, forced-colors; admin pages (Health/Settings/Import) axe = 0 |
| Template | Visual parity with the live reference-site site | T-10 | UNVERIFIED | - |
| Template | Reuse the government theme chrome | T-11 | UNVERIFIED | E2E-FRONT on a stand-in classic theme and on Twenty Twenty-Five (block theme) |
| Template | Scoped CSS, theme untouched | T-12 | PASS | E2E-RC2 CSS isolation: 89 of 89 selectors scoped to .tdpub; the front page loads no plugin CSS/JS |
| Template | English and Greek chrome | T-13 | PASS | WP-INT LAB-1..LAB-4 |
| Conversion | Local conversion only | C-01 | PASS | DOCKER D18-D21: converter runs with --network none (offline, models preloaded) and converts with Docling, coverage 1.0, no egress |
| Conversion | Docling evaluated and preferred, with fallback | C-02 | PASS | PYTEST (29 tests under Docling); PYTEST test_docling_memory_starvation; WP-INT run with TDP_ENGINE=docling |
| Conversion | English and Greek fidelity | C-03 | PARTIAL | CORPUS 13-document synthetic corpus x 2 engines (EN, GR, mixed, long 120p, 29 MB, complex headings); PYTEST |
| Conversion | Never summarise or silently omit | C-04 | PASS | PYTEST fidelity tests (100% on 4 text fixtures); regression for Docling page loss (coverage 26.7% detected, blocked) |
| Conversion | Structured IR with page references | C-05 | PASS | PYTEST; WP-INT IMP-7 (IrValidator accepts/rejects) |
| Conversion | Furniture removal, recorded | C-06 | PASS | WP-INT IMP-8; PYTEST furniture tests |
| Conversion | Flag uncertain extractions | C-07 | PASS | WP-INT IMP-7, IMP-11 (Docling Greek footnote flagged) |
| Conversion | Structure reconstruction | C-08 | PARTIAL | CORPUS; PYTEST; WP-INT IMP-4; E2E-EDITOR |
| Conversion | Reject unsafe or invalid files | C-09 | PASS | PYTEST preflight tests; WP-INT invalid-input suite; E2E-ADMIN invalid upload message |
| Conversion | Scanned PDFs | C-10 | PASS | PYTEST test_scanned_pdf_rejected_by_default |
| Lifecycle | Permanent family UUID | L-01 | PASS | WP-INT IMP-6, IMP-10 |
| Lifecycle | States Draft/Current/Superseded | L-02 | PASS | WP-INT LIF-1..LIF-13 |
| Lifecycle | Publishing supersedes the old version | L-03 | PASS | WP-INT LIF-5, CON-5, CON-6 |
| Lifecycle | Stable authoritative URL | L-04 | PASS | WP-INT LIF-4, LIF-6, LIF-11; E2E-FRONT |
| Lifecycle | Permanent historical URLs, HTML and PDF preserved | L-05 | PASS | WP-INT LIF-7, LIF-8, LIF-9 |
| Lifecycle | Superseded notice | L-06 | PASS | WP-INT LIF-7; E2E-FRONT superseded page |
| Lifecycle | Concurrency-safe, idempotent, recoverable | L-07 | PASS | WP-INT CON-1..CON-6 on SQLite; FAILURE-INJ 53 scenarios on MariaDB (4 concurrent publishers -> exactly one current; publisher SIGKILLed 6x converges); smoke + RC1 regression on MySQL 8.0 and MariaDB |
| Lifecycle | Audit logging | L-08 | PASS | WP-INT LIF-12 |
| Lifecycle | Language isolation | L-09 | PASS | WP-INT ISO-1..ISO-4 |
| Lifecycle | Drafts never public | L-10 | PASS | WP-INT PUB-1, PUB-2 |
| Lifecycle | Rollback and withdrawal | L-11 | PASS | WP-INT ROLL-1..ROLL-7 |
| Integration | Discover the Documents CPT (do not assume) | I-01 | PARTIAL | WP-INT INS-3; clean-site run (no CPT: warning shown, no import page) |
| Integration | Gutenberg-native, editable output | I-02 | PASS | WP-INT IMP-3; E2E-EDITOR 144 blocks in 4 drafts (EN+EL), 0 invalid, 0 freeform/missing; E2E-ADMIN editor load after UI import |
| Integration | Native revisions | I-03 | PASS | WP-INT REV-1 |
| Integration | Existing taxonomies | I-04 | PASS | WP-RC2 TAX-1, TAX-2 (category and classification chosen at import are assigned to the draft) |
| Integration | Media Library | I-05 | PARTIAL | WP-INT IMP-5 (attachment created, SHA matches) |
| Integration | Multisite isolation | I-06 | PASS | MULTISITE MS-1..MS-10 on a real 3-site multisite installed from the RC2 ZIP, incl. per-site private storage and per-site System Health |
| Integration | WPML | I-07 | UNVERIFIED | - |
| Integration | No changes to core/theme/Stackable/WPML | I-08 | PASS | ZIP inspection; clean-site install |
| Integration | Stackable compatibility | I-09 | UNVERIFIED | - |
| Integration | Deactivation safety | I-10 | PASS | WP-INT DEA-1, DEA-2; HTTP 200 with headings/table/lists after deactivation |
| Integration | ZIP installs on a clean site | I-11 | PARTIAL | MATRIX: clean 'wp plugin install <rc2 zip>' on 6 fresh installs (MariaDB, MySQL 8.0, SQLite; WP 6.2/6.5/7.2) + multisite + RC1->RC2 in-place upgrade (UPGRADE) |
| Integration | Block themes | I-12 | PASS | E2E-FRONT on Twenty Twenty-Five x3 viewports |
| Security | Capability checks | S-01 | PASS | WP-INT SEC-1..SEC-4 |
| Security | Nonces and REST authorisation | S-02 | PASS | E2E-ADMIN REST 401/403 anonymous, cookie-without-nonce denied; WP-INT SEC-7 |
| Security | Output escaping | S-03 | PASS | WP-INT SEC-8 |
| Security | Upload validation | S-04 | PASS | PYTEST; WP-INT invalid-input suite |
| Security | SHA-256 and duplicate protection | S-05 | PASS | WP-INT IMP-5, IMP-12; MULTISITE MS-2 |
| Security | Resource limits, isolation, timeouts, retries | S-06 | PASS | WP-INT FAIL-0..FAIL-4; PYTEST limits; DOCKER D10-D17, D22 (read-only rootfs, uid 10001, cap_drop ALL, 6 GB memory limit, pids 256, graceful SIGTERM drain, 300 MB cap fails cleanly); FAILURE-INJ (low memory, disk full, read-only FS) |
| Security | Signed service requests | S-07 | PASS | PYTEST; DOCKER D6-D9 (bad signature, expired timestamp, replay, legacy format) against the real container; FAILURE-INJ auth/replay scenarios |
| Security | No PDF processing on public requests | S-08 | INSPECTED | Code review of hook registration; the converter is spawned only from Jobs::run (cron/REST/CLI) |
| Security | No secrets or fixtures in the ZIP | S-09 | PASS | ZIP listing check in the build (no tests/fixtures/caches/.env/keys) |
| Process | Playwright at desktop, tablet, mobile | P-01 | PASS | E2E-FRONT; E2E-RC2; VISUAL-DIFF (RC1 vs RC2 pixel diff: 12 of 12 screenshots identical on the upgraded site) |
| Process | Docker/compose deployment of the converter | P-02 | PASS | DOCKER 25 of 25: real image built, container started, health, signed HTTP conversion, offline, graceful shutdown, resource limits |
| Process | Documentation set and handover | P-03 | PASS | Files present in the repository |
| Scope | OCR for scanned PDFs | X-01 | OUT_OF_SCOPE | - |
| RC2 | KI-1 Docker image builds and runs | K-01 | PASS | DOCKER D1-D25 (25/25) on Docker 29.9.3; build log; tests/docker/last-run.log |
| RC2 | KI-2 private files are not web-reachable | K-02 | PASS | HTTP-EXPOSURE 37/37 over real nginx and Apache (PHP-FPM); WP-RC2 PS-*, MED-*, MIG-*, REL-*; UPGRADE |
| RC2 | RC1 private files migrate safely | K-03 | PASS | UPGRADE U1-U17; WP-RC2 MIG-* |
| RC2 | System Health page and WP-CLI command | H-01 | PASS | WP-RC2 HLT-*; E2E-RC2 admin_a11y (report is valid JSON, no secrets/paths/cookies); CLI exit code; FI scenarios show FAIL while the converter is down |
| RC2 | Compatibility matrix on real installs | M-01 | PARTIAL | MATRIX (see COMPATIBILITY_MATRIX.md) |
| RC2 | Failure injection | F-01 | PASS | FAILURE-INJ 53/53 on MariaDB with a real converter and a fault-injecting proxy |
| RC2 | Upgrade, rollback, deactivate/reactivate | U-01 | PASS | UPGRADE 19/19 incl. pixel-identical pages |
| RC2 | PDF acceptance corpus | Q-01 | PARTIAL | CORPUS native and Docling (PDF_FIDELITY_REPORT.md) |
| Security | Cross-site scripting | S-10 | PASS | SECURITY SEC-11..SEC-13 (+ RC1 WP-INT SEC-8) |
| Security | SQL injection | S-11 | PASS | SECURITY SEC-15, SEC-16; PHPCS PreparedSQL review (all findings are internal table names, values prepared) |
| Security | Path traversal, zip-slip, decompression bomb | S-12 | PASS | SECURITY SEC-17..SEC-20 |
| Security | Command injection | S-13 | PASS | SECURITY SEC-21..SEC-23 |
| Security | SSRF / service URL / secret storage | S-14 | PASS | SECURITY SEC-24..SEC-28 |
| Security | CSRF and capability separation | S-15 | PASS | SECURITY SEC-1..SEC-10 |
| Security | Dependency and static analysis | S-16 | PASS | SECURITY_TEST_REPORT.md: no confirmed critical/high finding; pip-audit: 0 known vulnerabilities (torch CPU wheels not auditable) |
| Security | Malicious PDF | S-17 | PASS | PYTEST preflight tests incl. RC2 regression; SECURITY SEC-30, SEC-31 |
