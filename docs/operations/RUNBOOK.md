# Runbook

For administrators. Settings are under **Settings → Technical Documents**, checks under **Settings → Tech Docs Health**.

## Give an editor the rights

Only administrators have the rights after installation. Give them to a role, on each site separately:

```sh
wp cap add editor tdpub_import tdpub_publish
```

Give only `tdpub_import` to people who prepare drafts that others publish. Remove a right with `wp cap remove`. The rights stay when the plugin is updated.

## Configuration

| Setting | Default | Change it when |
| --- | --- | --- |
| Post type, category, classification | Found automatically | The site has its own names |
| PDF engine | Automatic | You want to fix one engine |
| Converter address, `TDPUB_SERVICE_SECRET` | Empty | You use the HTTP service. Put the secret in `wp-config.php`, not in the database |
| Largest file, pages, time | 50 MB, 300, 600 s | Documents are larger. PHP `upload_max_filesize` and `post_max_size` must allow it |
| Contents levels | 2 to 4 | The list is too long or too short |
| Address base | `document-family` | Before the first publication only. A later change breaks links |

## Routine

| When | Task |
| --- | --- |
| Daily | Read **Recent imports** for failures |
| Weekly | `wp tdpub system_health`; look at the security workflow in GitHub |
| Monthly | WordPress, theme and plugin updates on staging first; check for a new PDF.js release |
| Every three months | Restore a backup on a test site; review who has the two rights |

## Troubleshooting

| Sign | Look at | Do |
| --- | --- | --- |
| "PDF conversion: Not available" | Settings page, which names the cause | Browser engine: install the plugin files again. Server engine: `wp tdpub health` |
| Import stays at "Waiting" | The tab of the editor was closed | Import again. Waiting jobs are cleared after one hour |
| Import stays at "Queued" | WP-Cron | `wp tdpub run_jobs`, then repair cron |
| "Not ready" message | Health page | Repair private storage; do not move it into the web root |
| Family address gives 404 | Permalinks | Open **Settings → Permalinks** and save |
| Contents list missing | Heading levels in the draft | Set headings to level 2 to 4 |
| Editor sees no import menu | Rights | See above |

### A failed import, step by step

1. Ask for the title, the message, the time and the browser.
2. Find the job in **Recent imports**. The error code names the stage: upload check, reading, result check or draft.
3. Try the same file yourself. If it works, the cause was the editor's connection or browser.
4. If it fails again, try the other format (Word instead of PDF).
5. Report it with an invented file that shows the same problem. Never attach the real document to a public issue.

## Withdraw a page or go back

- **Withdraw:** set the page to draft in the editor. The address then shows the newest version that is still published. If there is none, the address gives "not found".
- **Go back to an earlier version:** open that version and select **Publish as current version**.
- **Go back to an earlier plugin:** see [upgrade and rollback](UPGRADE_AND_ROLLBACK.md).

## Scheduling

Only a person with the publish right can schedule. If anyone changes the title or text before the time, or the approver loses the right, the document is not published; it goes to **Pending** or **Draft** and the audit trail records why. A publisher checks it and schedules it again.

## Backup

Back up together, at the same time: the database, the `uploads` folder, the private storage folder (its path is on the health page) and `wp-config.php`. Restore them together. The private folder holds conversion results and the **uploaded files of unpublished, withdrawn and deleted documents**, so it is required for a complete restore. Set `TDPUB_PRIVATE_DIR` to a fixed path; the default path is derived from the site address. Published pages do not need it.

After a restore: run the health check, open one family address, one old version and one download.

## Support

| Task | Role |
| --- | --- |
| Questions about content and publication | Content owner |
| Rights, settings, updates, backup | WordPress administrator |
| Defects, dependencies, releases | Plugin maintainer |
| Hosting, storage, TLS | Infrastructure team |
| Privacy, retention, accessibility statement | Data protection officer and site owner |

Names must be filled in by the organisation before production.
