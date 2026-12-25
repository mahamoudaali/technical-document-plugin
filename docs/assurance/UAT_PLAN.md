# UAT plan — staging acceptance testing (RC1)

Purpose: close the acceptance criteria that could not be verified in the development environment. **Status of the original PBI: PARTIALLY COMPLETE until this plan has been executed and signed off.** This plan does not authorise production deployment.

## Rules
- Execute only on a **staging** system. Never use production data without the Product Owner's written approval.
- Record evidence for every step; a test without evidence is not passed.
- Severity: **High** = content loss/corruption, security bypass, data loss, broken published page; **Medium** = wrong but flagged/recoverable; **Low** = cosmetic. Any open High blocks release.
- Results table at the end must be completed and signed by the tester, the client infrastructure administrator and the Product Owner.

## Mapping of outstanding criteria to staging tests
Every acceptance criterion that is not PASS in `ACCEPTANCE_CRITERIA.md` (17 detailed rows, 5 mandatory) is covered below.

### Mandatory criteria (PBI §10) not yet PASS

| # | Criterion | Staging tests |
|---|---|---|
| 2 | English and Greek documents convert correctly | UAT-04, UAT-05 |
| 3 | Document content is preserved |  |
| 4 | Tables, images and headings are correctly reconstructed | UAT-04, UAT-05, UAT-06, UAT-07, UAT-08, UAT-09 |
| 7 | The generated page matches the reference layout | UAT-10 |
| 18 | Accessibility tests pass against the defined criteria | UAT-19 |

### Detailed criteria not yet PASS

| AC | Requirement | Current status | Gap | Staging tests |
|---|---|---|---|---|
| T-09 | WCAG 2.2 AA | PARTIAL | Automated scanning finds only part of WCAG issues. No manual keyboard/screen-reader audit was done | UAT-19 |
| T-10 | Visual parity with the live reference-site site | UNVERIFIED | Live site returns HTTP 403 to this environment; parity judged against the supplied screenshot only | UAT-10 |
| T-11 | Reuse the government theme chrome | UNVERIFIED | The real government theme was not available. The template calls get_header()/get_footer() (classic) or block template parts (block themes) | UAT-01, UAT-11 |
| C-01 | Local conversion only | INSPECTED | Docling models must be pre-downloaded (offline-capable); not asserted by a network-blocked test | UAT-03 |
| C-03 | English and Greek fidelity | PARTIAL | Only synthetic fixtures were available. Real reference-site PDFs were never tested | UAT-04, UAT-05 |
| C-08 | Structure reconstruction | PARTIAL | Docling merges Greek list items into paragraphs (text kept, list structure lost) and drops the Greek footnote marker (flagged). Multi-column | UAT-04, UAT-05, UAT-06, UAT-07, UAT-08, UAT-09 |
| L-07 | Concurrency-safe, idempotent, recoverable | PARTIAL | Executed on SQLite, which serialises writes. Behaviour under MySQL/InnoDB concurrency was not executed | UAT-16, UAT-17, UAT-18, UAT-22 |
| I-01 | Discover the Documents CPT (do not assume) | PARTIAL | Real CPT slug, taxonomies and meta of the production site are unknown; a stand-in CPT was used | UAT-01, UAT-12, UAT-14 |
| I-04 | Existing taxonomies | UNVERIFIED | Implemented in the importer and import form; no automated assertion was written | UAT-01, UAT-12 |
| I-05 | Media Library | PARTIAL | Picking an existing file through the media modal was not exercised | UAT-13 |
| I-07 | WPML | UNVERIFIED | WPML is commercial and unavailable here. Only generic language meta and filters exist | UAT-14 |
| I-09 | Stackable compatibility | UNVERIFIED | Stackable not installed in the test environment. Output uses only core blocks | UAT-15 |
| I-11 | ZIP installs on a clean site | PARTIAL | The wp-admin upload form itself was not driven (same installer class) | UAT-02, UAT-22 |
| S-06 | Resource limits, isolation, timeouts, retries | PARTIAL | Container isolation (Docker) was not run: no Docker daemon | UAT-03, UAT-20, UAT-21 |
| S-08 | No PDF processing on public requests | INSPECTED | No automated test asserts that a front-end request never spawns the converter | UAT-20 |
| P-01 | Playwright at desktop, tablet, mobile | PARTIAL | No stored pixel baselines: page content includes the run date. Geometry and computed-style assertions are used instead of pixel diffs | UAT-10, UAT-11 |
| P-02 | Docker/compose deployment of the converter | UNVERIFIED | No Docker daemon in this environment | UAT-03 |

## Tests

### UAT-01 — Staging parity and discovery

- **Covers:** T-11, I-01, I-04
- **Prerequisites:** Staging WordPress cloned from production (real government theme + child theme, Documents CPT, taxonomies, plugins incl. WPML and Stackable, MySQL/MariaDB). Admin account. Plugin installed (UAT-02).
- **Actions:** 1) Record WP, PHP, DB engine/version, theme + version, active plugins. 2) Record the Documents CPT slug, its taxonomies (category, classification), registered meta, permalink structure. 3) Open Settings → Technical Documents; confirm the CPT is auto-detected; if not, select it. 4) Run `wp tdpub health`.
- **Expected results:** CPT detected (or selectable) without code changes; the import page appears under the Documents menu; taxonomies listed; no PHP notices in the debug log.
- **Evidence required:** Inventory table; screenshot of settings; `wp eval 'var_dump(TechDocPublisher\Settings::cpt());'` output; debug.log excerpt.
- **Pass/fail criteria:** PASS: all four steps succeed with zero PHP warnings. FAIL: CPT not detectable, or any warning/fatal. A different CPT slug/taxonomy is recorded as a finding, not a pass.

### UAT-02 — Installation through the wp-admin Upload form

- **Covers:** I-11
- **Prerequisites:** Fresh staging site or one without the plugin; checksum of the RC1 ZIP verified.
- **Actions:** 1) Plugins → Add New → Upload Plugin → choose `technical-document-publisher.zip` → Install → Activate. 2) Check the three `{prefix}tdpub_*` tables exist. 3) Check capabilities on the Administrator role. 4) Repeat on one multisite subsite (activate per site).
- **Expected results:** Installs and activates without error or warning; tables created; Administrator holds `tdpub_import` and `tdpub_publish`; no other role does.
- **Evidence required:** Screenshots of each step; `wp db query "SHOW TABLES LIKE '%tdpub%'"`; `wp cap list administrator | grep tdp`.
- **Pass/fail criteria:** PASS: all expectations met. FAIL: any error, missing table, or capability granted to a non-administrator.

### UAT-03 — Converter transports, health and offline operation

- **Covers:** P-02, S-06, C-01
- **Prerequisites:** Converter host/container prepared per STAGING_DEPLOYMENT.md; shared secret set; firewall rules applied (egress denied to the converter).
- **Actions:** 1) CLI transport: `wp tdpub health`; import a 5-page PDF. 2) HTTP transport: set service URL; import the same PDF; confirm identical IR block counts. 3) Docker: build the image from `converter/Dockerfile`, start it with the compose file (apply KI-1 workaround), `docker inspect` health = healthy. 4) With the container's egress blocked (`--network none` for a direct test or host firewall), convert a PDF with Docling. 5) Send a request with a wrong signature, an old timestamp and a replayed request.
- **Expected results:** Both transports convert; Docling works with no outbound network; bad signature/old timestamp/replay are rejected (401/403) with no conversion started; the container runs read-only, non-root, with capabilities dropped.
- **Evidence required:** Command output; `docker inspect` extract; firewall rule listing; service logs; the three rejection responses.
- **Pass/fail criteria:** PASS: all five steps as expected, and Docling coverage ≥ 99.5% with egress denied. FAIL: any conversion needs the network, any unsigned/replayed request is processed, or the container cannot start.

### UAT-04 — Real English documents: content completeness

- **Covers:** C-03, C-08
- **Prerequisites:** ≥10 real English client PDFs chosen by the Product Owner (short, long ≥100 pages, tables, images, footnotes), plus the original reference-site guideline PDF if available.
- **Actions:** For each PDF: import; open the review box; record engine, coverage, flags and the removed-items list. Compare draft to PDF page by page (or word-count + diff of extracted text for ≥3 documents). List every difference.
- **Expected results:** Coverage ≥ 99.5% and every missing word explained (e.g. furniture, TOC); no paragraph, list item, table cell or footnote silently absent; flags are accurate and actionable; furniture removal does not remove real content.
- **Evidence required:** Per-document record (PDF name, SHA-256, pages, engine, coverage, flags, differences); the text diff for sampled documents.
- **Pass/fail criteria:** PASS: 100% of documents meet every expectation. FAIL: any silently omitted or altered content (severity = high), or coverage < 99.5% with no explanation.

### UAT-05 — Real Greek documents: content completeness and encoding

- **Covers:** C-03, C-08
- **Prerequisites:** ≥10 real Greek client PDFs including accents, capitals without tonos, mixed Greek/Latin, numbers and dates in Greek style.
- **Actions:** As UAT-04. Additionally check accents/diacritics, final sigma, punctuation (·, «», ;), Greek section numbering, and the Greek front-end labels and `lang="el"`.
- **Expected results:** Text identical to the PDF text layer; no mojibake; Greek labels shown; list structure issues are flagged if Docling merges items.
- **Evidence required:** As UAT-04 plus screenshots of rendered Greek pages and the HTML `lang` attribute.
- **Pass/fail criteria:** PASS: as UAT-04 and all Greek labels correct. FAIL: any character corruption or silent omission.

### UAT-06 — Heading hierarchy and numbering

- **Covers:** C-08
- **Prerequisites:** UAT-04/05 documents with numbered headings to 4 levels and some unnumbered headings.
- **Actions:** Compare the heading outline of each draft with the PDF's own table of contents/bookmarks. Edit one heading in the editor and reload the public page.
- **Expected results:** Levels and numbering identical to the source; no artificial pre-introduction section; inline TOC lists levels 2–4 in the same order; the edited heading appears in the TOC without any other action. **Known result for 1.3.0-rc3:** new PDF files are expected to fail this case before manual correction ([release blocker](PDF_HEADINGS_LIMITATION.md)). Record Word and PDF separately, with the minutes needed for correction.
- **Evidence required:** Outline comparison table; before/after TOC screenshots.
- **Pass/fail criteria:** PASS: zero level/number/order mismatches in all documents. FAIL: any mismatch not flagged by the plugin.

### UAT-07 — Complex tables

- **Covers:** C-08
- **Prerequisites:** Real documents with: multi-line cells, merged/spanned cells, header rows, wide tables (≥8 columns), tables splitting across pages, borderless tables.
- **Actions:** Convert; compare each table with the PDF cell by cell; check the draft in the editor and on the public page at 375 px.
- **Expected results:** All cells present in correct row/column; header row marked; no table fused into text; splits across pages are merged or flagged; wide tables remain usable on mobile.
- **Evidence required:** Side-by-side screenshots; cell-count table per table.
- **Pass/fail criteria:** PASS: zero lost/misplaced cells, or each deficiency is flagged by the plugin AND fixable in the editor. FAIL: any silent table corruption.

### UAT-08 — Images, diagrams and captions

- **Covers:** C-08
- **Prerequisites:** Real documents with raster images, vector diagrams, figure captions, and images with text.
- **Actions:** Convert; inspect each image in the Media Library and body; check caption association, alt-text flags, image size/quality and file weight.
- **Expected results:** Every image present once, with its caption; vector diagrams rendered legibly (resolution adequate); alt text blank and flagged; no decorative extras; no images missing.
- **Evidence required:** Image inventory per document (count in PDF vs draft); screenshots.
- **Pass/fail criteria:** PASS: counts match and each missing alt text is flagged. FAIL: any image missing, duplicated or detached from its caption without a flag.

### UAT-09 — Footnotes and hyperlinks

- **Covers:** C-08
- **Prerequisites:** Real documents with footnotes (numeric and symbolic), internal cross-references, external URLs, mailto links.
- **Actions:** Convert; click every footnote marker and back-link; compare link targets with the PDF annotations; run a link check.
- **Expected results:** Markers link to the right note and back; unreferenced footnotes are flagged (known Docling-Greek limitation); external links keep their URL; no javascript:/data: links.
- **Evidence required:** Link-check report; list of markers and targets.
- **Pass/fail criteria:** PASS: all links correct or flagged. FAIL: any wrong target, any non-http(s)/mailto/tel link, or an unflagged lost marker.

### UAT-10 — Exact reference-site visual layout and pixel baselines

- **Covers:** T-10, P-01
- **Prerequisites:** Read access to the live reference pages (or exported HTML/CSS); staging with the real theme; Playwright suite from the source commit.
- **Actions:** 1) Extract computed styles (font family/weight/size/line-height, widths, margins, colours, borders, table and link styles) from the live reference at 1280, 768 and 375 px. 2) Render an equivalent document on staging. 3) Compare element by element; compare screenshots with a pixel diff after masking dynamic text. 4) Store approved screenshots as baselines and run `tests/e2e` against staging.
- **Expected results:** Every measured property is within ±1 px / identical colour and weight; section order identical; no forbidden elements; responsive breakpoints coincide with the reference.
- **Evidence required:** Computed-style comparison sheet; side-by-side and diff images; baseline set committed; Playwright report.
- **Pass/fail criteria:** PASS: all properties match within tolerance and diff ≤ 0.5% of unmasked pixels at each viewport. FAIL: any deviation not approved by the Product Owner. The values used so far (940/616/32/292 px, 44/55 px H1, 20/32 px body, #bbbcbe rules, #ecf1f5 TOC, #1f62a0 links) were measured from one screenshot and tablet/mobile values are estimates.

### UAT-11 — government theme compatibility

- **Covers:** T-11, P-01
- **Prerequisites:** Staging with the real government theme (classic or block) and any child theme; browser matrix (Chrome, Firefox, Safari, Edge; iOS/Android).
- **Actions:** Open a published document, a superseded document, a draft preview and the family URL. Inspect header, navigation, breadcrumbs, footer, search, cookie banner; check CSS conflicts (theme rules leaking in), skip links and the theme's own landmark structure.
- **Expected results:** Theme header/nav/footer render unchanged around the template; no layout breakage; no theme CSS alters the template beyond the reference; no duplicated landmarks or heading-1.
- **Evidence required:** Screenshots per browser/viewport; DOM landmark list; console log without errors.
- **Pass/fail criteria:** PASS: no visual or structural conflicts in any listed browser. FAIL: any defect; record the theme rule responsible.

### UAT-12 — Category and classification taxonomies

- **Covers:** I-04, I-01
- **Prerequisites:** Documents CPT with real taxonomies and terms.
- **Actions:** Import with category and classification chosen; also with none. Edit terms in the editor; view the meta line on the page.
- **Expected results:** Terms are assigned to the draft; the meta line shows date | category | classification exactly as the reference; changing terms updates the page; no new terms are created implicitly.
- **Evidence required:** Term list before/after; page screenshots.
- **Pass/fail criteria:** PASS: as expected. FAIL: wrong, missing or auto-created terms.

### UAT-13 — Media Library selection

- **Covers:** I-05
- **Prerequisites:** A PDF already in the Media Library (uploaded by another user).
- **Actions:** Import → Choose from Media Library → select the PDF → Start import. Repeat with the same attachment twice. Try selecting a non-PDF.
- **Expected results:** Draft created from the attachment; no duplicate attachment is created; a second import is rejected as duplicate; non-PDF cannot be selected or is rejected; ownership/permissions respected.
- **Evidence required:** Screenshots; attachment count before/after.
- **Pass/fail criteria:** PASS: as expected. FAIL: duplicate attachment, accepted non-PDF, or permission bypass.

### UAT-14 — WPML integration

- **Covers:** I-07, I-01
- **Prerequisites:** WPML (with String Translation and Media Translation as used in production) active; Documents CPT set to translatable; EN default, EL secondary.
- **Actions:** 1) Import an English document, publish. 2) Import its Greek counterpart as a new document and as a translation (via the target selector). 3) Check the WPML translation dashboard, language switcher, hreflang, and each language's family URL and version history. 4) Publish new versions in both languages and confirm each supersedes only its own language. 5) Check translated permalinks versus `/document-family/<slug>/`.
- **Expected results:** Language of each post is registered in WPML; the two languages are isolated for lifecycle and history; switcher links to the right counterpart; no WPML errors; family URLs work per language (or the required adjustment is documented).
- **Evidence required:** WPML dashboard screenshots; HTML head (hreflang/canonical); lifecycle table export.
- **Pass/fail criteria:** PASS: all five steps as expected. FAIL: any cross-language supersession, missing language registration, or WPML error. Findings feed a decision on the Greek/English relationship.

### UAT-15 — Stackable coexistence

- **Covers:** I-09
- **Prerequisites:** Stackable active with its global styles; an existing page built with Stackable blocks.
- **Actions:** Open imported drafts in the editor with Stackable active; edit and save; view the public page; check Stackable's CSS/JS enqueue on the template pages.
- **Expected results:** No block validation errors; no recovery prompts; template styling unaffected by Stackable; no console errors.
- **Evidence required:** Editor block-validity script output (`tests/e2e/editor.js`); screenshots.
- **Pass/fail criteria:** PASS: zero invalid blocks and no visual change. FAIL: any.

### UAT-16 — MySQL/MariaDB concurrency and schema

- **Covers:** L-07
- **Prerequisites:** Staging on the production database engine and version (InnoDB). WP-CLI access; ability to run parallel processes.
- **Actions:** 1) Install; confirm `dbDelta` created the tables with the expected indexes (PRIMARY KEY on the locks table). 2) Run the WordPress integration runner (`tests/wp/run.php`) with the real CPT/theme. 3) Stress: for one family, run 20 parallel `wp tdpub publish <id>` processes across 3 versions, repeated 20 times; after each round query the lifecycle. 4) Kill a publishing process mid-transition and run the reconciler by publishing again. 5) Run 5 parallel imports of different PDFs.
- **Expected results:** Exactly one `current` version per family+language after every round; no deadlocks or duplicate-key errors surfaced to users (409 busy is acceptable); expired locks are taken over; the audit journal shows each transition completed; imports run independently.
- **Evidence required:** Script and output of every round; SQL query results; MySQL error log; audit rows.
- **Pass/fail criteria:** PASS: 400 rounds with zero invariant violations and the integration runner 100% green. FAIL: any round with ≠ 1 current version, or a lock that never recovers.

### UAT-17 — Version history and supersession on real documents

- **Covers:** L-07, T-06
- **Prerequisites:** Real EN and GR documents with ≥3 versions each.
- **Actions:** Publish v1, v2, v3 in order; view each version's URL and the family URL after every step; check the sidebar, the superseded notice, canonical URL, sitemap/SEO plugin output and search results; roll back by re-publishing v2.
- **Expected results:** Family URL always shows the current version; every historical URL stays reachable and unchanged; sidebar lists exactly the superseded versions of the same language, as plain underlined links; drafts never listed; SEO plugin canonical/noindex behaviour documented.
- **Evidence required:** URL table with HTTP status per step; screenshots; sitemap extract.
- **Pass/fail criteria:** PASS: all assertions hold at every step. FAIL: any broken historical URL, wrong sidebar entry or stale current version.

### UAT-18 — Historical document accessibility

- **Covers:** L-07, T-07
- **Prerequisites:** UAT-17 completed; an anonymous browser session and a screen reader.
- **Actions:** Open each superseded version (HTML) and download each original PDF; follow notice links; test with bots (curl) and with the PDF opened in a viewer.
- **Expected results:** HTML and PDF of every superseded version remain reachable anonymously with correct content; notice is perceivable and links to the current version (or is absent when none exists); PDF checksum equals the original upload.
- **Evidence required:** HTTP status table; SHA-256 of downloaded PDFs vs stored values.
- **Pass/fail criteria:** PASS: all reachable, hashes equal. FAIL: any 4xx/5xx or hash mismatch.

### UAT-19 — Manual accessibility audit (WCAG 2.2 AA)

- **Covers:** T-09
- **Prerequisites:** Accessibility specialist; NVDA + Firefox/Chrome, JAWS if available, VoiceOver + Safari (iOS and macOS), TalkBack; Greek and English documents.
- **Actions:** Audit each WCAG 2.2 AA success criterion for: document page (desktop/tablet/mobile), superseded page, import page, review/publish metabox. Include keyboard-only walkthrough, focus order/visibility (2.4.7, 2.4.11), target size (2.5.8), 200% text and 400% zoom reflow, contrast of every text/link/focus state, forced-colours and dark mode, reduced motion, headings/landmarks/table semantics, language of parts (Greek), reading order of the sidebar. Run axe and Lighthouse as supplementary checks.
- **Expected results:** No failure of any applicable A/AA criterion on the public template; admin screens meet at least the standard of core WordPress admin; defects are logged with severity.
- **Evidence required:** Signed audit report with a criterion-by-criterion table and recordings/notes for screen-reader tests.
- **Pass/fail criteria:** PASS: zero open A/AA failures on the public template. FAIL: any open failure. Automated results alone never satisfy this test.

### UAT-20 — Security validation and no public PDF processing

- **Covers:** S-06, S-08
- **Prerequisites:** Independent tester or security engineer; staging with logging; process-audit capability (auditd/`strace -f`/container PID metrics).
- **Actions:** 1) Authorisation matrix (anonymous, subscriber, contributor, editor, author, administrator) against each REST route, import page and publish action. 2) Upload attacks: non-PDF with .pdf extension, polyglot, truncated, encrypted, JavaScript/Launch/EmbeddedFile, object-stream-hidden actions, decompression bombs, 1000-page, oversized. 3) CSRF, stored XSS in title/metadata/PDF text/links, SSRF via service URL setting. 4) Request `/wp-content/uploads/tdpub-private/ir/job-<id>.json` (and, on multisite, the `sites/<id>/` equivalent) anonymously (KI-2). 5) Count converter processes spawned during 1000 anonymous page views of documents, family URLs and superseded pages (must be 0). 6) Signed-transport tests (tamper, replay, clock skew). 7) Dependency scan of the converter image (e.g. pip-audit/Trivy).
- **Expected results:** All unauthorised actions denied with 401/403; hostile files rejected or confined without affecting the site; no script execution; anonymous requests to the private working folder return 403/404 on the actual web server (nginx and Apache); zero converter processes caused by public requests; no high/critical dependency vulnerabilities unmitigated.
- **Evidence required:** Test log with request/response evidence; process-audit output; scanner reports; written security sign-off.
- **Pass/fail criteria:** PASS: all expectations met and no open high/critical finding. FAIL: any bypass or any converter process started by a public request.

### UAT-21 — Resource limits and failure behaviour at production scale

- **Covers:** S-06
- **Prerequisites:** Largest real documents (≥300 pages if any, image-heavy); monitoring (RSS, CPU, disk).
- **Actions:** Convert the largest and an image-heavy PDF with each engine; record peak **resident** memory, wall time and CPU (not only the virtual limit); run two concurrent conversions; exceed the timeout deliberately; kill the converter mid-job; fill the work directory.
- **Expected results:** Peak physical memory within the container/host limit with ≥30% headroom; virtual-address limit not hit; timeouts retried with backoff; published documents unaffected; temp files cleaned; failures surfaced to the admin with a clear message.
- **Evidence required:** Measurement table (see INFRASTRUCTURE_REQUIREMENTS.md for the format); job rows; audit log.
- **Pass/fail criteria:** PASS: all conversions complete or fail cleanly within limits. FAIL: OOM-kill of the web server, silent partial result, leftover temp data, or damage to a published document.

### UAT-22 — Installation, deactivation, uninstall and rollback

- **Covers:** I-11, L-07
- **Prerequisites:** Staging snapshot taken (DB + uploads) before the test.
- **Actions:** 1) Deactivate: browse five published documents, a superseded one, the family URL. 2) Reactivate: confirm template and sidebar return. 3) Rollback a version by re-publishing the previous one. 4) Withdraw the current version and observe the fallback. 5) Delete the plugin (data kept) then reinstall. 6) Define `TDPUB_REMOVE_ALL_DATA`, delete, confirm tables/options removed and content/attachments kept. 7) Restore the snapshot and confirm state.
- **Expected results:** Content stays readable at each step; behaviours match ROLLBACK.md; no orphaned scheduled events; restore returns exactly the snapshot state.
- **Evidence required:** Screenshots and HTTP status per step; table list before/after; restore verification.
- **Pass/fail criteria:** PASS: all seven steps as documented. FAIL: any content loss or any behaviour that contradicts ROLLBACK.md.

## Known issues to verify first
**KI-2** — private working files (including the IR of unpublished documents) are protected only by `.htaccess`; nginx ignores it. Verify the server rule in INFRASTRUCTURE_REQUIREMENTS.md §6a (UAT-20).

**KI-1** — `converter/Dockerfile` starts the service with `python -I -m tdp_convert.server`. Isolated mode removes the working directory from the import path and the image does not install the package, so the container **cannot start as written** (reproduced outside Docker). Use the override in STAGING_DEPLOYMENT.md §6.3 and record the outcome in UAT-03. Source was not changed in RC1 (release administration only).

## Results (to be completed)

| Test | Result (PASS/FAIL/BLOCKED) | Date | Tester | Evidence reference | Findings / severity |
|---|---|---|---|---|---|
| UAT-01 | | | | | |
| UAT-02 | | | | | |
| UAT-03 | | | | | |
| UAT-04 | | | | | |
| UAT-05 | | | | | |
| UAT-06 | | | | | |
| UAT-07 | | | | | |
| UAT-08 | | | | | |
| UAT-09 | | | | | |
| UAT-10 | | | | | |
| UAT-11 | | | | | |
| UAT-12 | | | | | |
| UAT-13 | | | | | |
| UAT-14 | | | | | |
| UAT-15 | | | | | |
| UAT-16 | | | | | |
| UAT-17 | | | | | |
| UAT-18 | | | | | |
| UAT-19 | | | | | |
| UAT-20 | | | | | |
| UAT-21 | | | | | |
| UAT-22 | | | | | |

## Exit criteria for closing the PBI
1. All tests PASS (or a documented, Product-Owner-approved deviation).
2. Zero open High findings; Medium findings have an owner and date.
3. `ACCEPTANCE_CRITERIA.md` regenerated with the new evidence (.
4. Sign-off: Tester ____  Infrastructure administrator ____  Product Owner ____

## Added for 1.3.0-rc3

### UAT-23 — Publication rights and heading confirmation
With an account that may edit but not publish managed documents: try Publish, Schedule and Quick Edit. **Expected:** the document stays unpublished. As a publisher, confirm the headings of a PDF draft, change one heading, save. **Expected:** publishing is refused until the page is reloaded and the confirmation ticked again. Schedule a document a few minutes ahead. **Expected:** it publishes on time.

### UAT-24 — Uploaded files of unpublished documents
Import a file and keep the draft. In a private browser window open `/wp-json/wp/v2/media`. **Expected:** the file is not listed. Publish, download the original, withdraw, and try the old download address. **Expected:** it no longer answers with the file.

### UAT-25 — Pictures of unpublished documents (1.3.0-rc4)
Import a file with a picture. Copy the picture's address from the draft and open it in a private browser window. **Expected:** not found. Publish: the address shows the picture. Withdraw: not found again.
