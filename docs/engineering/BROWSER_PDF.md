# PDF conversion in the browser

## Assessment before the change

| Question | Finding |
| --- | --- |
| Architecture | One pipeline for all formats: upload checks, job, conversion to an intermediate representation (IR), validation, draft, review, publication, version history. Word files are read in PHP. PDF files were read by a Python converter, as a local process or an HTTP service. |
| Root cause | PDF intake called the converter's preflight through `proc_open`. WordPress Playground runs PHP as WebAssembly inside a web page. It has no operating system to start a process on, and networking is off. Every PDF ended in "converter unavailable". |
| Changed | Engine choice (`PdfEngine`), PDF checks in PHP (`PdfPreflight`), a validator for untrusted results (`IrSanitizer`), three REST operations bound to a waiting job, the import screen, version matching (`Matcher`). |
| Preserved | Both Python transports, IR, block compiler, lifecycle, audit log, private storage, capabilities, public template and addresses. |
| Security consequence | The reader now runs on a machine the server does not control. Its result is input like any form field. |
| Accepted when | A real PDF becomes a reviewed draft in a fresh Playground with networking off, through the normal import screen, and hostile results are refused. |

## How it works

```mermaid
flowchart LR
  U[Editor chooses a file] --> S1
  subgraph Server [WordPress server]
    S1[Capability, nonce, size, signature, active content, duplicate check] --> E{Format and engine}
    E -->|DOCX| D[Word reader in PHP]
    E -->|PDF, server or HTTP engine| P[Python converter]
    E -->|PDF, browser engine| W[Job waits, one-time token]
    V[IrSanitizer builds a new IR from known fields] --> I[(IR 1.0)]
    D --> I
    P --> I
    I --> M[Metadata and version matching] --> B[Core blocks and contents] --> R[Draft, review, publication, history]
  end
  subgraph Browser [Editor's browser]
    W --> K[Web Worker with PDF.js] --> L[Lines, reading order, headings, lists, tables] --> J[JSON and PNG pictures]
  end
  J -->|token, SHA-256| V
```

A PDF holds no paragraphs. It holds instructions such as "draw these letters at x, y". The converter therefore works in steps, each in its own file under `browser-converter/src/` and testable without a browser:

1. `extract.js` reads positioned text, ruled lines, pictures, links, bookmarks and tags through PDF.js.
2. `layout.js` joins text into lines, finds columns and reading order, and separates running headers.
3. `headings.js` scores headings. Evidence includes numbering, size, weight, spacing, shading, tags and bookmarks. One sign alone is not enough, and uncertain headings are flagged. On new files the result is weak and [release-blocking](../assurance/PDF_HEADINGS_LIMITATION.md) for automatic contents lists. `patterns.js` holds the Greek and English numbering rules.
4. `tables.js` rebuilds a table from tags, ruled lines or row rules. A table that does not form a regular grid stays as text with a warning. Cells are never invented.
5. `normalize.js` writes the [IR](../IR_SCHEMA.md), records removed text and measures how much of the text arrived.

No step knows any particular document. Results do not depend on time or machine, and a test checks that.

## Which engine is used

| Setting | Behaviour |
| --- | --- |
| Automatic (default) | Keeps a server converter that was set up here or has worked here. Uses the browser where there is none. |
| Browser (PDF.js) | Reading happens on the editor's computer. |
| Server (Python) | Local process. |
| HTTP conversion service | The only choice that sends a document to another address, which an administrator must enter. |

A configured converter that stops answering keeps PDF import off. The plugin does not switch engines silently, because that would hide a fault and change how documents are read.

## What happens to a file

1. The server stores the original in the protected upload folder and records its SHA-256.
2. The browser reads its own copy in a Web Worker. PDF.js runs without `eval`; the code never enables the PDF scripting sandbox. No file is fetched from another site.
3. The result goes to the server with the token of that job. The server compares the SHA-256, checks every value and creates one draft.
4. Cancelling ends the worker at once. A failed or cancelled import deletes the uploaded file and leaves no draft. An abandoned import is cleared after an hour.
5. The IR is kept in private storage, as for the other engines. Metadata and version links are stored with the document.

In Playground all of this, the "server" included, is inside one browser tab. Closing it discards the site unless the user saves or exports it.

## Limits

| Limit | Value |
| --- | --- |
| File size, pages, time | Plugin settings; reading stops after 180 seconds at most |
| Extracted text | 5,000,000 characters |
| Pictures | 60, each up to 8 MB and 2,400 pixels a side |
| Result | 32 MB of JSON; 6 list levels; 100 table columns |

## Known limitations

- No OCR. Scanned PDF files are refused, and scanned pages inside a text PDF are flagged.
- Tables without lines or tags usually stay as text, with a warning.
- Greek lists numbered α, β, γ stay as paragraphs with their printed letters, because HTML has no such list type.
- In a one-page PDF a running header cannot be told from text by repetition, so it may stay in the body.
- Formulas, charts and vector drawings are not converted.
- A document without an official date shows its publication date on this site, as before this change. The draft carries a warning.
- Tested by program in Chromium, Firefox and Safari; see the [test report](../assurance/BROWSER_PDF_REPORT.md).

## Maintaining PDF.js

`pdfjs-dist` is pinned in `browser-converter/package-lock.json`. Built files are committed because Playground installs the plugin from Git without a build step. Dependabot proposes updates.

```sh
cd browser-converter
npm ci
npm install --save-exact pdfjs-dist@NEW_VERSION
npm run lint && npm run build && npm test && npm run check-build
node ../demo/record-results.mjs
```

Review changes in `demo/results`, update `THIRD_PARTY_NOTICES.md` and `sbom/browser-converter.cdx.json`, run `tests/e2e/browser-pdf.cjs`, and commit `assets/pdf` together with the lockfile. CI fails when the built files do not match their source. Security notices for PDF.js apply to this plugin as soon as they are published.
