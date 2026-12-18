# Changelog

## 1.3.0-rc1

- Start a draft by dropping one document, or use the existing file and media pickers.
- Recover once from a rejected REST nonce and provide a direct preview link.
- Compare extracted structures and compiled text with the initial saved draft.
- Use the GOV.CY grid when the CMS stylesheet is present. Retain standalone styling elsewhere.
- Check the active uploads directory on fresh installations and display the effective upload limit.
- Release PDFium resources after verification. Add Playground and JavaScript regression tests.

### Rendering and converter changes
- **Changed:** the document template now uses **Roboto** (regular, italic, bold; Latin and Greek), self-hosted in `assets/fonts/` under the SIL OFL (licence file included), with weight pinned to 400/700. No third-party font requests. Theme header, navigation and footer are unchanged and remain the theme's job; the sidebar stays "Version history".
- **Fixed:** Greek `μ` stored as the MICRO SIGN (U+00B5) by many PDF fonts is now written as the Greek letter (U+03BC) when it sits inside Greek text; a real unit such as "5 µm" is untouched.
- **Fixed:** a decorative drop cap no longer interleaves the letters of the paragraph's first lines (the conversion was refused with PARTIAL_RESULT at 97.3% coverage; it now passes at 99.78%). Large multi-letter titles are not treated as drop caps.
- **Fixed:** one-column or all-empty framed boxes (ads, footers) are no longer turned into empty "tables"; their text, if any, stays as normal paragraphs.
- **Tests:** `tests/python/test_native_greek_fixes.py` (5 synthetic cases). The 13-document corpus gives identical results before and after (0 differences).
- **Fixed:** paragraphs were cut mid-sentence when body text ran into the top/bottom 8.5% of a page (web pages printed with almost no margin), because lines in those margin zones were never merged. A line there now continues the open paragraph only when it is body-sized, closely spaced, aligned, not a page number, and the previous line did not end a sentence, so real footers and running headers are still kept apart. On the real test article the paragraph blocks dropped from 63 to 52 and the cut sentences are whole again.
- Converter: short sub-headings that are set apart only by space (same font as the body, so no "bold" hint exists, as in web pages printed to PDF) are now typed as headings. Rule: at most 45 characters, no sentence-ending punctuation, extra space above (1.2-3.5 line heights), the line above finished a sentence, left-aligned, and a body-text line follows. They are flagged `heading_inferred_from_layout` for review and are never promoted to the document title.
- **Known, not fixed:** a sub-heading that lands in the page's top or bottom margin zone is still typed as a paragraph (running headers share that position, so it is not guessed). Its text is complete. Docling was not available to compare.

## 1.2.0 — DOCX-first import (see DOCX_FIRST.md)
- **Added:** built-in pure-PHP Word (.docx) reader: no Python/Docker/service. PDF import stays as an optional path. Same IR, lifecycle, template and security model.
- **Added:** `Source` intake (content must match extension), `source_type` meta, Word-specific review flags, completeness gate, Health "Word import" check and `OPTIONAL` status.
- **Changed:** admin/REST/CLI wording says "Word or PDF"; front end says "original Word document (DOCX)" for Word sources (PDF pages unchanged); flags show page numbers only when a page exists; image alt text is now emitted; compiler supports line breaks, subscripts, roman list types.
- **Changed:** a missing local converter is OPTIONAL, not FAIL, in System Health.
- **Fixed:** the settings page no longer shows a red "Converter did not respond" error when no PDF converter is set up. It now shows "Word (.docx) import: Ready" and a neutral "PDF converter (optional): not set up" note; red is kept only for an HTTP service the admin configured that then fails.
- Schema unchanged (DB version 2). Version 1.1.0 → 1.2.0.

## RC2 — reliability, compatibility and deployment assurance (plugin 1.1.0, converter 1.1.0, schema 2)
Branch `claude/rc2-reliability`, from the frozen RC1 baseline (`c8430fb`; verified RC1 source `b3b575c`). **No new publishing features, no new template.** RC1 artefacts and checksums are unchanged.

### Fixed — known issues
- **KI-1 Docker.** The RC1 image could not have been built or run. RC2: multi-stage build from pinned constraints, `pip check`, models downloaded with **no ignored failure** and verified, import self-test at build time, non-root, read-only root filesystem, `cap_drop: ALL`, PID/memory limits; the RC1 entrypoint used `python -I`, which drops `PYTHONPATH` so the package could not be imported. **Built and run for real** (25 checks).
- **KI-2 Private files reachable by URL.** RC1 relied on `.htaccess`, which nginx ignores (the IR of unpublished documents was readable). RC2: private directory **outside the web root**, loopback-probe-gated fallback, **fail closed**; unpublished media moved to unguessable folders with an authenticated download handler; migration of RC1 files (copy → verify → delete, resumable). Verified over real nginx and Apache.

### Added
- **System Health** page (Settings → Tech Docs Health) and `wp tdpub system_health` (32 checks, PASS / WARNING / FAIL / UNVERIFIED, sanitised JSON report, exit code for pipelines). Blocks import/publish only for four unsafe conditions; never blocks page requests.
- `wp tdpub migrate_private`, `wp tdpub relocate_media [--apply] [--include-pdfs]`.
- Converter: per-request nonce in the signature and a replay cache; graceful SIGTERM drain; typography-loss warning (`typography_normalised`).
- Test suites: RC2 WordPress tests (67), security (33), failure injection (53), HTTP exposure on nginx/Apache (37), Docker (25), upgrade/rollback (19, incl. pixel diff RC1 vs RC2), compatibility harness (clean-ZIP installs on 6 combinations + PHP 8.0–8.4), PDF corpus (13 documents × 2 engines), browser responsive/accessibility/isolation suite.

### Fixed — defects found by the RC2 tests
- Three identical simultaneous uploads were all accepted (non-atomic duplicate check) → atomic hash lock.
- Orphaned converter work directories after a killed PHP process were never removed → garbage collection in the reaper.
- Publish gate ordering (database health is checked before anything else).
- Under PHP-FPM the converter interpreter was resolved through a different `PATH` than the CLI (`No module named 'resource'`) → absolute interpreter path.
- The preflight reported a false `ACTIVE_CONTENT` for a 29 MB image PDF whose binary stream bytes spelled `/JS`, and reported 42 bytes as the file size → stream bodies are stripped before the raw scan; real size reported.
- **The stable family URL of a document with a Greek (non-ASCII) slug returned 404** (rewrite rule accepted only `[a-z0-9-]`) → rule fixed, 5 regression tests. *This defect exists in RC1.*
- **Block themes: JavaScript error on every document page** (header block rendered after `wp_head()`, so the Navigation module had no import map) → template parts rendered before `wp_head()`. *Exists in RC1.*
- WCAG 1.4.3: text contrast depended on the theme's page background (3.95:1 on Twenty Twenty-One) → the template wrapper sets its own white background (pixel-identical on white themes).
- **Visible effect on upgrade (block themes only):** the *theme's* site header/footer now render with their proper layout (RC1 printed them before the theme's layout styles, so the title and menu stacked). The plugin-owned Template B region is pixel-identical RC1 → RC2 (12/12 screenshots); the full-page comparison differs only in that header — evidence `evidence/rc2/upgrade-fullpage-chrome-diff.txt`.
- The shared-secret option was autoloaded on every request → not autoloaded.
- Invalid `Network:` plugin header removed.

### Changed
- Version 1.0.0 → 1.1.0; schema `tdpub_db_version` 1 → 2 (additive only). Converter 1.0.x → 1.1.0 (upgrade the service first).
- Docling engine: heading-level, typography and rowspan limitations are now documented per document in `PDF_FIDELITY_REPORT.md`.

### Not changed / out of scope
OCR (descoped), the reference-site template, the lifecycle model, the IR schema (1.0).

### Unverified in RC2
WPML, Stackable, the real government theme, reference-site visual parity, the client infrastructure, assistive-technology testing, a genuine database write failure, container-image CVE scanning, any non-loopback network.

## RC1 — release candidate (no source change)
Frozen at `b3b575c`. Added release-administration documents and the portable RC1 package; recorded known issues KI-1…KI-5 and the OCR scope-change record. Application source unchanged.

## 1.0.0 — initial release (unreleased, not deployed)

### Added
- PDF → Gutenberg draft pipeline: local converter (Docling preferred, pdfplumber fallback), IR schema 1.0, independent coverage verification, furniture removal with a recorded `removed[]` list, uncertainty flags.
- Template B (Technical Document): server-rendered inline TOC, publication table, version-history sidebar, superseded notice, original-PDF link, scoped responsive CSS, English/Greek chrome.
- Versioned lifecycle (Draft/Current/Superseded), family UUID, stable `/document-family/<slug>/` URL, journalled and lock-protected publication, reconciliation, audit log, rollback by re-publishing, withdrawal handling.
- Admin: import page, review/publish metabox, settings; REST API (`tdpub/v1`); WP-CLI (`wp tdpub`).
- Per-site tables, capabilities, uninstall that keeps data by default.
- Converter transports: CLI worker with rlimits; HMAC-signed HTTP service; Dockerfile/compose (unbuilt).
- Test suites: pytest (converter), WordPress integration runner, Playwright (front end, admin, editor), multisite scripts.

### Changed during development (defects found by the tests)
- Docling under a tight address-space limit silently dropped pages (coverage 26.7% yet `ok`). The converter now treats coverage as authoritative: `auto` falls back to native with an `engine_fallback` flag; an explicit engine that loses content fails with `PARTIAL_RESULT`. Default worker memory ceiling raised to 12288 MB.
- A REST route used `is_numeric` as `validate_callback`; WordPress passes three arguments, which is a fatal error on PHP 8. Found by the browser admin journey (the PHP-level tests had bypassed HTTP).
- The WP-CLI exemption allowed publishing without the publish capability (SEC-6).
- Converter start-up failures were reported as "invalid PDF"; they are now a 503 service-unavailable.
- Front-end labels followed the site locale; they now follow the document language and declare `lang`.
- Unpublishing/trashing the current version left a stale `current` flag and a dead link on superseded pages.
- Mobile tables broke words mid-word; table borders were overridden by block themes.
- Declared PHP minimum changed from 7.4 (never executed) to 8.0.

### Out of scope
- OCR (product-owner decision). Code is dormant, default off.

### Known limitations
See `INFRASTRUCTURE_REQUIREMENTS.md` for open items.
