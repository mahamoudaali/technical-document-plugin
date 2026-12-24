# Executive assessment

Technical Document Publisher 1.3.0-rc3, 24 December 2026.

**The plugin is ready to be demonstrated and to start user acceptance testing. It is not ready for production.** It turns Word and PDF files into WordPress pages, keeps the text and the original, and manages editions safely.

**One function is blocked: an automatic contents list from PDF files.** In the last independent test the tool found 17 % of the headings in new PDF files, and only 9 % of the lines it marked were headings. **Decision for this release:** the plugin refuses to publish a PDF import until an editor has confirmed its headings, and Word files with heading styles are preferred. Better PDF recognition is a [future enhancement](engineering/FUTURE_ENHANCEMENTS.md). Causes, options and effort: [PDF headings](assurance/PDF_HEADINGS_LIMITATION.md).

## Readiness by file type

| Function | Word | PDF |
| --- | --- | --- |
| Text, pictures, original file, versions | PASS | PASS |
| Automatic contents list | PARTIAL: 80 % of headings found, no false ones, 74 % of levels right | **FAIL, release-blocking** |
| Contents list after an editor's check | PASS | PASS, with more work |
| Acceptance testing | Ready | Ready for text import with manual headings |
| Production | After the conditions below | Blocked for automatic contents lists |

## Readiness by area

| Area | Status | Reason |
| --- | --- | --- |
| Functions | PARTIAL | All twelve supplied documents and nineteen unseen ones were imported and published with identical originals. Headings miss the target of 95 % for both file types, and by far for PDF (table above) |
| Engineering quality | PASS | 365 automated checks in WordPress and 176 outside it pass, and the browser tests pass, the package can be rebuilt byte for byte, design and decisions are written down. No independent review yet |
| Security | PARTIAL | No open finding in the plugin's own code. Imports now belong to their owner (PR 13 is merged). One point is open: an optional Python part has a known vulnerability without a released fix |
| Accessibility | PARTIAL | No automated finding against WCAG 2.2 AA on public pages. No test by people. No conformance is claimed |
| Demonstration | PASS | Two public links, tested today from fresh browsers, a ten-minute script and an offline copy |
| User acceptance testing | PARTIAL | Plan, guides and test data exist. Testers, a staging site and dates are missing |
| Handover to editors | PARTIAL | Illustrated guides in English and Greek are complete. No editor has tried them |
| Production | NOT TESTED | Real theme, hosting, WPML, load and backup were not available |

## What must happen before production

1. Have an independent person review PR 17 before it is merged.
2. Run the staging plan on the real theme and hosting.
3. Test with a screen reader and keyboard, by people.
4. Let editors process ten real documents and accept the effort for correcting headings.
5. Have another developer review the code. This work and its tests were made with an AI assistant, and that is not independent assurance.
6. Name the owner, the maintainer and the data protection contact.

Details, impact, action, owner role and acceptance criteria for each open issue: [release notes, known issues and risks](operations/RELEASE_1.3.0-rc3.md#known-issues-and-risks).

## Decisions needed from management

| Decision | Recommendation |
| --- | --- |
| Start acceptance testing now? | Yes, with real editors and public documents only |
| Accept manual checking of headings in Word files? | Yes. Few corrections are expected when heading styles are used |
| Contents lists from PDF files? | **Decided:** mandatory check by an editor. Fund the [future enhancement](engineering/FUTURE_ENHANCEMENTS.md) (about 15 to 22 developer days) only if automatic lists from PDF are required |
| Require heading styles in new Word documents? | Yes. It improves the result more than further development |
| Add an approval step before publication (PR 15)? | Decide after the acceptance test. It changes who may publish |
