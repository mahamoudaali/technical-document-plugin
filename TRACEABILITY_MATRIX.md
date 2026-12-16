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
| Template | Responsive | T-08 | PASS | E2E-FRONT x3 viewports on two themes |
| Template | WCAG 2.2 AA | T-09 | PARTIAL | E2E-FRONT axe-core (wcag2a/aa, 21a/aa, 22aa tags) = 0 violations in the plugin region x3 viewports x2 themes; focus visible; WP-INT LAB-3 lang attribute |
| Template | Visual parity with the live reference-site site | T-10 | UNVERIFIED | - |
| Template | Reuse the government theme chrome | T-11 | UNVERIFIED | E2E-FRONT on a stand-in classic theme and on Twenty Twenty-Five (block theme) |
| Template | Scoped CSS, theme untouched | T-12 | PASS | Selector scan: 91 selectors, 0 unscoped; ZIP contains only the plugin directory |
| Template | English and Greek chrome | T-13 | PASS | WP-INT LAB-1..LAB-4 |
| Conversion | Local conversion only | C-01 | INSPECTED | grep of converter for network clients: none outside the local signed HTTP server |
| Conversion | Docling evaluated and preferred, with fallback | C-02 | PASS | PYTEST (29 tests under Docling); PYTEST test_docling_memory_starvation; WP-INT run with TDP_ENGINE=docling |
| Conversion | English and Greek fidelity | C-03 | PARTIAL | PYTEST EN/EL x2 engines; WP-INT IMP-9..11 |
| Conversion | Never summarise or silently omit | C-04 | PASS | PYTEST fidelity tests (100% on 4 text fixtures); regression for Docling page loss (coverage 26.7% detected, blocked) |
| Conversion | Structured IR with page references | C-05 | PASS | PYTEST; WP-INT IMP-7 (IrValidator accepts/rejects) |
| Conversion | Furniture removal, recorded | C-06 | PASS | WP-INT IMP-8; PYTEST furniture tests |
| Conversion | Flag uncertain extractions | C-07 | PASS | WP-INT IMP-7, IMP-11 (Docling Greek footnote flagged) |
| Conversion | Structure reconstruction | C-08 | PARTIAL | PYTEST; WP-INT IMP-4; E2E-EDITOR |
| Conversion | Reject unsafe or invalid files | C-09 | PASS | PYTEST preflight tests; WP-INT invalid-input suite; E2E-ADMIN invalid upload message |
| Conversion | Scanned PDFs | C-10 | PASS | PYTEST test_scanned_pdf_rejected_by_default |
| Lifecycle | Permanent family UUID | L-01 | PASS | WP-INT IMP-6, IMP-10 |
| Lifecycle | States Draft/Current/Superseded | L-02 | PASS | WP-INT LIF-1..LIF-13 |
| Lifecycle | Publishing supersedes the old version | L-03 | PASS | WP-INT LIF-5, CON-5, CON-6 |
| Lifecycle | Stable authoritative URL | L-04 | PASS | WP-INT LIF-4, LIF-6, LIF-11; E2E-FRONT |
| Lifecycle | Permanent historical URLs, HTML and PDF preserved | L-05 | PASS | WP-INT LIF-7, LIF-8, LIF-9 |
| Lifecycle | Superseded notice | L-06 | PASS | WP-INT LIF-7; E2E-FRONT superseded page |
| Lifecycle | Concurrency-safe, idempotent, recoverable | L-07 | PARTIAL | WP-INT CON-1..CON-6 (incl. two real OS processes), LIF-13, FAIL-1..FAIL-4 |
| Lifecycle | Audit logging | L-08 | PASS | WP-INT LIF-12 |
| Lifecycle | Language isolation | L-09 | PASS | WP-INT ISO-1..ISO-4 |
| Lifecycle | Drafts never public | L-10 | PASS | WP-INT PUB-1, PUB-2 |
| Lifecycle | Rollback and withdrawal | L-11 | PASS | WP-INT ROLL-1..ROLL-7 |
| Integration | Discover the Documents CPT (do not assume) | I-01 | PARTIAL | WP-INT INS-3; clean-site run (no CPT: warning shown, no import page) |
| Integration | Gutenberg-native, editable output | I-02 | PASS | WP-INT IMP-3; E2E-EDITOR 144 blocks in 4 drafts (EN+EL), 0 invalid, 0 freeform/missing; E2E-ADMIN editor load after UI import |
| Integration | Native revisions | I-03 | PASS | WP-INT REV-1 |
| Integration | Existing taxonomies | I-04 | UNVERIFIED | - |
| Integration | Media Library | I-05 | PARTIAL | WP-INT IMP-5 (attachment created, SHA matches) |
| Integration | Multisite isolation | I-06 | PASS | MULTISITE MS-1..MS-7 on a real 3-site multisite installed from the ZIP |
| Integration | WPML | I-07 | UNVERIFIED | - |
| Integration | No changes to core/theme/Stackable/WPML | I-08 | PASS | ZIP inspection; clean-site install |
| Integration | Stackable compatibility | I-09 | UNVERIFIED | - |
| Integration | Deactivation safety | I-10 | PASS | WP-INT DEA-1, DEA-2; HTTP 200 with headings/table/lists after deactivation |
| Integration | ZIP installs on a clean site | I-11 | PARTIAL | wp plugin install <zip> on two clean sites (single + multisite): activated, tables created |
| Integration | Block themes | I-12 | PASS | E2E-FRONT on Twenty Twenty-Five x3 viewports |
| Security | Capability checks | S-01 | PASS | WP-INT SEC-1..SEC-4 |
| Security | Nonces and REST authorisation | S-02 | PASS | E2E-ADMIN REST 401/403 anonymous, cookie-without-nonce denied; WP-INT SEC-7 |
| Security | Output escaping | S-03 | PASS | WP-INT SEC-8 |
| Security | Upload validation | S-04 | PASS | PYTEST; WP-INT invalid-input suite |
| Security | SHA-256 and duplicate protection | S-05 | PASS | WP-INT IMP-5, IMP-12; MULTISITE MS-2 |
| Security | Resource limits, isolation, timeouts, retries | S-06 | PARTIAL | WP-INT FAIL-0..FAIL-4; PYTEST limits |
| Security | Signed service requests | S-07 | PASS | PYTEST HTTP service tests |
| Security | No PDF processing on public requests | S-08 | INSPECTED | Code review of hook registration |
| Security | No secrets or fixtures in the ZIP | S-09 | PASS | ZIP listing check in the build (no tests/fixtures/caches/.env/keys) |
| Process | Playwright at desktop, tablet, mobile | P-01 | PARTIAL | E2E-FRONT 32 checks; screenshots captured |
| Process | Docker/compose deployment of the converter | P-02 | UNVERIFIED | - |
| Process | Documentation set and handover | P-03 | PASS | Files present in the repository |
| Scope | OCR for scanned PDFs | X-01 | OUT_OF_SCOPE | - |
