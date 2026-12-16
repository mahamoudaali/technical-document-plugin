# Security

**Concept — threat model.** The risky input is the PDF itself (attacker-controlled bytes parsed by complex code), and the risky actors are users with too little or too much privilege. The design therefore (1) validates the file before parsing, (2) parses in a confined process, (3) never trusts the parser's output (the IR is schema-validated and every string is escaped on output), and (4) authorises every action by capability, not by "being logged in".

## Controls and the evidence for each
| Area | Control | Evidence |
|---|---|---|
| Authorisation | Capabilities `tdpub_import`, `tdpub_publish` (granted to administrators only). Publishing by a user without the publish capability is downgraded to *pending* (WP-CLI included) | WP-INT SEC-1..SEC-4; defect SEC-6 found and fixed |
| REST | Every route has a `permission_callback`; cookie auth requires the REST nonce | E2E-ADMIN: anonymous and cookie-without-nonce denied; valid nonce reaches handler |
| CSRF | Metabox save verifies a nonce | WP-INT SEC-7 |
| Output | Escaping at output (`esc_html`, `esc_url`, `esc_attr`); link schemes limited to http(s)/mailto/tel in compiled content | WP-INT SEC-8 (one payload class) |
| Upload | Extension, size cap, `%PDF-` magic, polyglot/truncated/corrupt detection, encryption rejected, JavaScript/Launch/EmbeddedFile/OpenAction rejected, page cap | PYTEST preflight; WP-INT invalid-input suite; E2E-ADMIN invalid upload |
| Integrity | SHA-256 stored and compared; duplicate import rejected per site | WP-INT IMP-5, IMP-12 |
| Isolation | Converter in a separate process with `setrlimit` (address space, CPU, file size, files), wall-clock timeout, killed on timeout | WP-INT FAIL-2; PYTEST |
| Service transport | HMAC-SHA256 over method/path/timestamp/body, bounded timestamp window, replay rejection; secret via `TDPUB_SERVICE_SECRET` constant preferred | PYTEST HTTP tests |
| Process arguments | The converter is started with an argument array (no shell); Python is run with `-s -B` | code |
| Zip handling | The converter's result ZIP is accepted only for `ir.json` and `images/img-NNNN.png`, with a total size cap (zip-slip and zip-bomb guard) | code (`ConverterClient`) |
| Public requests | No PDF processing on public requests; conversion runs only from cron, authenticated REST, or WP-CLI | **inspection only** |
| Multisite | Per-site tables, locks, settings; family URL only on the owning site | MS-1..MS-7 |
| Packaging | ZIP holds runtime files only: no fixtures, tests, caches, `.env`, keys | build check |
| Data retention | Uninstall keeps data unless `TDPUB_REMOVE_ALL_DATA` is defined | `uninstall.php` (not executed) |

## Known weaknesses and accepted risks
1. **Not penetration-tested.** No third-party review, no fuzzing campaign. Active-content detection is a raw-byte scan for dangerous keys (`/Launch`, `/JavaScript`, `/JS`, `/EmbeddedFile`, `/RichMedia`, `/XFA`, `/SubmitForm`, `/ImportData`) plus a structural check of the JavaScript name tree and the catalog `/OpenAction`. It does **not** walk every annotation or page action, and name-obfuscation (`#`-escapes) or content hidden in compressed object streams may evade the raw scan. Treat preflight as defence in depth; the process limits are the real boundary.
2. **Docker/container isolation never ran** (no daemon). Until the HTTP-service deployment is built and reviewed, isolation = OS process limits only; the CLI worker runs as the web server's user.
3. **`TDPUB_TESTING` constant.** WP-CLI import defines it so a file on disk can be treated as an upload (`is_uploaded_file` would otherwise fail). Anything able to define PHP constants already has code execution, so this is not a privilege escalation, but the name is misleading.
4. **XSS testing covered one payload class** in stored metadata; the block content is produced by the plugin from validated IR, not from raw HTML.
5. **No rate limiting** on the import endpoint beyond capability checks, size/page caps and duplicate detection.
6. **MySQL behaviour unverified** (all executed on SQLite): lock and schema SQL are portable by construction, not by test.
7. Docling and its Python dependencies are third-party code with their own vulnerability history. Pin and scan them in the deployment image; models must be vendored for offline operation.
8. A shared secret stored in the database (fallback when the constant is absent) is readable by anyone with database access.

## Reporting
Raise issues with the client technical owner named in `HANDOVER.md` (the contact is not known to this project).
