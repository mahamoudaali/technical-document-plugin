# Technical Document Publisher

Import Word documents and text-based PDFs into WordPress as editable Gutenberg drafts. Editors review the conversion, correct any flagged content and publish a version at a stable URL. Previous versions remain available by language.

**Release candidate · 1.3.0-rc1**
Target-site acceptance is pending. See the [release checklist](GOVCY-CHECKLIST.md) before deploying.

## Requirements

- WordPress 6.2 or later, PHP 8.0 or later, and a Documents post type exposed to the block editor.
- PHP ZIP, DOM, XMLReader, mbstring and fileinfo, writable uploads and private storage outside the web root.
- For PDF imports, a local Python environment or an internal conversion service. Word imports work without either. Scanned PDFs require OCR and are rejected by default.

## Install on staging

Configure [private storage and the converter](docs/operations/INSTALLATION.md) first. From the repository root, build the plugin and install it against the intended WordPress instance.

```sh
bash tools/build.sh
wp plugin install dist/technical-document-publisher.zip --activate
wp tdpub system_health
```

Check **Settings → Tech Docs Health**. Resolve blocking checks before importing. Confirm the configured post type, taxonomies and language settings match the site.

## Import and publish

1. Open the document import screen. Choose a language override or an existing version family if needed.
2. Drop a single DOCX or PDF to start immediately. Alternatively, browse or select a Media Library file and choose **Start import**.
3. Review the draft against the source. Check section numbering, Greek accents, tables, links, notes, image descriptions and the original download.
4. Save edits and preview the page. **Publish as current version** supersedes the current version in that family and language.

## Try the release candidate

[Open WordPress Playground](https://playground.wordpress.net/?blueprint-url=https%3A%2F%2Fraw.githubusercontent.com%2Fmahamoudaali%2Ftechnical-document-plugin%2F90929d3896ece3d7c941bc53f950ccf4e241cd85%2Ftests%2Fplayground%2Fblueprint.json) with synthetic fixtures. Four Word drafts and one expected empty-file failure appear in Recent imports. Select the Greek sample from Media Library to test the editor workflow. Python is unavailable in this sandbox.

## Architecture

Both readers produce the same intermediate document structure. The importer validates it, compiles core blocks and stores a review record. The template builds navigation from the edited headings. The active theme supplies the header and footer.

| Area | Entry point |
| --- | --- |
| Import and job processing | [Jobs](technical-document-publisher/includes/Jobs.php) · [Importer](technical-document-publisher/includes/Importer.php) |
| Document readers | [DOCX](technical-document-publisher/includes/Docx/) · [PDF](technical-document-publisher/converter/) |
| Rendering | [Block compiler](technical-document-publisher/includes/BlockCompiler.php) · [Template](technical-document-publisher/templates/single-technical-document.php) |
| Versioning | [Lifecycle](technical-document-publisher/includes/Lifecycle.php) |
| Verification | [Tests](tests/) · [CI](.github/workflows/tests.yml) · [Acceptance plan](docs/assurance/UAT_PLAN.md) |

## Operations

[Documentation](docs/README.md) · [Installation](docs/operations/INSTALLATION.md) · [Preflight](docs/operations/PREFLIGHT_GUIDE.md) · [Upgrade and rollback](docs/operations/UPGRADE_AND_ROLLBACK.md) · [Security reporting](SECURITY.md) · [Changelog](CHANGELOG.md) · [Licence](LICENSE)

Use synthetic fixtures for public reports. Keep unpublished documents, intermediate files, credentials and production logs out of the repository.
