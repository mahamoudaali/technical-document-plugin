# Technical Document Publisher

[![Tests](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/tests.yml)
[![Security checks](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/security.yml/badge.svg?branch=main)](https://github.com/mahamoudaali/technical-document-plugin/actions/workflows/security.yml)

Turn a DOCX or text-based PDF into an editable WordPress draft. Editors review the conversion in Gutenberg and publish each language at a stable URL. Readers can navigate sections and download earlier versions.

**1.4.0-rc1** is a staging candidate. [Deployment checklist](GOVCY-CHECKLIST.md) · [Changelog](CHANGELOG.md) · [Security policy](SECURITY.md)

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
3. **Complete details.** Confirm the title, category, version, date, language and description. Choose a document type, enter the content owner and keywords, then select **Save and check details** or save the draft and reload. Revisions inherit the previous edition's classifications and ownership. Confirm these are still accurate.
4. **Approve.** Select **Submit for review** to hand off a saved draft. An authorised approver can also review it directly and choose **Approve for external publication**. Check the original file, links, version and language first. The approval records the WordPress user, time in UTC, decision and a fingerprint of the edition. A changed edition needs fresh approval.
5. **Publish.** Use **Publish as current version** in Document details. For an older numbered edition, confirm **Add to version history**. Only dotted numeric versions are compared automatically. The normal WordPress Publish button cannot release a managed draft.

Use **Upload translation** in the Documents list for the opposite language. Both editions share a document family and have separate approvals and version histories. Readers see the available current translation or a localised message. The standalone document template omits theme headers and footers. The right column contains version history only.

## One-time site setup

- Assign `tdpub_import` and upload/edit permissions to editors, `tdpub_approve` and edit access to approvers, and `tdpub_publish` and edit access to publishers. Administrators receive all three. Follow the site's delegation policy when combining roles.
- Open the admin area as an administrator to initialise the 15 document types. Confirm the category and classification mappings under Settings. Create approved categories, domains and standards families before rollout. The `tdpub_requires_element` filter receives a boolean and document ID for site-specific rules.
- Add a Shortcode block containing `[tdpub_repository]` to the repository page. The language follows WPML or the site locale. Use `[tdpub_repository lang="el"]` or `[tdpub_repository lang="en"]` to choose explicitly. Translate site-specific taxonomy terms in the CMS.
- Test on the target theme with real WPML mappings, approved translation labels and any external search provider. The repository uses WordPress queries. Earlier editions are accessible through history until withdrawn.
- Page approval does not protect original media URLs. Use only material cleared for public storage until the host enforces private downloads. Existing live records are not automatically withdrawn or re-approved on upgrade.

## Developer guide

| Area | Implementation |
| --- | --- |
| Ingestion | [Job queue](technical-document-publisher/includes/Jobs.php) · [DOCX reader](technical-document-publisher/includes/Docx/) · [PDF converter](technical-document-publisher/converter/) |
| Editing | [Importer](technical-document-publisher/includes/Importer.php) · [Block compiler](technical-document-publisher/includes/BlockCompiler.php) |
| Presentation | [Document template](technical-document-publisher/templates/single-technical-document.php) · [Contents](technical-document-publisher/includes/Toc.php) |
| Publishing | [Version lifecycle](technical-document-publisher/includes/Lifecycle.php) · [Public URLs](technical-document-publisher/includes/Frontend.php) |

[Documentation](docs/README.md) · [Contributing](CONTRIBUTING.md) · [Tests](tests/) · [Third-party notices](THIRD_PARTY_NOTICES.md) · [Licence](LICENSE)
