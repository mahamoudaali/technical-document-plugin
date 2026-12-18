# Third-party notices

## Roboto (fonts bundled in the plugin)
* Files: `technical-document-publisher/assets/fonts/roboto-*.woff2` (regular, italic and bold; Latin, Latin-extended, Greek and Greek-extended character sets).
* Source: the `@fontsource/roboto` package 5.3.1, which redistributes the Roboto font family.
* Copyright 2011 The Roboto Project Authors.
* Licence: **SIL Open Font License 1.1**. The full text is in `technical-document-publisher/assets/fonts/LICENSE-Roboto-OFL.txt` and must stay with the font files. The OFL allows bundling and redistribution with software, including GPL software, provided the fonts are not sold on their own.
* Why self-hosted: loading fonts from a third-party font service would make every visitor's browser contact that service. Self-hosting means the public page makes no outside requests (see `PRIVACY_AND_DATA_PROTECTION.md`).

## Python and PHP dependencies
See `sbom/` (CycloneDX) for the converter's Python packages. The plugin itself has no PHP dependencies.
