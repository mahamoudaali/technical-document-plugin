# Documentation

Start with the [installation guide](operations/INSTALLATION.md), [administrator guide](operations/ADMINISTRATOR_GUIDE.md) and [GOV.CY release checklist](../GOVCY-CHECKLIST.md).

- [Operations](operations/) covers hosting, preflight, deployment and rollback.

## Index

Assurance reports and documents marked RC1 or RC2 record earlier builds. They are evidence, not current instructions. Some cite `evidence/` and `release/` artefacts that are not stored in this repository.

| Operations | Purpose |
| --- | --- |
| [Installation](operations/INSTALLATION.md) | Install and configure |
| [Administrator guide](operations/ADMINISTRATOR_GUIDE.md) | Import, review, publish, troubleshoot |
| [Preflight](operations/PREFLIGHT_GUIDE.md) | System health checks |
| [Upgrade and rollback](operations/UPGRADE_AND_ROLLBACK.md) | Change plugin versions |
| [Rollback](operations/ROLLBACK.md) | Recover from a bad import or publication |
| [Infrastructure requirements](operations/INFRASTRUCTURE_REQUIREMENTS.md) | Sizing and hosting (RC1) |
| [Staging deployment](operations/STAGING_DEPLOYMENT.md) | Staging procedure (RC1) |
| [EU Member State deployment](operations/EU_MEMBER_STATE_DEPLOYMENT.md) | Public-sector compliance guidance |

| Engineering | Purpose |
| --- | --- |
| [Architecture](engineering/ARCHITECTURE.md) | Components and data model |
| [Decisions](engineering/DECISIONS.md) | Design decisions |
| [DOCX-first import](engineering/DOCX_FIRST.md) | Word reader design (1.2.0) |
| [Threat model](engineering/THREAT_MODEL.md) | Trust boundaries |
| [Security controls](engineering/SECURITY_CONTROLS.md) | Controls, evidence and limitations |
| [Privacy and data protection](engineering/PRIVACY_AND_DATA_PROTECTION.md) | Data handling |
| [Repository governance](engineering/REPOSITORY_GOVERNANCE.md) | Branch protection, releases, dependencies |
| [Release history](engineering/RELEASE_HISTORY.md) | Engineering notes by version |

| Assurance | Purpose |
| --- | --- |
| [Acceptance criteria](assurance/ACCEPTANCE_CRITERIA.md) · [Traceability](assurance/TRACEABILITY_MATRIX.md) · [UAT plan](assurance/UAT_PLAN.md) | What is accepted and how |
| [Government readiness review](assurance/GOVERNMENT_READINESS_REVIEW.md) · [GOV.CY staging run](assurance/GOVCY-CHECKLIST-STAGING-RUN.md) | Readiness assessments |
| [Security](assurance/SECURITY_TEST_REPORT.md) · [Test](assurance/TEST_REPORT.md) · [Failure injection](assurance/FAILURE_INJECTION_REPORT.md) · [PDF fidelity](assurance/PDF_FIDELITY_REPORT.md) | Test evidence |
| [Accessibility conformance](assurance/ACCESSIBILITY_CONFORMANCE.md) · [Manual accessibility tests](assurance/MANUAL_ACCESSIBILITY_TESTS.md) | Accessibility |
| [Compatibility matrix](assurance/COMPATIBILITY_MATRIX.md) | Builds tested |

## Reproduce the release checks

The commands are in [local checks](../CONTRIBUTING.md#local-checks). Run them from the repository root with Node.js 20+, PHP and Python installed. For PDF tests install the native converter requirements, pytest and ReportLab. The synthetic PDF generator expects Liberation Sans. Greek regression tests use DejaVu Sans.

The [Playground blueprint](../tests/playground/blueprint.json) pins a reviewed source revision. Update its Git reference and all raw fixture URLs together for future release tests. Never use real source documents in public fixtures.
