# DOCX-first import (plugin 1.2.0)

**Status: PARTIALLY COMPLETE.** Built and verified offline in this environment. Not deployed anywhere; not verified on real Word-authored files from your organisation; production readiness is not claimed. RC1 and RC2 packages are untouched.

## Why this exists (the concept)
A **PDF stores where ink sits on a page**. Headings, table cells and reading order are not stored, so any PDF converter must *guess* them, and guessing needs heavy software (Python, Docling, models).
A **.docx stores the structure**: "this paragraph is Heading 2", "this cell spans 2 columns", "this is footnote 3". It is a ZIP file of XML, which PHP can open with its built-in `ZipArchive` and `DOMDocument`. So the Word reader *translates* instead of guessing, in pure PHP: **no Python, no Docker, no service, nothing to install.**

## What the user does
Upload a `.docx` (or pick one in the Media Library) → an editable, unpublished draft appears. PDF still works if the optional converter is installed; without it a PDF upload says so plainly and points to Word.

## How it fits the existing design
The Word reader emits the **same intermediate representation (IR 1.0)** as the PDF converter. Block compiler, lifecycle (Draft/Current/Superseded), family UUID and URLs, version history, audit log, Template B and security are unchanged and shared.
New files: `includes/Docx/{Package,Styles,Numbering,Reader}.php`, `includes/Source.php`.

## What is converted
Title/Subtitle styles → title/description; "Version x / Έκδοση x" and dates (numeric, English and Greek month names) → metadata; Heading 1–9 (and outline levels) → h2–h6 with **Word's automatic numbering written out as text** (1., 1.1 …); bullet/numbered/lettered/roman lists with nesting and restarts; tables with merged cells (`gridSpan`→colspan, `vMerge`→rowspan) and header rows; footnotes and endnotes (numbered by first reference, with back-links); hyperlinks (including `HYPERLINK` fields); bold/italic/sub/superscript; line breaks; images (PNG/JPEG/GIF/WebP) with Word's alt text and captions.

## Never silent (review flags, stored with the draft)
Tracked changes (deleted text is left out, warned), hidden text (included, warned), text boxes (imported as paragraphs, flagged), charts/SmartArt/embedded objects (listed as **not imported**), equations (text only), unsupported pictures (EMF/WMF/TIFF/SVG or absurd pixel size), linked/missing pictures, images in table cells (moved below the table), nested tables (flattened), comments (ignored), missing alt text, assumed header rows, inferred title. Word's own table of contents and page headers/footers are not copied (the generated TOC and the template replace them) and are listed under "removed".

## Completeness check
The reader re-counts the characters in the Word XML independently and compares with the characters in the result. Below **99.5 %** no draft is created (`PARTIAL_RESULT`), the same rule as PDF engines. An empty document is refused.

## Security
Intake checks magic bytes **and** extension agree; ZIP structure (entry count, total size, compression ratio → zip bomb, odd names → traversal, duplicate names, encryption); macros (`vbaProject.bin`, `.docm` type) refused; XML with `DOCTYPE`/`ENTITY` refused at upload (XXE, entity expansion), `LIBXML_NONET`, per-part size cap; strict-OOXML and old `.doc` refused with "save as .docx" advice; relationship targets are resolved inside the package only; nothing is ever extracted to disk by name. Private storage rules are unchanged.

## Health
New check **Word (.docx) import** (needs only PHP zip + DOM). A missing local Python converter is now **OPTIONAL**, not FAIL. A deliberately configured HTTP service that is broken still FAILs.

## Verified (all executed here)
| Suite | Result |
|---|---|
| Reader tests on 10 benign + 17 malicious/broken fixtures + pandoc + LibreOffice files | 92/92 |
| WordPress integration (`tests/wp/run_docx.php`, real DB, media, HTTP) | 63/63 |
| Previous WordPress regression suite (PDF) | 79/79 |
| Security suite | 33/33 |
| Browser journey for Word (`tests/e2e/docx.js`): UI import, bad files, editor 0 invalid blocks on 8 drafts, publish, public page | 25/25 |
| Browser journey for PDF (`tests/e2e/admin.js`) | 15/15 |
| Admin accessibility (axe) | 16/16 |
| axe on 5 public Word/PDF document pages (theme navigation excluded) | 0 violations |
Defects found by these tests and fixed: double-close crash on rejected archives; `.docm` type not detected; attack/strict files accepted into the queue before being refused; false rejection of a document whose title came from a numbered heading; misleading "linked picture" message for a missing picture.

## Known limitations / UNVERIFIED
- **Not tested on real Microsoft Word-authored files** (none available here). Tested: hand-written OOXML, pandoc and LibreOffice output. Test with your own documents (UAT).
- Nested ordered lists use the parent's numbering style (Word's `i.` level shows as `a.`); text is intact.
- Table column widths, colours, fonts, page layout, columns and cell shading are not carried over (the fixed template governs appearance).
- Only the PHP 8.3 and WordPress 7.2/SQLite combination was run for this feature; the earlier six-site matrix, PHP 8.0–8.4, MariaDB/MySQL, WPML, multisite and the government theme were **not** re-run for 1.2.0.
- RC2 package/checksums were not rebuilt for 1.2.0; nothing was committed or pushed.
- The admin "Choose from Media Library" picker filter was changed (JS) and exercised only by code review, not by a click-through test.
