# Acceptance criteria — status

**Mandatory acceptance criteria (PBI section 10): 15 of 20 PASS.** 

| # | Mandatory criterion | Detailed rows | Status | Gap / note |
|---|---|---|---|---|
| 1 | Valid PDF generates an editable Gutenberg draft | I-02, C-02 | PASS |  |
| 2 | English and Greek documents convert correctly | C-03 | PARTIAL | Synthetic corpus only; Docling flags ASCII typography; no real reference-site PDFs |
| 3 | Document content is preserved | C-04, C-06 | PARTIAL | Verified by an independent coverage check on synthetic fixtures; real documents untested |
| 4 | Tables, images and headings are correctly reconstructed | C-08 | PARTIAL | Docling merges Greek lists; native engine lacks multi-column/borderless-table support |
| 5 | The inline table of contents reflects the document hierarchy | T-05 | PASS |  |
| 6 | Editing headings updates the table of contents | T-05 | PASS | WP-INT TOC-1 |
| 7 | The generated page matches the reference layout | T-02, T-10 | PARTIAL | Matches the supplied screenshot's measured geometry; live reference-site site unreachable (403), so parity is not claimed |
| 8 | Publishing a new version automatically supersedes the previous version | L-03 | PASS |  |
| 9 | Historical HTML and original PDFs remain accessible | L-05, T-07 | PASS |  |
| 10 | The Version history sidebar updates automatically | T-06 | PASS |  |
| 11 | Drafts do not appear in public version history | L-10, T-06 | PASS |  |
| 12 | English and Greek lifecycle records remain isolated | L-09 | PASS |  |
| 13 | Invalid uploads are rejected | C-09, S-04 | PASS |  |
| 14 | Interrupted conversions do not damage published content | L-07, S-06 | PASS | FAIL-1..FAIL-4 + 53 failure-injection scenarios on MariaDB |
| 15 | Unauthorised users cannot perform privileged operations | S-01, S-02 | PASS |  |
| 16 | Multisite records remain isolated | I-06 | PASS | Real 3-site multisite from the RC2 ZIP (SQLite) |
| 17 | Responsive layout functions correctly | T-08 | PASS | 3 viewports + 320px reflow, 6 installs |
| 18 | Accessibility tests pass against the defined criteria | T-09 | PARTIAL | Automated axe scan clean; no manual/assistive-technology audit |
| 19 | Plugin installation and deactivation are safe | I-10, I-11 | PASS | Installed via WP-CLI on clean single and multisite; upload form not driven |
| 20 | Native document content remains available following deactivation | I-10 | PASS |  |

## Detailed engineering criteria

**61 of 74** in-scope acceptance criteria are PASS (executed evidence). 61 PASS, 8 PARTIAL, 4 UNVERIFIED, 1 INSPECTED, 1 OUT_OF_SCOPE.

Status vocabulary:
- **PASS** — an executed test or measurement demonstrates it.
- **PARTIAL** — implemented; executed evidence covers part of the criterion (gap stated).
- **UNVERIFIED** — implemented/designed, but the required environment was not available.
- **INSPECTED** — read in the code only; no executed test.
- **OUT_OF_SCOPE** — removed by the product owner; excluded from totals.

A PARTIAL, UNVERIFIED or INSPECTED criterion is **not** counted as passed.

| ID | Requirement | Criterion | Status | Gap / note |
|---|---|---|---|---|
| T-01 | Fixed section order | Header/nav, breadcrumbs, title, meta, description, version, publication table, inline TOC, body, PDF download, version-history sidebar appear in that order; sidebar beside the main column on desktop | PASS | Order asserted by vertical position; identical on stand-in theme and Twenty Twenty-Five |
| T-02 | Reference geometry | At 1280px: container 940 (main 616 \| gap 32 \| sidebar 292), centred; H1 44px, body 20px | PASS | Measured from the supplied screenshot only; live reference-site site returned HTTP 403 |
| T-03 | No decorative UI | No cards, shadows, decorative icons, sticky/floating TOC, 'Show all subsections', 'Relevant Content' | PASS |  |
| T-04 | Front matter styling | Italic description with vertical grey bar, version line, 3-column publication table, thin grey rules | PASS | Visual review by the author, no pixel baseline |
| T-05 | Inline hierarchical TOC | Generated server-side from live content, levels 2-4, unique anchors, updates when a heading is edited | PASS |  |
| T-06 | Version-history sidebar | Plain underlined links; same family and language only; excludes drafts and the current version | PASS |  |
| T-07 | Original PDF | Original PDF downloadable from every version; historical PDFs preserved | PASS |  |
| T-08 | Responsive | No horizontal overflow and correct stacking at 1280, 768 and 375px | PASS | Tablet/mobile type sizes are the author's estimates; the reference screenshot is desktop only |
| T-09 | WCAG 2.2 AA | Accessible markup, contrast, focus visibility, language of parts, landmarks | PARTIAL | Automated + scripted checks only. The manual keyboard/screen-reader procedure (MANUAL_ACCESSIBILITY_TESTS.md) is written but NOT executed: no assistive technology was available. Full WCAG conformance is not claimed |
| T-10 | Visual parity with the live reference-site site | Matches the reference site pages | UNVERIFIED | Live site returns HTTP 403 to this environment; parity judged against the supplied screenshot only |
| T-11 | Reuse the government theme chrome | Existing theme header/nav/footer wrap the template | UNVERIFIED | The real government theme was not available. The template calls get_header()/get_footer() (classic) or block template parts (block themes) |
| T-12 | Scoped CSS, theme untouched | All selectors scoped to .tdpub; no edits to core/theme/other plugins | PASS |  |
| T-13 | English and Greek chrome | Labels follow the document language; lang attribute declared | PASS | Built-in en/el table; other languages fall back to gettext + filter |
| C-01 | Local conversion only | No external AI/SaaS calls | PASS |  |
| C-02 | Docling evaluated and preferred, with fallback | Docling used when installed; native engine otherwise or on failure | PASS |  |
| C-03 | English and Greek fidelity | Both languages convert with full text coverage | PARTIAL | Synthetic/authorised documents only. Real reference-site PDFs were never tested. See PDF_FIDELITY_REPORT.md for per-document defects |
| C-04 | Never summarise or silently omit | Independent coverage verifier (pdfium tokens vs IR); omissions flagged; partial engine results rejected | PASS |  |
| C-05 | Structured IR with page references | ir.json schema 1.0 with source pages and flags | PASS |  |
| C-06 | Furniture removal, recorded | Repeated headers/footers/page numbers/source TOC removed and listed, not lost | PASS |  |
| C-07 | Flag uncertain extractions | Inferred title/description, missing alt text, unreferenced footnotes, possible omissions flagged in the review panel | PASS |  |
| C-08 | Structure reconstruction | Headings, lists, tables, images+captions, footnotes, links | PARTIAL | Native: merged-cell spans lost (flagged), two-column pages rejected as PARTIAL_RESULT (never published). Docling: heading levels differ on 2 documents, ASCII typography (flagged), rowspan lost. Editorial review required for uncertain conversions |
| C-09 | Reject unsafe or invalid files | Non-PDF, polyglot, corrupt/truncated, encrypted, JavaScript/launch actions, oversize, too many pages | PASS |  |
| C-10 | Scanned PDFs | Image-only PDFs are rejected with OCR_UNAVAILABLE (OCR descoped by the product owner) | PASS | See OCR row below |
| L-01 | Permanent family UUID | Each document family has a stable UUID | PASS |  |
| L-02 | States Draft/Current/Superseded | Transitions as specified | PASS |  |
| L-03 | Publishing supersedes the old version | Exactly one current per family+language | PASS |  |
| L-04 | Stable authoritative URL | /document-family/<slug>/ always serves the current version | PASS |  |
| L-05 | Permanent historical URLs, HTML and PDF preserved | Superseded versions stay reachable and unchanged | PASS |  |
| L-06 | Superseded notice | Notice with link to the current version | PASS |  |
| L-07 | Concurrency-safe, idempotent, recoverable | Locking, journalled transitions, reconcile, reaper | PASS |  |
| L-08 | Audit logging | Transitions and imports recorded with user and outcome | PASS |  |
| L-09 | Language isolation | EN and EL families never supersede each other | PASS |  |
| L-10 | Drafts never public | Anonymous users cannot reach drafts or see them in history | PASS |  |
| L-11 | Rollback and withdrawal | Re-publishing a superseded version restores it; unpublishing the current version is recorded and leaves no dead links | PASS |  |
| I-01 | Discover the Documents CPT (do not assume) | Auto-detect with settings/filter override; clear notice when none | PARTIAL | Real CPT slug, taxonomies and meta of the production site are unknown; a stand-in CPT was used |
| I-02 | Gutenberg-native, editable output | Core blocks only; no invalid blocks in the real editor | PASS |  |
| I-03 | Native revisions | Edits create core revisions | PASS |  |
| I-04 | Existing taxonomies | Category/classification assigned to the draft | PASS |  |
| I-05 | Media Library | PDF stored as an attachment; existing attachment selectable | PARTIAL | Picking an existing file through the media modal was not exercised |
| I-06 | Multisite isolation | Per-site tables, families, URLs, locks | PASS | SQLite only; the multisite run was not repeated on MySQL/MariaDB |
| I-07 | WPML | Language relationships work with WPML | UNVERIFIED | WPML is commercial and unavailable here. Only generic language meta and filters exist |
| I-08 | No changes to core/theme/Stackable/WPML | Plugin is self-contained | PASS |  |
| I-09 | Stackable compatibility | Coexists with Stackable blocks | UNVERIFIED | Stackable not installed in the test environment. Output uses only core blocks |
| I-10 | Deactivation safety | Content stays readable and data is kept | PASS |  |
| I-11 | ZIP installs on a clean site | Installs and activates through WordPress's installer | PARTIAL | The wp-admin upload form itself was not driven (same installer class) |
| I-12 | Block themes | Template works on block themes | PASS |  |
| S-01 | Capability checks | Anonymous/subscriber/editor denied; administrator allowed; publish needs its own capability | PASS |  |
| S-02 | Nonces and REST authorisation | Cookie auth without nonce is anonymous; metabox nonce enforced | PASS | Regression found by this test: validate_callback fatal fixed |
| S-03 | Output escaping | Stored XSS in metadata is escaped | PASS | One payload class tested |
| S-04 | Upload validation | Extension, MIME, magic bytes, size, active content | PASS |  |
| S-05 | SHA-256 and duplicate protection | Hash stored; identical PDF rejected per site | PASS |  |
| S-06 | Resource limits, isolation, timeouts, retries | Separate process with rlimits, wall-clock timeout, backoff, stale-job reaper | PASS |  |
| S-07 | Signed service requests | HMAC, timestamp window, replay rejection | PASS | RC2 adds a per-request nonce and a replay cache; the RC1 signature is still accepted for compatibility |
| S-08 | No PDF processing on public requests | Conversion only via cron, authenticated REST, WP-CLI | INSPECTED | No automated test asserts that a front-end request never spawns the converter |
| S-09 | No secrets or fixtures in the ZIP | Package contains runtime files only | PASS |  |
| P-01 | Playwright at desktop, tablet, mobile | Automated browser checks at 3 viewports | PASS | Pixel baselines are RC1-vs-RC2 on the same content; there is no reference to diff against |
| P-02 | Docker/compose deployment of the converter | Image builds and serves | PASS | RC1 image never built: its Dockerfile was defective (KI-1) |
| P-03 | Documentation set and handover | All mandatory documents | PASS |  |
| X-01 | OCR for scanned PDFs | Removed by the product owner ('I do not need OCR') | OUT_OF_SCOPE | Code is dormant, opt-in and off by default; not tested for production use |
| K-01 | KI-1 Docker image builds and runs | Image builds from the shipped Dockerfile with no silently ignored failures, starts, is healthy, converts over signed HTTP, runs offline, drains on SIGTERM, honours resource limits | PASS | Run on this container's Docker only; no external registry, no GPU, no other CPU architecture |
| K-02 | KI-2 private files are not web-reachable | IR, unpublished source PDFs, extracted images, temp files and logs are not retrievable by URL; storage outside the web root, fail closed | PASS | Verified with nginx 1.x and Apache 2.4 on this container. Production web-server configuration was not available |
| K-03 | RC1 private files migrate safely | Copy, verify SHA-256, then delete; resumable; fail closed; reversible from a backup | PASS |  |
| H-01 | System Health page and WP-CLI command | Checks classified PASS/WARNING/FAIL/UNVERIFIED; blocks import/publish only when unsafe; sanitised downloadable report | PASS | Checks that need production infrastructure report UNVERIFIED rather than PASS |
| M-01 | Compatibility matrix on real installs | WP/PHP/DB/theme/CPT/engine/transport combinations installed from the ZIP | PARTIAL | WPML, Stackable and the real government theme were not available (UNVERIFIED). PHP 8.0-8.4 covered over signed HTTP with the native engine only |
| F-01 | Failure injection | 53 scenarios: converter killed/invalid/unavailable, auth, network, disk, memory, read-only FS, DB, concurrency, cron, deactivation | PASS | Process-level and mount-level faults; no hardware or network-partition faults |
| U-01 | Upgrade, rollback, deactivate/reactivate | RC1->RC2 preserves documents, versions, URLs, PDFs, family IDs; interrupted migration; rollback from a verified backup | PASS | MariaDB only. After a file-level rollback PHP must be restarted (OPcache) - documented |
| Q-01 | PDF acceptance corpus | 13 synthetic documents with independent ground truth; defects and ambiguities recorded; uncertain conversions require editorial review | PARTIAL | Native fails two-column safely (PARTIAL_RESULT); no real reference-site documents |
| S-10 | Cross-site scripting | Hostile text/URLs in every IR slot do not produce live markup | PASS |  |
| S-11 | SQL injection | Payloads through route ids, family and language are inert | PASS |  |
| S-12 | Path traversal, zip-slip, decompression bomb | Hostile converter response cannot write or read outside the job directory | PASS |  |
| S-13 | Command injection | File names and settings cannot reach a shell | PASS |  |
| S-14 | SSRF / service URL / secret storage | Only http(s) service URLs; secret never exposed; not autoloaded; wp-config constant supported | PASS | The service URL is an administrator-only trusted setting: an administrator can point it at any http(s) host (documented) |
| S-15 | CSRF and capability separation | Nonce required, and not sufficient without capability; import without publish | PASS |  |
| S-16 | Dependency and static analysis | PHPCS WordPress + PHPCompatibilityWP 8.0-, PHPStan 5, WordPress Plugin Check, pip-audit | PASS | Plugin Check style/i18n findings accepted and listed; torch/torchvision CPU builds cannot be audited from PyPI |
| S-17 | Malicious PDF | JavaScript/Launch/embedded files rejected; hostile bytes inside streams do not false-positive | PASS |  |

## Previous versions

- A superseded revision with an original file uses a centred GOV.CY document page. Show the title and metadata, followed by a short summary immediately above the linked original, format and file size. Include a route back to the current revision.
- Use an editorial excerpt when present. Otherwise derive an extractive summary of up to 55 words from that revision’s own paragraphs, falling back to its description or text. Never borrow the current document’s content or send text to external services.
- Preserve the full stored content. The archive view omits the full body, contents and publication table. Keep the current version’s automatic contents and history unchanged.
- Verify English and Greek, long titles, missing metadata, correct original file and a working return link. Preserve the actual file type when the original is DOCX.
