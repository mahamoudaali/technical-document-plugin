# Release blocker: contents list from PDF files

24 December 2026, 1.3.0-rc3. Work on the heading rules has stopped. This page explains the limitation, its causes and the options. It starts no new work.

**Decision for this release (24 December 2026).**

- An editor must check and confirm the headings of every PDF import. The plugin enforces this: without the confirmation the document cannot be published or scheduled. The name and time are recorded.
- For automated publishing, structured Word files with heading styles are preferred.
- Better automatic headings from PDF are a [future enhancement](../engineering/FUTURE_ENHANCEMENTS.md). No more work on the heading rules in this release.

The confirmation proves that a person took responsibility. It cannot prove that the check was careful.

**Status.** A contents list from PDF without a check by a person is **FAIL and release-blocking**. The mandatory check keeps that use out of this release. Text, tables, pictures, original files and version history from PDF are not affected. Word files have a separate, better result.

## Readiness by file type

| Function | Word (.docx) | PDF with text |
| --- | --- | --- |
| Import, text, original file, versions | PASS | PASS |
| Headings on unseen files, last independent round | 80 % found, 100 % of marked ones right, 74 % of levels right | 17 % found, 9 % of marked ones right, 64 % of levels right |
| Contents list **without** a check by a person | PARTIAL. It omits headings, but added no false ones in the last two rounds | **FAIL, release-blocking** |
| Contents list **after** an editor has corrected the headings | PASS | PASS, but the correction can take long |
| Demonstration | PASS | PASS with the invented files. Say that headings are a proposal |
| Acceptance testing | Ready | Ready only as "text import with manual headings" |
| Production | Not before the general conditions in the [executive assessment](../EXECUTIVE_ASSESSMENT.md) are met | Blocked for automatic contents lists |

Scanned PDF files without text are refused.

## Evidence

All first runs on documents that had not influenced the rules at that time. Target: 0.95 for each figure.

| Round | Type | Files | Headings expected | Found | Wrongly marked | Precision | Recall | Levels |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | PDF | 3 | 42 | 42 | 5 | 0.89 | 1.00 | 0.62 |
| 2 | PDF | 2 | 27 | 24 | 105 | 0.19 | 0.89 | 1.00 |
| 3 | PDF | 3 | 63 | 11 | 115 | **0.09** | **0.17** | **0.64** |
| 1 | Word | 3 | 261 | 157 | 109 | 0.59 | 0.60 | 0.74 |
| 3 | Word | 3 | 97 | 80 | 0 | 1.00 | 0.82 | 0.19 |
| 4 | Word | 5 | 44 | 35 | 0 | **1.00** | **0.80** | **0.74** |

The rules changed after rounds 1 and 2, and for Word levels after round 3. The PDF rules are the same now as in round 3. The samples are small, and a few files dominate each figure. Earlier summaries gave one figure for both types (0.44 and 0.57 in round 3), which hid the PDF result. Details: [holdout report](HOLDOUT_REPORT.md).

## Root causes

1. **Most PDF files do not say what a heading is.** A PDF stores letters and positions. A tagged PDF *can* name its headings, but many do not. Of the eight unseen files, seven are tagged and only three contain heading tags. This difference explains most of the result:

   | Unseen PDF files | Files | Expected | Found | Wrongly marked | Precision | Recall |
   | --- | --- | --- | --- | --- | --- | --- |
   | With heading tags (H1, H3, S2) | 3 | 40 | 40 | 11 | 0.78 | 1.00 |
   | Without heading tags (H2, S1, F1, F2, F3) | 5 | 92 | 37 | 214 | 0.15 | 0.40 |

2. **Emphasis is taken for structure.** Without tags the rules use size, weight, spacing and numbers. In brochures and slides, large or bold type is also used for body text and for text in graphics (F2: 77 wrong headings, S1: 98).
3. **A heading in two parts is split.** In legal texts "Article 5" stands on one line and its title on the next. The tool marks only the first line. In F3 this concerns 37 of 45 headings. Each one counts twice, as a wrong heading and as a missed one. The place is right, but the contents list shows a bare "Article 5".
4. **Characters and punctuation.** Greek and Latin letters are mixed in Roman numerals, and headings that end with a colon are read as an introduction to a list (F1).
5. **The rules were written on too few sources.** The six PDF files used for development are two editions of three documents from one publisher. More rules from the same files cannot repair this.

## Options

Effort is a planning estimate for one developer who knows the code, with tests and documentation. It was not measured. All options are general; none contains a rule for one document.

| Option | What it does | Causes | Effort | Limits |
| --- | --- | --- | --- | --- |
| A. Source rule | Publish from Word with heading styles, or from PDF with heading tags. Authors get a one-page instruction | 1, 2 | 1–2 days, no code | Does not help with old files |
| B. Trust gate | A contents list is created automatically only when the PDF has usable heading tags or bookmarks. In all other files headings are proposals, and publication asks for a confirmation | 1, 2 | 4–6 days | Prevents wrong lists, does not find more headings |
| C. Heading review screen | One list with all candidate lines. The editor accepts, rejects or changes the level without leaving the list | all | 6–9 days | Work stays with the editor, but becomes short |
| D. Joined structural headings | "Article", "Chapter", "Part" and "Annex" are joined with a title on the next line; numerals and final colons are normalised | 3, 4 | 3–4 days | Helps legal and administrative texts only |
| E. Page type check | Pages that look like slides or brochures get no automatic headings | 2 | 3–5 days | Such files need manual headings |
| F. Layout model on a server | Compare the optional Docling engine on the same sealed files before any decision | 1, 2 | 3–5 days to evaluate, 10–15 more to operate | Needs a server, a licence review and a security review. Benefit not proven |
| G. Independent test set | At least 40 public documents from five or more publishers. A person who does not write the rules marks the headings. Half stays sealed | 5 | 5–7 days | Needed to prove any of B to F |

## Recommendation

1. **Now, decided:** option A, and the mandatory confirmation by an editor. This is the simple half of option B. It does not look for heading tags.
2. **If automatic contents lists from PDF are required:** G, then B and C, about 15 to 22 days. This makes the function safe even when recognition is weak.
3. **Only if legal texts are common:** add D.
4. **Do not** start with more rules, and do not buy a model before G exists.

**A fixed limit instead of an open cycle.** One round of work on the chosen options, one measurement on the sealed half, then a decision. If the target is missed, automatic lists stay off for PDF files without heading tags, and the review screen is the final solution.

## When the blocker can be closed

- At least 20 sealed PDF files from five or more publishers were run once with frozen rules.
- For every file that receives an automatic list, precision, recall and levels are 0.95 or higher.
- All other files cannot be published before a person confirms the headings.
- Someone other than the developer wrote the expected headings and signed the result.

Owner role: product owner for the decision, plugin maintainer for the work, content owner for option A.
