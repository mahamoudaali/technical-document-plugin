# Technical Document Publisher

[![Tests](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/tests.yml)
[![Security checks](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/security.yml/badge.svg?branch=main)](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/security.yml)

Turn a DOCX or text-based PDF into an editable WordPress draft. Editors review the conversion in Gutenberg and publish each language at a stable URL. Readers can navigate sections and download earlier versions.

**1.3.0-rc3** is a release candidate for demonstration and user acceptance testing. It is not approved for production. [Deployment checklist](GOVCY-CHECKLIST.md) · [Changelog](CHANGELOG.md) · [Security policy](SECURITY.md)

## Try it in WordPress Playground

- [Empty site](https://playground.wordpress.net/?blueprint-url=https%3A%2F%2Fraw.githubusercontent.com%2Fmahamoudaali%2Ftechnical-document-plugin%2Fmain%2Fblueprint.json): import your own Word or PDF file.
- [Populated demonstration](https://playground.wordpress.net/?blueprint-url=https%3A%2F%2Fraw.githubusercontent.com%2Fmahamoudaali%2Ftechnical-document-plugin%2Fmain%2Fdemo%2Fblueprint.json): six invented documents with contents, version history and originals.

![A document from the demonstration, with contents and version history](docs/images/demo-document.png)

Word files are read by WordPress and PDF files by the browser. No Python, account or outside service is involved. See the [Playground guide](docs/operations/PLAYGROUND.md).

## Install on staging

Requires WordPress 6.2+, PHP 8.0+, a block-enabled Documents post type and private storage. See the [installation guide](docs/operations/INSTALLATION.md) for PHP extensions, filesystem permissions and the choice of [PDF engine](docs/engineering/BROWSER_PDF.md).

From the repository root, build the ZIP and point WP-CLI at the target WordPress installation.

```sh
bash tools/build.sh
wp --path=/path/to/wordpress plugin install dist/technical-document-publisher.zip --activate
wp --path=/path/to/wordpress tdpub system_health
```

On multisite, include the target site's `--url` and activate per site. Resolve blocking health checks before importing.

## Editorial workflow

Illustrated guides for editors in [English and Greek](docs/guides/README.md), as Word and PDF files.

Check the headings of every import. **PDF:** the automatic contents list is not reliable. On the last new files 17 % of the headings were found and 9 % of the marked lines were headings, so this function is [release-blocking](docs/assurance/PDF_HEADINGS_LIMITATION.md). The plugin refuses to publish a PDF import until an editor confirms its headings. Prefer Word files with heading styles. **Word:** 80 % were found, and all marked ones were right. At least 99.8 % of the words were kept in both ([holdout report](docs/assurance/HOLDOUT_REPORT.md)).

1. **Import.** Open **Documents → Import document**. Drop a file to match one editable current document by exact title and language. For a changed title, choose **Upload new version** beside the original document instead. Browsing and Media Library selection are also available.
2. **Review.** Compare the draft with the original. Check tables, lists, images, footnotes and flagged content. The contents list follows saved heading blocks, using H2–H4 by default.
3. **Publish.** Select **Publish as current version**. The old page moves into version history. WordPress selects up to 55 words from that edition or uses its excerpt. No AI account, per-document fee or external summary service is required.

To add an older file, choose **Upload new version**, import it, check the lower number (for example 0.9 against 1.0), save the draft, reload the editor and select **Add to version history**. Only dotted numeric versions are compared automatically. Check the proposed document and number before publishing. If a match is missing or incorrect, discard the draft and choose the intended document explicitly.

Publishing a new revision keeps the earlier source file accessible. Confirm that both the current and previous originals are suitable for publication.

## Screenshots

From the Playground demo, using synthetic documents.

| Import screen | Draft preview |
| --- | --- |
| ![Import screen with file drop zone, language and document matching options](docs/images/import-screen.png) | ![Draft preview showing the publication table and version history](docs/images/draft-preview.png) |

## Readiness

| Level | Status |
| --- | --- |
| Demonstration | Available. The Playground link runs `main` with synthetic data. Do not upload real documents. |
| Staging | 1.3.0-rc2 is a release candidate for staging review. Approval is recorded per site on the [deployment checklist](GOVCY-CHECKLIST.md). |
| Production | Not ready and not approved. No release or tag has been published. |

## Supported environments

WordPress 6.2+ (single site or multisite, activated per site) and PHP 8.0+ with ZIP, DOM, XMLReader, mbstring, fileinfo and an image editor such as GD. PDF conversion also needs Python, as a local process or internal service. CI checks PHP syntax on 8.0 to 8.4 and tests the converter on Python 3.12. See the [compatibility matrix](docs/assurance/COMPATIBILITY_MATRIX.md) for the builds tested.

## Developer guide

| Area | Implementation |
| --- | --- |
| Ingestion | [Job queue](technical-document-publisher/includes/Jobs.php) · [DOCX reader](technical-document-publisher/includes/Docx/) · [PDF in the browser](browser-converter/src/) · [PDF on the server](technical-document-publisher/converter/) |
| Editing | [Importer](technical-document-publisher/includes/Importer.php) · [Block compiler](technical-document-publisher/includes/BlockCompiler.php) |
| Presentation | [Document template](technical-document-publisher/templates/single-technical-document.php) · [Contents](technical-document-publisher/includes/Toc.php) |
| Publishing | [Version lifecycle](technical-document-publisher/includes/Lifecycle.php) · [Public URLs](technical-document-publisher/includes/Frontend.php) |

## Architecture

WordPress handles intake, the job queue, review, publication and rendering. DOCX files are read in PHP; PDF files go to a separate Python converter. Both produce one validated intermediate format that is compiled into core Gutenberg blocks. See [architecture](docs/engineering/ARCHITECTURE.md).

## Testing

```sh
node --test tests/js/import.test.cjs
python3 tests/docx/test_reader.py
python3 -m pytest -q tests/python
bash tools/build.sh
```

See [prerequisites](docs/README.md#reproduce-the-release-checks) and the [test workflow](.github/workflows/tests.yml). WordPress integration and browser suites need a disposable site and do not run in CI.

## Security

Report vulnerabilities through a [private advisory](https://github.com/mahamoudaali/technical-document-plugin/security/advisories/new), not a public issue. See the [security policy](SECURITY.md).

## Known limitations

- PDF conversion needs the optional converter, which the demo does not include. Scanned documents are not supported.
- Every conversion needs editorial review against the original.
- A draft does not make its attachment private; a direct file URL may remain reachable.
- WPML, the production government theme and screen readers have not been verified.

## Documentation

| Reader | Start with |
| --- | --- |
| Platform administrator | [Installation](docs/operations/INSTALLATION.md) · [Administrator guide](docs/operations/ADMINISTRATOR_GUIDE.md) · [Upgrade and rollback](docs/operations/UPGRADE_AND_ROLLBACK.md) |
| Architect or assessor | [Architecture](docs/engineering/ARCHITECTURE.md) · [Threat model](docs/engineering/THREAT_MODEL.md) · [Deployment checklist](GOVCY-CHECKLIST.md) |
| Contributor | [Contributing](CONTRIBUTING.md) · [Repository governance](docs/engineering/REPOSITORY_GOVERNANCE.md) · [Changelog](CHANGELOG.md) |

[All documentation](docs/README.md)

## Licence and maintainer

Licensed under [GPL-2.0-or-later](LICENSE); bundled components are listed in [third-party notices](THIRD_PARTY_NOTICES.md). Maintained by Mahmoud Ali; see [authors and contributions](AUTHORS.md).
