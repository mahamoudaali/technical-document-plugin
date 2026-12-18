# Security

**Concept — threat model.** The risky input is the PDF itself (attacker-controlled bytes parsed by complex code), and the risky actors are users with too little or too much privilege. The design therefore (1) validates the file before parsing, (2) parses in a confined process, (3) never trusts the parser's output (the IR is schema-validated and every string is escaped on output), (4) authorises every action by capability, not by "being logged in", and (5) **never leaves derived or unpublished data where a URL can reach it**. The full RC2 evidence is in `SECURITY_TEST_REPORT.md`.

## Controls and the evidence for each
| Area | Control | Evidence |
|---|---|---|
| Authorisation | Capabilities `tdpub_import`, `tdpub_publish` (administrators only). Publishing without the publish capability is refused (WP-CLI included) | WP-INT SEC-1..SEC-4; SECURITY SEC-1..SEC-5 (every REST route × anonymous / subscriber / editor) |
| REST | Every route has a `permission_callback`; cookie auth requires the REST nonce | SECURITY SEC-4; E2E-ADMIN |
| CSRF | Nonce on the metabox, the authorised download and the health-report download; a valid nonce does **not** substitute for the capability | SECURITY SEC-6..SEC-10 |
| Output | Escaping at output; link schemes limited to http(s)/mailto/tel in compiled content | SECURITY SEC-11..SEC-14 |
| SQL | Every value bound with `$wpdb->prepare()`; only plugin table names (from `$wpdb->prefix`) are interpolated | SECURITY SEC-15/16; PHPCS review |
| Upload | Extension, size cap, `%PDF-` magic, polyglot/truncated/corrupt detection, encryption rejected, JavaScript/Launch/EmbeddedFile/OpenAction rejected, page cap | PYTEST preflight; SECURITY SEC-30/31 |
| Integrity | SHA-256 stored and compared; duplicate import rejected per site, **atomically** (an identical simultaneous upload cannot slip past) | WP-INT IMP-5/IMP-12; FAILURE-INJ FI-22 |
| Isolation | Converter in a separate process with `setrlimit`, wall-clock timeout; or in a container: non-root, read-only root filesystem, `cap_drop: ALL`, memory and PID limits, no egress needed after model preload | PYTEST; DOCKER D10–D22 |
| Service transport | HMAC-SHA256 over `timestamp.nonce.sha256(body)`, ±300 s window, **replay cache**; secret via the `TDPUB_SERVICE_SECRET` constant (preferred), never autoloaded when stored in the database | DOCKER D6–D9; SECURITY SEC-26..SEC-28 |
| Process arguments | Argument array, no shell; absolute interpreter path; Python run with `-s -B` | SECURITY SEC-21..SEC-23 |
| Zip handling | Result ZIP accepted only for `ir.json` and `images/img-NNNN.png`; size cap; zip-slip, backslash, nesting and bomb refused | SECURITY SEC-17..SEC-19 |
| **Private files (KI-2)** | IR, job work directories, temp files and logs live **outside the web root**; the `uploads` fallback is accepted only when a loopback HTTP probe proves the web server refuses it; otherwise **fail closed** (import/publish blocked, public site unaffected). RC1 files are migrated copy → verify → delete | HTTP-EXPOSURE 37/37 on real nginx and Apache; UPGRADE 19/19 |
| Unpublished media | Plugin-created PDFs/images of new imports go to `uploads/tdpub-media/<32 hex>/` (unguessable, no directory index); admins reach the original PDF through an authenticated download handler | HTTP-EXPOSURE; WP-RC2 MED-* |
| Multisite | Per-site tables, locks, settings and private directory; family URL only on the owning site | MULTISITE MS-1..MS-10 |
| Packaging | ZIP holds runtime files only; reproducible build; SHA-256 manifest | `tools/build.sh`, `SHA256SUMS.txt` |
| Data retention | Uninstall keeps data unless `TDPUB_REMOVE_ALL_DATA` is defined; the private directory is never deleted automatically | `uninstall.php` |

## Word (.docx) import controls (1.2.0)
**Concept.** A .docx is a ZIP archive of XML files, so the attacks are the archive's (zip bomb, path traversal) and the XML parser's (XXE, entity expansion), plus active content (macros). Word never writes a DOCTYPE, so the safest rule is to refuse it instead of parsing it carefully.
| Area | Control | Evidence |
|---|---|---|
| Type confusion | File extension and magic bytes (`%PDF-` / `PK\x03\x04`) must agree; old OLE `.doc`, text, PDF-as-docx and docx-as-pdf refused | `tests/wp/run_docx.php` DX-3i..3l, DX-76 |
| Zip bomb / size | ≤5 000 entries, ≤256 MB expanded, ratio ≤250 on entries >1 MB, ≤32 MB per XML part, bounded stream reads | m03, DX-3c |
| Path traversal | Names with `..`, `\\`, leading `/`, NUL or duplicates refused; nothing is extracted by name; relationship targets resolve inside the package only | m06, m13, m14 |
| XXE / entity expansion | `DOCTYPE`/`ENTITY` refused at upload for every XML part; `LIBXML_NONET` | m01, m02, DX-3a/3b |
| Macros | `vbaProject.bin`, macro-enabled content type and executable embeddings refused | m04, m05 |
| Unsupported format | Strict OOXML namespace and encrypted/legacy containers refused with advice | m07, m09 |
| Resource limits | ≤500 images, ≤25 MB each, ≤120 M pixels, ≤20 000 blocks; 300-deep nesting survives | m16, m17, DX-42 |
| Output | Same block compiler: escaping, link scheme allow-list (http/https/mailto/tel) | SEC suite |

## What is and is not protected (be precise)
* **Protected (access-controlled):** the IR/job/temp/log files (outside the web root), the REST and admin actions, the signed converter channel.
* **Unlisted, not access-controlled:** the *source PDF and extracted images of an unpublished document*. They must be in the WordPress Media Library, which WordPress serves as static files. RC2 puts them at an unguessable URL with no directory listing; anyone **given** the exact URL can still fetch it. If that is unacceptable, serve the uploads folder behind the web server's own authorisation.
* **Public by design:** published documents, their PDFs and images.

## Known weaknesses and accepted risks
1. **Not penetration-tested.** No third-party review and no fuzzing campaign. Active-content detection scans stream-stripped bytes for dangerous keys and inspects the parsed catalog objects; name obfuscation or content hidden in compressed object streams may evade the raw scan. Treat preflight as defence in depth; the process/container limits are the real boundary.
2. **The converter is a large native-code attack surface** (Docling, PyTorch, pdfium). The container reduces blast radius but is not a sandbox against a native-code exploit. Keep it on a segment that cannot reach internal services.
3. **The service URL is a trusted administrator setting** (SSRF by an administrator is possible by design): only `http`/`https` schemes are accepted and only users with `manage_options` can change it.
4. **`TDPUB_TESTING` constant.** WP-CLI import defines it so a file on disk can be treated as an upload. Anything able to define PHP constants already has code execution, so this is not a privilege escalation, but the name is misleading.
5. **No rate limiting** on the import endpoint beyond capability checks, size/page caps and duplicate detection.
6. **Container image CVE scan not run** (no scanner reachable); `torch`/`torchvision` CPU wheels are not auditable on PyPI. `pip-audit` of the shipped pins found no known vulnerabilities in the auditable packages.
7. A shared secret stored in the database (fallback when the constant is absent) is readable by anyone with database access; System Health warns.
8. The RC2 hardening was verified on Apache 2.4, nginx and PHP-FPM **in a test container**, not on the client production stack.

## Static analysis and supply chain (1.2.0)
Executed locally; results and triage in `SECURITY_TEST_REPORT.md`. Summary: WordPress security sniffs (escaping, nonces, capabilities, sanitising, direct file/system functions) clean; 25 "SQL not prepared" findings all reviewed = constant table names with bound values, no injection; PHP 8.0 compatibility clean (one false positive); Bandit 0 high / 0 medium / 10 low (reviewed); `pip-audit` 0 known vulnerabilities in 9 + 116 pinned packages; secrets scan clean after triage. SBOMs (CycloneDX 1.6) in `sbom/`. CI definitions are in `.github/`; both workflows (`tests`, `security`) pass on `main` on GitHub.

## Vulnerability disclosure
* Report privately through GitHub: **https://github.com/mahamoudaali/technical-document-plugin/security/advisories/new** ("Report a vulnerability" on the repository's Security tab). Only the maintainers can see it. Do not open a public issue for a vulnerability.
* Please include version, steps to reproduce and impact. Do not include real personal data.
* Intended handling targets (owner to confirm): acknowledge within 5 working days, assess and give a fix plan within 30 days, coordinated public disclosure after a fix.
* Supported version: the latest release (currently 1.2.x). RC1/RC2 packages are not supported.

## Reporting
Report vulnerabilities through the private process in the disclosure section above; ordinary bugs can use public issues.
