# Technical Document Publisher

[![Tests](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/tests.yml)
[![Security checks](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/security.yml/badge.svg?branch=main)](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/security.yml)

Turn a DOCX or text-based PDF into an editable WordPress draft. Editors review the conversion in Gutenberg and publish each language at a stable URL. Readers can navigate sections and download earlier versions.

**Release candidate 1.3.0-rc2** · Staging approval pending. [Deployment checklist](GOVCY-CHECKLIST.md) · [Changelog](CHANGELOG.md) · [Security policy](SECURITY.md)

## Try it in WordPress Playground

[Launch the demo](https://playground.wordpress.net/?blueprint-url=https%3A%2F%2Fraw.githubusercontent.com%2Fmahamoudaali%2Ftechnical-document-plugin%2Fmain%2Ftests%2Fplayground%2Fblueprint.json) · [Administrator guide](docs/operations/ADMINISTRATOR_GUIDE.md)

1. Under **Recent imports**, open a sample draft. Check the headings and table of contents against the source.
2. Return to **Documents → Import document** and select `d06_greek.docx` from the Media Library.
3. Preview the new draft and check the Greek text before publishing.

The demo uses synthetic documents, a temporary Documents post type and the plugin from `main`. [Review the demo configuration](docs/README.md#playground-revisions) before recording acceptance results. PDF conversion requires a separate Python service.

## Install on staging

Requires WordPress 6.2+, PHP 8.0+, a block-enabled Documents post type and private storage. See the [installation guide](docs/operations/INSTALLATION.md) for PHP extensions, filesystem permissions and optional PDF processing.

From the repository root, build the ZIP and point WP-CLI at the target WordPress installation.

```sh
bash tools/build.sh
wp --path=/path/to/wordpress plugin install dist/technical-document-publisher.zip --activate
wp --path=/path/to/wordpress tdpub system_health
```

On multisite, include the target site's `--url` and activate per site. Resolve blocking health checks before importing.

## Editorial workflow

Before importing restricted material, verify who can open the original file by direct URL. Saving a draft does not guarantee attachment privacy. See the [security policy](SECURITY.md#deployment-boundaries).

1. **Import.** Open **Documents → Import document**. Drop a file to match one editable current document by exact title and language. For a changed title, choose **Upload new version** beside the original document instead. Browsing and Media Library selection are also available.
2. **Review.** Compare the draft with the original. Check tables, lists, images, footnotes and flagged content. The contents list follows saved heading blocks, using H2–H4 by default.
3. **Publish.** Select **Publish as current version**. The old page moves into version history. WordPress selects up to 55 words from that edition or uses its excerpt. No AI account, per-document fee or external summary service is required.

To add an older file, choose **Upload new version**, import it, check the lower number (for example 0.9 against 1.0), save the draft, reload the editor and select **Add to version history**. Only dotted numeric versions are compared automatically. Check the proposed document and number before publishing. If a match is missing or incorrect, discard the draft and choose the intended document explicitly.

Publishing a new revision keeps the earlier source file accessible. Confirm that both the current and previous originals are suitable for publication.

## Developer guide

| Area | Implementation |
| --- | --- |
| Ingestion | [Job queue](technical-document-publisher/includes/Jobs.php) · [DOCX reader](technical-document-publisher/includes/Docx/) · [PDF converter](technical-document-publisher/converter/) |
| Editing | [Importer](technical-document-publisher/includes/Importer.php) · [Block compiler](technical-document-publisher/includes/BlockCompiler.php) |
| Presentation | [Document template](technical-document-publisher/templates/single-technical-document.php) · [Contents](technical-document-publisher/includes/Toc.php) |
| Publishing | [Version lifecycle](technical-document-publisher/includes/Lifecycle.php) · [Public URLs](technical-document-publisher/includes/Frontend.php) |

[Documentation](docs/README.md) · [Contributing](CONTRIBUTING.md) · [Run the tests](docs/README.md#reproduce-the-release-checks) · [Third-party notices](THIRD_PARTY_NOTICES.md) · [Licence](LICENSE)
