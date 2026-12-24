# Technical Document Publisher

[![Tests](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/tests.yml)
[![Security checks](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/security.yml/badge.svg?branch=main)](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/security.yml)

Turn a DOCX or text-based PDF into an editable WordPress draft. Editors review the conversion in Gutenberg and publish each language at a stable URL. Readers can navigate sections and download earlier versions.

**1.3.0-rc2** is ready for staging review. [Deployment checklist](GOVCY-CHECKLIST.md) · [Changelog](CHANGELOG.md) · [Security policy](SECURITY.md)

## Try it in WordPress Playground

[Launch the demo](https://playground.wordpress.net/?blueprint-url=https%3A%2F%2Fraw.githubusercontent.com%2Fmahamoudaali%2Ftechnical-document-plugin%2Fmain%2Ftests%2Fplayground%2Fblueprint.json) with synthetic documents. Four drafts and one deliberately empty document appear in **Recent imports**. Select `d06_greek.docx` from the Media Library to try a Greek import.

The demo uses a temporary Documents post type. PDF conversion requires a Python service outside Playground.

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

1. **Import.** Open **Documents → Import document**. Drop a file to match one editable current document by exact title and language. For a changed title, choose **Upload new version** beside the original document instead. Browsing and Media Library selection are also available.
2. **Review.** Compare the draft with the original. Check tables, lists, images, footnotes and flagged content. The contents list follows saved heading blocks, using H2–H4 by default.
3. **Publish.** Select **Publish as current version**. The old page moves into version history. WordPress selects up to 55 words from that edition or uses its excerpt. No AI account, per-document fee or external summary service is required.

To add an older file, choose **Upload new version**, import it, check the lower number (for example 0.9 against 1.0), save the draft, reload the editor and select **Add to version history**. Only dotted numeric versions are compared automatically. Check the proposed document and number before publishing. If a match is missing or incorrect, discard the draft and choose the intended document explicitly.

Publishing a new revision keeps the earlier source file accessible. Confirm that both the current and previous originals are suitable for publication.

## Screenshots

Captured from the Playground demo with synthetic documents.

| Import screen | Draft preview |
| --- | --- |
| ![Import screen with file drop zone, language and document matching options](docs/images/import-screen.png) | ![Draft preview showing the publication table and version history](docs/images/draft-preview.png) |

## Release status

| Stage | Status |
| --- | --- |
| Demonstration | The Playground link above runs `main` with synthetic data. It is not a test environment for real documents. |
| Release candidate | 1.3.0-rc2 is offered for staging review. No GitHub release or tag has been published. |
| Production | Not approved. The [readiness review](docs/assurance/GOVERNMENT_READINESS_REVIEW.md#7-go--no-go-for-staging) sets conditions for staging and further conditions for production. |

## Supported environments

| Component | Requirement |
| --- | --- |
| WordPress | 6.2 or later, single site or multisite (activated per site) |
| PHP | 8.0 or later. CI checks syntax on 8.0 to 8.4. |
| PHP extensions | ZIP, DOM, XMLReader, mbstring, fileinfo; an image editor such as GD |
| PDF conversion (optional) | Python process or internal HTTP service. CI tests Python 3.12. |

Tested combinations are listed in the [compatibility matrix](docs/assurance/COMPATIBILITY_MATRIX.md). Results apply only to the builds named there.

## Developer guide

| Area | Implementation |
| --- | --- |
| Ingestion | [Job queue](technical-document-publisher/includes/Jobs.php) · [DOCX reader](technical-document-publisher/includes/Docx/) · [PDF converter](technical-document-publisher/converter/) |
| Editing | [Importer](technical-document-publisher/includes/Importer.php) · [Block compiler](technical-document-publisher/includes/BlockCompiler.php) |
| Presentation | [Document template](technical-document-publisher/templates/single-technical-document.php) · [Contents](technical-document-publisher/includes/Toc.php) |
| Publishing | [Version lifecycle](technical-document-publisher/includes/Lifecycle.php) · [Public URLs](technical-document-publisher/includes/Frontend.php) |

## Architecture

WordPress handles intake, the job queue, review, publication and page rendering. A built-in PHP reader converts DOCX files. PDF files go to a separate Python converter, so parser failures stay outside the web request. Both paths produce the same validated intermediate format, which is compiled into core Gutenberg blocks. See the [architecture](docs/engineering/ARCHITECTURE.md) and [design decisions](docs/engineering/DECISIONS.md).

## Testing

Run from the repository root with Node.js, PHP and Python. The [documentation index](docs/README.md#reproduce-the-release-checks) lists prerequisites.

```sh
node --test tests/js/import.test.cjs
python3 tests/docx/test_reader.py
python3 -m pytest -q tests/python
bash tools/build.sh
```

`test_reader.py` needs the generated fixtures. Running `tests/docx/generate_docx.py` rewrites the committed files, so restore them before committing. WordPress integration and browser suites need a disposable site and are not part of CI. The [test workflow](.github/workflows/tests.yml) shows what runs on each push.

## Security

Report vulnerabilities through a [private advisory](https://github.com/mahamoudaali/technical-document-plugin/security/advisories/new), not a public issue. The [security policy](SECURITY.md) describes scope and deployment boundaries.

## Known limitations

- PDF import needs the optional converter, which does not run in the Playground demo. Scanned documents are not read (OCR is out of scope).
- Conversion needs editorial review. Check headings, tables, lists, images and footnotes against the original.
- A draft does not make its attachment private. A direct file URL may remain reachable.
- WPML, the production government theme and screen-reader use have not been verified. See [accessibility conformance](docs/assurance/ACCESSIBILITY_CONFORMANCE.md).
- The review is internal engineering assurance, not a penetration test or independent audit.

## Documentation

| Reader | Start with |
| --- | --- |
| Platform administrator | [Installation](docs/operations/INSTALLATION.md) · [Administrator guide](docs/operations/ADMINISTRATOR_GUIDE.md) · [Upgrade and rollback](docs/operations/UPGRADE_AND_ROLLBACK.md) |
| Architect or assessor | [Architecture](docs/engineering/ARCHITECTURE.md) · [Threat model](docs/engineering/THREAT_MODEL.md) · [Deployment checklist](GOVCY-CHECKLIST.md) |
| Contributor | [Contributing](CONTRIBUTING.md) · [Repository governance](docs/engineering/REPOSITORY_GOVERNANCE.md) · [Changelog](CHANGELOG.md) |

[All documentation](docs/README.md)

## Licence and maintainer

Licensed under [GPL-2.0-or-later](LICENSE); bundled components are listed in [third-party notices](THIRD_PARTY_NOTICES.md). Maintained by Mahmoud Ali; see [authors and contributions](AUTHORS.md).
