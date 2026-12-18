# Installation

Install on a staging site first. For the release decision, use the [deployment checklist](../../GOVCY-CHECKLIST.md). Historical test environments are listed in the [compatibility matrix](../assurance/COMPATIBILITY_MATRIX.md).

## 1. Check prerequisites

- WordPress 6.2 or later and PHP 8.0 or later with ZIP, DOM, XMLReader, mbstring and fileinfo. Enable an image editor such as GD.
- A Documents post type with the block editor and REST API enabled. Configure the post type and taxonomies under **Settings → Technical Documents**.
- A writable WordPress uploads directory and a separate directory for unpublished text, job output and diagnostics.
- Python only for PDF conversion. A DOCX-only site can skip step 4.

## 2. Configure storage

Create a directory outside every web root. Substitute the PHP worker account and an appropriate host path.

```sh
install -d -m 0700 -o www-data -g www-data /var/lib/tdpub-private
```

Set the path in `wp-config.php` before WordPress loads.

```php
define( 'TDPUB_PRIVATE_DIR', '/var/lib/tdpub-private' );
```

Confirm the web server cannot serve this directory. Original attachments and extracted images use WordPress media storage and require a separate access review. See the [security policy](../../SECURITY.md).

## 3. Install and activate

From the repository root, build and verify the archive.

```sh
bash tools/build.sh
(cd dist && sha256sum -c SHA256SUMS.txt)
wp --path=/path/to/wordpress plugin install dist/technical-document-publisher.zip --activate
```

Alternatively, upload the ZIP under **Plugins → Add New → Upload Plugin**. On multisite, activate per site using the intended site URL. Activation creates site-specific jobs, audit and lock tables and grants the plugin capabilities to administrators.

## 4. Configure PDF conversion

Choose one transport under **Settings → Technical Documents**.

### Local process

The PHP worker needs permission to launch the interpreter through `proc_open`. Run these commands from the repository root.

```sh
python3 -m venv /opt/tdp-convert
/opt/tdp-convert/bin/pip install -r technical-document-publisher/converter/requirements.txt
```

Set the Python binary to `/opt/tdp-convert/bin/python`. For Docling, review the [additional dependencies](../../technical-document-publisher/converter/requirements-docling.txt), memory budget and offline model requirements.

### Internal HTTP service

Use the [Compose configuration](../../technical-document-publisher/converter/docker-compose.yml) on the converter host. Provision a persistent random `TDP_CONVERTER_SECRET` of at least 24 characters through the host's secret manager. Set `TDPUB_SERVICE_SECRET` in WordPress to the same value.

```sh
cd technical-document-publisher/converter
docker compose up --build -d
docker compose ps
```

The example binds to loopback on port 8765. If WordPress runs on a separate host, configure an approved private route and TLS. Restrict network access to the converter. Select HTTP transport and enter its internal service URL.

## 5. Verify the site

Run from the target WordPress directory.

```sh
wp tdpub system_health
wp tdpub health
```

The second command checks the optional PDF converter. Confirm the configured post type, media permissions, private storage and scheduled job processing. Import an English and a Greek synthetic document, save each draft and check the preview. For PDF-enabled sites, also test the configured transport with a text-based PDF.

[Administrator guide](ADMINISTRATOR_GUIDE.md) · [Preflight](PREFLIGHT_GUIDE.md) · [Upgrade and rollback](UPGRADE_AND_ROLLBACK.md)
