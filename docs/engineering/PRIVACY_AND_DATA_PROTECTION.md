# Privacy and data protection (GDPR) — information for the controller

**This is technical information about what the software does, not legal advice, and not a DPIA.** The deploying organisation is the *controller*; it must decide the legal basis, retention and whether a DPIA (Art. 35) is needed. **Nothing here has been reviewed by a data-protection officer.**

**Concept.** Personal data is anything about an identifiable person. This plugin handles two kinds: (1) data about *staff users* (who imported or published something) and (2) whatever personal data happens to be *inside the documents* that are uploaded. It does not collect data about website visitors.

## Data inventory (from the code)
| Data | Where | Why | Retention |
|---|---|---|---|
| WordPress user ID of the importing/publishing user | `{prefix}tdpub_audit.user_id`, `…_jobs.user_id`, post author | Accountability / audit trail | Kept until the tables are dropped; no automatic expiry |
| Audit events (type, post, family, language, job, checksums, outcome) | `{prefix}tdpub_audit` | Audit trail of imports/publication | As above |
| Source document (.docx / .pdf) and extracted images | WordPress Media Library | Original-document download; preserved version history | Until the document/attachment is deleted by an editor |
| Document text | Post content | The published document | As editorial policy |
| Structured conversion record (IR JSON) incl. text | Private directory outside web root | Troubleshooting | Until an administrator removes the files; **no automatic expiry** |
| Conversion working files | Private directory | Conversion | Deleted after each job; stale ones removed by garbage collection |
| Shared converter secret | wp-config constant (preferred) or option (not autoloaded) | Authenticate to the optional PDF service | Until changed |

**Not collected:** IP addresses, user-agent strings, cookies, analytics, tracking, visitor data. The audit log stores a user ID, not a name or e-mail.

## Transfers and processors
* Word conversion runs **inside PHP on the same server**. PDF conversion runs in the browser of the person importing the file, on the same server, or on a converter service **you configure**. The browser engine loads all its files from your site and returns the result only to your site; the plugin makes **no other outbound request** (the only others are a loopback self-test and the converter health check). **No third-party AI or cloud service is used**; document text is not sent outside your infrastructure unless you place the converter service elsewhere. If you do, that host is a processor/sub-processor and may be a third-country transfer — your decision.
* Documents may contain personal data (names, contact details). Uploaded Word and PDF files stay in private storage until a document that uses them is published, and return there when it is withdrawn, trashed or deleted. Their media records are private in the meantime. Pictures taken from a draft stay in an unguessable uploads folder so that the editor can show them: they are not listed, but anyone given the exact address can open one. Files chosen from the Media Library are left where they were. Private storage now holds these files: cover it in backup, retention and erasure procedures.

## Rights and erasure
* Erasing a document: delete the post and its attachments in WordPress. The private IR JSON for that job (`ir/job-<id>.json`) is **not** deleted automatically — delete it, or remove the folder; the audit log keeps the user ID and checksums (no text).
* Uninstall keeps all data by default. Defining `TDPUB_REMOVE_ALL_DATA` in `wp-config.php` before deleting the plugin drops the plugin tables and options (posts/attachments/private files are never deleted by the plugin).
* WordPress's own personal-data export/erasure tools are **not** extended by this plugin (the audit log is not registered with them). *Gap — open item for the owner.*

## Security of processing (Art. 32) — measures implemented
Role-based access (two capabilities), nonces, escaping, prepared SQL, private storage outside the web root with fail-closed behaviour, signed converter requests, hostile-file defences, audit log. Evidence: SECURITY.md, SECURITY_TEST_REPORT.md. Not implemented: encryption at rest of the private files (rely on disk/volume encryption), automatic retention limits, privacy-notice text.

## Open items for the controller
1. Legal basis, retention periods and a retention job for IR files and the audit log.
2. Whether a DPIA is required for the documents you will process.
3. Registering the audit log with WordPress privacy export/erase hooks, if staff data-subject requests apply.
4. Hosting location and any processor agreement if the converter runs off-site.

## Fonts on the public page
The template uses Roboto, **bundled inside the plugin** (see `THIRD_PARTY_NOTICES.md`). The public document page therefore loads its fonts from your own server and sends no request, and no visitor IP address, to a third-party font service. Your theme may still load its own fonts; that is outside this plugin.
