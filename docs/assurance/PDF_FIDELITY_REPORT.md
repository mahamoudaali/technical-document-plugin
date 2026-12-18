# PDF fidelity report (RC2)

**Scope.** How faithfully the local converter turns a PDF into the Template B document, measured against an
*independent* expected result, on a corpus of **13 synthetic documents**. OCR is out of scope by decision
(scanned PDFs are rejected with `OCR_UNAVAILABLE`).

**Headline.** Both engines convert the clean documents completely and in order. They have **known, specific
limits** (merged table cells, two columns on the native engine, typographic punctuation and footnote markers on
Docling). Every one of those is either *refused safely* or *flagged for editorial review*; none is silently
accepted. **No conversion should be published without a human reading the draft** — this report is the evidence
for why, not a claim that review is unnecessary.

## Concept: why "it looks right" is not a fidelity measurement

A conversion can look plausible and still lose a sentence, swap two paragraphs, or flatten a merged cell. To
measure that you need an **oracle**: a statement of what the right answer is that does *not* come from the code
under test. `tests/corpus/generate.py` draws each PDF *and* writes `expected/<name>.json` from the same source data,
so the expectation is independent of the converter. `tests/corpus/evaluate.py` then compares the converter's
intermediate representation (IR) with it and records four defect classes:

| Defect class | Meaning |
|---|---|
| **missing** | an expected text unit does not appear in the IR (content loss) |
| **order** | units appear, but in the wrong reading order |
| **level** | a heading is found but at the wrong level (h1 vs h2) |
| **table** | a cell's text is missing, or the grid shape / merged-cell geometry is wrong |

The converter also reports its own **coverage** (share of characters in the PDF text layer that reached the IR).
Coverage is authoritative: below 99.5 % an explicit engine returns `PARTIAL_RESULT` and **no draft is created**.

## Corpus

All documents are synthetic (original text written for the test; nothing copied). Generated with
`python3 tests/corpus/generate.py <dir>`; evaluated with
`python3 tests/corpus/evaluate.py <dir> <native|docling> <python> out.json`. Raw results:
`evidence/rc2/corpus-native.json` and `evidence/rc2/corpus-docling.json`.

Verdicts: **PASS** = every expected unit present, in order, right level, tables intact. **REVIEW** = nothing lost,
but a known limitation applies and is flagged. **FAIL** = content loss or a defect that is *not* safely flagged.

| # | Document | Pages | Native | Docling |
|---|---|---|---|---|
| c01 | Mixed English + Greek | 1 | **PASS** 9/9 | **PASS** 9/9 |
| c02 | Deep heading hierarchy (h1–h5) | 3 | **PASS** 43/43 | **PASS** 43/43 |
| c03 | Two-column layout | 1 | **Refused safely** — `PARTIAL_RESULT`, coverage 94.3 %, no draft | **REVIEW** — 13/13 units, correct order; heading levels inferred |
| c04 | Multi-page table (73 rows, 3 pages) | 3 | **PASS** — 0/284 cells missing, header repeats counted | **PASS** — 0/284 cells missing |
| c05 | Table with merged cells | 1 | **REVIEW** — text complete (0/14 missing); colspan **and** rowspan lost; flagged `table_merged_cells` | **REVIEW** — colspan kept, rowspan lost |
| c06 | Images / diagrams | 1 | **PASS** 5/5 (alt text flagged missing: `image_alt_missing`) | **PASS** 5/5 |
| c07 | Footnotes + hyperlinks | 1 | **PASS** 9/9 — footnote text kept as body text, not typed as a footnote | **FAIL** 7/9 — see below |
| c08 | Special characters, curly quotes, dashes | 1 | **PASS** 5/5 | **FAIL** 4/5 — see below; now flagged `typography_normalised` |
| c09 | Long document (78 pages, 661 units) | 78 | **PASS** 661/661, 7.5 s | **REVIEW** 661/661, 83 s; chapter titles h2 instead of h1 |
| c10 | Large file (29 MB, images) | 6 | **PASS** 25/25, 1.7 s | **PASS** 25/25, 15.5 s |
| c11 | Password-protected | – | **Rejected** `ENCRYPTED` (correct) | **Rejected** `ENCRYPTED` |
| c12 | Corrupt / truncated | – | **Rejected** `CORRUPT_PDF` (correct) | **Rejected** `CORRUPT_PDF` |
| c13 | Scanned, image-only | – | **Rejected** `OCR_UNAVAILABLE` (correct; OCR descoped) | **Rejected** `OCR_UNAVAILABLE` |

Summary: **native** 8 PASS, 1 REVIEW, 1 safe refusal on content (c03), 3 correct rejections; **Docling** 5 PASS,
3 REVIEW, 2 FAIL, 3 correct rejections.

## Findings (defects, ambiguities, limits)

**F1 — Two-column reading order (native).** The native engine reads text lines across the full page width, so two
columns interleave. The built-in coverage check detects the loss and **refuses to create a draft**
(`PARTIAL_RESULT`). That is the correct failure mode: the editor is told to retry with Docling or review manually.
*Operational rule:* for multi-column sources use `engine = docling` (or `auto`, which falls back from Docling to
native, never the reverse).

**F2 — Merged table cells.** Neither engine preserves `rowspan`; native loses `colspan` as well. The text of every
cell is kept (0 missing), but the *shape* of the table can mislead a reader. The IR carries
`table_merged_cells`, which the draft's "Conversion review" meta box lists. *Residual risk:* a heavily merged financial or
legal table needs a human to rebuild its header structure.

**F3 — Docling flattens typographic punctuation (c08).** Docling normalises curly quotes `“ ”`, `‘ ’`, en/em
dashes and `…` to ASCII (`"`, `-`, `...`) and its "original text" field is flattened as well (an attempt to read
`orig` instead of `text` was tried and **reverted** because it changed nothing). This is a **silent text change** in
the engine's output. RC2 mitigation, implemented and tested: `verify.py::typography_loss` compares the PDF's own
text layer with the IR, counts each lost character class (e.g. `U+201C`), and `convert.py` raises the
`typography_normalised` warning flag. The evaluator still scores c08 as FAIL on Docling because the *text* differs;
that is accurate — the risk is mitigated by flagging, not removed. *Native does not have this defect.*
Test: `test_typographic_punctuation_is_preserved_or_flagged_never_silently_flattened`.

**F4 — Docling footnote markers (c07).** Docling inserts a space before the superscript footnote number
(`matter. 1` instead of `matter.1`), so the evaluator's strict text match reports 2 units missing. The footnote
bodies are typed as footnotes but flagged `footnote_unreferenced`. Content is present; the marker spacing and the
marker↔footnote link need review. *Native* keeps footnote text as ordinary body text (not typed as a footnote), which
is also flagged in the evaluator notes. Neither engine silently drops a footnote.

**F5 — Heading levels are inferred, not read.** A PDF has no heading tags; levels are inferred from font size and
weight. Docling returned h2 for the chapter titles of c09 where the source intent was h1. Wrong levels change the
inline TOC and the outline. Flags: `heading_level_inferred`, `title_inferred`, `no_headings_found`.

**F6 — Alt text is never invented.** Images are extracted and kept; their alternative text is **not** generated (no
external AI). The IR flags `image_alt_missing` so an editor supplies it (WCAG 1.1.1 is therefore an editorial task).

**F7 — Speed.** Native: 0.2–7.5 s per document (78 pages in 7.5 s). Docling: 7–83 s (78 pages in 83 s, CPU only).
This is why conversion runs as a background job.

**F8 — Ambiguities that no engine can resolve:** which line is the document title; whether a bold line is a
heading or emphasis; which of two valid reading orders a complex page intends; whether a numeric grid is a table.
These are the reason editorial review is mandatory.

## Editorial-review requirement (what the product enforces)

* Every import produces an **unpublished draft**; nothing is auto-published.
* The draft's "Conversion review" meta box on the draft edit screen lists its flags (`table_merged_cells`, `typography_normalised`,
  `heading_level_inferred`, `footnote_unreferenced`, `image_alt_missing`, `mixed_language`, …).
* An editor must open the draft and may edit every block (Gutenberg) before an authorised user publishes it.
* The original PDF is linked from every document, so a reader can always check the source.

## What this does **not** show

* **Synthetic documents only.** Real client PDFs are more varied (scanner artefacts, odd fonts, legacy templates).
  Fidelity on them is **UNVERIFIED** until they are run through UAT (see `UAT_PLAN.md`).
* **Greek on Docling beyond c01/c03** was exercised only by those two documents.
* **No visual parity claim.** This report measures *content* fidelity, not whether the page matches the reference-site
  reference screenshot pixel-for-pixel; that comparison needs the real government theme (UNVERIFIED).
* **OCR** is out of scope and disabled; scanned PDFs are rejected, not approximated.
