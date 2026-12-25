# Changelog

## 1.3.0-rc4 (release candidate, not published)

[Release notes, known issues and risks](docs/operations/RELEASE_1.3.0-rc4.md).

- Pictures from unpublished documents are private and delivered after an access check.
- Fixed: `wp tdpub relocate_media --include-pdfs` could copy a privately held original into public uploads.
- Fixed: `wp tdpub publish <id>` rejected the document id.
- Deactivating the plugin keeps the pictures of published documents.
- Plugin author metadata. Editor guides 1.1.

## 1.3.0-rc3 (release candidate, not published)

Release notes, known issues and risks: [docs/operations/RELEASE_1.3.0-rc4.md](docs/operations/RELEASE_1.3.0-rc4.md).

### Added

- PDF import in the browser with a bundled copy of PDF.js. It needs no Python, server process or outside service, and works in WordPress Playground.
- A PDF import can be published only after an editor confirms its headings. The import screen recommends the Word file.
- Unsaved corrections in the editor stop the publication, so they cannot be lost.
- Setting for the PDF engine (automatic, browser, server, HTTP service) with a status table.
- Progress stages, cancel and "Try again" on the import screen, and a Greek translation of all admin texts.
- Matching of editions by title, identifier, authority and text. Uncertain cases stay separate and are explained.
- Identifier, issuing authority and file dates in the review box.
- A populated Playground demonstration with invented documents.
- Illustrated editor guides in English and Greek, as Word and tagged PDF files.

### Security

- Publishing and scheduling need the plugin's publish right on every route, checked again when a scheduled time arrives. Schedules made before this change must be saved again by a publisher.
- The confirmation of PDF headings is tied to the confirmed text, and is checked on every route, including direct WordPress publishing functions.
- Uploaded source files are kept in private storage until publication. Files from earlier builds are moved on the first administrator, cron or WP-CLI request after the update.
- "Publish as current version" now publishes at once when the draft still carries a later date.

### Known limitation

- The automatic contents list from new PDF files is not reliable and is [release-blocking](docs/assurance/PDF_HEADINGS_LIMITATION.md). An editor must check them and confirm this. Improvement is a [future enhancement](docs/engineering/FUTURE_ENHANCEMENTS.md).

### Fixed

- Word files whose title and headings are made by formatting now get a title, contents, version and identifier.
- A table with header rows only no longer triggers a recovery warning in the editor.
- Tables with five or more columns keep whole words and scroll sideways, also by keyboard.
- An import belongs to the person who started it. Others cannot see, run or cancel it unless they may edit other people's content (PR 13).
- The converter service checks a request before it reads the file, and limits time and size (PR 13).
- A version that was withdrawn can be published again.
- The page of an earlier edition says again that it was superseded.
- Two imports at the same moment no longer fail each other's lock check.
- The name of an act, repeated from the title above the first numbered section of a Word file, is no longer listed as a section.
- Word headings that share one style take their level from the numbering.
- Server messages on the import screen follow the language of the signed-in person, not of the site.
- A document without an official date is no longer given the import date in its details.

## 1.3.0-rc2

- Match current documents by exact title and language, with a direct update action for renamed files.
- Keep older numbered imports in history and preview locally selected summaries.
- Preserve the detected file type when processing drag-and-drop uploads.

## 1.3.0-rc1

### Added

- Drag-and-drop import with keyboard-accessible file selection and direct draft previews.
- A comparison of extracted document structure and the initial saved Gutenberg draft.
- Native GOV.CY layout support and an archive summary above each previous revision’s original file.
- WordPress Playground fixtures, import interface tests and package integrity checks.

### Fixed

- A rejected REST nonce can be renewed once without retrying unrelated permission failures.
- Fresh sites initialise the active uploads directory before checking write access.
- The import form displays the lower of the WordPress and plugin upload limits.
- Contents lists preserve parent sections when source heading levels skip a depth.
- PDF extraction handles Greek drop capitals, micro signs, sparse framed content and paragraphs near page margins. Verification releases PDFium resources after use.

## 1.2.0

- Added native DOCX import, shared conversion review and Word-specific health checks.
- Made the PDF converter optional for Word-only deployments.

## 1.1.0

- Added system health reporting and private storage checks.
- Improved converter deployment, upgrade handling and block-theme compatibility.

## 1.0.0

- Introduced PDF import, editable Gutenberg drafts, automatic contents and version history for English and Greek.

Entries record source versions. None has been published as a GitHub release or tag.

[Release engineering notes](docs/engineering/RELEASE_HISTORY.md)
