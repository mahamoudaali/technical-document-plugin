# Rollback

**Concept.** A rollback plan answers: "if this goes wrong, what is the smallest action that returns the site to a known-good state, and what do we lose?" The plugin is designed so the *content* never depends on the plugin: the body is plain core blocks and the PDFs are ordinary Media Library files.

## 1. Stop new conversions (no data change)
- Deactivate the plugin: `wp plugin deactivate technical-document-publisher`.
- Verified: after deactivation all documents still render (HTTP 200, headings, tables, lists), data and tables are kept (WP-INT DEA-1/2). What you lose: the Template B layout, the inline TOC, the version-history sidebar, the stable family URL and the superseded notice. Documents appear in the active theme's normal single template.

## 2. Undo a single bad publication
**Rollback = publish the previous version again.** Open the previous (Superseded) version, open the *Technical document* box and press *Publish as current version*. It becomes current again, the faulty one becomes Superseded, and the stable family URL immediately serves the restored text. Verified: WP-INT ROLL-1..ROLL-3.

Other verified behaviour:
- If an administrator **unpublishes or trashes the current version** the plugin records it as withdrawn (audit event `version_withdrawn`) instead of leaving a stale "current" flag. Until a version is published again, the family URL falls back to the newest *published* version (never a draft) and superseded pages stop showing a link to a current version (ROLL-4..ROLL-6). Re-publishing restores it (ROLL-7).
- Edit the current version in the block editor; native revisions are kept and can be restored from the Revisions panel (REV-1).

## 3. Failed or interrupted conversion
Jobs are retried with backoff and a reaper recovers stale jobs. A failed job never creates or changes a post (verified: FAIL-1..FAIL-4). Retry or cancel from the REST API (`/imports/<id>/retry|cancel`).

## 4. Remove the plugin completely
- Delete via the Plugins screen. **Data is kept by default** (job/audit tables, post meta, attachments, drafts).
- To also drop tables and options, define `TDPUB_REMOVE_ALL_DATA` as `true` in `wp-config.php` *before* deleting the plugin. Post content, attachments and the post meta `_tdpub_*` of existing documents are **never** deleted automatically.

## 5. Revert to a previous plugin version (RC2 → RC1)
Follow **`UPGRADE_AND_ROLLBACK.md`**. In short: restore the verified backup of code **and** database together, then **restart PHP** (OPcache would otherwise serve stale RC2 classes). Replacing only the plugin folder after the RC2 migration has run leaves RC1 unable to find its (moved) private files. The rollback to the exact RC1 state was executed and verified (19-check upgrade/rollback test).

## 6. Turn off the browser PDF engine
- **Without a release:** choose another engine under Settings → Technical Documents. With **Server (Python)** and no converter installed, PDF import is off and Word import continues.
- **By code:** `add_filter( 'tdpub_pdf_engine', fn() => 'cli' );`
- **Back to the previous build:** install the ZIP you ran before. The change adds no table or column. Documents imported through the browser are ordinary drafts and pages and stay as they are. Imports that wait for a browser at that moment end as unfinished; cancel them first.
