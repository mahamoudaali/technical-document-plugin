# Upgrade and rollback — RC1 → RC2 (and back)

Everything here was **executed** by `tests/upgrade/upgrade_test.sh` on a real MariaDB-backed WordPress 7.2 (19 checks, all pass; run again on the final RC2 ZIP, see TEST_REPORT.md). Documents are never deleted by an upgrade, a deactivation or a rollback.

## Concept: why upgrades need a "recoverable migration strategy"

An upgrade changes two kinds of state that must stay consistent: **code** (the plugin files) and **data** (database rows, files on disk). Code can be swapped atomically by replacing a folder; data cannot. If a data change is *destructive* (delete, overwrite, rename in place) and the process dies halfway, there is no way back. RC2 therefore follows three rules:

1. **Additive first.** The schema change (version 1 → 2) only *adds* (dbDelta); nothing is dropped or altered destructively.
2. **Copy → verify → delete.** Moving a file is a copy, a SHA-256 comparison of source and destination, and only then deletion of the source. If it is interrupted at any step, the original still exists and the next run resumes. The migration is **idempotent** (running it twice equals running it once).
3. **Fail closed, not fail destructive.** If the new private location cannot be made safe, the old files are **left exactly where they are** and importing is refused — the site keeps serving, nothing is lost.

## What changes between RC1 and RC2

| Item | RC1 (1.0.0) | RC2 (1.1.0) |
|---|---|---|
| Plugin version / schema (`tdpub_db_version`) | 1.0.0 / `1` | 1.1.0 / `2` (additive) |
| Private files (IR, temp, logs) | `uploads/tdpub-private/` guarded by `.htaccess` | Outside the web root (`TDPUB_PRIVATE_DIR` or `dirname(ABSPATH)/tdpub-private/site-<id>-<hash>`); verified-probe fallback; fail closed |
| Unpublished media | `uploads/YYYY/MM/` | `uploads/tdpub-media/<32 hex>/` for **new** imports; existing ones via `wp tdpub relocate_media` (opt-in) |
| Signature | `ts.sha256(body)` | `ts.nonce.sha256(body)` + replay cache; RC1 format still accepted |
| Converter service | 1.0.x | 1.1.0 — use the RC2 converter ZIP/image with the RC2 plugin (an RC1 plugin talking to an RC2 service works through the legacy signature; an RC2 plugin talking to an RC1 service sends a nonce header the RC1 service ignores, and fails the signature check — **upgrade the service first, then the plugin**) |
| New | — | System Health page and `wp tdpub system_health`, `migrate_private`, `relocate_media` |

Document records (posts, post meta, family UUIDs, versions, slugs, permalinks, original PDFs) are **not modified** by the upgrade. The upgrade test proves this by snapshotting every document before and after and comparing: IDs, status, family id, language, lifecycle, version, slug, permalink, PDF SHA-256, the rendered HTML **of the plugin-owned region** (`.tdpub`), plus a **pixel comparison of that region for every published page and family URL at three viewports** (12 of 12 screenshots identical).

*Why only the plugin-owned region:* the surrounding theme header/footer is the theme's output, and on **block themes** RC2 deliberately fixes how it is laid out (RC1 printed the template parts before the theme's layout CSS, so the site title and menu stacked). A whole-page comparison therefore differs (0 of 12 identical, `evidence/rc2/upgrade-fullpage-chrome-diff.txt`) — that is the fix, not a regression, and the document itself is unchanged. Hashing the whole page would turn a deliberate improvement into a false alarm.

## Upgrade procedure (production)

1. **Run the preflight on the current RC1 site** and note the state: `wp tdpub health`.
2. **Back up** (the rollback contract). All three, and *verify* them:
   * database: `wp db export rc1-backup.sql` (check the file contains `tdpub_jobs`);
   * files: `tar -C wp-content -czf rc1-content.tgz plugins/technical-document-publisher uploads` (plus the RC2 private directory if you pre-created one);
   * keep `Technical-Document-Publisher-RC1.zip`.
3. **Prepare the private directory** *before* installing RC2: create a directory outside the web root, owned by the PHP user, mode `0700`, and define `TDPUB_PRIVATE_DIR` in `wp-config.php`. (If you skip this, RC2 uses `dirname(ABSPATH)/tdpub-private/…` when writable, otherwise import is blocked until you do. Nothing is lost either way.)
4. **Upgrade the converter service first** (container/ZIP RC2) and confirm `GET /v1/health`.
5. **Install the RC2 plugin ZIP over RC1** (Plugins → Add New → Upload → *Replace current*, or `wp plugin install <zip> --force`). Do not deactivate first; do not delete.
6. **Load any admin page or run `wp tdpub system_health`.** The first admin/cron/CLI request after the upgrade runs the schema step and then **migrates RC1 private files** (never on an ordinary front-end request). Output: `migrated N`.
7. **Verify:** System Health has no `FAIL`; `https://<site>/wp-content/uploads/tdpub-private/ir/job-1.json` returns 404; family URLs and a few historical versions render the same document content (on a **block theme** the site header/footer now render with the theme's real layout, because RC2 fixes RC1's template-part ordering — expect that visible change, and no other); the original PDF links work.
8. *Optional:* `wp tdpub relocate_media` (dry run) then `--apply` (and `--include-pdfs`) to move **existing unpublished** documents' images/PDFs into unguessable folders. Published documents are never touched.

### Interrupted or blocked migration

| Situation | What RC2 does | Evidence |
|---|---|---|
| The configured private directory is inside the web root / not writable | Refuses it, **leaves every RC1 file untouched**, blocks import and publish, front end unaffected. After you fix the configuration, the next admin/CLI request resumes automatically | upgrade test U4–U7 |
| The process is killed halfway through copying | Source files are only deleted after the copy's SHA-256 matches, so every file exists in at least one place; re-running continues | `run_rc2.php` MIG-* |
| A file already exists at the destination | Identical SHA-256 → the source is simply removed (already migrated). A different file would be replaced by a verified copy; job file names contain the job id, which is unique per site, so a collision is not expected | MIG-* (source reading) |

## Updating an earlier 1.3.0 candidate

1. Back up the database, `uploads` and private storage.
2. Install the ZIP over the old version and open any administrator page (or run `wp tdpub system_health`). Uploaded source files of unpublished documents move to private storage. The audit trail records "Earlier files made private"; if it records a move failure, repair folder permissions and load the page again.
3. Save scheduled documents again as a publisher: earlier schedules carry no approval and will not publish.
4. Confirm the headings of unpublished PDF drafts again: earlier confirmations are not tied to their text.
5. Files that 1.0 to 1.2 or RC1 stored in dated upload folders are not moved by this step. Run `wp tdpub relocate_media --include-pdfs` first, then load an administrator page again.

Going back to an older build: it cannot find files held in private storage. Publish the affected documents first, or restore the backup.

## Updating to 1.3.0-rc4

1. Back up the database, `uploads` **and private storage** together.
2. Install the ZIP over the old version, then open an administrator page or run `wp tdpub system_health`. Pictures and originals of unpublished documents move to private storage, and picture addresses in posts change to `/?tdpub_picture=…`. Until this step runs, earlier files stay where they were.
3. From rc1, rc2 or a public rc3 build: save scheduled documents again as a publisher and confirm the headings of unpublished PDF drafts again. Files stored by 1.0 to 1.2 or RC1 in dated folders need `wp tdpub relocate_media --include-pdfs`, then one more administrator page.
4. External bookmarks to an old picture file under `uploads` stop working. Pages of the site keep their pictures.

**Going back.** Deactivate rc4 first: pictures of published documents return to `uploads` as ordinary files. Then install the earlier build. Pictures of unpublished documents stay private, so the older build shows them as missing; to restore those, restore the backup.



Rollback = restore **code and data together** from the backup taken in step 2. Do not try to roll back by only replacing the plugin folder after the migration has run: RC1 looks for its private files in the old location, which RC2 has emptied (the data is safe in the new location; RC1 just cannot see it).

1. Put the site in maintenance mode.
2. Deactivate the plugin.
3. Restore files: remove `wp-content/plugins/technical-document-publisher` and `wp-content/uploads`, extract `rc1-content.tgz`.
4. Restore the database: `wp db reset --yes && wp db import rc1-backup.sql`.
5. **Restart PHP** (php-fpm / Apache / the PHP built-in server). *This is required:* PHP's OPcache keeps compiled RC2 classes in memory, and mixing them with RC1 files causes a fatal error (`Class Media not found`) — observed in the rollback test. Reloading OPcache or the PHP service clears it.
6. Reactivate RC1 and run the checks below. Remove the RC2 private directory only after you are sure you will not roll forward again.

The test proves the end state: after the restore the **exact RC1 state** is back — documents, PDFs, rendered pages and RC1 IR files — checked by the same snapshot comparison (U16, U17).

## Deactivate / reactivate / uninstall

* **Deactivate:** content stays public and readable; family URLs (a rewrite rule) stop resolving; data, tables and files are kept. (Test DEA-1/DEA-2 and upgrade U14.)
* **Reactivate:** identical state restored (U15).
* **Uninstall (Delete in wp-admin):** keeps documents. It removes plugin tables, options and capabilities **only if** `define( 'TDPUB_REMOVE_ALL_DATA', true );` is set in `wp-config.php`; the default is to keep everything. The private directory (derived data only: IR copies and temp files) is **never deleted automatically** — remove it by hand once you are sure you will not reinstall.
* The plugin **never deletes a user document** on any of these paths.

## Checks after any upgrade or rollback

```
wp tdpub system_health --format=table
wp post list --post_type=document --post_status=any --fields=ID,post_status,post_name
curl -sI https://<site>/document-family/<slug>/ | head -1       # 200
curl -sI https://<site>/wp-content/uploads/tdpub-private/ir/job-1.json | head -1   # 404 / 403
```

## Not covered

* Upgrades from versions older than RC1 (none were released).
* A network upgrade across a large multisite (the multisite test is install-only on three sites; the migration runs per site).
* Upgrade of a site whose RC1 data was edited by hand.
* Rollback after documents were **created or published in RC2** and then restored from a pre-upgrade backup: those edits are lost with the restore, as with any backup-based rollback. Export them first.
* Databases other than MariaDB for the upgrade test (the migration's file operations are database-independent; the schema step uses `dbDelta`, which is exercised on MySQL, MariaDB and SQLite by the clean-install matrix).
