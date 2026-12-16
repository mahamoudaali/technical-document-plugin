# Changelog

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
See `HANDOVER.md` §14.
