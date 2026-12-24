# Publishing this plugin on an EU Member State public-sector WordPress site

Engineering and compliance guidance, not legal advice. Every Member State transposed the directives below
into its own national law with its own regulator, deadlines and wording, so the final word is your
organisation's legal, data-protection and accessibility officers — this document tells you what to put in
front of them and what to build.

## Concept: three separate regimes, three different owners

People usually treat "can we publish this?" as one question. In the EU it is three, with different owners,
and the plugin sits differently in each:

1. **Accessibility** — the *public body* is liable for what its site publishes, including the documents.
   Nothing the plugin does transfers that. This is where most document-publishing projects actually fail.
2. **Data protection** — the public body is the *controller*; whoever hosts the converter may be a
   *processor*. The plugin is a tool the controller configures.
3. **Product cybersecurity** — a new layer. The Cyber Resilience Act puts duties on whoever *places a product
   on the market*. A public body self-hosting an internal tool is normally a user, not a manufacturer, but
   that changes if you distribute a fork.

Work them in that order: accessibility decides whether you may publish at all, data protection decides what
you may store, cybersecurity decides who must maintain it.

---

## A. Accessibility — Directive (EU) 2016/2102 (the Web Accessibility Directive)

### A1. Your documents are in scope, not just your pages

This is the point to internalise. The directive covers "office file formats" published after
**23 September 2018**. A PDF or Word file offered for download is in scope exactly as the HTML page is.

The plugin serves the **original file as uploaded, byte-for-byte** — verified: the archived original's
SHA-256 matched the imported file exactly. That is the right behaviour for records integrity and the wrong
behaviour for accessibility, because an untagged or scanned original stays untagged. `ACCESSIBILITY_CONFORMANCE.md`
records PDF/UA tagging of the originals as **not verified**, and it cannot be: the plugin does not retag.

**What you must do:** before publication, require that every source document is itself accessible —
tagged PDF (PDF/UA, ISO 14289) or a properly styled Word file with real heading styles, table header rows,
alternative text and a document language. Put that in the authoring guidance for the people producing the
documents, because no plugin can retrofit it. For legacy scanned PDFs you have three honest options: retag
them, publish an accessible alternative alongside, or claim disproportionate burden with the assessment
written down (the directive requires the assessment, not merely the claim).

### A2. Which standard version binds you

The harmonised standard is **EN 301 549**. The version with confirmed legal effect has been **V3.2.1**
(harmonised 18 August 2021), whose web baseline is WCAG 2.1 AA. **V4.1.1** was published on 2 September 2026
and moves the baseline to WCAG 2.2 AA, but a version only becomes legally relevant once cited in the Official
Journal — check the current citation status before you write your statement, because this is in flux right now.

Good news on this one: the plugin's browser suite already tests **WCAG 2.2 AA** (`tests/e2e/rc2.js`, 166
checks passing, including 320 px reflow, 200 % zoom, forced colours and Greek/English language declaration),
so it is tested against the stricter baseline either way. Clause 10 of EN 301 549 — non-web documents — is the
clause your *content* has to satisfy, and that is A1 above.

### A3. The three things the directive makes you publish and do

- **An accessibility statement** in the prescribed model (Implementing Decision (EU) 2018/1523), for *your*
  site. `ACCESSIBILITY_CONFORMANCE.md` is deliberately not one: it covers the plugin, and your statement must
  cover your theme, your navigation and your content. Reuse its "measured / by design / not verified"
  structure, then add your own testing.
- **A feedback mechanism** so a user can report an inaccessible document and request an accessible version,
  with a response deadline set by your national law.
- **An enforcement route** naming the national monitoring body.

### A4. What the plugin does *not* test, and you must

Real screen-reader testing (NVDA, JAWS, VoiceOver), voice control, high-contrast modes, **your production
theme**, and the accessibility of the author's Word content. Automated tools catch roughly a third of
accessibility problems. A concrete example from this project: two photographs in a test document had
`alt=""`, axe-core reported **zero violations** — an empty alt is valid HTML meaning "decorative" — and the
document was publishable. Whether a photograph is decorative is a human judgement no scanner makes.
The plugin *warns* the editor (`image_alt_missing`) but does not block publication. If you need that
blocked, it is a change to request, not a setting.

---

## B. Data protection — GDPR

`docs/engineering/PRIVACY_AND_DATA_PROTECTION.md` has the data inventory taken from the code. What that
document leaves to you, and you must close:

1. **Legal basis and retention** for conversion work files, the import queue and the audit log — plus an
   actual retention job, not just a stated period.
2. **DPIA applicability.** Technical documents are usually low risk; if your documents carry personal data,
   get the DPO's written applicability decision either way.
3. **Data-subject requests.** The audit log records which staff member imported and published what. If staff
   requests apply, register it with WordPress's privacy export and erase hooks — not done by default.
4. **Processor arrangements and location** if the PDF converter runs off-site. Keep it inside the EU/EEA, or
   run the transfer-mechanism analysis. Simplest answer: run the converter on the same host, loopback-bound.
5. **No external calls.** Fonts are self-hosted and the public page makes no third-party requests — worth
   stating in your privacy notice, as it removes the usual web-font and CDN problem.
6. **Do not send live documents to external models.** Summaries here are local; keep it that way without a
   separate authorisation.

---

## C. Product cybersecurity — Cyber Resilience Act, Regulation (EU) 2024/2847

Newly live and widely missed. **Vulnerability and incident reporting duties applied from 11 September 2026**;
the essential requirements, conformity assessment and machine-readable SBOM duties apply from
**11 December 2027**. Reporting duties reach products already on the market, and penalties run to
€15 million or 2.5 % of worldwide turnover.

How this lands on you:

- **Self-hosting for your own use:** you are normally a user, not a manufacturer, so the manufacturer duties
  are your supplier's. Confirm with legal, because national interpretations differ.
- **If you fork, rebrand or distribute it** — including to other public bodies — you may become the
  manufacturer, and then the December 2027 essential requirements, CE marking and SBOM duties are yours.
  Decide this deliberately rather than discovering it after a fork.
- **Either way, ask your supplier now** for: a vulnerability-handling policy, a security contact, a support
  period, and a machine-readable SBOM. This repository already has CycloneDX SBOMs in `sbom/` and a
  `SECURITY.md` disclosure process, which is further along than most WordPress plugins.
- **Open-source stewards** have their own, lighter duties starting December 2027.

Also check whether your body is in scope of **NIS2**; many public administrations are, and that brings its own
incident reporting on a different clock.

---

## D. The rest of the EU layer, briefly

- **Language.** Several Member States require official content in the national language(s), sometimes with
  equal prominence. The plugin handles one language per document with a stable family URL per language, and
  declares the document language on its own region while the site locale stays as it is — so bilingual
  publishing works, but *your* obligation is to actually produce both.
- **Open Data Directive (EU) 2019/1024.** If these documents are public-sector information, check whether
  machine-readable formats and open licensing are required. A published PDF alone may not satisfy it.
- **eIDAS.** If a document's authority depends on a signature, note that conversion produces a new HTML
  rendering; only the *original* download carries the signature. Say which artefact is authoritative.
- **European Interoperability Framework / national digital standards.** Your national design system may
  impose its own header, footer and component rules. Note that this plugin ships **no** national-branding
  header or footer — page chrome comes from your theme — so there is nothing to strip out.

---

## E. Technical build-out, in order

1. **Host.** PHP 8.0+ (tested through 8.4), WordPress 6.2+. Run `Tech Docs Health` and require all checks
   green; on the test install it reports 33 PASS.
2. **Private storage outside the web root.** Non-negotiable, and Health verifies it
   (`mode: outside_webroot`). This is the RC1 defect KI-2; do not deploy without it.
3. **Converter decision.** Word needs no converter. From 1.3.0-rc3 PDF files can be read in the editor's browser, with no service. Use the Python service only if you prefer it, and then choose:
   - `cli` transport — Python beside WordPress, needs `proc_open`;
   - `http` transport — a separate signed service, needs `TDPUB_SERVICE_SECRET` set **in `wp-config.php`**,
     not in the database.
   Bind it to loopback or a private network and verify from outside the host that `/v1/health` is
   unreachable; it is unauthenticated by design and discloses engine and version strings.
4. **TLS everywhere**, including WordPress→converter if it is not on loopback. Health already fails plain
   `http` to a public address.
5. **Upload limits.** Default 50 MB; align it with your own evidence policy and the hosting limits, and
   remember the expansion budget derives from it.
6. **Cron.** Imports are background jobs. Use a real system cron, not WordPress's request-driven pseudo-cron,
   or large imports stall.
7. **Backups and rollback.** Follow `docs/operations/ROLLBACK.md`. Test a restore before go-live, not after.
8. **Install from the verified artefact**, checking the SHA-256 — the build is reproducible, so your hash must
   match the published one.
9. **Staging first**, on a production-like site, with your real theme.

---

## F. Open items specific to this plugin

Carried from the security review in `GOVERNMENT_READINESS_REVIEW.md`:

| Item | Why it matters here | Decision needed |
| --- | --- | --- |
| Published originals stay web-reachable at an unguessable token URL with **no capability check** | Anyone with the URL gets the file, drafts included. Unguessable is not the same as access-controlled | Accept for public documents, or request a capability-checked download endpoint — which would change the originals feature |
| Word originals are publicly downloadable | Some bodies permit PDF-only downloads | Set the policy before publishing, not after |
| Missing alt text warns but does not block | §A4 | Accept with editorial process, or request a hard gate |
| Converter `/v1/health` is unauthenticated | Discloses engine/version | Mitigated by network binding — verify it |
| Five stale acceptance assertions and an overstated `TEST_REPORT.md` | An assurance reviewer will treat a report that overstates its own coverage as a finding | Reconcile before submitting evidence |
| No independent penetration test | Most national frameworks require one for public-facing services | Commission one against staging |

## G. The short version

**Before you publish anything:** accessible source documents (§A1), an accessibility statement with a
feedback route (§A3), the DPO's applicability decision (§B), private storage outside the web root and the
converter off the public network (§E), and a penetration test against staging (§F).

**Before you fork or redistribute:** the CRA question in §C, which is cheap to answer now and expensive later.

---

## H. Cyprus and Greece specifically

Both are Greek-language jurisdictions, which suits this plugin: the Greek label table is built in, the
document language is declared on the plugin's own region while the site locale is left alone, and the browser
suite covers Greek and English (166 checks). The legal layer differs more than the technical one.

**Verify every law number below against the primary source before you rely on it.** The secondary sources
conflict, and this document is not legal advice. For Cyprus: CyLaw and the official gazette. For Greece: the
consolidated text in the Government Gazette (ΦΕΚ).

### Cyprus

- **Transposing law — sources conflict.** The EU's own AccessibleEU platform names *The Accessibility of
  Websites and Mobile Applications of Public Sector Organizations Law of 2019*, **50(I)/2019**. Another
  secondary source names **L119(I)/2018** instead. Resolve this on CyLaw; do not quote either in a statement
  until you have.
- **You already have the national layer in this repository.** `GOVCY-CHECKLIST.md` maps the Deputy Ministry's
  Digital Services Factory (DSF) guidance and Final Assessment Checklist to this plugin, and
  `docs/assurance/GOVCY-CHECKLIST-STAGING-RUN.md` is a worked run of it with the technical items evidenced.
  Start there: it is more specific than anything generic about the directive. Ask DSF which controls apply to
  this change and record accepted exceptions, as that checklist says.
- **Monitoring body:** not confirmed by the sources I could check, and one report suggests Cyprus had been
  slow to publish its monitoring report. Confirm who maintains the national register of accessibility
  statements before you publish yours.
- **Language.** Greek and Turkish are the Republic's official languages under the Constitution, and English
  is widely used in practice. The plugin publishes one language per document under a stable family URL per
  language, so this is a content decision — decide which languages each document family must exist in, and
  who produces them.

### Greece

This is the better-documented of the two.

- **Where the obligations live now.** Law **4591/2019** (ΦΕΚ 19/Α/12.2.2019) transposed the directive, but
  the operative provisions sit in the **Digital Governance Code, Law 4727/2020**, in its Digital
  Accessibility chapter — amended since, most recently by Law 5188/2025. Greek public bodies' own
  accessibility statements cite its articles directly, which is the most reliable guide to the numbering:
  - **Article 39** — the accessibility requirements;
  - **Article 40** — disproportionate burden;
  - **Article 37(3)** — the third-party content exemption;
  - **Article 42** — the accessibility statement;
  - **Article 45** — public comments and requests for information.
  Whether 4591/2019 was expressly repealed is **not confirmed**; cite 4727/2020 and check.
- **Write the statement against those articles**, not against a generic template. Look at how comparable Greek
  bodies word theirs (AADE and the Ministry of Digital Governance both publish one) and match the structure.
- **Standard cited in Greek practice:** EN 301 549 **V3.2.1**, i.e. **WCAG 2.1 AA**. The plugin is tested
  against WCAG 2.2 AA, so it is ahead of that baseline — but your theme and your documents are what get
  measured.
- **Deadlines, long past:** websites 23 September 2020, mobile applications 23 June 2021. There is no grace
  period for something published now.
- **Monitoring** is run through the Ministry of Digital Governance and GSIS, which publishes Greece's
  monitoring-period reports. Expect your site to be sampled.

### Two traps that apply to both

1. **Article 37(3)-style third-party exemptions will not cover your imported documents.** The exemption is
   for content the body neither funds, develops, nor controls. A document you imported and published is
   squarely under your control, so the accessibility of the downloadable original is yours.
2. **Disproportionate burden (Article 40 in Greece) is an assessment, not a sentence.** If you invoke it for
   legacy untagged PDFs you must carry out and record the assessment, state it in the statement, and offer the
   feedback route to request an accessible version. Writing the phrase without the assessment is the single
   most common finding in national monitoring reports.
