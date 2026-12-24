# GOV.CY deployment checklist

**Decision pending · Technical Document Publisher**

Record the exact build under review. Start a fresh copy for each release candidate and retain the completed worksheet with the deployment evidence.

Use this worksheet with the WordPress platform owner, service owner and security lead. It maps published Digital Services Factory (DSF) guidance to this plugin. It does not grant permission to install software, publish code or use government branding. The DSF checklist evaluates whole services. Ask DSF which controls apply to this change and record any accepted exceptions.

| Record | Complete before release |
| --- | --- |
| Site, environment and network | |
| Service owner and platform administrator | |
| Plugin version | |
| Commit, ZIP SHA-256 and change ticket | |
| Evidence location and exceptions | |
| Approver, decision and date | |

## Decisions before installation

- [ ] **Authority and ownership.** Confirm who owns the source, who can release it publicly, whether the existing public repository is permitted and where the supported delivery copy must reside. Check contractual terms, third-party notices and rights to the documents, photographs and fonts. Keep service-specific material in the agreed location. See [development guidelines §§2–4](https://dsf.dmrid.gov.cy/2026/09/04/dsf-service-development-and-implementation-guidelines/).
- [ ] **Scope of installation.** Obtain the platform administrator’s change decision for the named site. Agree activation scope, allowed file types, PHP extensions, storage, scheduled jobs and supported WordPress, WPML and theme versions. Confirm a rollback owner. These are implementation decisions for this plugin.
- [ ] **DOCX approval.** [DSF testing guidance §3.1.3](https://dsf.dmrid.gov.cy/2025/12/08/highlights-of-the-testing-process/) describes a 5 MB limit for evidence and recommends non-editable formats. Ask whether this applies to authenticated editorial imports. The plugin defaults to 50 MB subject to hosting limits. Agree the limit and whether a Word original can be downloaded publicly. If Word originals cannot be public, withhold publication until a supported PDF-only download policy is in place.
- [ ] **Data flow.** Record who can see originals, embedded media, drafts, conversion work files, logs, backups and older versions. Agree retention, deletion and processor arrangements. Obtain the data protection officer’s applicability decision and any required DPIA approval. Document the processing boundary for the PDF converter. Do not send live documents to external models without separate authorisation.
- [ ] **Deployment model.** Confirm whether the existing CMS process or a separate DSF onboarding process applies. Agree the approved repository and hosting route. Confirm any additional onboarding requirements for separately hosted services.

## Evidence for assessment

The section numbers below follow the [DSF Final Assessment Checklist](https://dsf.dmrid.gov.cy/final-assessment-checklist/). Keep test evidence in the approved project workspace. Record a reason for each control marked inapplicable.

| Done | DSF area | Evidence to collect |
| --- | --- | --- |
| [ ] | 1–3 User needs | Demonstrate editor upload, review, correction, replacement and reader access. Include failure recovery and assisted alternatives. |
| [ ] | 4 Design | Compare real English and Greek pages at phone, tablet and desktop widths. Check breadcrumbs, title, dates, classification, grid, links, contents, tables, history and download. Confirm theme-owned metadata, navigation, footer and branding are unchanged. |
| [ ] | 5 Accessibility | Supply an accessibility report and user findings. Check keyboard-only browsing and file selection, focus order, status announcements, zoom, reflow, language, contrast, headings, table headers, link names, alternative text and accessible source downloads. Cover the accessibility statement. |
| [ ] | 6–8 Delivery | Record content, engineering, accessibility, privacy, security and operations owners. Retain issue history, review decisions and evidence of fixes. |
| [ ] | 9 Privacy and security | Record DPIA decision, required web application assessment and penetration-test reports, remediation evidence and any accepted risks. Keep detailed findings private. |
| [ ] | 10 Performance | Agree meaningful measures such as successful imports, conversion time and unresolved content differences. Avoid recording document text or filenames in analytics. |
| [ ] | 11 Technology | Provide architecture, support costs, licences, converter capacity and maintenance arrangements. Demonstrate a reproducible build and dependency scanning. |
| [ ] | 12 APIs | Inventory endpoints and permissions. Verify TLS, session expiry, server-side validation, access controls and draft isolation. Supply test results. |
| [ ] | 13 Common components | Inventory GOV.CY components and document-specific additions with screenshots. Confirm native CMS styles load on the target theme. |
| [ ] | 14 Reliability | Run staging tests on a production-like site. Demonstrate backup, restore, rollback, queue recovery, monitoring, release notes and support handover. |
| [ ] | 15 Portability | Document dependencies, configuration, private storage, deployment options and whether converter containerisation and portability requirements apply. |

## Plugin acceptance on staging

- [ ] Check the actual Documents post type, upload directory, private directory outside the web root, multisite isolation, cron and converter readiness. Run Settings → Tech Docs Health.
- [ ] Import approved representative files in both languages through drop, file picker and Media Library. Cover missing converter, duplicate, empty, unsupported and oversize inputs. Confirm failures leave no unintended drafts.
- [ ] Compare source and preview side by side. Verify every heading, paragraph, list, merged table cell, caption, image, note, link and removed element. Token coverage does not establish reading order or visual fidelity.
- [ ] Save and reopen Gutenberg without invalid blocks. Confirm changes appear in the contents and preview. Verify downloads, public metadata, classification and redaction before release.
- [ ] Verify non-editors cannot read unpublished documents or assets. Test translated versions independently. Confirm exactly one current version per family and language, working historical links and a stable family URL.
- [ ] Verify dependency checks and required reviews on the exact build. Agree an owner and deadline for each unresolved risk. Attach the deployment decision to the change record.

## Official references

[Service Standard](https://dsf.dmrid.gov.cy/service-standard/) · [Design system](https://dsf.dmrid.gov.cy/2025/04/17/design-system/) · [Testing process](https://dsf.dmrid.gov.cy/2025/05/27/testing-process-for-a-digital-service/) · [EN 301 549](https://www.gov.cy/app/uploads/sites/14/2025/08/en_301549v030201p.pdf)
