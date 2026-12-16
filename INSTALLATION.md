# Installation

## Requirements
| Component | Verified | Notes |
|---|---|---|
| WordPress | 7.2 (single site and multisite, SQLite) | plugin header says 6.2+; older versions were **not** tested |
| PHP | 8.3 only | header declares 8.0+; 8.0–8.2 not tested |
| Database | SQLite (via the official sqlite-database-integration plugin) | **MySQL/MariaDB was not available**; schema uses `dbDelta` and portable SQL, but this is unverified |
| Python (converter host) | 3.13 | `pdfplumber`, `pypdfium2` (see `converter/requirements.txt`) |
| Docling (optional, preferred) | 2.159, CPU PyTorch | `converter/requirements-docling.txt`; models must be pre-downloaded to run offline |
| `proc_open` | required for the local (CLI) transport | disabled on some hosts — use the HTTP transport instead |

## Install the plugin
**From the ZIP** (the same installer the Upload form uses):
```bash
wp plugin install release/technical-document-publisher.zip --activate
```
or *Plugins → Add New → Upload Plugin*. (The Upload form itself was not driven in testing; the WP-CLI path was, on a clean single site and a clean multisite.)

On a multisite, **activate per site** (the plugin is not network-activated by design: each site has its own tables, lifecycle and settings).

Activation creates three tables per site (`{prefix}tdpub_jobs`, `_audit`, `_locks`) and grants the capabilities `tdpub_import` and `tdpub_publish` to administrators.

## Install the converter
Pick one transport (Settings → Technical Documents → Transport):

### A. Local process (default)
```bash
python3 -m venv /opt/tdp-convert && /opt/tdp-convert/bin/pip install -r technical-document-publisher/converter/requirements.txt
# optional, preferred engine:
/opt/tdp-convert/bin/pip install -r technical-document-publisher/converter/requirements-docling.txt
```
Set **Python binary** to `/opt/tdp-convert/bin/python`. Check with `wp tdpub health`.
Memory: Docling needs a generous address-space limit (default `--memory-mb 12288`). With too small a limit it would drop pages; the converter now **detects this and either falls back to the native engine (auto) or fails (explicit)** — it never produces a silent partial draft.

### B. HTTP service (isolated host or container)
`converter/Dockerfile` and `docker-compose.yml` are provided **but were never built or run** (no Docker daemon was available). Define the shared secret in `wp-config.php`, not in the database:
```php
define( 'TDPUB_SERVICE_SECRET', '<long random string>' );
```

## Documents post type
The plugin **discovers** a Documents post type (`document`, `documents`, `tdp_document`, `tdp-document`) or uses the one chosen in settings / the `tdpub_cpt` filter. If none exists you get an admin warning and no import page. The production CPT, its taxonomies and its meta are unknown to this project: confirm them first (see `HANDOVER.md`).

## Verify the installation
```bash
wp tdpub health
wp tdpub import some.pdf --user=<admin>      # creates an unpublished draft
```
Then open the draft, review the *Technical document* box (conversion review, removed items), and publish.
