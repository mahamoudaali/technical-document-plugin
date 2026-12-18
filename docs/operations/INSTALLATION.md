# Installation

For Word-only publishing, skip Python and the converter service. Configure protected storage and run the health checks before importing. The historical matrix below describes RC2. Revalidate it for each target site.

## Requirements
| Component | Verified in RC2 | Notes |
|---|---|---|
| WordPress | 6.2, 6.4.1, 6.5, 6.9, 7.2 (single site; multisite on 7.2) | 6.2 is the declared minimum and was executed. See `COMPATIBILITY_MATRIX.md` |
| PHP | 8.0.30, 8.1.34, 8.2.36, 8.3.6, 8.4.28 | Over the signed HTTP transport with the native engine for 8.0/8.1/8.2/8.4; 8.3 with every engine and transport. No deprecation notices in `debug.log` |
| Database | MySQL 8.0.46, MariaDB 10.11.14, SQLite (official sqlite-database-integration) | Lifecycle, concurrency and failure-injection suites on MariaDB; full regression on MySQL and MariaDB |
| Web server | Apache 2.4 (event MPM + PHP-FPM), nginx + PHP-FPM, PHP built-in server (tests only) | The private-file protection was verified over **real HTTP** on nginx and Apache |
| Python (converter host) | 3.13 | `pdfplumber`, `pypdfium2` (see `converter/requirements.txt`; exact pins in `constraints-*.txt`) |
| Docling (optional, preferred) | 2.159, CPU PyTorch | `converter/requirements-docling.txt`; models must be pre-downloaded to run offline |
| `proc_open` | required for the local (CLI) transport | disabled on some hosts — use the HTTP transport instead |
| Private directory | **required, outside the web root** | `TDPUB_PRIVATE_DIR` (recommended). See below and `PREFLIGHT_GUIDE.md` |

Not verified: WPML, Stackable, the real government theme, the real client hosting stack.

## Install the plugin
**From the ZIP** (the same installer the Upload form uses):
```bash
bash tools/build.sh
wp plugin install dist/technical-document-publisher.zip --activate
```
or *Plugins → Add New → Upload Plugin*. (The Upload form itself was not driven in testing; the WP-CLI path was, on a clean single site and a clean multisite.)

On a multisite, **activate per site** (the plugin is not network-activated by design: each site has its own tables, lifecycle and settings).

Activation creates three tables per site (`{prefix}tdpub_jobs`, `_audit`, `_locks`) and grants the capabilities `tdpub_import` and `tdpub_publish` to administrators.

## Prepare private storage (do this first)
The plugin keeps the converter's intermediate text (the IR — it includes the text of **unpublished** documents), job directories and logs in a private directory that **must not be reachable by URL**. Create one outside the web root, owned by the PHP user, mode `0700`, and tell the plugin about it in `wp-config.php`:
```bash
install -d -m 0700 -o www-data -g www-data /var/lib/tdpub-private
```
```php
define( 'TDPUB_PRIVATE_DIR', '/var/lib/tdpub-private' );
```
Without the constant the plugin tries `dirname( ABSPATH ) . '/tdpub-private/site-<id>-<hash>'`; if that is not possible it will only use a folder under `uploads` when a loopback HTTP probe **proves** the web server refuses it (never true on nginx). If no safe location exists, **import and publish are blocked** (the public site is unaffected) and System Health says why. Details: `PREFLIGHT_GUIDE.md`.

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
`converter/Dockerfile` and `docker-compose.yml` were **built and run for real in RC2** (25 checks: health, signed conversion, replay/expiry rejection, offline operation with preloaded models, read-only root filesystem, non-root, memory/PID limits, graceful shutdown). Build and start:
```bash
cd converter
docker build -t tdp-convert:rc2 .            # downloads the Docling models at build time; the build FAILS if any step fails
export TDP_CONVERTER_SECRET='<at least 24 random characters>'
docker compose up -d                           # healthcheck: GET /v1/health
```
Behind a corporate proxy that re-signs TLS, pass the CA with a BuildKit secret (`--secret id=cabundle,src=ca.pem`) and `--build-arg HTTPS_PROXY=…`; no secret is stored in the image. The container does **not** need outbound network access at run time (`--network none` was tested).

In WordPress set Transport = HTTP, the service URL (use https or a private network), and define the secret in `wp-config.php`, not in the database:
```php
define( 'TDPUB_SERVICE_SECRET', '<the same long random string>' );
```
Upgrade the **service before the plugin** (see `UPGRADE_AND_ROLLBACK.md`). Stopping the container waits up to 130 s for running conversions (`stop_grace_period`).

## Documents post type
The plugin **discovers** a Documents post type (`document`, `documents`, `tdp_document`, `tdp-document`) or uses the one chosen in settings / the `tdpub_cpt` filter. If none exists you get an admin warning and no import page. The production CPT, its taxonomies and its meta are unknown to this project: confirm them first (see `HANDOVER.md`).

## Verify the installation
```bash
wp tdpub system_health --format=table   # RC2 preflight: must have no FAIL
wp tdpub import some.pdf --user=<admin>      # creates an unpublished draft
```
Then open the draft, review the *Technical document* box (conversion review, removed items), and publish.
