# Infrastructure requirements (RC1)

For the client infrastructure administrator. Legend: **[M]** measured here · **[V]** verified working here · **[R]** recommendation (reasoned, not tested) · **[U]** unverified · **[D]** decision needed.

## 1. Virtual address-space limit ≠ physical memory — read this first
Two different numbers are involved and they must not be confused.

| | What it is | Who enforces it | Value |
|---|---|---|---|
| **Virtual address-space limit** (`RLIMIT_AS`, converter option `--memory-mb`) | The total address space a process may *map*, including memory-mapped libraries, model files and allocator reservations that are never touched | The converter's own worker (`setrlimit`), per process | Default **12 288 MB** |
| **Physical memory (resident set, RSS)** | RAM the process actually occupies | The OS / container (`mem_limit`, cgroup) | **[M]** peak **1.6 GB** (Docling, 5 pages) and **2.5 GB** (Docling, 45 pages); **72 MB** and **221 MB** (native) |

Consequences:
1. **Do not size RAM from the 12 GB figure.** It is a *ceiling that protects against runaway allocation*, not a consumption estimate. Measured consumption was about one fifth of it.
2. **Do not lower the virtual limit to "save memory".** PyTorch maps far more than it uses: at **4 096 MB Docling loses pages** (coverage fell to 26.7% on a 5-page file, in the RC1 development run), at **6 144 MB** it worked on both test files, at 8 192 MB and above it worked. The converter now detects this and falls back to the native engine or fails, but a limit that is too low makes Docling unusable.
3. **Enforce physical memory with the container or cgroup limit** (compose: `mem_limit: 6g`). The measured peak plus headroom is the right basis. Setting `mem_limit` below the real peak makes the kernel OOM-kill the converter (a failed, retried job; published content is unaffected).
4. Physical measurements come from 5- and 45-page **synthetic text** documents on a 4-vCPU/16 GB host. **Image-heavy and 300-page documents were not measured [U]**; UAT-21 must measure them.

## 2. Compute, memory, storage, time
| Item | Measured [M] | Recommended [R] |
|---|---|---|
| Docling peak RSS | 1.6 GB (5 p), 2.5 GB (45 p) | container limit **6 GB** (as in `docker-compose.yml`); raise after UAT-21 |
| Native engine peak RSS | 72 MB (5 p), 221 MB (45 p) | covered by the above |
| CPU | Docling used 19 s CPU for 5 p and 106 s CPU for 45 p across 4 threads | **2–4 vCPU** for the converter; compose caps at 2 (wall-clock will be longer than measured below — not measured at 2 cpus [U]) |
| Wall time (warm) | Docling 10 s (5 p), 37 s (45 p); native 0.5 s / 2 s. **First Docling run after start-up: 56 s** (model load from disk) | Timeouts: CLI default **600 s**, service default **900 s**; keep unless UAT shows longer jobs |
| Concurrency | service default 2 parallel conversions; not load-tested [U] | start with 1–2; each Docling job needs its own ~2.5 GB RSS |
| Disk — converter environment | Docling venv **1.6 GB** (PyTorch CPU 0.78 GB); native-only venv ≈ tens of MB | **≥ 5 GB** for image/venv + build cache |
| Disk — models | **506 MB** Hugging Face cache (layout + table models) | **≥ 1 GB** volume, read-only at runtime |
| Disk — per job work area | **272 KB** for the 45-page text document; image-heavy unknown [U] | `/tmp` tmpfs 1 GB (compose) or ≥ 2 GB scratch. The per-job work directory is deleted after each job [V in code]; **the job's IR JSON (full extracted text) is kept** in `uploads/tdpub-private/ir/job-<id>.json` for troubleshooting and grows with every import — see KI-2 |
| Disk — WordPress uploads | original PDF + extracted images per document | plan for 2× PDF size + images; keep **all versions forever** (historical PDFs are never deleted) |
| Plugin package | 190 KB | — |
| Database | 3 small tables per site + post meta | negligible |

## 3. Software versions
| Component | Tested [V] | Declared minimum | Notes |
|---|---|---|---|
| WordPress | 7.2 (single, multisite, block theme) | header says 6.2 [U below 7.2] | |
| PHP | 8.3 | header says 8.0 [U below 8.3] | `proc_open` enabled for CLI transport |
| Database | SQLite (integration plugin) | MySQL/MariaDB **[U]** | MySQL/MariaDB concurrency is UAT-16 |
| Python | 3.13 | 3 (3.12 used in the Docker image [U]) | |
| Docling | 2.159.0, torch 2.15.0+cpu, transformers 5.27.1 | `docling>=2.50` (unpinned) | exact versions in `tested-environment/` of the RC1 package; **pin them** in the deployment image |
| pdfplumber / pypdf / pypdfium2 | 0.11.11 / 7.4.0 / 5.15.2 (clean venv from `requirements.txt` alone [V]) | see `requirements.txt` | |
| Docker | none available [U] | any current engine with compose v2 | image never built here |
| Browser (UAT) | Chromium via Playwright | Chrome, Firefox, Safari, Edge | |

## 4. Network and firewall
| Flow | Direction | Needed | Status |
|---|---|---|---|
| Visitors → WordPress | inbound 80/443 | as today | — |
| WordPress → converter (HTTP transport) | WP host → converter **TCP 8765** (internal only) | yes if HTTP transport | **[V]** health and signature rejection; [U] across hosts |
| WordPress → converter (CLI transport) | none (local process) | no network | [V] |
| Converter → Internet | **deny all** | not needed at runtime once models are cached | **[V]** at environment-variable level: with `HF_HUB_OFFLINE=1` and an unreachable proxy Docling converted at 100% coverage. [U] as a true network-isolated container |
| Build time only: PyPI, `download.pytorch.org` (CPU wheels), Hugging Face (model download) | outbound from the build host | yes, once | image build [U] |
| Converter port exposure | bind to loopback or a private interface only | **never** expose 8765 publicly | [R] |
| Shared secret | ≥ 24 characters; WordPress `TDPUB_SERVICE_SECRET` = converter `TDP_CONVERTER_SECRET` | yes | [V] signing/replay logic; rotate by changing both |
| Clock sync | NTP on both hosts (signed requests carry a timestamp window) | yes | [R] |

## 5. Permissions
| Who | Needs |
|---|---|
| Infrastructure administrator | shell/`sudo` on the converter host; ability to create a service user; Docker access; firewall change rights; edit `wp-config.php`; WP-CLI as the web user |
| WordPress web user (e.g. `www-data`) | execute the Python interpreter and read the converter directory (CLI transport); write to the uploads directory and the plugin work directory; **no** write access to plugin code |
| Converter service account | read converter code; write only to its scratch/tmp; no access to WordPress files, DB credentials or uploads (HTTP transport sends the PDF in the request) |
| WordPress roles | Administrators get `tdpub_import` and `tdpub_publish` on activation; assign to editors deliberately |
| Database | the existing WordPress DB user must be allowed `CREATE TABLE` at activation (dbDelta); no extra grants afterwards |
| PHP | `proc_open` allowed (CLI transport); `upload_max_filesize`/`post_max_size` ≥ plugin max upload (default 50 MB) |
| Cron | WP-Cron enabled **or** a system cron running `wp cron event run --due-now` every minute |

## 6. Dependencies (all)
Plugin: WordPress core only (no other plugin required). Converter: `pdfplumber`, `pypdf`, `pypdfium2`, `Pillow`; optional `docling` (+ PyTorch CPU, transformers and ~100 transitive packages). The shipped `Dockerfile` also installs Tesseract packages that are **not needed** (OCR is out of scope). Known issue **KI-1**: the Dockerfile `CMD` cannot start as written — see `STAGING_DEPLOYMENT.md` §6.3.

## 6a. Web-server rule required (KI-2)
The plugin stores private working files (including the IR of **unpublished** documents) under `wp-content/uploads/tdpub-private/` and protects the folder only with an Apache `.htaccess` (`Require all denied`). **Nginx ignores `.htaccess`.** On nginx (or any server not honouring `.htaccess`) add, before the PHP/static location blocks:
```nginx
location ^~ /wp-content/uploads/tdpub-private/ { deny all; return 403; }
```
Multisite uses `uploads/sites/<id>/tdpub-private/`: use a regex `location ~* /tdpub-private/ { deny all; }`. Verify with UAT-20 (anonymous request to a known `ir/job-<id>.json` must return 403/404). Separately, the original PDF of a draft is an ordinary Media Library attachment and is reachable by anyone who guesses its URL — standard WordPress behaviour, unchanged by this plugin.

## 7. Decisions required [D]
1. **Transport**: local process (simplest, converter runs as the web user) or signed HTTP service in a container (recommended for isolation).
2. **Where the converter runs** and which network segment; who patches it (PyTorch/Docling vulnerabilities).
3. **Engine policy**: `auto` (Docling, with automatic fallback to native) — recommended — or `native` only (lighter, weaker structure recovery).
4. **Greek/English model**: WPML translations of one another, or independent documents.
5. **URL strategy**: keep `/document-family/<slug>/` or map to the existing reference-site URL scheme.
6. **Retention**: historical versions and PDFs are kept indefinitely; confirm storage and backup policy.
7. **Who may publish** (`tdpub_publish`).
8. **Monitoring/alerting** for failed jobs and converter health.
9. Whether OCR scope removal (Product Owner decision) is formally acknowledged — see `RC1_CLOSURE.md`.

## 8. Information required from Savvas
| # | Needed | Used for |
|---|---|---|
| 1 | Staging WordPress URL and an administrator account (or a production clone) | all UAT |
| 2 | The real government theme (and child theme) and the list of active plugins incl. WPML and Stackable (versions/licences) | UAT-01, 11, 14, 15 |
| 3 | The Documents CPT slug, its taxonomies, registered meta, URL/permalink rules | UAT-01, 12; plugin settings |
| 4 | MySQL/MariaDB version and settings of staging/production | UAT-16 |
| 5 | A representative set of **real English and Greek client PDFs** (≥ 10 each, including the largest, table-heavy, image-heavy, footnoted; and the original reference-site guideline PDF) and approval to use them on staging | UAT-04…09, 21 |
| 6 | Access to the live reference pages (or exported HTML/CSS and fonts) | UAT-10 |
| 7 | Name of the client infrastructure administrator and the converter host/segment decision | STAGING_DEPLOYMENT |
| 8 | Product Owner **acknowledgement of the OCR scope change** | `RC1_CLOSURE.md` §4 |
| 9 | Decisions 3–5 and 7 in §7 | configuration |
| 10 | Accessibility specialist and security reviewer (internal or external) and the target browsers/assistive technologies | UAT-19, 20 |
| 11 | Content-owner contact for judging conversion fidelity | UAT-04…09 |
| 12 | Authorisation to install/run the converter container on a client host (no production deployment is implied) | UAT-03 |
