# Editor guides

For people who publish documents, without technical knowledge. Word files are for editing, PDF files (tagged, with bookmarks) for reading.

| | English | Ελληνικά |
| --- | --- | --- |
| Full illustrated guide | [Word](en/Content-Editor-User-Guide.docx) · [PDF](en/Content-Editor-User-Guide.pdf) | [Word](el/Odigos-Syntakti.docx) · [PDF](el/Odigos-Syntakti.pdf) |
| One-page quick reference | [Word](en/Quick-Reference.docx) · [PDF](en/Quick-Reference.pdf) | [Word](el/Syntomos-Odigos.docx) · [PDF](el/Syntomos-Odigos.pdf) |
| Troubleshooting and FAQ | [Word](en/Troubleshooting-and-FAQ.docx) · [PDF](en/Troubleshooting-and-FAQ.pdf) | [Word](el/Provlimata-kai-Erotiseis.docx) · [PDF](el/Provlimata-kai-Erotiseis.pdf) |
| Pre-publication checklist | [Word](en/Pre-publication-Checklist.docx) · [PDF](en/Pre-publication-Checklist.pdf) | [Word](el/Lista-Elegchou.docx) · [PDF](el/Lista-Elegchou.pdf) |

Administrator tasks are in the [administrator guide](../operations/ADMINISTRATOR_GUIDE.md).

## Status

Draft 1.0 for user acceptance testing. The instructions were tried in both languages on WordPress 7.2 by a script; no editor has tested the guides yet, and a Greek-speaking colleague should review the Greek text.

The pictures are real screens with invented documents, taken by `source/capture.cjs`. Only the numbered marks were added. They show the default WordPress theme, so take these again on the production site: 09, 10, 11, 15 and 16 (public pages). Take the others again only if the production WordPress version looks different.

## Changing a guide

Edit the text in `source/en` or `source/el`, then build (needs python-docx, pypdf and LibreOffice). The build makes the contents page, page numbers and picture descriptions.

```sh
python3 docs/guides/source/build.py
```
