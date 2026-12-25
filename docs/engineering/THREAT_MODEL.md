# Threat model

**Concept.** List what you protect (assets), who could attack (actors), where untrusted data enters (trust boundaries), then ask for each: spoofing, tampering, repudiation, information disclosure, denial of service, elevation of privilege (STRIDE).

**Assets:** published documents and their integrity; unpublished drafts and source files; the audit log; the server (the converter and PHP run on it); the converter secret.
**Actors:** anonymous visitor; low-privilege WordPress user; malicious/careless importer (has the import capability); attacker who controls an uploaded file; network attacker between WordPress and a remote converter.
**Trust boundaries:** (1) browser → REST/admin; (2) uploaded bytes → reader/converter (**the main one**); (3) PHP → converter process/service; (4) plugin → private storage; (5) WordPress → front end.

| # | Threat | Mitigation | Residual risk |
|---|---|---|---|
| T1 | Visitor reads unpublished content (S/I) | IR/temp and uploaded source files in private storage, fail closed; private media records; authenticated download | Pictures of unpublished documents are reachable if their URL leaks |
| T2 | Low-privilege user imports/publishes (E) | Capabilities, REST permission callbacks and nonces on every route | Admins can do both by design |
| T3 | Hostile .docx: zip bomb, traversal, XXE, macros (D/T/I/E) | See SECURITY.md Word table; refusal at upload; limits; no extraction by name | Unknown parser bugs in PHP zip/libxml |
| T4 | Hostile PDF (D/E) | Preflight, process limits, container, no shell | Native parser exploit in Docling/pdfium; run converter isolated |
| T5 | Stored XSS through document text/links/alt text (T/E) | Escaping, link-scheme allow-list, core blocks only | Editors with `unfiltered_html` can add anything by design |
| T6 | Forged/replayed converter request (S/T) | HMAC + timestamp + nonce + replay cache; https or private network only | Secret in DB if no constant (warned) |
| T7 | Content silently altered or lost in conversion (T) | Independent completeness check, review flags, no-draft below 99.5 %, original file kept, SHA-256 | Visual/semantic errors that preserve the characters (e.g. wrong reading order) need human review |
| T8 | Denial of service by repeated large imports (D) | Size/page/entry caps, timeouts, background jobs, duplicate lock | No rate limiting beyond capability (accepted) |
| T9 | Deleting history / repudiation (R) | Audit log with user ID, immutable family/versions, superseded not deleted | Database admins can alter rows |
| T10 | Supply chain (T) | Pinned constraints, pip-audit, SBOM, no PHP dependencies | Wheels not on PyPI advisories; CI runs on GitHub (see Actions tab) |
| T11 | Forged or broken result from the browser engine (S/T/E) | Job bound to user, one-time token, nonce and SHA-256 of the stored original; one submission per job; `IrSanitizer` rebuilds the IR from known fields, types and limits; markup never accepted; wording of errors and flags comes from the server | An authorised editor can submit text that differs from the PDF. The same person could type it into the editor. Review before publication remains the control |
| T12 | Hostile PDF attacks the editor's browser (E/D) | PHP refuses scripts, launch actions, attachments and XFA before PDF.js opens the file; PDF.js runs in a dedicated worker, without scripting support and `eval`; page, text, picture and time limits | Unknown flaw in PDF.js or the browser. Keep PDF.js current |
