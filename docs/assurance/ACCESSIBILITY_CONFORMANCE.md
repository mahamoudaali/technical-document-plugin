# Accessibility conformance (WCAG 2.2 AA / EN 301 549 clause 9 and 11)

**Concept.** Automated tools (axe) find roughly a third of accessibility problems; the rest needs human testing. This document separates what was measured from what was not. **It is not an accessibility statement under Directive (EU) 2016/2102** — that must be published by the public body for its own site and depends on its theme and content.

## Measured (executed)
* Public document pages built from Word and PDF sources: axe-core with WCAG 2.0/2.1/2.2 A and AA tags, **0 violations** in the document content on 5 pages (theme navigation excluded: the WordPress block-theme navigation emits a `list` violation of its own).
* Earlier matrix (RC2): 311 browser checks × 6 theme/WordPress combinations, including 320 px reflow, 200 % zoom text, keyboard order, contrast, one `h1`, landmarks, language attribute.
* Admin screens (Import, Settings, System Health): axe 0 violations, every status carries text (not colour alone), visible focus (16/16).
* Imported drafts open in the block editor with 0 invalid blocks.

## By design
Headings come from Word heading styles, tables carry header cells (`th`) and captions, images keep Word alt text and **missing alt text is flagged for the editor before publishing**, document language is set from the content (el/en) so screen readers pronounce correctly.

## Not verified
Real screen-reader testing (NVDA/JAWS/VoiceOver), high-contrast modes, voice control, the real production theme, PDF/UA-tagging of the *original* downloads (the original file is served as uploaded), accessibility of the author's Word content (alt text and heading discipline are the author's job). The manual checklist is `MANUAL_ACCESSIBILITY_TESTS.md`.
