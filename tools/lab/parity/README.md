# The parity proof

`composer run test:parity` (`tools/parity.sh`) proves on a disposable lab that
a Polylang site moves to SiteChorus without visitors, search engines or the
site's own code noticing anything but the corrections the move is meant to
make, and that going back to Polylang restores it exactly. The steps are in
the header of `tools/parity.sh`; the report goes to `.lab/parity/report.md`
(and `report.json`), one line per parity item with pass or fail and the
evidence. `KEEP_LAB=1` keeps the lab `parity`; `SITECHORUS_PARITY=0` skips the
proof.

The lab is `tools/lab.sh create parity --seed polylang` (the `parity` shape of
the Polylang seed, `tools/lab/polylang-parity-site.php`, with the snippet
stand-ins in `tools/lab/parity-snippets.php`). Everything in it is invented.

## The tools

| File | What it does |
| --- | --- |
| `record.php` | Records a site over HTTP: every address reachable from both homes, both sitemaps, `robots.txt` and `--start`, with its status, redirect, canonical, hreflang set, `<html lang>`, title, description, robots, `og:locale` and its alternates, the switcher entries, the menu items with their IDs, the listings, the theme fixture's answers, the forms, a fingerprint of each post's content and, apart from it, where the links in that content lead, each feed's language and items, the cookies, and `/` asked with `Accept-Language: de`. |
| `compare.php` | Compares two recordings with every check in `checks/`; `--strict` allows no difference at all (going back), `--manifest` gives the lab's checks the seed's expectations. |
| `lab-checks.php` | The checks a crawl cannot make, through the lab's WP-CLI and HTTP: the dry run's counts, the import's verification and that no post or term is left with two languages, switching back without a second import, new posts in English, the admin screens, the title-named switcher and the child listing, copies of a LiveCanvas page and a Markdown post, and renaming the German posts page. |
| `report.php` | Writes the report from the results. |

The differences the move may make, and nothing else: `x-default` and
`og:locale:alternate` added, `<html lang>` (and the switcher's language
attributes) as the language tag (`de` for `de-DE`), the `pll_language` cookie
gone, the German home's own title and description, and no hreflang on a
German listing that lists nothing and is kept out of search engines
(SiteChorus lists hreflang only on pages search engines may index). German
listings and
feeds list what they listed under Polylang: the import's default content
policy is `hide` ("Leave it out"). Only an import that chose `fallback`
("Show the original") may add English stand-ins to German listings (never
to feeds), with a German listing that had no posts of its own kept out of
search engines and linked by the switcher instead of the German home.
Every other difference fails a check; `everything-else` catches the fields
no other check compares.

## Using it on a real site

The recorder and the comparison never write and need nothing but HTTP, so a
real migration (staging first) can reuse them, read-only:

```
php tools/lab/parity/record.php https://staging.example before.json --start=/old-address/,/de/feed/
# migrate
php tools/lab/parity/record.php https://staging.example after.json --start=/old-address/,/de/feed/
php tools/lab/parity/compare.php before.json after.json result.json
```

**HTTP only, reusable on staging** (`reuse: http` in the results): the
recorder and every check that compares the two recordings: `addresses`
(addresses and redirects), `languages` (`<html lang>`, `og:locale`, the feeds'
language), `hreflang`, `seo-head` (titles, descriptions, canonical, robots,
`og:locale:alternate`), `tsf-sitemaps` (sitemaps and `robots.txt`), `menus`
(menu items and their IDs in the page), `switcher`, `site-texts`,
`query-filtering` (listings, feeds, child lists), `snippets`, `privacy`
(cookies, no browser-language redirect), `coexistence` (content, the links in it, and forms; a link may lead, after the move, to the version in the page's own language of the page it led to, as that page's hreflang before the move names it),
`fixed-by-the-move` and `everything-else`. Without `--manifest` the lab's
fixture expectations are left out. A real site's German prefix is `/de/`
(`--prefixes` changes it for the recorder; the comparison's German listings
rule uses `/de/`).

**Lab only** (`reuse: lab`): `polylang-functions` (the fixture theme's
`data-` answers), the dry run's counts (`import-dry-run`, against the seed
manifest), `import`, going back to Polylang (`going-back: …`, `switch-back`),
and the checks of `lab-checks.php site`. Nothing here is ever run against a
real site by the proof itself.
