# Staging deployment — RC1

**Audience:** client infrastructure administrator. **Scope:** a *staging* environment only. Do not run these steps on production. Status of the PBI: PARTIALLY COMPLETE; staging UAT (`UAT_PLAN.md`) follows this document.

Legend: **[V]** executed successfully in the development environment · **[R]** recommended, not executed · **[U]** unverified or known to need confirmation. Requirement sizes and measured figures: `INFRASTRUCTURE_REQUIREMENTS.md`.

## 0. Before you start
- [ ] You hold the RC1 package and have verified it (§2).
- [ ] You can take a full backup/snapshot of staging (database + `wp-content/uploads`). **Take it now.**
- [ ] Decisions in `INFRASTRUCTURE_REQUIREMENTS.md` §7 items 1–3 are made (transport, host, engine policy).
- [ ] Known issues read: **KI-1** (Dockerfile cannot start as written → §6.3), **KI-2** (private folder protected only by `.htaccess` → §8.4).

## 1. Prerequisites
| Requirement | Verified [V] | Recommended / unverified |
|---|---|---|
| WordPress | 7.2 (single site, multisite, classic and block theme) | header says 6.2+ [U below 7.2] |
| PHP | 8.3 | header says 8.0+ [U on 8.0–8.2]; `proc_open` enabled for the CLI transport; `upload_max_filesize` and `post_max_size` ≥ 50 MB [R] |
| Database | SQLite only | **MySQL/MariaDB [U]** — UAT-16 |
| WP-CLI | used for all verified install steps | strongly recommended [R] |
| Python (CLI transport / bare service) | 3.13 | any current Python 3 [U]; Docker image uses 3.12 [U] |
| Docker (HTTP transport in a container) | — | engine + compose v2 [U]; never run here |
| OS | Linux | systemd for the service unit [R] |
| Permissions | see `INFRASTRUCTURE_REQUIREMENTS.md` §5 | |

## 2. Verify the package
```bash
unzip Technical-Document-Publisher-RC1.zip && cd Technical-Document-Publisher-RC1
sha256sum -c SHA256SUMS.txt            # every line must say OK            [V]
cat SOURCE_COMMIT.txt                  # the verified source commit
```
Stop if any line fails.

## 3. Converter — choose ONE transport
Decision guide: **A (CLI)** is the simplest (converter runs as the web user on the WordPress host; [V]). **B (signed HTTP)** isolates the converter on its own host/container (recommended for staging/production [R]).

### 3A. CLI transport (local process) [V]
```bash
sudo mkdir -p /opt/tdp-convert && sudo python3 -m venv /opt/tdp-convert/venv
sudo /opt/tdp-convert/venv/bin/pip install -r converter/requirements.txt            # native engine [V: clean venv converts EN/GR]
# preferred engine (adds ~1.6 GB):
sudo /opt/tdp-convert/venv/bin/pip install -r converter/requirements-docling.txt \
     --extra-index-url https://download.pytorch.org/whl/cpu                            # [V with the tested versions]
```
Install the converter code where the plugin expects it — it ships **inside the plugin** (`<plugin>/converter`); no separate copy is needed. Make sure the web user can execute `/opt/tdp-convert/venv/bin/python` and read the plugin directory. Pre-download the Docling models **once** while the host has internet, as the web user, so they are cached for offline use:
```bash
sudo -u www-data env HF_HOME=/var/cache/tdp-hf /opt/tdp-convert/venv/bin/python -c \
  "from docling.utils.model_downloader import download_models; download_models()"       # [U as written; the cache mechanism was verified with the default cache]
```
Then set the worker environment (e.g. in PHP-FPM pool `env[...]` or the system environment): `HF_HOME=/var/cache/tdp-hf`, `HF_HUB_OFFLINE=1`. Offline operation with cached models was **[V]** (100% coverage with `HF_HUB_OFFLINE=1` and no reachable network).

Plugin settings (after §7): *Transport* = Local process (CLI); *Python binary (CLI)* = `/opt/tdp-convert/venv/bin/python`; *Engine* = `auto`.

### 3B. Signed HTTP transport
Pick a way to run the service (§6) and then set in `wp-config.php` (above "That's all, stop editing"):
```php
define( 'TDPUB_SERVICE_SECRET', '<same value as TDP_CONVERTER_SECRET, ≥ 24 chars>' );
```
Generate the secret: `openssl rand -hex 32`. Never put it in the database or in version control. Plugin settings: *Transport* = HTTP service; *Service URL (HTTP)* = `http://<converter-host>:8765/`.

## 4. Resources and limits (summary)
Measured peak **physical** memory 1.6–2.5 GB (Docling) — **not** the 12 GB virtual ceiling. Do not lower the virtual limit below 6 GB. Give the converter ≥ 2 vCPU and a 6 GB container limit; first Docling run after start-up takes ≈ 1 min. Timeouts: 600 s (CLI) / 900 s (service). Full table and the virtual-vs-physical explanation: `INFRASTRUCTURE_REQUIREMENTS.md` §1–2.

## 5. Network and firewall (summary)
- WordPress → converter: TCP 8765, internal only (HTTP transport).
- Converter → Internet: **deny** at runtime (models cached). Allow only at build time: PyPI, `download.pytorch.org`, Hugging Face.
- Bind the service to loopback/private IP; never publish 8765 publicly.
- Time sync (NTP) on both hosts.

## 6. Running the HTTP service (transport B)
### 6.1 Bare service under systemd [command V; unit file U]
Run as an unprivileged service account with no access to WordPress files.
```ini
# /etc/systemd/system/tdp-convert.service
[Unit]
Description=client PDF conversion service
After=network.target
[Service]
User=tdp-convert
WorkingDirectory=/opt/tdp/converter
Environment=PYTHONUNBUFFERED=1 HF_HOME=/opt/models HF_HUB_OFFLINE=1
Environment=TDP_BIND=127.0.0.1 TDP_PORT=8765 TDP_CONCURRENCY=2 TDP_TIMEOUT=900
EnvironmentFile=/etc/tdp-convert.env          # contains: TDP_CONVERTER_SECRET=<secret>   (chmod 600, root-owned)
ExecStart=/opt/tdp-convert/venv/bin/python -s -B -m tdp_convert.server
Restart=on-failure
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=strict
ProtectHome=yes
MemoryMax=6G
[Install]
WantedBy=multi-user.target
```
Copy `converter/tdp_convert` to `/opt/tdp/converter/tdp_convert`. The `ExecStart` command line (without systemd) was run here: health returned 200 and an unsigned convert returned 401 **[V]**. Do **not** add `-I` (see KI-1).
### 6.2 Check
```bash
curl -s http://127.0.0.1:8765/v1/health          # {"ok": true, "status": {... "docling": "2.159.0" ...}}   [V]
curl -s -o /dev/null -w "%{http_code}\n" -X POST --data-binary @some.pdf http://127.0.0.1:8765/v1/convert   # must print 401  [V]
```
### 6.3 Docker [U — no daemon was available; KI-1 reproduced outside Docker]
**KI-1:** `converter/Dockerfile` ends with `CMD ["python", "-I", "-m", "tdp_convert.server"]`. `-I` (isolated mode) removes the working directory from the import path and the image does not install the package, so the container exits with `No module named 'tdp_convert'`. RC1 does not change source; use an override that drops `-I`:
```yaml
# converter/docker-compose.override.yml   (create next to docker-compose.yml)
services:
  tdp-convert:
    command: ["python", "-s", "-B", "-m", "tdp_convert.server"]
```
Also note: the Dockerfile ends the model download with `|| true`, so a failed download will not stop the build; and it installs Tesseract (not needed). Build and verify models are baked in:
```bash
cd converter
docker build -t tdp-convert:1.0.0 .
docker run --rm --network none --entrypoint python tdp-convert:1.0.0 -c "import docling; print(docling.__version__)"
export TDP_CONVERTER_SECRET=$(openssl rand -hex 32)       # store it for wp-config.php
docker compose up -d && docker compose ps                    # expect "healthy"
curl -s http://127.0.0.1:8765/v1/health
```
Convert a real PDF with `--network none`-equivalent egress denial (UAT-03). Record the result; if the image build or start fails, report it — do not patch ad hoc.

## 7. WordPress plugin installation
Take the snapshot (§0). Then **either**:
```bash
wp plugin install plugin/technical-document-publisher.zip --activate         # [V on clean single + multisite]
```
**or** *Plugins → Add New → Upload Plugin* (UAT-02 verifies this path [U]). On **multisite**, activate **per site** (§10).
Confirm: `wp plugin list | grep tdp` → active 1.0.0; `wp db query "SHOW TABLES LIKE '%tdpub%'"` → three tables per site; `wp cap list administrator | grep tdp` → two capabilities.

## 8. Configuration
### 8.1 Documents CPT and taxonomies [U on the real site]
The plugin auto-detects a post type named `document`, `documents`, `tdp_document` or `tdp-document` [V]. If the real slug differs, set it: *Settings → Technical Documents → Documents post type slug*, or in code `add_filter( 'tdpub_cpt', fn() => 'your_cpt' );` in a must-use plugin. Select the category and classification taxonomies in the same screen. If no CPT is found, a warning appears and no import page is registered [V].
### 8.2 Settings
*Engine* `auto` · *Max PDF size (MB)* 50 · *Max pages* 300 · *Conversion timeout (seconds)* 600 · *Max attempts* 3 · *TOC first/last heading level* 2–4 · *Stable document URL base* `document-family`. **Set the URL base before the first publication and never change it afterwards** — it changes every authoritative URL (the settings screen says so too); after any change run `wp rewrite flush`.
### 8.3 Cron
Ensure WP-Cron runs, or add `* * * * * www-data cd /var/www/html && wp cron event run --due-now >/dev/null 2>&1` [R].
### 8.4 Web-server rule (KI-2) — **required on nginx**
```nginx
location ^~ /wp-content/uploads/tdpub-private/ { deny all; return 403; }
```
(multisite: `location ~* /tdpub-private/ { deny all; }`). Apache honours the plugin's `.htaccess` [R, not tested on Apache].

## 9. WPML configuration [U — never executed]
1. WPML → Settings → Post Type Translation: set the Documents CPT to *Translatable* (or *Not translatable* if Greek and English documents are independent — decide first, `INFRASTRUCTURE_REQUIREMENTS.md` §7.4).
2. Default language English, secondary Greek. Confirm language URL format (directory/parameter/domain).
3. Import the English document, then import the Greek document as a **new document** (family isolation is by language) or via the *Target* selector. Check WPML → Translation Management for the language of each post.
4. Check `hreflang`, the language switcher, and that each language's `/document-family/<slug>/` URL resolves (WPML may rewrite permalinks; record any adjustment).
5. Publish new versions in both languages; confirm each supersedes only its own language. The plugin calls `wpml_element_language_code` and `wpml_set_element_language_details` when WPML is active.
Full test: UAT-14.

## 10. Multisite configuration [V]
- Install the ZIP once at network level (*Network Admin → Plugins → Upload*, or `wp plugin install … ` without `--activate`), then **activate on each subsite** that will publish documents: `wp --url=https://site.example/sub plugin activate technical-document-publisher`.
- Do **not** network-activate: each site gets its own tables, lifecycle, settings and family URLs. Verified on a 3-site subdirectory network (7/7 isolation checks). Subdomain networks and domain mapping were not tested [U].
- Set the converter secret once in `wp-config.php` (shared) and the settings per site.

## 11. Health checks
```bash
wp tdpub health                                   # {"converter":"1.0.0","ir_schema":"1.0","docling":"2.159.0","native":true,...}
wp option get tdpub_settings --format=json
# after the first import, an anonymous request to the private IR file must be refused (KI-2):
curl -s -o /dev/null -w "%{http_code}\n" https://staging.example/wp-content/uploads/tdpub-private/ir/job-1.json   # expect 403 or 404
```
Settings screen shows no notices; the *Documents → Import PDF* menu exists.

## 12. Smoke tests (in order; stop at the first failure)
1. `wp tdpub import /path/to/small-english.pdf --user=<admin>` (any small, text-based English PDF) → `Draft #<id>`; open the draft: **Meta Boxes** pane → *Technical document* box shows conversion review. [V pattern]
2. Anonymous browser: the draft URL must not be viewable.
3. Press *Publish as current version* → family URL `/document-family/<slug>/` renders Template B. [V]
4. Import a **modified copy** of the same document → draft; publish → the previous version shows the superseded notice and the sidebar lists it. [V]
5. Import an invalid file (rename a `.txt` to `.pdf`) → rejected with a clear message. [V]
6. Repeat 1–3 with a Greek PDF → Greek labels, `lang="el"`. [V]
7. Check the converter log/`wp tdpub` for errors; check the audit trail in the metabox.
Then proceed to `UAT_PLAN.md`.

## 13. Troubleshooting
| Symptom | Likely cause | Action |
|---|---|---|
| No *Import PDF* menu; warning "no Documents post type" | CPT slug not detected | set it in settings or `tdpub_cpt` filter |
| Import fails: *service unavailable* (503) | converter unreachable / Python path wrong / `proc_open` disabled / secret < 24 chars | `wp tdpub health`; check URL, secret, firewall, `disable_functions` |
| Import fails `ENCRYPTED`, `ACTIVE_CONTENT`, `NOT_A_PDF`, `FILE_TOO_LARGE`, `TOO_MANY_PAGES` | the PDF itself | fix the PDF or raise the limit deliberately |
| `OCR_UNAVAILABLE` | scanned, image-only PDF | not supported (OCR out of scope) |
| Review shows flag `engine_fallback` | Docling failed or lost content; native used | check memory limit (virtual ≥ 6 GB, physical ≥ 3 GB free), models cached; inspect lists/tables |
| `PARTIAL_RESULT` | engine forced to `docling` and it lost content | switch to `auto`, or fix memory limits |
| Job stuck *queued* | WP-Cron not running | run `wp cron event run --due-now`; add system cron |
| HTTP 401 from service | secret mismatch, clock skew > window, replay | compare secrets; sync NTP |
| Container exits immediately, `No module named 'tdp_convert'` | KI-1 | apply the §6.3 override |
| Docling slow on first run | model load | expected (~1 min); keep the service running |
| `tdpub_duplicate` | identical PDF already imported on this site | open the named document, or import a changed file |
| Family URL 404 | permalinks not flushed or no published version | `wp rewrite flush`; check lifecycle in the metabox |
| Private IR file reachable by URL | nginx without the §8.4 rule | add the rule |
| Template looks unstyled | theme/caching plugin stripping the plugin CSS | clear caches; check that `assets/css/frontend.css` loads |
| Debug details | `WP_DEBUG_LOG` on; `wp-content/debug.log` | |

## 14. Rollback commands
```bash
# soft stop (content stays readable; verified):
wp plugin deactivate technical-document-publisher
# roll back ONE version: open the previous version → "Publish as current version"   (verified)
# stop conversions only:
sudo systemctl stop tdp-convert        # or: docker compose down
# remove plugin, keep data (default):
wp plugin delete technical-document-publisher
# remove plugin AND its tables/options (content, attachments and post meta are never deleted):
#   add to wp-config.php:  define( 'TDPUB_REMOVE_ALL_DATA', true );   then delete the plugin
# full restore: restore the snapshot taken in §0 (database + uploads)
```
Details and verified behaviour: `ROLLBACK.md`.
