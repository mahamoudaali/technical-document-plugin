# WordPress Playground

Playground runs WordPress inside a browser tab. Nothing is installed and nothing outlives the tab unless you save or export it.

| Blueprint | Purpose |
| --- | --- |
| [`blueprint.json`](../../blueprint.json) | Empty site that opens the import screen. Use it to try your own files. |
| [`demo/blueprint.json`](../../demo/blueprint.json) | Populated demonstration: six invented documents in Greek and English, each with a current and an earlier edition. |
| [`tests/playground/blueprint.json`](../../tests/playground/blueprint.json) | Automated check. The site is called "Document tests passed" when every assertion held. |

All three switch networking off inside WordPress and install the plugin from one fixed commit of this repository, named in the [release notes](RELEASE_1.3.0-rc3.md). Change it in all three at each release. Print a link for another branch or commit with:

```sh
node tools/playground-link.mjs demo/blueprint.json my-branch
```

## The demonstration content

`demo/content.json` holds invented text. `demo/make-files.py` turns it into PDF and Word files, and `demo/record-results.mjs` records what the browser converter returns for the PDF files. `demo/populate.php` sends every file through the normal checks, job, validation, matching and publication. Recording saves the visitor six manual imports; the recorded answer is validated like a live one, and CI fails if it no longer matches the converter.

## Privacy

Files imported in Playground stay in the browser tab. The page around it, playground.wordpress.net, belongs to WordPress.org and loads its own usage statistics (Google Analytics). WordPress also requests a Gravatar picture for the signed-in user. The plugin sends neither of them anything. Use a staging site for confidential documents.

## If something fails

- **The page stays empty.** The company network may block `playground.wordpress.net`, `wpsandbox.wordpress.net` or `github.com`.
- **"The PDF converter did not start."** Reload the page. If it returns, the plugin files did not load completely.
- **Your work has gone.** Use **Export → Download as .zip** before closing, and **New → Import .zip** to continue.
