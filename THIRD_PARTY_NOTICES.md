# Third-party notices

## Roboto (fonts bundled in the plugin)
* Files: `technical-document-publisher/assets/fonts/roboto-*.woff2` (regular, italic and bold; Latin, Latin-extended, Greek and Greek-extended character sets).
* Source: the `@fontsource/roboto` package 5.3.1, which redistributes the Roboto font family.
* Copyright 2011 The Roboto Project Authors.
* Licence: **SIL Open Font License 1.1**. The full text is in `technical-document-publisher/assets/fonts/LICENSE-Roboto-OFL.txt` and must stay with the font files. The OFL allows bundling and redistribution with software, including GPL software, provided the fonts are not sold on their own.
* Why self-hosted: loading fonts from a third-party font service would make every visitor's browser contact that service. Self-hosting means the public page makes no outside requests (see `PRIVACY_AND_DATA_PROTECTION.md`).

## PDF.js (browser PDF engine)
* Files: `technical-document-publisher/assets/pdf/pdfjs-6.5.438/`, copied unchanged from the npm package `pdfjs-dist` 6.5.438 of Mozilla. Only the browser build, character maps, standard fonts, colour profiles and image decoders are included.
* Licence: **Apache License 2.0**, in `LICENSE` in that folder. It is compatible with GPL version 3, so the plugin (GPL-2.0-or-later) is distributed under GPL version 3 terms when it includes PDF.js.
* `cmaps/` (Adobe, BSD-style licence), `standard_fonts/` (Foxit, BSD-style licence, and Liberation, SIL OFL 1.1), and the decoders in `wasm/` keep their own licence files where the package provides them.
* `converter.worker.js` and `client.js` are built from `browser-converter/src` in this repository.

## Python and PHP dependencies
See `sbom/` (CycloneDX) for the converter's Python packages. The plugin itself has no PHP dependencies.

The SBOMs record names, versions and package URLs but carry no `licenses` fields, so the licences of the
default (native) converter profile are stated here. All are permissive and compatible with the plugin's GPL-2.0-or-later
licence; none is a paid or source-available dependency. Licences are as declared by each package's own distribution metadata.

| Package | Version | Licence |
| --- | --- | --- |
| cffi | 2.1.1 | MIT-0 |
| charset-normalizer | 3.5.3 | MIT |
| cryptography | 51.0.1 | Apache-2.0 OR BSD-3-Clause |
| pdfminer.six | 20260107 | MIT |
| pdfplumber | 0.11.11 | MIT |
| pillow | 13.0.0 | MIT-CMU |
| pycparser | 3.12 | BSD-3-Clause |
| pypdf | 7.4.0 | BSD-3-Clause |
| pypdfium2 | 5.15.2 | BSD-3-Clause and Apache-2.0 (bundles PDFium, BSD-3-Clause) |

The optional `docling` profile is not installed by default and is not part of the plugin ZIP. Its 116 pinned
packages are listed in `sbom/converter-docling.cdx.json`; a licence review of that profile is required before it
is enabled on a government deployment.
