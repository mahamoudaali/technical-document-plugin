# Release candidate 1.3.0-rc3

24 December 2026. **Not published and not approved for production.** For demonstration, user acceptance testing and technical review. No tag, GitHub release or deployment was made.

| Item | Value |
| --- | --- |
| Package | `technical-document-publisher.zip`, 2835028 bytes, built with `bash tools/build.sh` |
| SHA-256 | `e27f9465f9bc04dc0a798829efdb041b8585435a7f09308d99e7e0bec04921b3` |
| Plugin code | commit `fe6ce7e116ce42b66fff93c3cbb2d9729a35b3c3` |
| Requires | WordPress 6.2, PHP 8.0. Tested on WordPress 7.2 with PHP 8.3 |
| Software list | [sbom/](../../sbom/) (CycloneDX), [notices](../../THIRD_PARTY_NOTICES.md) |
| Changes | [CHANGELOG](../../CHANGELOG.md) |

Two builds on one machine, with different file permissions, gave the same bytes. The date and permissions inside the ZIP are fixed. Compression depends on the zlib version, so another system may give a different hash for the same files.

## Install, upgrade, go back

New site: [installation](INSTALLATION.md), then [give editors the rights](RUNBOOK.md#give-an-editor-the-rights). From 1.3.0-rc1 or rc2: back up, install the ZIP over the old version, run `wp tdpub system_health`. No table changed; the database version is 3, so imported files are secured on the first administrator, cron or WP-CLI request, and four [follow-up steps](UPGRADE_AND_ROLLBACK.md#updating-an-earlier-130-candidate) apply. Going back: install the old ZIP again; documents stay, but it cannot find files held in private storage. Details: [upgrade and rollback](UPGRADE_AND_ROLLBACK.md).

## Playground

| Site | Link |
| --- | --- |
| Empty, for your own files | [Open in Playground](https://playground.wordpress.net/#eyIkc2NoZW1hIjoiaHR0cHM6Ly9wbGF5Z3JvdW5kLndvcmRwcmVzcy5uZXQvYmx1ZXByaW50LXNjaGVtYS5qc29uIiwibWV0YSI6eyJ0aXRsZSI6IlRlY2huaWNhbCBEb2N1bWVudCBQdWJsaXNoZXI6IGVtcHR5IHNpdGUiLCJkZXNjcmlwdGlvbiI6IkNsZWFuIGludGVyYWN0aXZlIHNpdGUuIE9wZW5zIHRoZSBpbXBvcnQgc2NyZWVuLiBXb3JkIGFuZCBQREYgZmlsZXMgYXJlIGNvbnZlcnRlZCBoZXJlLCBpbiB0aGUgYnJvd3Nlcjsgbm90aGluZyBpcyBzZW50IHRvIGEgY29udmVyc2lvbiBzZXJ2aWNlLiIsImF1dGhvciI6IlRlY2huaWNhbCBEb2N1bWVudCBQdWJsaXNoZXIgY29udHJpYnV0b3JzIiwiY2F0ZWdvcmllcyI6WyJEb2N1bWVudHMiXX0sImxhbmRpbmdQYWdlIjoiL3dwLWFkbWluL2VkaXQucGhwP3Bvc3RfdHlwZT1kb2N1bWVudCZwYWdlPXRkcHViLWltcG9ydCIsInByZWZlcnJlZFZlcnNpb25zIjp7InBocCI6IjguMyIsIndwIjoibGF0ZXN0In0sImZlYXR1cmVzIjp7Im5ldHdvcmtpbmciOmZhbHNlfSwibG9naW4iOnRydWUsInN0ZXBzIjpbeyJzdGVwIjoid3JpdGVGaWxlIiwicGF0aCI6Ii93b3JkcHJlc3Mvd3AtY29udGVudC9tdS1wbHVnaW5zL3RkcC10ZXN0LWNwdC5waHAiLCJkYXRhIjoiPD9waHBcbi8qKiBURVNUIEZJWFRVUkUgT05MWTogc3RhbmQtaW4gZm9yIHRoZSBwcm9kdWN0aW9uIFwiRG9jdW1lbnRzXCIgQ1BUIChyZWFsIHNsdWcvbWV0YSB1bmtub3duKS4gTm90IHNoaXBwZWQuICovXG5hZGRfYWN0aW9uKCAnaW5pdCcsIGZ1bmN0aW9uICgpIHtcblx0cmVnaXN0ZXJfcG9zdF90eXBlKCAnZG9jdW1lbnQnLCBhcnJheShcblx0XHQnbGFiZWwnID0+ICdEb2N1bWVudHMnLCAnbGFiZWxzJyA9PiBhcnJheSggJ25hbWUnID0+ICdEb2N1bWVudHMnLCAnc2luZ3VsYXJfbmFtZScgPT4gJ0RvY3VtZW50JyApLCAncHVibGljJyA9PiB0cnVlLCAnaGFzX2FyY2hpdmUnID0+IHRydWUsXG5cdFx0J3Nob3dfaW5fcmVzdCcgPT4gdHJ1ZSwgJ3N1cHBvcnRzJyA9PiBhcnJheSggJ3RpdGxlJywgJ2VkaXRvcicsICdleGNlcnB0JywgJ3JldmlzaW9ucycsICdjdXN0b20tZmllbGRzJywgJ3RodW1ibmFpbCcgKSxcblx0XHQncmV3cml0ZScgPT4gYXJyYXkoICdzbHVnJyA9PiAnZG9jdW1lbnRzJyApLCAndGF4b25vbWllcycgPT4gYXJyYXkoICdkb2N1bWVudF9jYXRlZ29yeScsICdkb2N1bWVudF9jbGFzc2lmaWNhdGlvbicgKSxcblx0KSApO1xuXHRyZWdpc3Rlcl90YXhvbm9teSggJ2RvY3VtZW50X2NhdGVnb3J5JywgJ2RvY3VtZW50JywgYXJyYXkoICdsYWJlbCcgPT4gJ0RvY3VtZW50IGNhdGVnb3J5JywgJ3B1YmxpYycgPT4gdHJ1ZSwgJ2hpZXJhcmNoaWNhbCcgPT4gdHJ1ZSwgJ3Nob3dfaW5fcmVzdCcgPT4gdHJ1ZSApICk7XG5cdHJlZ2lzdGVyX3RheG9ub215KCAnZG9jdW1lbnRfY2xhc3NpZmljYXRpb24nLCAnZG9jdW1lbnQnLCBhcnJheSggJ2xhYmVsJyA9PiAnQ2xhc3NpZmljYXRpb24nLCAncHVibGljJyA9PiB0cnVlLCAnaGllcmFyY2hpY2FsJyA9PiB0cnVlLCAnc2hvd19pbl9yZXN0JyA9PiB0cnVlICkgKTtcbn0gKTtcbiJ9LHsic3RlcCI6Imluc3RhbGxQbHVnaW4iLCJwbHVnaW5EYXRhIjp7InJlc291cmNlIjoiZ2l0OmRpcmVjdG9yeSIsInVybCI6Imh0dHBzOi8vZ2l0aHViLmNvbS9tYWhhbW91ZGFhbGkvdGVjaG5pY2FsLWRvY3VtZW50LXBsdWdpbiIsInJlZiI6ImZlNmNlN2UxMTZjZTQyYjY2ZmZmOTNjM2NiYjJkOTcyOWEzNWIzYzMiLCJyZWZUeXBlIjoiY29tbWl0IiwicGF0aCI6InRlY2huaWNhbC1kb2N1bWVudC1wdWJsaXNoZXIifSwib3B0aW9ucyI6eyJhY3RpdmF0ZSI6dHJ1ZX19XX0=) |
| Populated, with version history | [Open in Playground](https://playground.wordpress.net/#eyIkc2NoZW1hIjoiaHR0cHM6Ly9wbGF5Z3JvdW5kLndvcmRwcmVzcy5uZXQvYmx1ZXByaW50LXNjaGVtYS5qc29uIiwibWV0YSI6eyJ0aXRsZSI6IlRlY2huaWNhbCBEb2N1bWVudCBQdWJsaXNoZXI6IHBvcHVsYXRlZCBkZW1vbnN0cmF0aW9uIiwiZGVzY3JpcHRpb24iOiJTaXggaW52ZW50ZWQgZG9jdW1lbnRzLCBlYWNoIHdpdGggYSBjdXJyZW50IGFuZCBhbiBlYXJsaWVyIGVkaXRpb24sIGNvbnRlbnRzLCB2ZXJzaW9uIGhpc3RvcnkgYW5kIG9yaWdpbmFsIGZpbGVzLiIsImF1dGhvciI6IlRlY2huaWNhbCBEb2N1bWVudCBQdWJsaXNoZXIgY29udHJpYnV0b3JzIiwiY2F0ZWdvcmllcyI6WyJEb2N1bWVudHMiXX0sImxhbmRpbmdQYWdlIjoiLyIsInByZWZlcnJlZFZlcnNpb25zIjp7InBocCI6IjguMyIsIndwIjoibGF0ZXN0In0sImZlYXR1cmVzIjp7Im5ldHdvcmtpbmciOmZhbHNlfSwibG9naW4iOnRydWUsInN0ZXBzIjpbeyJzdGVwIjoid3JpdGVGaWxlIiwicGF0aCI6Ii93b3JkcHJlc3Mvd3AtY29udGVudC9tdS1wbHVnaW5zL3RkcC10ZXN0LWNwdC5waHAiLCJkYXRhIjoiPD9waHBcbi8qKiBURVNUIEZJWFRVUkUgT05MWTogc3RhbmQtaW4gZm9yIHRoZSBwcm9kdWN0aW9uIFwiRG9jdW1lbnRzXCIgQ1BUIChyZWFsIHNsdWcvbWV0YSB1bmtub3duKS4gTm90IHNoaXBwZWQuICovXG5hZGRfYWN0aW9uKCAnaW5pdCcsIGZ1bmN0aW9uICgpIHtcblx0cmVnaXN0ZXJfcG9zdF90eXBlKCAnZG9jdW1lbnQnLCBhcnJheShcblx0XHQnbGFiZWwnID0+ICdEb2N1bWVudHMnLCAnbGFiZWxzJyA9PiBhcnJheSggJ25hbWUnID0+ICdEb2N1bWVudHMnLCAnc2luZ3VsYXJfbmFtZScgPT4gJ0RvY3VtZW50JyApLCAncHVibGljJyA9PiB0cnVlLCAnaGFzX2FyY2hpdmUnID0+IHRydWUsXG5cdFx0J3Nob3dfaW5fcmVzdCcgPT4gdHJ1ZSwgJ3N1cHBvcnRzJyA9PiBhcnJheSggJ3RpdGxlJywgJ2VkaXRvcicsICdleGNlcnB0JywgJ3JldmlzaW9ucycsICdjdXN0b20tZmllbGRzJywgJ3RodW1ibmFpbCcgKSxcblx0XHQncmV3cml0ZScgPT4gYXJyYXkoICdzbHVnJyA9PiAnZG9jdW1lbnRzJyApLCAndGF4b25vbWllcycgPT4gYXJyYXkoICdkb2N1bWVudF9jYXRlZ29yeScsICdkb2N1bWVudF9jbGFzc2lmaWNhdGlvbicgKSxcblx0KSApO1xuXHRyZWdpc3Rlcl90YXhvbm9teSggJ2RvY3VtZW50X2NhdGVnb3J5JywgJ2RvY3VtZW50JywgYXJyYXkoICdsYWJlbCcgPT4gJ0RvY3VtZW50IGNhdGVnb3J5JywgJ3B1YmxpYycgPT4gdHJ1ZSwgJ2hpZXJhcmNoaWNhbCcgPT4gdHJ1ZSwgJ3Nob3dfaW5fcmVzdCcgPT4gdHJ1ZSApICk7XG5cdHJlZ2lzdGVyX3RheG9ub215KCAnZG9jdW1lbnRfY2xhc3NpZmljYXRpb24nLCAnZG9jdW1lbnQnLCBhcnJheSggJ2xhYmVsJyA9PiAnQ2xhc3NpZmljYXRpb24nLCAncHVibGljJyA9PiB0cnVlLCAnaGllcmFyY2hpY2FsJyA9PiB0cnVlLCAnc2hvd19pbl9yZXN0JyA9PiB0cnVlICkgKTtcbn0gKTtcbiJ9LHsic3RlcCI6Imluc3RhbGxQbHVnaW4iLCJwbHVnaW5EYXRhIjp7InJlc291cmNlIjoiZ2l0OmRpcmVjdG9yeSIsInVybCI6Imh0dHBzOi8vZ2l0aHViLmNvbS9tYWhhbW91ZGFhbGkvdGVjaG5pY2FsLWRvY3VtZW50LXBsdWdpbiIsInJlZiI6ImZlNmNlN2UxMTZjZTQyYjY2ZmZmOTNjM2NiYjJkOTcyOWEzNWIzYzMiLCJyZWZUeXBlIjoiY29tbWl0IiwicGF0aCI6InRlY2huaWNhbC1kb2N1bWVudC1wdWJsaXNoZXIifSwib3B0aW9ucyI6eyJhY3RpdmF0ZSI6dHJ1ZX19LHsic3RlcCI6IndyaXRlRmlsZXMiLCJ3cml0ZVRvUGF0aCI6Ii90bXAvdGRwLWRlbW8iLCJmaWxlc1RyZWUiOnsicmVzb3VyY2UiOiJnaXQ6ZGlyZWN0b3J5IiwidXJsIjoiaHR0cHM6Ly9naXRodWIuY29tL21haGFtb3VkYWFsaS90ZWNobmljYWwtZG9jdW1lbnQtcGx1Z2luIiwicmVmIjoiZmU2Y2U3ZTExNmNlNDJiNjZmZmY5M2MzY2JiMmQ5NzI5YTM1YjNjMyIsInJlZlR5cGUiOiJjb21taXQiLCJwYXRoIjoiZGVtbyJ9fSx7InN0ZXAiOiJydW5QSFAiLCJjb2RlIjoiPD9waHBcbnJlcXVpcmUgJy93b3JkcHJlc3Mvd3AtbG9hZC5waHAnO1xud3Bfc2V0X2N1cnJlbnRfdXNlciggMSApO1xucmVxdWlyZSAnL3RtcC90ZHAtZGVtby9wb3B1bGF0ZS5waHAnO1xuIn1dfQ==) |

Loading takes 10 to 30 seconds. Closing the tab deletes everything. The links and the committed blueprints install the commit named above. Change it at each release.

## Final test run on this code

| Check | Result | Status |
| --- | --- | --- |
| WordPress suites `run`, `run_rc2`, `run_docx`, `run_browser`, `security`, `run_remediation` (MariaDB, fresh site each) | 84, 85, 63, 88, 45 and 53 pass, 0 fail | PASS |
| Word reader; browser converter; Python converter; import screen | 115, 20, 36 (1 skipped, 2 deselected) and 5 pass, 0 fail | PASS |
| End-to-end with invented files, Chromium | 79 of 79 | PASS |
| Twelve originals through import, editor, publication and download, Chromium 159 | 63 of 63 on the earlier build; the originals were not available for a rerun | NOT RERUN |
| Refusals, cancel, retry, lost connection, Chromium | Included in the 79 | PASS |
| Headings and text on the twelve originals | Precision, recall and levels 1.00; words 99.19 % or more, on the earlier build. Reading code did not change | NOT RERUN |
| Headings on new **Word** files, last independent round | Precision 1.00, recall 0.80, levels 0.74 | FAIL |
| Headings on new **PDF** files, last independent round | Precision 0.09, recall 0.17, levels 0.64. **Release-blocking for automatic contents lists** ([details](../assurance/PDF_HEADINGS_LIMITATION.md)) | FAIL |
| Firefox | Not rerun locally; CI on the pushed commit is required | NOT RERUN |
| Safari on macOS | 63 of 63 on the earlier build; CI on the pushed commit is required | NOT RERUN |
| Safari with the file dialog, by a person | | NOT TESTED |
| Older browser suites, Chromium: responsive and accessibility, public pages, admin accessibility, admin journey | 167, 32, 16 and 16 pass, 0 fail | PASS |
| PHP security rules, PHP 8.0 compatibility, ESLint, npm audit | No findings | PASS |
| Upgrade from the earlier rc3 build with 12 published and 1 waiting file | Published originals unchanged, waiting file moved to private storage | PASS |
| Multisite, failure-injection and RC1 upgrade scripts | Not run here | NOT RERUN |
| The two Playground links above | Cannot be checked until the commit is on GitHub | NOT TESTED |
| pip-audit | Pillow 13.0.0, CVE-2026-137940 | FAIL |

The browser tests put the file into the form by program. Nobody has clicked through the file dialog of each browser by hand.

## Important: PDF and Word files

- **Use the Word file if you have it**, with heading styles. It is the preferred source for automated publishing.
- **PDF: an editor must check every heading.** Many can be wrong or missing. The plugin refuses to publish or schedule a PDF import until an editor ticks "I compared all headings and their levels with the original and corrected them." The name and time are recorded.
- The confirmation belongs to the text that was checked. A later change to the title or text cancels it; reload the page, check and tick again. PDF drafts from earlier builds need it again. A published page restored without changes does not.
- Limits of the control: it records a statement, it does not measure the headings. Code that writes to the database directly is not stopped.

## Changes since the first rc3 build

- The publish right applies to scheduling and to every other route.
- The heading confirmation is tied to the confirmed text and checked on every route.
- Uploaded originals are in private storage until publication. Private storage is now needed in backups.
- Playground links and blueprints install a fixed commit.
- Tests: `tests/wp/run_remediation.php`, also in CI. Older suites now confirm PDF headings before publishing and expect private originals.

## Known issues and risks

Order: most important first. Owner is a role; the organisation names the person.

| ID | Issue | Severity | Impact | Action | Owner | Done when |
| --- | --- | --- | --- | --- | --- | --- |
| R-1 | **PDF: headings of new files are mostly wrong or missing.** Release-blocking for automatic contents lists | Critical for that function | Wrong contents list, poor navigation with a screen reader | **Controlled in this release:** publication is refused until an editor confirms the headings. Automatic recognition is a [future enhancement](../engineering/FUTURE_ENHANCEMENTS.md) | Product owner | [Closing conditions](../assurance/PDF_HEADINGS_LIMITATION.md#when-the-blocker-can-be-closed) are met |
| R-1b | Word: about one heading in five is missed in new files, and levels can be wrong | High | Incomplete contents list | Editors check headings (guide, section 7). Authors use heading styles | Content owner | Editors process ten real documents and accept the effort |
| R-2 | Closed: imports now belong to their owner (PR 13) | – | – | None | Plugin maintainer | Done: 45 of 45 security checks pass on the merged code |
| R-3 | Not tested on the real theme, hosting and WPML | High | Layout, rights or storage may differ | [Staging plan](STAGING_DEPLOYMENT.md) | Infrastructure, web team | All staging tests have evidence |
| R-4 | No accessibility test by people | High | The legal duty covers more than automated checks find | [Manual tests](../assurance/MANUAL_ACCESSIBILITY_TESTS.md) with NVDA, VoiceOver and keyboard | Accessibility lead | Report with no serious finding |
| R-5 | Pictures from a draft can be opened by anyone who has the exact address. Uploaded originals of drafts are private | Low to medium | A picture from an unpublished document could leak | Do not import restricted documents; if needed, protect the uploads folder in the web server | Infrastructure | Decision recorded |
| R-6 | Pillow 13.0.0 has a published vulnerability | Medium | Only the optional Python engine contains it; the affected function is not called | Update `constraints-*.txt` when 13.1.0 is on PyPI. The check stays red until then | Plugin maintainer | pip-audit passes |
| R-7 | Safari was tested only by program, with invented files | Low | The file dialog or a real document may behave differently | A person imports a file on a Mac | Test lead | Import, review and publication work by hand |
| R-8 | Original PDF files are offered as they are | Medium | They may not be accessible | The page is the accessible version; say so in the accessibility statement | Site owner | Statement published |
| R-9 | Old originals stay public | Medium | Personal data or withdrawn text may stay online | Retention rule; check before the import | Data protection officer | Rule approved |
| R-10 | The work and its tests were made with an AI assistant | Medium | Shared blind spots | [Independent review](../REVIEWER_GUIDE.md) | Enterprise architecture | Review report closed |
| R-11 | A maintainer is not named | Medium | PDF.js and WordPress updates are missed | Name a person and a deputy | Solution owner | Names in the runbook |
| R-12 | Greek guides not read by an editor | Low | Unclear wording | Reading during the acceptance test | Content owner | Comments closed |

## Open pull requests

[PR 13](https://github.com/mahamoudaali/technical-document-plugin/pull/13) was merged into `main` on 24 December 2026, and `main` was merged into this branch. Both had the same repair for restoring a withdrawn version, so one copy was kept. For the comment in the publication table the solution of PR 13 was kept.

1. **[PR 17](https://github.com/mahamoudaali/technical-document-plugin/pull/17)** (this release): open, waits for an independent review. Do not merge before that.
2. **[PR 16](https://github.com/mahamoudaali/technical-document-plugin/pull/16)** (documentation): after PR 17. Correct the sentence that says PDF needs a Python service.
3. **[PR 14](https://github.com/mahamoudaali/technical-document-plugin/pull/14)**: do not merge as it is. Its readiness check is replaced by the engine status here. Take over the matching of translations and the preview button in a new small change.
4. **[PR 15](https://github.com/mahamoudaali/technical-document-plugin/pull/15)** (approval before publication): last. It changes who may publish, contradicts a tested withdrawal rule and has an open CodeQL finding. It needs a decision by the business owner and its own staging test.
5. **PR 5 to 10** (automatic version updates): not part of this release. Update each branch after PR 17 and merge only with green checks. Five concern the optional Python converter, one a test tool.
