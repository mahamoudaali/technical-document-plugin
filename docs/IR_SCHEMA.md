# Intermediate representation 1.0

Every reader produces this JSON. `IrValidator` checks it for all engines. A result from a browser first passes `IrSanitizer`, which creates a new structure from the fields below, drops unknown fields and refuses wrong types. HTML and block markup are never accepted: all text is plain and escaped later.

```jsonc
{
  "schema_version": "1.0",
  "generator": { "engine": "browser-pdfjs", "name": "…", "version": "1.0.0" },   // engine and name are set by the server
  "source": { "kind": "pdf", "language": "el", "mixed_language": false, "pages": 6, "tagged": true, "sha256": "…" },  // sha256 is set by the server
  "metadata": {
    // each is null or { "text", "page", "confidence", "source" }
    "title": {}, "subtitle": null, "description": null, "version": {}, "date": null, "identifier": null, "authority": null,
    "pdf": { "title": "", "author": "", "created": "2024-05-01", "modified": null }   // file properties, never used as official dates
  },
  "blocks": [],
  "removed": [ { "kind": "running_header", "text": "…", "pages": [1, 2] } ],
  "flags": [ { "code": "table_not_reconstructed", "page": 3, "detail": "…" } ],
  "summary": {},           // counted again by the server
  "verification": {}       // share of the characters in the PDF that arrived in the blocks or in "removed"
}
```

| Block | Fields besides `type`, `page`, `confidence` |
| --- | --- |
| `heading` | `level` 1 to 5, shown as H2 to H6; `runs` |
| `paragraph` | `runs` |
| `list` | `ordered`, `list_type` (`1 a A i I`), `start`, `items` of `{ runs, children }` |
| `table` | `rows` of cells `{ runs, colspan, rowspan }`, `header_rows`, `caption` |
| `image` | `file` (a picture already received for this job), `alt`, `caption` |
| `footnote` | `id`, `marker`, `runs` |

A run is `{ "text", "bold", "italic", "sup", "sub", "href", "fnref" }` or `{ "br": true }`. `href` accepts `http`, `https`, `mailto` and `tel`. The words shown for a flag come from the server. The browser supplies only its code and a short detail.
