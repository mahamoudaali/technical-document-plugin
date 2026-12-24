# Solution owner guide

For the person who presents and defends this solution. It explains the ideas first and the code second. Read sections 1 to 6 in about 30 minutes, then practise the questions in section 9.

## 1. The idea in one minute

A PDF is a picture made of letters. It says where each letter stands, not which line is a heading. A web page is the opposite: it says what each part *is*, and the browser decides how it looks. People who use a phone, a search engine or a screen reader need the second kind.

The plugin rebuilds the meaning of a file, lets a person check it, and publishes it as a normal WordPress page. It also remembers which edition is current and keeps the original file.

**The sentence to remember:** *the machine makes a draft, a person makes the decision, and the original is always there to compare.*

## 2. From file to page

| Step | What happens | Where in the code |
| --- | --- | --- |
| 1. Upload | Type, size, structure and active content are checked. A hash (SHA-256) identifies the file | `Jobs::from_upload`, `Source::check`, `PdfPreflight` |
| 2. Read | Word: PHP reads the XML inside the .docx. PDF: PDF.js reads it in the editor's browser | `Docx\Reader`, `browser-converter/src/` |
| 3. Describe | Both write the same neutral description, the IR | `docs/IR_SCHEMA.md` |
| 4. Validate | A browser result is rebuilt from known fields only | `IrSanitizer::clean`, `IrValidator` |
| 5. Match | Is it an edition of a known document? | `Matcher::match` |
| 6. Compile | The description becomes WordPress blocks in a draft | `BlockCompiler::compile`, `Importer::create_draft` |
| 7. Review | A person corrects and confirms | Editor, box "Document details" from `Admin.php` |
| 8. Publish | New version becomes current, old one moves to the history | `Lifecycle::publish_version` |
| 9. Show | Contents list and history are built when the page is shown | `Toc::render`, `Frontend::view` |

**Concept: the neutral middle.** With three ways to read and one way to publish, a common format in the middle means three small connections instead of three large ones. It is also the best security point, because there is one place where everything must pass.

## 3. Headings, details and the contents list

A Word file made with heading styles says "this is a heading, level 2". Those are read directly. Without styles the plugin weighs signs: a number like 2.1, larger or bolder type, space before the line, bookmarks in the PDF. One sign is not enough.

The contents list is not stored. It is made from the headings each time, so a corrected heading corrects the list.

Title, version, date and identifier are proposals from the first page. The dates of the PDF file itself are shown but not used, because they say when the file was saved, not when the document was approved.

**Concept: overfitting.** The rules were written while looking at twelve documents and score 100 % on them. In the last tests with new files they found 80 % of the headings in Word files but only 17 % in PDF files. A pupil who learned the answers to last year's exam has the same problem. That is why unseen documents were used as a test (a *holdout*), why the figures are published and why the tuning stopped. More rules for the same files would raise the score, not the quality.

## 4. Versions

All editions of one document in one language form a **family**. Exactly one is current. The family has a permanent address that always shows the current one.

A new file joins a family only if title and language agree and nothing contradicts it. When in doubt the plugin asks. The reason is cost: a question takes a minute, a wrong replacement puts a wrong legal text online.

**Concept: order of writing.** Publishing changes two pages, and a computer can stop between two steps. The plugin publishes the new one first and then retires the old one. If it stops in between, two are current for a moment, which it repairs itself. In the other order there could be none.

## 5. Security in plain words

| Rule | Why |
| --- | --- |
| Never trust the file | A document can carry scripts, a "zip bomb" or tricks for the reader. Such files are refused |
| Never trust the browser | Anyone can change a program that runs on their own computer. Its answer is checked like a form |
| List what is allowed, not what is forbidden | Nobody can list every attack. Unknown fields simply have no place in the new copy |
| Tie the answer to the question | One-time token, the same signed-in person, the same file hash |
| Stop when unsure | If private storage cannot be proven private, import stops (*fail closed*) |

What it does **not** do: hide a picture from a draft from someone who has its exact address, or make an original PDF accessible.

## 6. Tests and GitHub

Every push starts the workflows in `.github/workflows`. They install WordPress, run about 300 checks inside it, drive real browsers through an import and scan code and dependencies. A green mark means that these tests passed. It does not mean that the plugin is free of faults.

One mark is red on purpose: `python-static`. A part of the *optional* Python converter, Pillow, has a known vulnerability, and no fixed version is available yet. The check stays on, because a hidden warning is worse than a red one.

**Playground and production.** Playground is WordPress inside a browser tab. It proves that the functions work. It proves nothing about your hosting, your theme, your number of users or your backup.

## 7. When an import fails

Follow the [runbook](../operations/RUNBOOK.md#a-failed-import-step-by-step). Think in layers: was the file refused (file), was it read (converter), was the result refused (validation), was the draft made (WordPress)? The message and the error code name the layer.

## 8. Another developer takes over

They need: PHP and WordPress plugins; JavaScript for the PDF part. First day: [reviewer guide](../REVIEWER_GUIDE.md), then the [technical design](../engineering/TECHNICAL_DESIGN.md) and the [decision records](../engineering/ADR.md). First task: update PDF.js with the steps in [BROWSER_PDF.md](../engineering/BROWSER_PDF.md#maintaining-pdfjs). Every fault gets a test that fails first. Yearly work: WordPress and PHP releases, PDF.js, the converter packages, and one new holdout if the rules were changed.

## 9. Thirty questions you may hear

**Business**

1. *What problem does this solve?* Files are hard to read on phones, hard to find and often not accessible. Editors get a page from the same file without retyping it.
2. *Why not simply upload the PDF?* Uploading stays possible and the original is still offered. The page adds navigation, search, reading on small screens and one permanent address.
3. *Why not have staff copy and paste?* That works for one short text. It loses structure, takes hours for long documents and leaves no proof of completeness. Here the text is compared by program.
4. *Is it ready for production?* No. It is ready for a demonstration and for acceptance testing. Staging on the real site, an accessibility test by people and an independent review are missing.
5. *What does it cost to run?* No licence and no outside service. The cost is staff time for review and a maintainer for updates.
6. *What if the plugin is abandoned?* The pages are ordinary WordPress content and the originals are ordinary files. They stay readable. Layout, history view and the permanent addresses would need a replacement.
7. *Who is responsible for a mistake on a page?* The person who publishes. That is why nothing is published automatically and every publication is logged with the user.

**Quality**

8. *How accurate is it?* Text: at least 99 % of the words in every tested document. Headings in new Word files: 80 % found, no false ones. Headings in new PDF files: 17 % found, and most marked lines were wrong. So the contents list from a PDF is a proposal. The plugin refuses to publish a PDF import until an editor confirms its headings.
9. *So the 100 % was misleading?* On its own, yes. It shows that the rules fit the documents they were written for. The second figure is the honest one, and both are in the report.
10. *Why did you stop improving?* Each rule helped the documents that caused it and hardly helped new ones. A better way needs an independent test set first. [Causes, options and effort](../assurance/PDF_HEADINGS_LIMITATION.md).
11. *What must an editor always check?* Headings, tables, version, date and the document it replaces. The checklist has one page.
12. *Which files work best?* Word files with heading styles. Then PDF files with heading tags. PDF files without heading tags need headings by hand, above all brochures, slides and legal texts.
13. *Can it read scans?* No. It refuses them with an explanation. Text recognition must be run first.
14. *How do you know no text is lost?* The words of the page are counted against the words of the file, read by a different library. The editor sees the share for every import.
15. *Did you test with real documents?* Yes: twelve supplied documents and nineteen official ones it had never seen. They are not in the public repository. All were published with an identical download.

**Architecture**

16. *Why WordPress?* Editors, rights, media and backup are already there. A separate system would need its own of each.
17. *Why not artificial intelligence for headings?* Results must be repeatable and explainable, and documents should not leave the site. An AI proposal could be added later as another reader with the same checks.
18. *Why read PDF in the browser?* The Python reader needs software on the server that many hosts do not allow. The browser has a safe, maintained reader, and a hostile file then attacks a sandbox and not the server.
19. *Then can an editor falsify the result?* They could send other text, just as they could type other text into the editor. Rights, review, the log and the original file are the controls.
20. *Why keep the Python converter?* Sites that already use it keep working, and it can use the Docling layout model. It is optional.
21. *What happens with two current versions?* A lock lets one person publish at a time. After a crash the next publication repairs the state. This was tested by stopping processes on purpose.
22. *How many documents can it handle?* Not measured. Documents are normal posts, which WordPress handles in thousands. Conversion happens once per edition. A load test belongs to staging.
23. *Does it work with our theme and WPML?* It uses the theme's header and footer. Neither the real theme nor WPML was available, so the answer needs staging.

**Security and law**

24. *Do documents go to a cloud service?* No. By default everything stays between the editor's browser and your site.
25. *What if somebody uploads a malicious file?* It is checked before it is read, limits stop oversized content, and files with scripts or macros are refused.
26. *Is a draft secret?* The page is. Its file has an address that is hard to guess but not locked. Do not import restricted documents.
27. *Is it GDPR compliant?* The plugin supports data protection by design. Compliance depends on your purpose, retention rules and notices, which the controller decides.
28. *Is it accessible under the law?* Automated checks for WCAG 2.2 AA find no fault on the pages. The law asks for more: a test by people and an accessibility statement. No conformance is claimed.
29. *Why is a security check red?* See section 6. It is a real finding in an optional part that we chose to show.
30. *An AI wrote this. Why trust it?* Do not trust the author, check the evidence. Tests can be repeated, the package can be rebuilt, limits are written down, and the reviewer guide shows where to attack. An independent review is a condition for production.

## 10. Demonstration in ten minutes

Open both Playground links from the [release notes](../operations/RELEASE_1.3.0-rc3.md#playground) **before** the meeting and keep the tabs open. Have the guide as PDF in case the network blocks Playground.

| Minute | Show | Say |
| --- | --- | --- |
| 0–1 | An invented PDF on a phone-size window | "This is what a citizen gets today" |
| 1–3 | Populated site: a document, its contents list, the version history, the download | "One address, always the current text. The old edition and the original are still there" |
| 3–5 | Empty site: **Documents → Import document**, a file from `demo/files` | "The file stays in this browser" |
| 5–7 | The draft: outline, conversion review, one heading corrected | "The machine proposes. The editor decides. In new PDF files the headings must be set by hand" |
| 7–8 | Publish, open the page, test the contents | "Ordinary WordPress content" |
| 8–9 | **Upload new version**, the line that names the document | "It never guesses which page to replace" |
| 9–10 | Risks in the release notes | "Ready for acceptance testing. These four things come before production" |

If something fails, say so and use the PDF guide. Do not import a document of the audience live unless you accept visible heading errors. It can also be the most honest part of the demonstration.
