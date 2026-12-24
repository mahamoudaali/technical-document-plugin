# Administrator guide

## Before importing

Open **Settings → Tech Docs Health**. Resolve failures flagged as blocking. An optional PDF converter warning does not prevent DOCX imports. Confirm the Word reader, active uploads directory, private storage and target post type are available.

| Capability | Purpose |
| --- | --- |
| `tdpub_import` | Create import jobs and inspect results |
| `tdpub_publish` | Promote a revision to the current version |
| `manage_options` | Configure the plugin |

WordPress editing and media permissions also apply. Review role assignments separately on each site.

**After installation only administrators have the two `tdpub` rights.** Editors do not see the import screen until you [give them the rights](RUNBOOK.md#give-an-editor-the-rights).

## Create a draft

1. Open **Documents → Import document**.
2. For a replacement, select the existing document family. For a translation, select the family and target language. Confirm the category and classification.
3. Drop one file to import immediately. Alternatively, browse or choose a Media Library attachment, then select **Start import**.
4. Open the draft or preview. If the browser loses the connection, check **Recent imports** before submitting again.

## Review the conversion

Open **Document details and conversion review** in Gutenberg. Compare the source with the initial structure counts, flagged elements and recorded removals. A high token match cannot confirm reading order, formatting or the meaning of an illustration.

- Check the title, version, date, comments, description and language.
- Use heading blocks for sections. Preview the page after saving to verify the generated contents list and its links. Configure the heading range in **Settings → Technical Documents**.
- Review Greek accents, list numbering, table headers, links, notes and alternative text. Multi-column PDFs and borderless tables need particular attention.
- Ensure earlier and current downloads can be public. A draft post alone does not restrict direct access to every media URL.

## Publish and restore

Save edits before selecting **Publish as current version**. The stable family URL follows the latest current version in that language. Superseded revisions retain their original files and full stored content.

The archive uses an explicit excerpt when available. Otherwise it extracts up to 55 words from the revision’s paragraphs, with a description or text fallback. Edit the excerpt when the opening text is unsuitable.

To restore an earlier version, review its original and promote it again. For a software rollback, use the [upgrade and rollback guide](UPGRADE_AND_ROLLBACK.md).

## Troubleshooting

| Symptom | Action |
| --- | --- |
| No import menu | Check the Documents post type and import capability on this site. |
| No contents list | Check heading styles and the configured range. Bold paragraphs do not count as heading blocks. |
| PDF conversion "Not available" | Settings → Technical Documents names the engine and the cause. For a server engine run `wp tdpub health`. For the browser engine reinstall the plugin files. |
| Empty or scanned source | Supply a populated DOCX or a PDF with a text layer. OCR is disabled by default. |
| Jobs remain queued | Check WP-Cron and the converter, then run `wp tdpub run_jobs` if appropriate. |
| Duplicate warning | Locate the existing job or draft before uploading another copy. |
