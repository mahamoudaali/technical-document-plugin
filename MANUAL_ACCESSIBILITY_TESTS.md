# Manual accessibility test procedure (WCAG 2.2 AA)

**Status: written, NOT executed.** No assistive technology (screen reader, switch device, magnifier) was available in the build environment, and nobody has yet run this procedure on a real client page. Until a person signs the record at the end, the project claim is: *automated and scripted checks pass; manual conformance is unverified*. **Do not state that the output is "WCAG 2.2 AA conformant".**

## Concept: why automation is not enough

Automated engines such as axe-core evaluate what can be decided from the DOM and computed styles: missing `alt`, contrast ratios, invalid ARIA, duplicate ids, missing labels. Independent studies put this at roughly a third to a half of all WCAG failures. It **cannot** judge whether alt text is *meaningful*, whether the reading order *makes sense*, whether a focus indicator is *noticeable*, whether instructions rely on sensory cues, or whether a screen-reader user can actually *complete a task*. Those need a human.

## What is already checked by script (so you can skip re-testing it by hand)

`tests/e2e/rc2.js` and `tests/e2e/admin_a11y.js`, on 6 real installs, at 1280 / 768 / 375 / 320 px, English and Greek:

* axe-core with tags `wcag2a, wcag2aa, wcag21a, wcag21aa, wcag22aa`: 0 violations in the plugin region and on the three admin pages;
* reflow at 320 px (1.4.10) and 200 % zoom equivalent (1.4.4): no horizontal page scroll; text-spacing override (1.4.12) does not overflow; forced-colors mode keeps link underlines;
* every `<img>` has an `alt` attribute; page and content language declared (3.1.1/3.1.2) for the Greek and English pages;
* every link inside the template is reachable by `Tab` and has a visible focus indicator (2.1.1, 2.4.7); admin controls too;
* status in System Health is conveyed as text, not colour alone (1.4.1).

## Setup

* A staging site with the real theme and these documents: an English one with at least one table, one image and a version history; a Greek one; a long one with deep headings.
* Browsers: Firefox + NVDA (Windows); Chrome + JAWS or NVDA; Safari + VoiceOver (macOS and iOS); Chrome + TalkBack (Android). Test at least **NVDA + Firefox** and **VoiceOver + Safari**.
* Turn off the mouse for the keyboard tests.

## Procedure

### A. Keyboard only (2.1.1, 2.1.2, 2.4.3, 2.4.7, 2.4.11)
| # | Step | Expected | Pass? |
|---|---|---|---|
| A1 | From the top of a document page press `Tab` repeatedly | Focus visits skip link (if the theme has one), navigation, breadcrumb links, TOC links, body links, "Download PDF", version-history links — in visual order | |
| A2 | Activate a TOC link with `Enter` | Page scrolls to the heading **and** the next `Tab` continues from there (focus is not left behind) | |
| A3 | At every stop, look at the focus indicator | Always visible, not hidden under a sticky header, ≥ 2 px or equivalent contrast 3:1 | |
| A4 | Reach the large table | Table can be scrolled with the keyboard (focusable scroll region) or fits without scrolling | |
| A5 | `Shift+Tab` back to the top | No keyboard trap anywhere | |
| A6 | Admin: import page, upload, review panel, publish | Every control reachable and operable; the status messages are announced (A7) | |

### B. Screen reader (1.3.1, 1.3.2, 2.4.6, 3.1.2, 4.1.2, 4.1.3)
| # | Step | Expected | Pass? |
|---|---|---|---|
| B1 | Open the headings list (NVDA `Insert+F7`, VO rotor) | One `h1` (the title); `h2`–`h4` mirror the document structure; no skipped nonsense levels beyond what the source PDF itself has | |
| B2 | Open the landmarks list | `main`, navigation, the version-history region is named | |
| B3 | Move to the publication table | Read as a table with header cells; row/column headers announced | |
| B4 | Tables: navigate cell by cell (`Ctrl+Alt+Arrows`) | Header associations correct; merged cells (if any) make sense | |
| B5 | Images | Meaningful alt text or empty alt for decoration; the importer **flags missing alt text** — confirm editors fixed it | |
| B6 | Greek page | Screen reader switches to a Greek voice for Greek text (`lang="el"`); mixed-language passages are announced in the right voice | |
| B7 | Links | Link text is understandable out of context ("Version 2.0, current" not "click here"); the PDF link announces the file type and size | |
| B8 | Footnote reference → note → "Back to text" | The round trip works and is announced | |
| B9 | Admin import: start a conversion | Progress/result messages are announced without moving focus (`role=status`) | |

### C. Visual and cognitive (1.4.x, 3.x)
| # | Step | Expected | Pass? |
|---|---|---|---|
| C1 | Zoom the browser to 200 % and 400 % | No loss of content or function; no two-direction scrolling for text | |
| C2 | Windows High Contrast / forced colours | Content still readable; links still distinguishable | |
| C3 | OS "reduce motion" | No animation is required | |
| C4 | Text-only zoom, 150 % line height, 0.12 em letter spacing | No clipped or overlapping text | |
| C5 | Review the wording of error messages | Say what is wrong and what to do | |

### D. Mobile (1.3.4, 2.5.x)
| # | Step | Expected | Pass? |
|---|---|---|---|
| D1 | Phone, both orientations | Layout adapts; nothing locked to one orientation | |
| D2 | Touch targets in the version-history list and TOC | Large enough (≥ 24 × 24 CSS px, WCAG 2.2 2.5.8) | |
| D3 | VoiceOver/TalkBack swipe order | Matches reading order | |

## Known limits to expect (not bugs in the plugin)

* A converted PDF has **only the structure the PDF exposes**. An untagged PDF produces headings by inference (the importer flags `heading_level_inferred`), tables without a header row get `table_header_assumed`, images have no alt text. An editor must review these flags; the review panel lists them.
* The accessibility of the **theme** (header, navigation, footer) is the theme's responsibility; the plugin only wraps its content.
* Reading order of multi-column source PDFs is a conversion risk: such pages must be reviewed (see PDF_FIDELITY_REPORT.md).

## Record

| Date | Tester | AT + browser | Pages | Failures raised (ticket ids) | Signed off by |
|---|---|---|---|---|---|
| | | | | | |

When every row above is Pass (or has a raised, accepted exception), update `ACCEPTANCE_CRITERIA.md` row **T-09** from PARTIAL to PASS and cite this record.
