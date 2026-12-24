# GOV.CY checklist — worked run on an isolated test site

Completed against `GOVCY-CHECKLIST.md` by importing and publishing one real Greek Word document through the
admin screens, as an editor would. **This is a local test install, not a government site.** Nothing here
grants permission to install, publish or use government branding, and nothing below records an approval.

| Record | Value |
| --- | --- |
| Site, environment and network | WordPress 7.2, PHP 8.3.6, SQLite, loopback only (`127.0.0.1:8099`); isolated container, no external network |
| Service owner and platform administrator | **Not recorded — these are named people and only they can supply this** |
| Commit, ZIP SHA-256 and change ticket | commit `3911407`; ZIP `c586529d3f25c6acda5764b1dc407c517ca19e98c57e6d4f28f6d2544f944f0b`; **no change ticket** |
| Evidence location and exceptions | Screenshots and notes in the session scratchpad (`screens-admin/`), listed per item below |
| Approver, decision and date | **Not recorded — no approval has been sought or given** |

Document used: `kathimerini.gr-Θεωρείο_Ζήτησε_υπογραφές_για_τα_πάρκα.docx`, SHA-256 `f1573a07…be1b`, 15 OOXML
entries, 3 photographs. Imported as document #875, language detected `el`, version defaulted to `1.0`,
published as the current version of its family.

## Decisions before installation — none of these can be completed here

Each needs a named person's decision; recording a tick without one would be a false record.

- [ ] **Authority and ownership.** *Not completable, and this run surfaced a real problem with it:* the test
      document is a news article from kathimerini.gr by Σταύρος Παπαντωνίου, containing three photographs.
      The checklist asks for "rights to the documents, photographs and fonts". A third-party newspaper
      article would **fail** this control on a real GOV.CY site. It is fine as a local fidelity fixture, which
      is all it was used for here.
- [ ] **Scope of installation.** Not completable — needs the platform administrator's change decision, the
      activation scope and a named rollback owner.
- [ ] **DOCX approval.** *Partly answered by this run, and it is a gate.* The published page offers
      **`article.docx` — the Word original — as a public download**. The checklist states that if Word
      originals cannot be public, publication must be withheld until a PDF-only download policy exists. That
      decision has not been taken, so on a real site this item blocks publication. Observed default upload
      limit: 50 MB against the 5 MB figure in DSF testing guidance §3.1.3; the applicability question is open.
- [ ] **Data flow.** Not completable — needs the data protection officer's applicability decision and any
      DPIA. What can be stated factually: conversion work files and the import queue live in private storage
      **outside every web-served directory** (System Health: `mode: outside_webroot`), and no document left
      this container. Separately, a published original stays fetchable at its upload URL by anyone holding
      that URL, with no capability check — recorded as a residual risk in `GOVERNMENT_READINESS_REVIEW.md`.
- [ ] **Deployment model.** Not completable — needs DSF to say whether CMS process or DSF onboarding applies.

## Evidence for assessment

| Done | DSF area | What was actually done |
| --- | --- | --- |
| partly | 1–3 User needs | **Editor upload, review and reader access demonstrated** end to end (below). Correction, replacement and assisted alternatives were **not** exercised. |
| partly | 4 Design | Published page compared at 1280 px and 375 px: one `<h1>`, breadcrumbs, title, date, 8-entry table of contents, publication table, download, version history, no horizontal overflow, theme header and footer unchanged. **Greek and English were not compared side by side for this document** (it exists only in Greek). |
| partly | 5 Accessibility | axe-core WCAG 2.0/2.1/2.2 A and AA: **0 violations** at both widths; plugin region declares `lang="el"` while the site stays `en-US`. **But 2 of the 3 photographs carry empty alt text** — see the finding below. Keyboard-only browsing, focus order and the accessibility statement were not re-tested in this run (covered for the fixtures by `tests/e2e/rc2.js`, 166/0). |
| [ ] | 6–8 Delivery | Not completable — named owners. |
| partly | 9 Privacy and security | Security review and remediation are in `GOVERNMENT_READINESS_REVIEW.md`. **No DPIA decision, no web application assessment, no penetration test** — all outstanding. |
| [ ] | 10 Performance | Not agreed. One data point: this 275 KB Word file imported in a few seconds, content coverage 100%. |
| partly | 11 Technology | Reproducible build demonstrated (byte-identical ZIP across two builds) and dependency scanning run (pip-audit clean both profiles; licences tabulated in `THIRD_PARTY_NOTICES.md`). Support costs, capacity and maintenance arrangements **not** recorded. |
| partly | 12 APIs | Endpoint and permission behaviour verified, including draft isolation and cross-user job access; anonymous and nonce-less REST requests denied. **TLS not applicable on a loopback test site** and must be verified on staging. |
| partly | 13 Common components | Screenshots captured at two widths; native CMS styles load and the front page loads **no** plugin CSS or JS. **Scoping decision recorded: the DSF (GOV.CY) header and footer components are not required.** The plugin ships none and never did — `grep` over the whole plugin finds no DSF header or footer markup, only `tdpub-govcy` *layout* classes in `assets/css/frontend.css` that style the document body to sit inside a GOV.CY-style page. Page chrome comes from the active theme: the template calls `get_header()` and `get_footer()`, or renders the block theme's own `header` and `footer` template parts. So the site keeps its existing header and footer and no GOV.CY chrome is added. A wider component inventory was not written. |
| [ ] | 14 Reliability | Not done — needs a production-like staging site, backup, restore and support handover. |
| partly | 15 Portability | Dependencies, configuration and private storage documented. **Converter containerisation not assessed.** |

## Plugin acceptance on staging

- [x] **Health.** `Tech Docs Health`: **33 PASS, 0 WARNING, 0 FAIL** — WordPress 7.2, PHP 8.3.6, required
      extensions and functions present, plugin tables and schema at expected version, publication lock works,
      private storage outside the web root, no abandoned jobs. Evidence: `01-health.png`.
- [x] **Import through the file picker.** Logged in as the administrator, opened *Documents → Import
      document*, chose the file, submitted. A draft was created with **no PHP notices or warnings** and no
      JavaScript errors. Evidence: `02-import-page.png`, `03-file-chosen.png`, `04-after-submit.png`.
      *Not covered in this run:* drag-and-drop and Media Library routes, and the missing-converter,
      duplicate, empty, unsupported and oversize cases (those are covered for fixtures by the automated
      suites, and the DOCX path needs no converter at all).
- [x] **Source compared with the result.** The review panel reports **content coverage 100%** and
      element-by-element equality: headings 8/8, paragraphs 15/15, lists 0/0, tables 0/0, **images 3/3**,
      footnotes 0/0, links 2/2, with "Compiled text matches the initial saved draft." Greek text, including
      accented characters, is intact. Evidence: `06-metabox.png`.
- [x] **Gutenberg.** The draft opened in the editor with **0 invalid blocks**. Evidence: `05-editor.png`.
- [x] **Publishing.** Published from the metabox button, which asks for confirmation first ("Publish the
      saved version?"); the REST call returned `{"post_id":875,"superseded":[],"idempotent":false}` and the
      document became `publish` / `current`, version 1.0, one current version for its family and language,
      with a stable family URL. Evidence: `07-after-publish.png`, `09-live-desktop.png`, `09-live-mobile.png`.
- [x] **Build and dependency checks on this exact commit.** CI green on `3911407`; see the PR.
- [ ] **Non-editor access, translations, historical links.** Verified for fixtures by the automated suites,
      **not** re-verified for this document.
- [ ] **Owner and deadline for each unresolved risk.** Not completable — needs named people.

## What this run found that an editor should act on

1. **Two of the three photographs have empty alternative text.** The import panel warned about it twice
   (`image_alt_missing — add a description before publishing (accessibility)`), and the document was
   publishable anyway. Note that axe-core reported **0 violations**: an empty `alt=""` is valid HTML and means
   "decorative", so an automated checker accepts it. Whether a photograph is decorative is a human judgement
   no scanner can make. For EN 301 549 these need real descriptions, or the images should be removed.
2. **The Word original is offered as a public download.** This is the open "DOCX approval" decision above.
3. **The document carries website furniture.** Because the file is a web page exported to Word rather than an
   authored document, the body includes the byline, the source URL and a reading-time figure, and the title
   came from the document properties rather than a heading (`title_from_metadata — Verify it`). The plugin
   imported faithfully what the file contained; the clean-up is editorial.
4. **Version and date were defaulted** (`version_defaulted`, `date_defaulted`) because the file states
   neither. The editor should set both before publishing a real document.
5. **Word page headers and footers were not copied into the body**, and are listed under "removed" for review
   (`headers_footers_replaced`) — intended behaviour, but worth the editor's eye.

The publish button's status line stayed empty after a successful publish; the page state is correct and the
REST call succeeded, so this is cosmetic, but a confirmation message would tell an editor it worked.

## Honest summary

Everything in *Plugin acceptance on staging* that can be done without a staging site and named owners was
done and is evidenced. Everything in *Decisions before installation* and most of *Evidence for assessment*
requires the service owner, platform administrator, data protection officer and DSF, and **none of it has
been completed**. Two items — the public Word download and the empty alt text — would block publication of
this document on a real GOV.CY site today.
