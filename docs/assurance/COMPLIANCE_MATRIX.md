# Compliance matrix

This is an engineering assessment. It is not a certification, a regulatory approval or a statement of legal compliance.

| Source | Applies because | Implementation | Evidence | Status | Remaining gap |
| --- | --- | --- | --- | --- | --- |
| [Web Accessibility Directive 2016/2102](https://digital-strategy.ec.europa.eu/en/policies/web-accessibility-directive-standards-and-harmonisation) | Public body websites | Real headings, lists, tables with header cells, language attribute | axe, structure checks | PARTIAL | Accessibility statement and manual audit belong to the site owner |
| EN 301 549 V3.2.1 (WCAG 2.1 AA) | The Commission page names it as the latest harmonised version. The [Cyprus design system](https://gov-cy.github.io/govcy-design-system-docs/patterns/accessibility_pages) asks for it | As above | axe | PARTIAL | Manual evaluation of all clauses |
| EN 301 549 V4.1.1 (WCAG 2.2) | [Published on 2 September 2026](https://nda.ie/news/en301549-published). No reference in the Official Journal was found | Tested against 2.2 already | axe rules for 2.2 | PARTIAL | Confirm the legal status before acceptance |
| WCAG 2.2 AA | Project requirement | Keyboard use, visible focus, status messages, wide tables scroll in a named, focusable frame | axe: 0 on public pages and the import screen | PARTIAL | Screen reader, zoom and speech input by people. Original PDF downloads are not made accessible |
| [Cyprus Digital Service Standard](https://accessible-eu-centre.ec.europa.eu/digital-service-factory-service-standard-cyprus_en) and DSF checklist | Government use | Public template unchanged; [checklist](../../GOVCY-CHECKLIST.md) prepared | | NOT TESTED | Assessment by the Digital Services Factory on the real site |
| GDPR Art. 5, 25, 32 | Documents may name people | No outside processing by default, no document text in errors, failed uploads deleted, private storage | `run_browser.php`, network log of the end-to-end test | PARTIAL | Retention periods, privacy notice and any DPIA are the controller's decisions |
| WordPress coding and security rules | Plugin | Capability, nonce and permission callback on each route, escaping, prepared SQL | PHPCS security rules, security suite | PASS | Formatting rules are not enforced in this repository |
| Untrusted browser results | Project requirement | [IR validation](../IR_SCHEMA.md), one-time token, SHA-256 | Hostile-result tests | PASS | An editor can submit altered text, as in any editor |
| Licences | Bundled software | [Notices](../../THIRD_PARTY_NOTICES.md), [SBOM](../../sbom/browser-converter.cdx.json) | Licence files in the ZIP | PASS | |
