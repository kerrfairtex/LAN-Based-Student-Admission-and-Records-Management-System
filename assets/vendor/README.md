# Vendored front-end files

Served from the app itself so the system works on a school LAN with no
internet connection. Nothing here is loaded from a CDN.

| Folder | Package | Source | License |
|---|---|---|---|
| `bootstrap/` | Bootstrap 5.3.3 (`bootstrap.min.css`, `bootstrap.bundle.min.js`) | `https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/` | MIT (`bootstrap/LICENSE`) |
| `bootstrap-icons/` | Bootstrap Icons 1.11.3 (`bootstrap-icons.min.css` + `fonts/`) | `https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/` | MIT (`bootstrap-icons/LICENSE`) |
| `fonts/` | Inter, Fraunces (`fonts.css` + `.woff2`) | Google Fonts, see the header of `fonts/fonts.css` | SIL OFL 1.1 (`fonts/OFL-*.txt`) |

The Bootstrap and Bootstrap Icons files are byte-identical to the CDN
copies: the pages keep their `integrity="sha384-..."` attributes, so a
changed file is refused by the browser.

## Updating

1. Download the new files into the same paths (keep `bootstrap-icons/fonts/`
   next to its CSS; the CSS refers to `fonts/` relatively).
2. For Bootstrap / Icons, update the version in this file and the
   `integrity` hashes in `includes/layout.php` and
   `modules/records/print.php`:
   `echo "sha384-$(openssl dgst -sha384 -binary FILE | openssl base64 -A)"`.
3. For the fonts, request the Google Fonts CSS with a current browser
   User-Agent (to get `.woff2`), download every `url(...)` it lists into
   `fonts/`, and point the `url()`s at the local file names.
