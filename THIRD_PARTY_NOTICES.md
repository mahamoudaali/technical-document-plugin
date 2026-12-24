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
