# Technical design

Technical Document Publisher 1.3.0-rc3. For architects, reviewers and developers. Details live in the linked documents and are not repeated here. Diagrams and names follow the code at this commit.

## 1. Summary

Public bodies publish procedures, guides and forms as PDF or Word files. A file is hard to read on a phone, hard to search and often not accessible, and an old edition stays online beside a new one.

The plugin turns such a file into a **draft of ordinary WordPress blocks**. An editor checks it and publishes it. The page has a contents list, a permanent address, a version history and the unchanged original file. Everything runs inside WordPress and the editor's browser. No document goes to an outside service by default.

| Business need | Answer |
| --- | --- |
| Editors without technical skills | One import screen, a draft to check, one publish button, guides in English and Greek |
| One current text per document | A document family with exactly one current version per language |
| Proof of what was published | Original kept byte for byte with SHA-256, audit log, permanent old versions |
| No dependence on one supplier | Output is WordPress core blocks and stays readable without the plugin |
| Low running cost | No external service, no licence fee, no server software beyond WordPress |

## 2. Requirements

Functional requirements have identifiers and tests in the [traceability matrix](../assurance/REQUIREMENTS_TRACEABILITY.md). Non-functional requirements:

| Area | Requirement | How it is met |
| --- | --- | --- |
| Security | An uploaded file and a browser result are hostile until checked | `Source`, `PdfPreflight`, `Docx\Package`, `IrSanitizer`; section 9 |
| Privacy | No document text leaves the site by default | PDF.js and Word reader are local; section 9 |
| Accessibility | WCAG 2.2 AA is the target | Real headings, table headers, language, focus; section 10 |
| Reliability | A failed import leaves nothing behind; a crash never loses the current version | Job states, lock, journal; section 11 |
| Performance | A PDF of 6 to 7 pages becomes a draft in about 2 seconds | Section 10 |
| Portability | WordPress 6.2+, PHP 8.0+, MySQL, MariaDB or SQLite | `dbDelta`, primary-key lock |
| Maintainability | No PHP dependencies; one format between readers and WordPress | [IR 1.0](../IR_SCHEMA.md) |

## 3. System context

```mermaid
flowchart LR
  E[Content editor] -->|Word or PDF, review, publish| WP
  A[Administrator] -->|settings, rights, health| WP
  V[Visitor] -->|page, history, original| WP
  subgraph Site [WordPress site]
    WP[WordPress] --- P[Technical Document Publisher]
  end
  P -.->|only if an administrator chooses it| C[Python converter, local process or HTTP service]
```

## 4. Components

```mermaid
flowchart TB
  subgraph Browser [Editor's browser]
    UI[assets/js/admin.js]
    CL[assets/pdf/client.js]
    WK[converter.worker.js with PDF.js]
    UI --> CL --> WK
  end
  subgraph Plugin [PHP, namespace TechDocPublisher]
    REST[Rest] --> JOBS[Jobs]
    CAPS[Caps] --- REST
    JOBS --> SRC[Source, PdfPreflight]
    JOBS --> DOCX[Docx Reader, Package, Styles, Numbering, VisualHeadings]
    JOBS --> CC[ConverterClient]
    REST -->|browser result| SAN[IrSanitizer]
    DOCX --> IR[IrValidator]
    CC --> IR
    SAN --> IR
    IR --> IMP[Importer] --> BC[BlockCompiler]
    IMP --> MAT[Matcher]
    LIFE[Lifecycle] --> LOCK[Lock] & AUD[Audit]
    FRONT[Frontend, Toc, Labels, Summary, template]
    HEALTH[Health, PrivateStorage, Media, Migrator, Settings, Installer]
  end
  WPDB[(WordPress database and uploads)]
  UI -->|nonce, token| REST
  IMP --> WPDB
  LIFE --> WPDB
  FRONT --> WPDB
```

What each class does is in the [architecture notes](ARCHITECTURE.md). The browser converter is described in [PDF conversion in the browser](BROWSER_PDF.md), the Word reader in [DOCX first](DOCX_FIRST.md).

## 5. Data model

```mermaid
erDiagram
  FAMILY ||--|{ DOCUMENT : "has versions, one language each"
  DOCUMENT ||--|| ORIGINAL : "keeps"
  JOB ||--o| DOCUMENT : "creates"
  DOCUMENT ||--o{ AUDIT : "is recorded in"
  DOCUMENT {
    post id "WordPress post of the Documents type"
    meta lifecycle "draft, current or superseded"
    meta family_id "UUID"
    meta lang "el, en"
    meta version "for example 1.3"
    meta base_id "version it was made from"
    meta superseded_by "newer version"
    meta pub_date "official date"
    meta identifier "printed code, if any"
    meta pdf_sha256 "hash of the original"
    meta review "conversion report"
  }
  JOB {
    bigint id
    varchar status "queued, waiting, running, succeeded, failed, cancelled"
    char sha256
    bigint user_id
    longtext options
  }
  ORIGINAL {
    post id "WordPress attachment"
  }
  AUDIT {
    varchar event
    varchar state "started or done"
    bigint user_id
  }
```

A family is not a table. It is the `_tdpub_family_id` that versions share. Own tables: `tdpub_jobs`, `tdpub_audit`, `tdpub_locks` (`Installer::install_site`). Content stays in `wp_posts`.

## 6. Import

```mermaid
sequenceDiagram
  actor E as Editor
  participant B as Browser (admin.js, PDF.js worker)
  participant R as Rest / Jobs
  participant S as Checks
  participant I as Importer
  E->>B: choose file, Start import
  B->>R: POST /tdpub/v1/imports (nonce, file)
  R->>S: Source::check, PdfPreflight or Docx Package, SHA-256, duplicate lock
  alt refused
    S-->>B: plain message, nothing stored
  else Word file
    R->>R: Docx Reader makes the IR
  else PDF, browser engine
    R-->>B: job waiting, one-time token
    B->>R: GET source (same user, token)
    B->>B: worker reads, layout, headings, tables
    B->>R: POST image, POST result (token, SHA-256)
    R->>S: IrSanitizer builds a new IR from known fields
  end
  R->>I: Importer::create_draft
  I->>I: IrValidator, BlockCompiler, Matcher
  I-->>B: draft and review report
  E->>B: Open draft for review
```

**Why an intermediate format.** Three readers feed one document description (IR). WordPress code sees one format, and a browser cannot send HTML, because the format has no place for it.

## 7. New version

```mermaid
sequenceDiagram
  actor E as Editor
  participant L as Lifecycle::publish_version
  participant K as Lock
  participant D as Posts and meta
  participant A as Audit
  E->>L: Publish as current version (nonce, tdpub_publish)
  L->>K: acquire fam:uuid:language
  L->>D: reconcile, read the current version
  alt number in use, or page changed since import
    L-->>E: refused, draft unchanged
  else older number than the current version
    L->>D: publish as superseded, current page stays
  else newer
    L->>A: journal "started"
    L->>D: new version published and current
    L->>D: old version superseded, superseded_by set
    L->>A: journal "done"
  end
  L->>K: release
```

The new version goes live before the old one steps back. A crash between the two leaves two current versions for a moment, which `Lifecycle::reconcile` repairs. The other order could leave none.

`Matcher::match` proposes a family only when the normalised title and the language agree and nothing contradicts it: identifier, issuing authority, or less than 40 % shared words. Otherwise the draft stays separate and the editor decides.

## 8. Trust boundaries

```mermaid
flowchart LR
  subgraph U [Untrusted]
    F[Uploaded file]
    J[Result from the browser]
    Q[Any request]
  end
  subgraph T [Trusted after checks]
    CORE[Plugin and WordPress]
  end
  subgraph X [Private]
    PS[Private storage outside the web root]
  end
  Q -->|capability, nonce| CORE
  F -->|type, size, structure, active content| CORE
  J -->|job owner, token, SHA-256, whitelist| CORE
  CORE --> PS
```

## 9. Security and privacy

Controls and evidence: [security controls](SECURITY_CONTROLS.md), [threat model](THREAT_MODEL.md), [privacy](PRIVACY_AND_DATA_PROTECTION.md). Three points matter most in a review:

1. **The browser result is input, not output.** `IrSanitizer` rebuilds it field by field. It does not filter bad parts out of it.
2. **A draft's original file is unlisted, not locked.** It has an unguessable address in the uploads folder. Anyone who has the address can open it. The web server must enforce more if that is not enough.
3. **Classification is a label.** It controls no access.

## 10. Accessibility and performance

Accessibility: [conformance notes](../assurance/ACCESSIBILITY_CONFORMANCE.md), [manual tests to do](../assurance/MANUAL_ACCESSIBILITY_TESTS.md). Automated checks find no fault on public pages. No person has tested with a screen reader.

Performance: [measurements and method](../assurance/BROWSER_PDF_REPORT.md#performance). PDF.js (4.9 MB unpacked) loads only when an editor reads a PDF. Public pages load no converter code, and the contents list is built from the saved blocks at render time.

## 11. Failure and recovery

| Failure | Behaviour | Recovery |
| --- | --- | --- |
| Refused file | Message, no draft, upload deleted | Correct the file |
| Tab closed while reading | Job waits, cleared after one hour (`Jobs::reap`) | Import again; the unfinished job is replaced |
| Worker crash or time limit (180 s) | Job failed, upload deleted | **Try again** |
| Server converter down | PDF import stops; the engine does not change silently | Repair it, or select the browser engine |
| Two people import the same file | One import, one refusal (lock on SHA-256) | None needed |
| Two people publish | One waits, up to 3 seconds, then a message | Try again |
| Crash during publication | Journal stays "started"; two current versions at most | `reconcile` on the next publication |
| Wrong publication | Old version still exists | Publish the old version again ([rollback](../operations/ROLLBACK.md)) |
| Plugin removed | Pages keep text, lose layout, history and family address | Activate again |

## 12. Deployment

```mermaid
flowchart LR
  V[Visitors] --> LB[Web server, TLS]
  ED[Editors] --> LB
  LB --> PHP[PHP 8.0+, WordPress 6.2+, plugin]
  PHP --> DB[(MySQL or MariaDB)]
  PHP --> UP[uploads, public originals]
  PHP --> PR[Private folder outside the web root]
  PHP -. optional .-> CV[Converter container, private network]
  BK[Backup] --- DB & UP & PR
```

Requirements and steps: [infrastructure](../operations/INFRASTRUCTURE_REQUIREMENTS.md), [installation](../operations/INSTALLATION.md), [staging](../operations/STAGING_DEPLOYMENT.md), [runbook](../operations/RUNBOOK.md). The browser engine needs no converter host.

## 13. Dependencies and integration

| Dependency | Use | Pinned in |
| --- | --- | --- |
| WordPress core | Everything | Header: 6.2+ |
| PDF.js 6.5.438 | PDF in the browser, bundled | `browser-converter/package-lock.json` |
| Roboto fonts | Greek and Latin text on public pages, bundled | `assets/fonts` |
| pdfplumber, pypdf, pypdfium2, Pillow, Docling | Optional server engine | `converter/constraints-*.txt` |

There is no PHP library. Integration points: the Documents post type and its taxonomies (found by `Settings`), the active theme (header and footer), WPML hooks (never exercised), filters and actions in the [architecture notes](ARCHITECTURE.md#5-extension-points).

## 14. Limitations and technical debt

| Item | Effect | Direction |
| --- | --- | --- |
| Heading detection on unseen documents: precision 0.44 and 1.00, recall 0.57 and 0.80 in the last two rounds | Editors correct headings by hand | Ask for Word files with heading styles; better authoring brings more than better guessing |
| Imports belong to any person with the import right until [PR 13](https://github.com/mahamoudaali/technical-document-plugin/pull/13) is merged | A colleague with that right can see or cancel a job | Merge PR 13 first |
| `Docx/Reader.php` has 1,544 lines | Slow to learn | Split by element (tables, notes, pictures) when next changed; 115 tests protect it |
| Rules exist twice, in JavaScript for PDF and PHP for Word | A change may need both | Shared test cases before any merge of the two |
| Built PDF.js files are in Git | Larger repository | Needed by Playground; CI checks that they match the source |
| No OCR | Scans refused | Run OCR before the import |
| Real theme, hosting, WPML not available | Not tested | Staging |
