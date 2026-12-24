# Security policy

## Report an issue

[Submit a private advisory](https://github.com/mahamoudaali/technical-document-plugin/security/advisories/new) to the maintainers. Include the affected version, environment, observed behaviour, expected behaviour and impact. Replace personal information and production data with synthetic examples.

Keep sensitive details out of public issues, pull requests and workflow logs. Use the private advisory for follow-up and coordinated disclosure.

## Version scope

No release or tag has been published, so there is no stable release line. Report problems with the exact commit and any relevant converter version. Release candidates still require validation in their target environment.

## Deployment boundaries

- Store unpublished intermediate text and diagnostics outside the web root.
- A direct URL to a media attachment may remain accessible even when its parent is a draft. Verify storage policy before importing restricted content.
- Superseded documents retain downloadable originals. Include them in retention and publication reviews.
- Keep converter credentials outside the repository. Restrict access to the internal service and monitor dependency updates.

The [security workflow](.github/workflows/security.yml) checks PHP, Python dependencies, secrets and CodeQL results. Review the [control inventory and limitations](docs/engineering/SECURITY_CONTROLS.md) and [threat model](docs/engineering/THREAT_MODEL.md) when changing access, storage or conversion behaviour.
