# Rollback

**Concept.** A rollback plan answers: "if this goes wrong, what is the smallest action that returns the site to a known-good state, and what do we lose?" The plugin is designed so the *content* never depends on the plugin: the body is plain core blocks and the PDFs are ordinary Media Library files.

## 1. Stop new conversions (no data change)
- Deactivate the plugin: `wp plugin deactivate technical-document-publisher`.
- Verified: after deactivation all documents still render (HTTP 200, headings, tables, lists), data and tables are kept (WP-INT DEA-1/2). What you lose: the Template B layout, the inline TOC, the version-history sidebar, the stable family URL and the superseded notice. Documents appear in the active theme's normal single template.

## 2. Undo a single bad publication
A published version can be replaced, not "unpublished" by the plugin. Options:
1. Edit the current version in the block editor (native revisions are kept; restore one from the Revisions panel), or
2. Import/publish a corrected version (the faulty one becomes Superseded and stays reachable), or
3. As an administrator, move the faulty post to Draft in the normal WordPress UI. Then run `wp tdpub run-jobs` so the lifecycle reconciler heals the family (exactly one current).

## 3. Failed or interrupted conversion
Jobs are retried with backoff and a reaper recovers stale jobs. A failed job never creates or changes a post (verified: FAIL-1..FAIL-4). Retry or cancel from the REST API (`/imports/<id>/retry|cancel`).

## 4. Remove the plugin completely
- Delete via the Plugins screen. **Data is kept by default** (job/audit tables, post meta, attachments, drafts).
- To also drop tables and options, define `TDPUB_REMOVE_ALL_DATA` as `true` in `wp-config.php` *before* deleting the plugin. Post content, attachments and the post meta `_tdpub_*` of existing documents are **never** deleted automatically.

## 5. Revert to a previous plugin version
Re-install the earlier ZIP over the existing one; the database schema is versioned (`tdpub_db_version`) and `dbDelta` is additive. A downgrade that expects an older schema was not tested.
