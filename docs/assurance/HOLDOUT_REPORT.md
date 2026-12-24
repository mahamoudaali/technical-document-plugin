# Holdout test: how well does the converter handle documents it was never tuned on?

**Short answer.** Every supported file was read, no text was silently lost and the downloaded original was always identical. Headings are a different matter: on unseen documents they are found much less reliably than on the twelve acceptance files, so **an editor must check the headings of every import before publishing**. The heading targets are **not met** on unseen documents. Parser work has stopped; the limits below are accepted and documented.

## Why a holdout

The heading rules were written while looking at twelve files. A score on those files (1.00) shows that the rules fit them, not that they generalise. Only documents that played no part in writing the rules can show that. A holdout is spent once its result has influenced a rule, so each round below used new documents.

## Method

1. Commit and record the parser before looking for documents.
2. Take official Greek-language files from the publisher's own site, without looking at how the parser handles them. Keep the originals unchanged (SHA-256 checked before and after).
3. Write the expected title, headings and levels by reading the pages and listing bold and numbered lines with independent tools (pdfplumber, python-docx, LibreOffice). Hash the file, then run the parser once.
4. Score with [`tests/evaluation/holdout.py`](../../tests/evaluation/holdout.py). A heading counts only if its whole text matches. Repeated slide titles and form labels that may or may not be headings are listed as optional before the run.

The expected results were written by the same AI assistant that wrote the parser. That is not independent human assurance; an outside reviewer should repeat the exercise.

## Results

| Round | Parser | Documents | Heading precision | Recall | Correct levels | Lowest share of words kept | Titles | Targets |
|---|---|---|---|---|---|---|---|---|
| Acceptance set (tuned on) | 39e88c9 | 12 | 1.00 | 1.00 | 1.00 | 99.2 % | 12/12 | PASS |
| 1. First holdout | 07eb3d8 | H1–H6 | 0.63 | 0.65 | 0.72 | 99.6 % | 3/6 | **FAIL** |
| Same files after general fixes (no longer independent) | 1d2f2d3 | H1–H6 | 0.99 | 0.97 | 0.96 | 99.6 % | 5/6 | – |
| 2. Second check | before 1d2f2d3 | S1, S2 | 0.19 | 0.89 | 1.00 | 99.9 % | 2/2 | **FAIL** |
| Same files after fixes (no longer independent) | 1d2f2d3 | S1, S2 | 0.87 | 1.00 | 1.00 | 99.9 % | 2/2 | – |
| 3. Final holdout, frozen parser | 1d2f2d3 | F1–F6 | **0.44** | **0.57** | **0.24** | 99.8 % | 3/6 | **FAIL** |
| Same files after the last fix (no longer independent) | 39e88c9 | F1–F6 | 0.44 | 0.57 | 0.71 | 99.8 % | 3/6 | – |
| 4. Validation of the last fix | 39e88c9 | V1–V3 (Word only) | **0.71** | **0.54** | **1.00** | 100 % | 3/3 | **FAIL** |

Targets: precision and recall 0.95, levels 0.95, words 99 %. All 17 unseen files were also imported and published through the real plugin in Chromium: 17/17 published, 0 invalid blocks, only WordPress core blocks, 0 broken contents links, 17/17 downloads identical to the original, no script error, no external request.

The last fix (levels follow Word's own numbering when every heading has the same style) changed only the Word reader, so F1–F3 remain an independent result for PDF. V1–V3 confirm that the change does no harm; none of them happens to use that numbering pattern, so its benefit is shown only on F4 and F5.

Raw results: [`evidence/holdout/`](evidence/holdout/).

## What goes wrong, by document

| File | Result | Cause |
|---|---|---|
| F2 (slide-style brochure) | 77 wrong headings; title "NIS2" | Large coloured type is used for ordinary text and for text inside graphics. Size and weight say nothing about structure here. Accounts for two thirds of all wrong headings in round 3 |
| F3 (opinion with a draft law) | 38 of 45 not matched | "Article 5" and "CHAPTER B" are recognised, but the title printed on the next line becomes a separate paragraph, so the text does not match in full. The contents list shows "Article 5" without its title |
| F1 (vacancy notice) | 3 of 5, two levels wrong | Mixed Greek and Latin letters in Roman numerals; headings that end with a colon |
| F4, F5 (Word templates) | All 70 found; title missing | The title stands in a cover block without the Title style. Unnumbered appendix subheadings stay on the top level |
| F6 (Word form) | 10 of 27 | Bold questions and lettered labels without numbering stay paragraphs; section titles inside form tables |
| V1, V2 (Word) | 15 of 28 | Unnumbered capital-letter subheadings stay paragraphs |
| V3 (Word checklist) | 5 counted wrong | Band titles of a large table are shown as headings. This reads well, but was not in the expected list written beforehand, so it counts as wrong |

## Known limits for editors and administrators

- Good results: numbered headings, documents that use Word heading styles, regulations with numbered sections.
- Expect manual work: brochures, slides and infographics; legal texts with the article title on its own line; forms; unnumbered bold subheadings.
- Not supported: scanned PDF files without text (refused with a message).
- In every case the text itself is carried over. A missed heading appears as a paragraph and is changed in the editor in two clicks; the contents list follows.
- A design that does not depend on guessing: publish from Word files that use heading styles. This is the recommendation to document owners.

## Corrections made openly

- The first file chosen as F1 was in English and was replaced before any run.
- Three reference mistakes in rounds 1 and 2 (an accent, three full stops, a missing word in a title) were corrected; the first result was measured again with the corrected reference and both are kept.

## Provenance

| File | Pages | SHA-256 | Source |
|---|---|---|---|
| H1.pdf | 26 | `0d9da9a6a909a8c4…` | https://sch.cy/mc/361/kodikas_praktikis_prolipsis_antimetopisi_sexoualikis_parenohlisis_dimosias_ekpaideftiki_ypiresia.pdf |
| H2.pdf | 8 | `5f797d8846defa08…` | https://sch.cy/mc/1000/schedio_dimosiefsis_pliroforion_ypan.pdf |
| H3.pdf | 7 | `260bef395a2f2665…` | https://www.minedu.gov.gr/images/joomlart/PDFs/Politike_PPD_Istotopos_.pdf |
| H4.docx | 1 | `ec3988be08b953d3…` | https://sch.cy/mc/177/entypo_ypan_dde29.docx |
| H5.docx | ~96 | `b52e790e77081086…` | https://www.minedu.gov.gr/publications/docs2026/%CE%94%CE%99%CE%91%CE%9A%CE%97%CE%A1%CE%A5%CE%9E%CE%97_15.10.26.docx |
| H6.docx | ~69 | `30a433c4213386f5…` | https://religiousaffairs.minedu.gov.gr/ (ΣΥΝ_126198_…_2025_2026.docx) |
| S1.pdf | 65 | `9709535b3a335e7b…` | https://sch.cy/mc/1000/politiki_prostasias_dedomenon_prosopikou_charaktira_ypan.pdf |
| S2.pdf | 3 | `e864098c98f09164…` | https://www.minedu.gov.gr/images/joomlart/PDFs/Politike_Cookies_YPAITHA.pdf |
| F1.pdf | 2 | `a47be6fa26b4faee…` | https://dsa.cy/images/pdf-careers/14082026/prokirixi-theseon-doiikitikon-leitourgon-14082026.pdf |
| F2.pdf | 22 | `21d1d9f07a9d6e37…` | https://dsa.cy/images/pdf-upload/nis2-guide.pdf |
| F3.pdf | 40 | `05b790c58024d649…` | http://www.dpa.gr/ (Opinion 9/2026, anonymised) |
| F4.docx | 17 | `6a5b963384145bda…` | https://dsa.cy/images/Toolkit/New/Politiki_Asfaleias_Pliroforion.docx |
| F5.docx | 44 | `08e6fff25e446373…` | https://dsa.cy/images/Toolkit/New/Sxedio_Epixeirisiakis_Sinexeias.docx |
| F6.docx | 5 | `9698a169feec098d…` | https://www.dpa.gr/sites/default/files/2020-12/AITIMA-PLIROFORIES%20GIA%20YPEFTHINOUS.docx |
| V1.docx | 18 | `1f85909ab9c21191…` | https://greece20.gov.gr/ (form Δ1_Οδ.1, version 1.3) |
| V2.docx | 8 | `83d1596d73600842…` | https://greece20.gov.gr/ (form Δ1_Ε7, version 1.2) |
| V3.docx | 10 | `5191887e9b9a9a94…` | https://greece20.gov.gr/ (form Δ5_Ε3, version 1.4) |

The documents are public, but their redistribution has not been cleared, so they are not in this repository.
