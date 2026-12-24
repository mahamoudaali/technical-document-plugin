# Future enhancements

Not part of 1.3.0-rc3. Nothing here has started. An item starts only after the product owner approves it.

| ID | Enhancement | Why | First step | Estimate | Done when |
| --- | --- | --- | --- | --- | --- |
| FE-1 | Automatic headings and contents lists from PDF | Only 17 % of the headings in new PDF files were found. Until this is solved, a person must confirm the headings of every PDF import | Independent test set: at least 40 public documents from five or more publishers, marked by a person who does not write the rules | 15 to 22 developer days for test set, trust gate and review screen | The [closing conditions](../assurance/PDF_HEADINGS_LIMITATION.md#when-the-blocker-can-be-closed) are met |

FE-1 has a fixed limit: one round of work, one measurement on the sealed files, one decision. If the target is missed, the confirmation by an editor stays for good. Causes, options and costs: [PDF headings](../assurance/PDF_HEADINGS_LIMITATION.md).

The parser is closed for this release: no new heading rules, only repairs of critical defects.
