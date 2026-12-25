# Architecture decision records

An ADR keeps the reason for a choice, so that the next person can judge whether the reason still holds. These nine records cover the main choices of 1.3.0. Smaller and earlier ones are in [DECISIONS.md](DECISIONS.md). All are accepted.

## ADR-1. Build inside WordPress

- **Context.** Editors already use WordPress. The site has users, rights, media, revisions and backups.
- **Alternatives.** A separate conversion service that pushes pages through the API; a commercial converter in the cloud.
- **Decision.** One plugin. Documents are normal posts of the site's Documents type.
- **Rationale.** One login, one backup, one security perimeter. Documents do not leave the site.
- **Trade-offs.** The plugin depends on WordPress releases and on PHP limits.
- **Consequences.** Content survives without the plugin. Own tables hold only jobs, locks and the audit log.

## ADR-2. Gutenberg core blocks as output

- **Context.** An editor must be able to correct a conversion.
- **Alternatives.** Stored HTML; own blocks; a page builder.
- **Decision.** `BlockCompiler` writes only core blocks: heading, paragraph, list, table, image, separator.
- **Rationale.** Core blocks are edited with tools people know and stay valid when the plugin is off.
- **Trade-offs.** Merged cells and Greek letter lists cannot be shown exactly.
- **Consequences.** Tests count invalid blocks after every import. The limit is zero.

## ADR-3. PDF.js in the browser, Python as an option

- **Context.** Reading PDF on the server needs Python and the right to start processes. Playground and many hosts have neither.
- **Alternatives.** Python only; a PHP parser; a cloud service.
- **Decision.** Default engine `auto`: keep a working server converter, otherwise read the PDF in the editor's browser. The server engines remain.
- **Rationale.** PDF.js is maintained by Mozilla, works offline and runs a hostile file in a browser sandbox instead of on the server.
- **Trade-offs.** The result comes from a machine we do not control (ADR-8). The browser adds 2.5 MB to the package. Two engines need care.
- **Consequences.** No server software for PDF. PDF.js must be kept current.

## ADR-4. One neutral document description (IR 1.0)

- **Context.** Three readers, one WordPress side.
- **Alternatives.** Each reader writes blocks; readers write HTML.
- **Decision.** Readers write JSON after [IR_SCHEMA.md](../IR_SCHEMA.md): blocks, text runs, source page, removed text, doubts.
- **Rationale.** It can be validated, compared in tests and stored as evidence. It has no field for markup.
- **Trade-offs.** A new kind of content needs a change in the schema, the validator and the compiler.
- **Consequences.** An engine can be replaced without touching publication.

## ADR-5. Headings from evidence, doubts shown to the editor

- **Context.** A PDF has no headings, only letters at positions. Many Word files have bold lines instead of styles.
- **Alternatives.** A language model; a trained layout model; font size alone.
- **Decision.** Rules that combine numbering, size, weight, spacing, tags and bookmarks (`headings.js`, `VisualHeadings.php`). One sign alone is not enough. Doubts become review notes.
- **Rationale.** Repeatable, explainable, offline, and no document is sent to a model.
- **Trade-offs.** Rules fit what they were written for. On unseen documents the result is much weaker ([holdout report](../assurance/HOLDOUT_REPORT.md)).
- **Consequences.** Review of headings is a required step. Tuning stopped at commit 39e88c9. New rules need new unseen documents to prove them.

## ADR-6. Editions found by title and language, never guessed

- **Context.** A new edition must replace the right page. A wrong match replaces a wrong page in public.
- **Alternatives.** File name; similarity score that decides; always ask.
- **Decision.** `Matcher` needs the same normalised title and language. A different identifier, a different authority or less than 40 % shared words stops the match, and the editor chooses.
- **Rationale.** A question costs a minute. A wrong replacement costs trust.
- **Trade-offs.** Renamed documents without an identifier need a choice by the editor.
- **Consequences.** The safest way is **Upload new version** on the document itself.

## ADR-7. Keep the original file

- **Context.** The page is a conversion. The file is the official text.
- **Alternatives.** Keep only the page; keep originals in a separate archive.
- **Decision.** The original is a Media Library file, never changed, with its SHA-256. Every version keeps its own.
- **Rationale.** A reader can always compare. The hash proves that it is the same file.
- **Trade-offs.** WordPress serves uploads as static files. A draft's file is hard to guess but not locked.
- **Consequences.** Restricted documents must not be imported. Old originals stay public and belong in the retention policy.

## ADR-8. Treat the browser as hostile

- **Context.** With ADR-3 the converter runs where a person can change it.
- **Alternatives.** Sign the result in JavaScript (the key would be public); convert a second time on the server (needs Python).
- **Decision.** Bind the result to the job, the signed-in user, a one-time token and the SHA-256 of the stored original. Rebuild the content from known fields (`IrSanitizer`).
- **Rationale.** An allow-list fails safe. A block-list misses what nobody thought of.
- **Trade-offs.** An authorised editor could send text that differs from the PDF. The same person could type it into the editor.
- **Consequences.** Review before publication is a control, not a formality.

## ADR-9. Playground for demonstration only

- **Context.** Stakeholders want to try the plugin without a server.
- **Alternatives.** A public demo server; videos.
- **Decision.** Two blueprints: an empty site and a populated one with invented documents. Both have networking off.
- **Rationale.** Each visitor gets a private site in a browser tab. There is nothing to host, clean or attack.
- **Trade-offs.** WordPress in a browser uses SQLite, has no cron and forgets everything when the tab closes. The page around it has usage statistics from WordPress.org.
- **Consequences.** It proves functions, not hosting, performance or the real theme. Staging remains necessary.

## ADR-10. A person confirms PDF headings before publication

- **Context.** On new PDF files most headings were wrong or missing, and the contents list is made from them.
- **Alternatives.** A warning only (easy to overlook); more rules (did not help new files); no PDF import (loses text and version history).
- **Decision.** Publication of a PDF import needs a recorded confirmation of the current text. Word files with heading styles are the preferred source.
- **Rationale.** The step that people can skip is the step that fails. The server refuses, so every normal way to publish follows the same rule.
- **Trade-offs.** One more step for the editor, repeated (after reloading the page) if the text changes before publication. A tick can be careless.
- **Consequences.** Automatic PDF contents lists stay out of this release and are a [future enhancement](FUTURE_ENHANCEMENTS.md).
