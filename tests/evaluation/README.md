# Measuring conversion quality

Results on documents never seen before: [holdout report](../../docs/assurance/HOLDOUT_REPORT.md).

`evaluate.py` compares converter output (IR JSON) with a reference list of headings and with the source file itself.
The definitions below were fixed before the results were calculated. The real documents and reference lists are not
in this repository, because permission to redistribute them has not been confirmed.

## Text normalisation (applied to both sides)

1. Unicode NFKC, so a ligature or a compatibility form equals its plain letters. Accents are kept.
2. Soft hyphens and zero-width characters are removed.
3. Every run of white space becomes one space, and the ends are trimmed.
4. Headings only: digits at the end of a word are ignored where the reference has them and the output shows a footnote
   marker there (the reference lists `Έργου1` for "Έργου" with footnote 1).

Letter case, accents, final sigma, punctuation and numbering are **not** normalised. An error in any of them counts.

## Headings

The page title is not a section heading. It is scored separately under metadata.

- **Matched**: an output heading whose normalised text equals a reference heading. Matching follows document order
  (longest common subsequence), and each heading can be used once.
- **Precision** = matched / headings in the output. **Recall** = matched / headings in the reference.
- **Level accuracy** = matched headings with the reference level / matched headings.
- Aggregates add up the counts of all files (micro average). Per-file values are always shown next to them.
- A reference entry may contain only the first line of a heading. It then matches if the output heading starts with it at
  a word boundary. These matches are listed as `first line`.

## Text preservation

- **PDF**: the characters of every page are read again with a different library (PDFium). The multiset of its words is
  compared with the words in the output. Text that the converter lists under `removed` (page numbers, running headers
  and footers, the printed table of contents) counts as accounted for, and its share is reported.
- **DOCX**: the same, with words read directly from `word/document.xml` and the notes.
- **Preservation** = words found in the output / words in the source. Because a word can be divided differently at line
  ends, the same figure is also calculated on characters without spaces.
- Repeated column headings, which the DOCX reader adds when it divides a long table, are listed under `extra`.

### Amendment after the first run

The first run scored the PDFs at 0.89 to 0.97 for words. Every missing word was looked at. None was text of the document
that had been lost. Three rules were added, and `strict` still reports the figures without them:

1. A running header or footer is listed once under `removed`, with its pages. It is now counted once per page.
2. A bullet or number at the start of a line becomes a list item, and WordPress draws the marker. A marker is accepted
   only up to the number of list items in the output, so a lost list still lowers the score.
3. PDFium leaves out some spaces in justified lines ("χρονικήςπροθεσμίας"). A word of four or more characters that is
   not found as a word is looked up in the output without spaces. The character figure does not depend on spaces.

## Pass marks

Precision, recall and level accuracy at least 0.95. Text preservation at least 0.99.
