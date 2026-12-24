# Architecture

> PDF files can also be read in the editor's browser. [PDF conversion in the browser](BROWSER_PDF.md) has the current diagram for all engines. The sections below describe the server engine.

## 1. The big picture
```
 admin / WP-CLI / REST            WordPress (PHP)                         Converter (Python, separate process)
 ───────────────────  upload ─▶  preflight + SHA-256 + duplicate check
                                 job row (queued) ──cron / REST run──▶  CLI worker (rlimits, timeout)  or  signed HTTP service
                                                                          ├─ preflight (reject unsafe PDFs)
                                                                          ├─ Docling  | native pdfplumber  (same normaliser)
                                                                          ├─ independent coverage verifier (pdfium tokens)
                                                                          └─ ir.json + images/
                                 IrValidator ─▶ BlockCompiler ─▶ draft post (core blocks) + review report + attachments
 reviewer edits in Gutenberg ──▶ "Publish as current" ─▶ Lifecycle (lock, journal, supersede) ─▶ stable family URL
```
**Concept — why a separate process.** PDF parsing is the riskiest thing the plugin does: malformed files can exhaust memory or hang. Running it in its own process lets the operating system enforce hard limits (address space, CPU time, file size) and lets PHP kill it on a wall-clock timeout, so a bad PDF can hurt *one job*, never the web request or the site. For stronger isolation the same worker runs behind a signed HTTP service in a container (the container files exist but were never run here).

**Concept — an intermediate representation (IR).** The converter does not emit HTML. It emits a neutral, validated JSON document (`ir.json`, schema 1.0): headings with levels, paragraphs with inline runs, lists, tables, images with captions, footnotes, plus `removed[]` (everything deliberately left out, with pages) and `flags[]` (everything uncertain). Both engines feed the same normaliser, so the WordPress side has one input format and swapping engines cannot change the block output rules. Every block carries its source page.

## 2. Converter (`converter/tdp_convert/`)
| Module | Role |
|---|---|
| `preflight.py` | rejects non-PDF (magic bytes), polyglots, corrupt/truncated, encrypted, JavaScript/Launch/EmbeddedFile actions, oversize, too many pages |
| `native.py` / `docling_engine.py` | the two extraction engines |
| `normalize.py` | heading levels (numbering depth, then size), furniture removal by repetition in margins, TOC removal, front matter (title/description/version/date), captions, lists, footnote linking; records every removal |
| `verify.py` | **independent** check: tokens from pdfium vs tokens in the IR (including recorded removals) → `coverage` and a missing-word sample |
| `convert.py` | engine **policy**: coverage is authoritative. `auto`: Docling, and re-run with native if Docling crashes or loses content (flag `engine_fallback`). Explicit engine that loses content: fails with `PARTIAL_RESULT` (retryable) |
| `limits.py` | `setrlimit` (address space, CPU, file size, open files, no core dumps) |
| `cli.py` / `server.py` | transports: one-shot worker; HMAC-signed HTTP service (timestamp window, replay rejection, fresh worker per request) |
| `ocr.py` | dormant, opt-in, **out of scope** (default off) |

**Concept — verifying with a second opinion.** An extractor that reports "success" cannot be trusted to know what it dropped. `verify.py` reads the PDF's text layer with a different library and checks that each word appears in the output or in the recorded removals. This is what exposed Docling silently skipping pages under a memory limit (coverage 26.7% while reporting `ok`).

## 3. Plugin (`includes/`, namespace `TechDocPublisher`)
| Class | Role |
|---|---|
| `Plugin`, `Installer`, `Caps`, `Settings` | bootstrap, per-site tables (dbDelta), capabilities `tdpub_import` / `tdpub_publish`, CPT discovery |
| `Jobs`, `ConverterClient` | upload intake, SHA-256, duplicate guard, queue, atomic claim, retry with backoff, stale-job reaper, error classification (service down → 503, bad PDF → 422) |
| `IrValidator`, `BlockCompiler`, `Importer` | validate IR, compile to core blocks, create the draft, store review/meta/attachments |
| `Lifecycle`, `Lock`, `Audit` | states, publish/supersede transaction, portable lock, journal + reconcile, audit log |
| `Frontend`, `Toc`, `Labels`, `templates/` | Template B, server-side TOC, document-language labels, family-URL routing |
| `Rest`, `Admin`, `Cli` | REST (`tdpub/v1`), import page + metabox + settings, `wp tdpub` |

### Lifecycle
State is post meta (`_tdpub_lifecycle` = `draft|current|superseded`) on a normal post of the Documents CPT. A *family* is a UUID shared by all versions of one document in one language; the family+language pair is the unit of locking and of "exactly one current".

Publish order: lock `fam:<uuid>:<lang>` → journal `started` → publish new version as `current` → mark older currents `superseded` → journal `done` → unlock.

**Concept — crash-safe transitions.** Two writes can never be made atomically across a PHP request, so the order is chosen so that a crash leaves a state that can be *repaired*, never one that loses a document: the new version goes live *first* (worst case: briefly two "current"), and `reconcile()` — run under the same lock — resolves that to exactly one (the newest). The audit journal records which step was reached.

**Concept — a portable lock.** MySQL's `GET_LOCK` and `SELECT … FOR UPDATE` are not portable (SQLite has neither). The plugin uses a table with a `PRIMARY KEY` on the lock name: `INSERT` succeeds for exactly one process; others fail on the key and retry; expired rows (crashed holders) can be taken over. This works on any SQL engine, and was tested with two real concurrent OS processes.

### Superseded versions stay `publish`
So their permanent URLs, HTML and PDFs keep working; only the lifecycle meta changes, and the template shows a notice. Drafts are the only unpublished state.

### Stable authoritative URL
`/document-family/<slug>/` is a rewrite rule that resolves to the *current* version of the family (language-specific). The `request` filter returns the post query, and `redirect_canonical` is disabled for it; the canonical `<link>` of a current version is the family URL. If there is no current version it falls back to the newest published version, never a draft.

### Front end
`template_include` swaps in Template B only for managed documents. Classic themes: `get_header()/get_footer()`; block themes: `wp_head`/block template parts. All CSS is scoped to `.tdpub`. The TOC is built **at render time** from `post_content` (so editing a heading updates it), heading ids are injected at render time (the stored content stays clean), and labels come from `Labels` using the *document's* language. No PDF is ever processed on a public request.

### Body markup
Core blocks only (`heading`, `paragraph`, `list`/`list-item`, `table`, `image`, `separator`). Therefore the content stays editable, survives deactivating the plugin and Stackable-free. Footnotes are plain paragraphs with block-level anchors (`fn-N`, `fnref-N`) so the editor's block validation never rejects them (verified: 144 blocks, 0 invalid).

## 4. Multisite
Everything is per site: tables use the site's prefix, the lock/audit/jobs are per site, settings are per-site options, and the family URL resolves only on the owning site (MS-1..MS-7). The plugin is activated per site, not network-wide.

## 5. Extension points
Filters: `tdpub_cpt`, `tdpub_labels`, `tdpub_converter_dir`, `tdpub_allow_duplicate_import`. Action: `tdpub_version_published`. WPML hooks (`wpml_element_language_code`, `wpml_set_element_language_details`) are called if WPML is active — **never exercised**.

## 6. RC2 additions (reliability and deployment assurance)

```
 upload ──► Jobs::from_upload ──(atomic import lock on SHA-256)──► job row (queued)
                │                                                      │
        Health::gate (db, lock, CPT, private storage)                  ▼
                                              ConverterClient ── CLI (proc_open, abs. interpreter)
                                                    │          └─ signed HTTP  ts.nonce.sha256(body)  ──► converter service (container)
                                                    ▼
                    PrivateStorage::dir()  ──►  <outside web root>/job-N/, ir/job-N.json, tmp/      (fail closed)
                                                    │
                          IrValidator (schema, hash, image names) ──► Importer ──► Media::in_protected_dir ──► draft
```

* **`PrivateStorage`** decides *where derived data may live*. Order: configured constant/filter → default outside the web root → `uploads` only if a loopback HTTP canary proves denial → otherwise **not ready** and everything that writes there refuses (concept: *fail closed* — when you cannot prove a safe state, do the safe thing, not the convenient one).
* **`SourceVault`** keeps uploaded source files in private storage while no published document uses them, and serves them to signed-in users through `admin-post.php?action=tdpub_source` (`edit_post` on the file). **`Media`** puts published files and extracted pictures into `uploads/tdpub-media/<32 hex token>/`.
* **`Migrator`** upgrades RC1 data: private files (copy → SHA-256 verify → delete; resumable; never on a front-end request) and, opt-in, the media of unpublished documents.
* **`Health`** runs the 32 checks; `gate()` is called at the start of an import and as the **first statement** of `Lifecycle::publish_version`. Only `db_tables`, `db_lock`, `cpt`, `private_storage` can block, and only when FAIL.
* **`Lock`** is a portable primary-key lock (`INSERT` succeeds for exactly one owner) used for publication and, since RC2, for the per-file-hash import lock; each acquisition returns an owner token so a lock expired and re-taken by another process cannot be released by the first.
* **Converter service** verifies `HMAC(ts.nonce.sha256(body))`, caches verified MACs for the skew window (replay), and on `SIGTERM` stops accepting work and waits for running conversions (`TDP_SHUTDOWN_GRACE`, default 120 s; compose `stop_grace_period` 130 s).
* **Verification** adds an independent typography check: curly quotes, dashes and ellipses present in the PDF text layer but missing from the output raise `typography_normalised` (word-coverage ignores punctuation).
