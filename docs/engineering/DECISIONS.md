# Decisions

Format: context → decision → consequence. Each decision includes the concept it rests on.

**D1. OCR is out of scope.** Product owner: "I do not need OCR". *Consequence:* image-only PDFs are rejected with `OCR_UNAVAILABLE`. The OCR module remains in the code, default off and opt-in, but is not part of the acceptance criteria and is not supported.

**D2. Docling preferred, native engine as fallback; the verifier decides.** Docling recovers more structure; pdfplumber is lighter and deterministic. Engines disagree in practice (Docling merges Greek list items and drops the Greek footnote marker; the native engine cannot do multi-column or borderless tables). *Decision:* both feed one normaliser; the independent coverage check is authoritative; `auto` falls back to native on content loss. *Concept:* never trust a component to grade its own work.

**D3. Intermediate representation instead of direct HTML.** Decouples engines from WordPress, enables validation, page references and a reviewable record of removals/flags.

**D4. Core blocks only.** Output must be editable, survive deactivation and not depend on Stackable. *Cost:* the visual design lives in the template/CSS, not in per-block styling, so editing the body cannot break the layout — and the layout cannot be changed per document.

**D5. Version state in post meta; superseded versions stay `publish`.** Keeps URLs, PDFs and search indexing intact and uses native revisions and permissions. Alternative (a custom status) would have hidden old versions from existing queries and URLs.

**D6. Stable authoritative URL as a rewrite rule (`/document-family/<slug>/`).** The requirement "stable URL whose content changes" cannot be met by a post permalink, because each version is its own post. A rewrite resolves the family to its current version at request time. *Risk:* production may already define its own URL scheme; the base is configurable (`family_base`) but the production permalink structure is unknown.

**D7. Portable PRIMARY-KEY lock instead of `GET_LOCK`/`FOR UPDATE`.** Works on MySQL, MariaDB and SQLite; tested with two real processes. *Caveat:* it is a lease with expiry, so a holder stalled past the lease could overlap; `reconcile()` is the backstop.

**D8. Publish new-first, then supersede (not the reverse).** A crash between the two steps yields briefly two current versions (repairable) rather than none (an outage). See ARCHITECTURE §3.

**D9. Withdrawing the current version.** Un-publishing/trashing it records `version_withdrawn`; the family URL falls back to the newest *published* version; rollback is "publish the previous version again".

**D10. Labels follow the document language, not the site locale.** A bilingual site serves Greek and English documents together, and gettext selects one language per request. Built-in en/el table plus a filter; `lang` attribute on the content wrapper (WCAG 3.1.2).

**D11. Footnotes are renumbered sequentially and rendered as plain paragraphs with block-level anchors.** Avoids editor block-validation errors (footnote ids/aria-labels on inline anchors are stripped by the block validator). Original numbering from the PDF is not preserved.

**D12. Image alt text is left blank and flagged.** Inventing alt text would be fabricated content; the review panel lists every image needing a description before publishing.

**D13. Per-site, not network-wide.** Each site owns its tables, jobs, lifecycle and settings.

**D14. Test stand-ins.** The real government theme, the production Documents CPT and the live reference-site site were unavailable (the live site returns HTTP 403). A stand-in CPT (`tests/wp-fixtures/mu-plugins`) and stand-in theme imitate the header band of the reference screenshot; they are never shipped. *Consequence:* visual parity with the live site is **unverified**.

**D15. SQLite for integration tests.** The only database engine available here. It serialises writes, so the concurrency tests prove the lock logic and process-level race handling but not InnoDB behaviour.

**D16. Minimum PHP 8.0, tested on 8.3 only.** An earlier header claimed 7.4, which was never executed.

**D17. Visual regression by geometry and computed style, not pixel baselines.** The page contains the run date and test-site chrome, so pixel diffs would be noisy; assertions measure container widths, type sizes, order and absence of forbidden elements at three viewports instead.

## RC2 decisions
**D18. Private data goes outside the web root; `.htaccess` is never relied on.** nginx ignores `.htaccess`; reproduced by a real HTTP request (RC1 leak). The `uploads` fallback is accepted only after a loopback probe observes a refusal; otherwise import/publish stop (fail closed) while the public site keeps serving.

**D19. Unpublished source files are *private*; extracted pictures are *unlisted*.** A source file stays in private storage until publication. Pictures must be served as static files for the editor, so they get unguessable folders and private media records; direct-address protection for them is a web-server concern.

**D20. Health blocks four things only.** `db_tables`, `db_lock`, `cpt`, `private_storage`. A check that blocks too much turns a diagnostic into an outage; one that blocks too little lets unsafe imports run.

**D21. Add a nonce and a replay cache to the signature, keep the RC1 format accepted.** Compatible upgrades; the service is upgraded first.

**D22. Docling is not "fixed" for typography; the loss is made visible.** Docling flattens curly quotes/dashes to ASCII before the plugin sees them. Changing the engine is out of scope; a warning flag forces editorial review (native keeps them).

**D23. Two-column pages: native engine rejects, it does not guess.** Coverage 94.3 % → `PARTIAL_RESULT`, no draft. Docling reads them in order. Rewriting the native layout analysis would expand the product scope.

**D24. The template wrapper sets its own background.** A fixed foreground palette needs a fixed background to have a defined contrast ratio.

**D25. Test databases are per-site.** The RC2 matrix initially shared one database name per engine, so a later rebuild silently replaced an earlier site's data. Each site now has its own database; earlier per-combination results were taken immediately after each build and remain valid, but only per-site databases allow several sites to be tested at once.

**D-DOCX. DOCX-first, PDF optional (product owner: "build it DOCX-first with PDF optional").** Context: the PDF path needs Python/Docling, which a non-technical administrator cannot be expected to install. *Concept:* a .docx stores structure, a PDF stores ink positions, so Word can be read deterministically in pure PHP. *Decision:* a native reader emitting the existing IR 1.0; everything downstream is shared. *Consequence:* zero-setup default; PDF unchanged and optional; scope change relative to the original PDF-only PBI, recorded here and in DOCX_FIRST.md.
