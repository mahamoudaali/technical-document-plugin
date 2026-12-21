# Changelog

## 1.4.0-rc1

- Require saved metadata and approval for each published edition. Add review, archive, retirement and withdrawal actions.
- Add a bilingual document repository, translation links and a standalone DSF-style reading template.
- Test WordPress publication and search with synthetic records and verify the reading template in Chrome.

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

[Release engineering notes](docs/engineering/RELEASE_HISTORY.md)
