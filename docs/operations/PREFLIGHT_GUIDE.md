# Preflight guide — System Health (RC2)

Run this **before** the first import on any environment, and again after every change to PHP, the web server, the database, the converter or the WordPress configuration. It answers one question: *is it safe to import and publish here?*

## Concept: why a health check, and why it blocks only some things

A conversion pipeline has many independent things that must all be true: the right PHP functions exist, the database has the plugin's tables, the private folder really is private, the converter can be started, the shared secret matches. If one is false the failure normally appears **late and far away** from its cause (for example a half-converted draft). A preflight moves the failure to **the earliest moment**, with a name and a remedy.

The check never blocks ordinary page requests. It blocks exactly four things, and only when they are in the `FAIL` state, because proceeding would be *unsafe*, not merely inconvenient:

| Blocking check | Why proceeding would be unsafe |
|---|---|
| `db_tables` | Jobs, audit trail and locks cannot be written: a publication could not be journalled or recovered |
| `db_lock` | The atomic publication lock does not work: two publishers could both succeed |
| `cpt` | There is no Documents post type to write into |
| `private_storage` | Converted text (the IR) and unpublished PDFs would be web-reachable (KI-2). The plugin **fails closed** |

Everything else is advisory (`WARNING`) or informational.

## Status vocabulary

| Status | Meaning |
|---|---|
| `PASS` | Checked now, as expected |
| `WARNING` | Works, but a risk or a degraded mode is present (for example the secret is stored in the database instead of `wp-config.php`) |
| `FAIL` | Broken. The remedy column says what to do. Blocking checks stop import/publish |
| `UNVERIFIED` | The plugin could not decide from where it runs (for example the signed-HTTP check when the transport is CLI). Never counted as PASS |

## Where to run it

* **wp-admin:** Settings → **Tech Docs Health**. The page runs every check live each time it loads (reload to re-run) and offers *Download sanitised report (JSON)*.
* **WP-CLI:** `wp tdpub system_health [--format=table|json] [--report=<file>]`. The exit code is **1 when any check is FAIL**, 0 otherwise, so it can gate a deployment pipeline.
* Run it **in the web server context as well**, not only from the CLI. PHP-FPM, Apache and the CLI can differ in `PATH`, user, `open_basedir`, `disable_functions` and memory limits. The wp-admin page runs in the web context; the CLI does not. (RC2 found a real defect of exactly this kind: under PHP-FPM a bare `python3` resolved differently from the CLI. The interpreter path is now resolved to an absolute path.)

## What is checked

| Group | Check | What it verifies | Typical remedy |
|---|---|---|---|
| Platform | WordPress version | ≥ 6.2 | Upgrade WordPress |
| | PHP version | ≥ 8.0 | Upgrade PHP |
| | PHP extensions | json, mbstring, zip, fileinfo, hash, dom, curl | Install the extension |
| | Required functions | `proc_open`, `random_bytes`, `hash_hmac` | Remove from `disable_functions`, or use the HTTP transport (`proc_open` is then not needed) |
| | PHP memory limit | ≥ 128 MB (web/cron context) | Raise `memory_limit` to 256M for large documents |
| | Maximum execution time | informational (conversion is a background job) | — |
| Database | Engine | MySQL / MariaDB / SQLite recognised | — |
| | Plugin tables | `jobs`, `audit`, `locks` exist **(blocking)** | Deactivate and reactivate, or `wp tdpub health` |
| | Schema version | installed = expected | Reactivate to run the additive migration |
| | Character set | `utf8mb4` (complete Greek/Unicode) | Convert the tables |
| | Publication lock | acquire + release works **(blocking)** | Check DB write privileges |
| Storage | Private storage | outside the web root, or a loopback probe proves denial **(blocking)** | Define `TDPUB_PRIVATE_DIR` (see below) |
| | Uploads writable | — | Fix permissions |
| | Free disk | warns when low (large PDFs need ≈ 20× their size while converting) | Free space |
| | RC1 private files | legacy files awaiting migration | `wp tdpub migrate_private` |
| Background jobs | Abandoned jobs | jobs stuck `running` beyond the reaper window | They are requeued automatically; investigate the log |
| | Queue backlog | counts by status | — |
| | WP-Cron | enabled or not (jobs can also run from the admin screen or WP-CLI) | Enable cron or run `wp tdpub run_jobs` from a system cron |
| Converter | Transport | `cli` or signed `http` | — |
| | Converter executable / service | the interpreter resolves and reports its version; for HTTP: `GET /v1/health` | Fix `python_bin` or the service URL |
| | Signed request + authentication | a signed non-PDF request must be answered 401-vs-422 correctly, proving the secret matches **without sending any document** | Align the shared secret on both sides |
| | Engines | native / Docling present, selected engine | Preload the Docling models |
| | Memory available to the converter | measured available memory vs. observed peak | Raise the container limit |
| Content model | Target post type | Documents CPT found **(blocking)** | Set the post type in Settings |
| | Block editor | the CPT has editor support and `show_in_rest` | Enable on the CPT |
| | Post type public | — | — |
| | Permalinks | pretty permalinks | Settings → Permalinks |
| | URL collisions | nothing else answers `/document-family/` | Change the family base in Settings |
| Environment | Multisite | detected | Per-site tables and per-site private directory are automatic |
| | WPML | present or not. Language relations are only exercised when present | — |
| | Known conflicts | plugins known to disable the REST API | Allow the `tdpub/v1` namespace |
| | REST API | the plugin namespace is registered | — |
| | Object cache | informational | — |

On a clean MariaDB WordPress 7.2 install from the RC2 ZIP, the live run reports 32 checks, all `PASS` (evidence: `tests/wp/run_rc2.php` HLT-*, `final_matrix.sh`).

## The private storage requirement (KI-2) in practice

The plugin stores the converter's intermediate result (the IR: the full text of every imported document, including **unpublished** ones), job work directories and logs in a **private directory**. Resolution order:

1. `define( 'TDPUB_PRIVATE_DIR', '/var/tdpub-private' );` in `wp-config.php` (or the `tdpub_private_dir` filter). Must be **outside every web-served directory**, owned by the PHP user, mode `0700`. **Recommended.**
2. Default: `dirname( ABSPATH ) . '/tdpub-private/site-<blog>-<hash>'` — one level above the WordPress root. Works on most hosts when the parent directory is writable.
3. Last resort: a folder inside `wp-content/uploads`, accepted **only if a loopback HTTP probe proves the web server refuses it** (401/403/404). Apache with `.htaccess` honoured passes; **nginx never does** (it ignores `.htaccess`), so on nginx this fallback is refused and import is blocked until option 1 or 2 is available.
4. Otherwise: **fail closed** — `PRIVATE_STORAGE_UNSAFE`, import and publish are blocked, ordinary page requests are unaffected.

Uploaded Word and PDF files stay in private storage until a document that uses them is published, and return there when it is withdrawn, trashed or deleted. Their media records are private in the meantime. Pictures taken from a draft stay in an unguessable uploads folder so that the editor can show them: they are not listed, but anyone given the exact address can open one. Files chosen from the Media Library are left where they were. If that is not acceptable for a given class of document, protect the uploads folder in the web server.

## The sanitised report

*Download sanitised report (JSON)* writes JSON containing check ids, statuses, versions and remedies. It never contains: the shared secret or any credentials, cookies, nonces, URLs, document titles or text, absolute filesystem paths, e-mail or IP addresses. This is asserted by `tests/e2e/admin_a11y.js` (valid JSON, no secret/password/nonce/cookie/path patterns) and `tests/security/run.php` SEC-26. Attach it to a support request instead of screenshots.

## Preflight checklist for a new environment

1. Install and activate the RC2 ZIP.
2. `wp tdpub system_health --format=table` — resolve every `FAIL`, read every `WARNING`.
3. Open Settings → Tech Docs Health in the browser (web context) — expect the same result.
4. For the HTTP transport: confirm *Signed request + authentication* is `PASS`.
5. Import the sample PDF and publish it on a **staging** copy before touching production.
6. Download the sanitised report and file it with the change record.
