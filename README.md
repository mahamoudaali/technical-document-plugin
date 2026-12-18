# Technical Document Publisher

A standalone WordPress plugin that turns an uploaded PDF into an **editable, unpublished Gutenberg draft** laid out in one fixed template ("Template B – Technical Document", reproducing the reference page), and manages each document as a **versioned family** (Draft → Current → Superseded) behind a stable authoritative URL.

> **Status: RC2 — PARTIALLY COMPLETE, offline engineering verified; target-environment acceptance NOT done. Not verified for production.** RC2 closes the two RC1 known issues (Docker image, private-file exposure) and adds System Health, a compatibility matrix, failure injection, a security review and upgrade/rollback evidence — all executed in an offline test environment. WPML, Stackable, the real government theme, reference-site visual parity and client infrastructure are **unverified**. See `HANDOVER.md` and `ACCEPTANCE_CRITERIA.md` for exactly what was and was not verified. Nothing here has been deployed or tested against the live reference-site/government systems.

> **1.2.0:** Word (.docx) is now the zero-setup default; PDF import is optional. See [DOCX_FIRST.md](DOCX_FIRST.md).

## What it does
1. An administrator uploads a PDF (or picks one in the Media Library) under *Documents → Import PDF*.
2. A **local** converter (Docling preferred, pdfplumber fallback; no external services) extracts structure into a validated intermediate representation (IR) with source-page references, removes repeated headers/footers/page numbers (and records them), and flags anything uncertain.
3. The plugin compiles the IR into **core Gutenberg blocks** and creates a draft. Nothing is published automatically.
4. A reviewer edits the draft in the normal block editor, then presses *Publish as current version*. The previous current version of that family and language becomes **Superseded**; its URL, HTML and PDF stay available, with a notice pointing to the current version.

## Languages, scope
English and Greek. **OCR is out of scope** (product-owner decision); scanned, image-only PDFs are rejected with the code `OCR_UNAVAILABLE`.

## Repository layout
| Path | Contents |
|---|---|
| `technical-document-publisher/` | The plugin (this directory becomes the ZIP) incl. `converter/` Python service |
| `tests/` | Python converter tests, WordPress integration runner, Playwright browser tests, multisite scripts, test-only fixtures (never shipped) |
| `tools/` | `build.sh` (ZIP + checksums), `acceptance.py` (generates the acceptance documents) |
| `*.md` | Documentation set (see below) |

## Documents
`PREFLIGHT_GUIDE.md` · `COMPATIBILITY_MATRIX.md` · `FAILURE_INJECTION_REPORT.md` · `SECURITY_TEST_REPORT.md` · `PDF_FIDELITY_REPORT.md` · `UPGRADE_AND_ROLLBACK.md` · `MANUAL_ACCESSIBILITY_TESTS.md` · `RC1_VS_RC2.md` · `RC1_CLOSURE.md` · `STAGING_DEPLOYMENT.md` · `UAT_PLAN.md` · `INFRASTRUCTURE_REQUIREMENTS.md` · `PBI.md` · `INSTALLATION.md` · `ADMINISTRATOR_GUIDE.md` · `ARCHITECTURE.md` · `SECURITY.md` · `TEST_REPORT.md` · `ACCEPTANCE_CRITERIA.md` · `TRACEABILITY_MATRIX.md` · `DECISIONS.md` · `ROLLBACK.md` · `CHANGELOG.md` · `HANDOVER.md`

## Quick start
```bash
tools/build.sh                       # builds dist/ and release/
wp plugin install release/technical-document-publisher.zip --activate
wp tdpub system_health           # RC2 preflight (run before the first import)
```
Details: `INSTALLATION.md`.

## Try it in a browser (no install)
Open this link: https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/mahamoudaali/technical-document-plugin/main/blueprint.json
It starts a throw-away WordPress inside your browser tab with the plugin active and a stand-in "Documents" post type. Nothing is saved on any server. Sample Word files are in `tests/fixtures/docx/`.
Status: the blueprint is **untested** (written, not yet run). WordPress Playground's PHP build may lack an extension the Word reader needs; the plugin's Health page (Settings -> Tech Docs Health) shows which checks fail.
