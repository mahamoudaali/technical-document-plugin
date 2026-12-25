# Security policy

## Report an issue

[Submit a private advisory](https://github.com/mahamoudaali/technical-document-plugin/security/advisories/new) to the maintainers. Include the affected version, environment, observed behaviour, expected behaviour and impact. Replace personal information and production data with synthetic examples.

Keep sensitive details out of public issues, pull requests and workflow logs. Use the private advisory for follow-up and coordinated disclosure.

## Version scope

The stable release line is 1.2.x. Report regressions against 1.3.0-rc4 with the exact commit and any relevant converter version. The candidate still requires validation in its target environment.

## Deployment boundaries

- Store unpublished intermediate text and diagnostics outside the web root.
- Uploaded Word and PDF files stay in private storage until a document that uses them is published, and return there when it is withdrawn, trashed or deleted. Their media records are private in the meantime.
- Pictures taken from a document are kept in private storage and delivered after an access check, so only published documents show them to anonymous visitors. Deactivating the plugin puts pictures of published documents back into uploads. Files chosen from the Media Library are left where they were.
- Publishing and scheduling need the plugin's publish right. A scheduled publication goes ahead only if the text is unchanged since an authorised person scheduled it.
- Include private storage in backups. Set `TDPUB_PRIVATE_DIR` so that the path does not change when the site address does.
- Superseded documents retain downloadable originals. Include them in retention and publication reviews.
- Keep converter credentials outside the repository. Restrict access to the internal service and monitor dependency updates.

The [security workflow](.github/workflows/security.yml) checks PHP, Python dependencies, secrets and CodeQL results. Review the [control inventory and limitations](docs/engineering/SECURITY_CONTROLS.md) and [threat model](docs/engineering/THREAT_MODEL.md) when changing access, storage or conversion behaviour.
