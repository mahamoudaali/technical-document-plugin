# Administrator guide

## Roles
| Capability | Who | Allows |
|---|---|---|
| `tdpub_import` | Administrators (grant to others with a role editor plugin) | upload/convert PDFs, view jobs |
| `tdpub_publish` | Administrators | publish a version as current |
| `manage_options` | Administrators | plugin settings |
A user who can edit posts but lacks `tdpub_publish` can prepare a draft; their attempt to publish is downgraded to *Pending review*.

## Check the system first (RC2)
*Settings → Tech Docs Health* (or `wp tdpub system_health`) lists 32 checks. **FAIL** on a check marked *blocks import/publish* disables importing and publishing only; the public site is never affected. `UNVERIFIED` means "could not be checked from here", not "fine". *Download sanitised report (JSON)* is safe to attach to a support request (no secrets, paths, URLs, titles or document text). If the private-storage check fails, see `PREFLIGHT_GUIDE.md`.

## Original PDF of an unpublished document
For a draft the *Original PDF* link in the editor box goes through an authenticated download (it checks your login and your right to edit that document). The file's real address is deliberately unguessable; do not paste it into messages.

## Import a PDF
1. *Documents → Import PDF*.
2. Choose a PDF file (or *Choose from Media Library*).
3. Set **Document language** (or leave *Detect automatically*), the **Target** (*New document*, or an existing document to create a **new version or a translation in the same family**), and the category/classification.
4. *Start import*. The page shows *Queued → Converting → Draft created* and links to the draft. Conversion runs outside the web request; large files can take a minute or more.

Typical rejections and what they mean: `NOT_A_PDF`/`CORRUPT_PDF` (damaged or not a real PDF), `ENCRYPTED` (remove the password first), `ACTIVE_CONTENT` (contains scripts/launch actions), `FILE_TOO_LARGE`, `TOO_MANY_PAGES`, **`OCR_UNAVAILABLE` (scanned, image-only PDF: not supported)**, `tdpub_duplicate` (this exact file was already imported; the message names the document), 503 *service unavailable* (the converter could not start — nothing is wrong with the PDF; retry after fixing the service).

## Review the draft (mandatory before publishing)
Open the draft. **The *Technical document* box is inside Gutenberg's collapsed "Meta Boxes" pane at the bottom of the editor — click "Meta Boxes" to expand it.** It shows:
- **Conversion review**: engine used, content coverage (100% means every source word is in the draft or in the recorded removals), and flags. Treat these as a to-do list: *title/description inferred*, *image has no alt text* (add it — the plugin never invents descriptions), *footnote unreferenced*, *possible omission*, *engine_fallback* (Docling failed and the native engine was used — check lists/tables).
- **Content not copied into the body (recorded, not lost)**: repeated headers/footers, page numbers, the PDF's own table of contents. Check nothing important is listed.
- Version, publication date, comments and description fields (feed the publication table and the italic description).
- **Audit trail**.
Compare the draft with the PDF, especially tables and lists. Edit with the normal block editor (revisions are kept).

## Publish
Press **Publish as current version** (confirm). The previous current version of the same document *and language* becomes **Superseded**; its URL keeps working, with a notice linking to the current version. The stable URL is shown as `/document-family/<slug>/`.
Publishing an already-current version does nothing (idempotent). **Rollback**: open the previous version and press *Publish as current version* (see `ROLLBACK.md`).

## Version history sidebar
Automatic. Lists published, *superseded* versions of the same document and language as plain links; never drafts, never the current page itself. Greek and English documents are separate families.

## Settings (*Settings → Technical Documents*)
Documents post type and taxonomies, transport (local process or HTTP service), Python binary, engine (`auto`/`docling`/`native`), limits (upload MB, pages, timeout, attempts), TOC levels (default 2–4), URL base (`document-family`). After changing the URL base, re-save permalinks.

## Operations
```bash
wp tdpub health                       # engines available
wp tdpub import file.pdf --user=admin [--lang=el] [--family=<uuid>]
wp tdpub publish <post_id> --user=admin
wp tdpub run_jobs                     # process queued jobs now
```
Queued jobs also run from WP-Cron (add a real system cron calling `wp cron event run --due-now` on busy sites). Failed jobs retry with backoff up to the configured attempts; stale "running" jobs are recovered automatically.

## Known limits to tell editors about
- Lists in Greek documents converted by Docling may arrive as paragraphs; re-create lists in the editor.
- Multi-column pages and tables without ruling lines may be mis-ordered (native engine). Check them against the PDF.
- Footnotes are renumbered 1…n.
- Scanned PDFs are not supported.
