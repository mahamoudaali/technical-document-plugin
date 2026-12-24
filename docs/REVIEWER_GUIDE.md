# Guide for an independent reviewer

You need about half a day. This project was written with an AI assistant, which also wrote most tests and reports. Its checks are not independent assurance. Your review is.

## 1. Build and compare (15 minutes)

```sh
git clone https://github.com/mahamoudaali/technical-document-plugin.git
```

```sh
bash tools/build.sh
```

Compare the SHA-256 with the [release notes](operations/RELEASE_1.3.0-rc3.md). Use the commit named there.

## 2. Try it (30 minutes)

Open the two Playground links in the release notes. Import a Word and a PDF file of your own in the empty site. Choose documents nobody here has seen, and count the headings that are right.

## 3. Run the tests (30 minutes)

Commands: [documentation index](README.md#reproduce-the-release-checks). WordPress suites and browser tests run in [GitHub Actions](../.github/workflows/tests.yml); the workflow is also the exact recipe.

## 4. Read the risky code (2 hours)

| Question | File |
| --- | --- |
| Can someone without rights do anything? | `includes/Rest.php`, `includes/Caps.php` |
| Can a changed browser put markup or scripts into a page? | `includes/IrSanitizer.php`, then `includes/BlockCompiler.php` |
| Can a result be sent for another person's import? | `includes/Jobs.php`: `token_for`, `open_waiting`, `complete` |
| What does a hostile Word file reach? | `includes/Docx/Package.php` |
| Can two versions be current, or none? | `includes/Lifecycle.php`: `publish_version`, `reconcile` |
| Is anything written for one document? | `browser-converter/src/headings.js`, `includes/Docx/VisualHeadings.php` |

## 5. Challenge the claims

- [Requirements traceability](assurance/REQUIREMENTS_TRACEABILITY.md): pick three PASS rows and look for the test.
- [Holdout report](assurance/HOLDOUT_REPORT.md): the expected results were written by the author of the parser. Repeat with your own documents.
- [Test report](assurance/BROWSER_PDF_REPORT.md): the text measure was changed once after the first run. The reason and both figures are there.
- Known issues are in the [release notes](operations/RELEASE_1.3.0-rc3.md). Tell us what is missing.

Write findings as severity, place, how to repeat it and suggested change. Report security findings [privately](../SECURITY.md).
