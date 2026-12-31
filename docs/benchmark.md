# Benchmark against other multilingual plugins

This page compares the same small two-language site under SiteChorus, Polylang and TranslatePress,
with plain WordPress in English as the reference. It counts the database
queries and measures the server time of a few pages, cold and warm, on one
machine, on 16 December 2026. The script `tools/bench-compare.sh` wrote this page
from that run. Another machine gives other absolute numbers, so compare the
rows of one run with each other.

WPML was not measured: this run had no local copy of it (set `SITECHORUS_WPML_DIR` to one), and the script never downloads it.

## In short

- **SiteChorus**: +4 to +9 queries over plain WordPress on the 8 front-end pages measured, cold and warm, and +16 / +10 on the admin post list (cold / warm). Warm server time: +11.0 ms to +43.4 ms on each of them. That is more than its budget of 4 extra queries per front-end page when every request starts with an empty object cache; the note after the tables shows why.
- **Polylang**: +8 to +32 queries over plain WordPress on the 8 front-end pages measured, cold and warm, and +15 / +9 on the admin post list (cold / warm). Warm server time: +9.9 ms to +18.4 ms on each of them.
- **TranslatePress**: +11 to +25 queries over plain WordPress on the 7 front-end pages measured, cold and warm, and +19 / +17 on the admin post list (cold / warm). Warm server time: +9.2 ms to +38.9 ms on each of them. It also sent 1 statement per request straight to the database on its 3 German pages, cold and warm, outside `$wpdb`'s count, which the query columns leave out. On its other pages it sent no more such statements than plain WordPress.

"Extra" compares with plain WordPress on the same page in English, the page
a site without a multilingual plugin serves. A time difference counts as
about the same when each median lies within the other's range, from the
lowest to the highest sample.

## What was measured

- **The site**: 100 posts and 10 pages per language (a static front page and a posts page among them), 8 categories, 20 tags, 6 images used as the featured image of 24 posts, and a primary menu with 8 items and the language switcher. English is the main language and German the
  second. The same site is written into every lab with WordPress's own
  functions, and each plugin makes the German version its own way, with
  its public functions: SiteChorus with a German language and translation
  links, Polylang with its languages and translations, TranslatePress with
  German as its second language and the German texts in its own
  translation tables. German is at `/de/` in every lab, and each plugin's
  language switcher is in the primary menu.
- **The labs**: one disposable WordPress site per plugin, and one with plain
  WordPress in English only. Each runs only its own multilingual plugin
  (SiteChorus's files are there but inactive in the other labs), and the
  plain lab runs none. Every lab has the same WordPress, theme, PHP server
  and database server, with debug mode off, WP-Cron off (so no scheduled
  task runs inside a measured request) and no persistent object cache, so
  every request starts with an empty object cache. The labs answer
  WordPress.org with empty lists, so every lab holds the list of
  WordPress's translations as WordPress caches it on a site that reaches
  WordPress.org; without it, a plugin that reads the list would ask
  WordPress.org for it on every request.
- **The pages**: the front page (a static page), one article, one category
  archive and the posts sitemap, in English and in German at the address
  each plugin gives them, and the admin post list in English, logged in as
  the administrator, who logs in once before the first round so no login
  runs between a cold sample and its deleted transients. Before measuring,
  the script checks that every page answers 200, that the German pages
  show the German text, and that every lab holds the same English posts,
  pages and terms.
- **Cold and warm**: a cold sample is the first request after the lab's
  transients were deleted, which is where these plugins keep what they
  reuse between requests. A warm sample is the same request again after two
  warm-up requests.
- **Samples**: 3 rounds that go through the labs in turn, each starting with the next lab; per round, page and language 5 cold samples, 2 warm-up requests and 20 warm samples, so 15 cold and 60 warm samples in all. Requests go one at a time.
- **The numbers**: the queries are `$wpdb->num_queries`. The server time
  runs from `REQUEST_TIME_FLOAT` to the very end of the request, after the
  last output buffer was flushed; a lab-only mu-plugin takes both numbers
  there and writes them to a log, keyed by a request ID the script sends.
  The time to first byte is as `curl` sees it.

## What differs between the plugins

- SiteChorus and Polylang keep every translation as a post, page or term of
  its own, and serve a German page as WordPress serves any page.
  TranslatePress keeps one post and translates the page when it is served:
  it takes the finished page in an output buffer, looks up the translations
  of its texts and puts them in, at the very end of the request. That is
  why the numbers are taken after the last output buffer.
- TranslatePress free keeps the English slugs: the German article is at
  `/de/` followed by its English address. SiteChorus and Polylang give the
  German posts, pages and terms German slugs.
- Sitemaps:
  - SiteChorus lists the German posts in a sitemap of their own, `/de/wp-sitemap-posts-post-1.xml`, next to the English `/wp-sitemap-posts-post-1.xml`.
  - Polylang lists the German posts in a sitemap of their own, `/de/wp-sitemap-posts-post-1.xml`, next to the English `/wp-sitemap-posts-post-1.xml`.
  - TranslatePress lists no German address in the sitemaps WordPress serves (`/wp-sitemap.xml`); the English posts are in `/wp-sitemap-posts-post-1.xml`. Its German sitemap row shows no number.
  - Size of the posts sitemaps in bytes, English / German: plain WordPress 11,198; SiteChorus 41,168 / 41,871, with 300 / 300 hreflang links; Polylang 11,198 / 11,898; TranslatePress 11,198. The other sitemaps carry no hreflang links.
- The document title of a German page (the `<title>` in the page head, which browsers and search results show): German with SiteChorus and Polylang; English with TranslatePress. The check after seeding looks for the German texts in the page body, which a visitor reads.
- TranslatePress registered 599 texts on the German pages, and each got its German text from the site's content. So no measured German page has a text TranslatePress still has to translate, as on a finished site.
- No lab has WordPress's German language files, so texts from WordPress and
  the theme stay English on the German pages in every lab.

## Results per page

Queries per request, cold / warm; the range follows when a count varies.
Server times in milliseconds: the median, with the lowest and highest
sample in brackets.

### Front page

| Plugin | Language | Queries, cold / warm | Extra queries, cold / warm | Server time cold, ms | Server time warm, ms | Extra time, cold / warm |
| --- | --- | --- | --- | --- | --- | --- |
| Plain WordPress | English | 28 / 26 |  | 60.2 (54.0 to 84.8) | 28.0 (25.8 to 37.7) |  |
| SiteChorus | English | 36 / 32 | +8 / +6 | 104.9 (91.7 to 203.9) | 39.1 (34.7 to 49.2) | +44.6 ms / +11.0 ms |
| SiteChorus | German | 37 / 33 | +9 / +7 | 109.7 (95.4 to 156.7) | 42.0 (36.1 to 46.4) | +49.4 ms / +14.0 ms |
| Polylang | English | 53 / 47 | +25 / +21 | 108.3 (82.1 to 126.6) | 41.2 (36.9 to 45.9) | +48.1 ms / +13.2 ms |
| Polylang | German | 55 / 47 | +27 / +21 | 103.3 (88.7 to 117.1) | 41.2 (38.1 to 55.7) | +43.0 ms / +13.1 ms |
| TranslatePress | English | 41 / 39 | +13 / +13 | 73.9 (64.0 to 89.7) | 41.2 (35.9 to 57.5) | +13.7 ms / +13.1 ms |
| TranslatePress | German | 53 / 47 | +25 / +21 | 154.5 (134.4 to 194.9) | 54.8 (49.3 to 61.4) | +94.3 ms / +26.8 ms |

### Article

| Plugin | Language | Queries, cold / warm | Extra queries, cold / warm | Server time cold, ms | Server time warm, ms | Extra time, cold / warm |
| --- | --- | --- | --- | --- | --- | --- |
| Plain WordPress | English | 37 / 35 |  | 63.3 (55.1 to 72.4) | 34.8 (30.9 to 44.9) |  |
| SiteChorus | English | 46 / 42 | +9 / +7 | 115.9 (95.8 to 132.3) | 48.0 (37.5 to 54.7) | +52.6 ms / +13.1 ms |
| SiteChorus | German | 46 / 42 | +9 / +7 | 110.0 (97.0 to 125.0) | 48.0 (43.2 to 55.3) | +46.7 ms / +13.2 ms |
| Polylang | English | 66 / 61 | +29 / +26 | 108.4 (91.1 to 123.2) | 45.4 (39.7 to 56.0) | +45.1 ms / +10.6 ms |
| Polylang | German | 69 / 62 | +32 / +27 | 105.1 (95.7 to 114.4) | 44.7 (40.5 to 55.2) | +41.8 ms / +9.9 ms |
| TranslatePress | English | 50 / 48 | +13 / +13 | 75.5 (69.3 to 89.1) | 46.9 (41.3 to 71.0) | +12.2 ms / +12.0 ms |
| TranslatePress | German | 62 / 56 | +25 / +21 | 163.3 (140.6 to 186.6) | 62.9 (55.2 to 69.8) | +100.0 ms / +28.1 ms |

### Category archive

| Plugin | Language | Queries, cold / warm | Extra queries, cold / warm | Server time cold, ms | Server time warm, ms | Extra time, cold / warm |
| --- | --- | --- | --- | --- | --- | --- |
| Plain WordPress | English | 38 / 36 |  | 72.0 (55.0 to 84.5) | 37.0 (34.1 to 41.9) |  |
| SiteChorus | English | 46 / 42 | +8 / +6 | 121.6 (108.3 to 141.0) | 53.9 (49.5 to 106.1) | +49.6 ms / +16.9 ms |
| SiteChorus | German | 46 / 42 | +8 / +6 | 120.8 (107.5 to 135.7) | 57.8 (51.8 to 75.0) | +48.8 ms / +20.8 ms |
| Polylang | English | 66 / 61 | +28 / +25 | 110.4 (95.5 to 136.8) | 54.7 (45.6 to 63.0) | +38.4 ms / +17.7 ms |
| Polylang | German | 68 / 61 | +30 / +25 | 118.8 (94.4 to 154.5) | 55.3 (49.2 to 61.4) | +46.8 ms / +18.4 ms |
| TranslatePress | English | 51 / 49 | +13 / +13 | 84.1 (64.1 to 94.4) | 52.4 (43.9 to 58.5) | about the same / +15.4 ms |
| TranslatePress | German | 58 / 56 | +20 / +20 | 108.3 (94.4 to 143.5) | 75.9 (69.6 to 88.2) | +36.3 ms / +38.9 ms |

### Posts sitemap

| Plugin | Language | Queries, cold / warm | Extra queries, cold / warm | Server time cold, ms | Server time warm, ms | Extra time, cold / warm |
| --- | --- | --- | --- | --- | --- | --- |
| Plain WordPress | English | 10 / 10 |  | 18.7 (17.5 to 20.1) | 18.1 (16.9 to 20.8) |  |
| SiteChorus | English | 16 / 14 | +6 / +4 | 95.9 (86.0 to 105.0) | 58.2 (56.0 to 77.2) | +77.2 ms / +40.1 ms |
| SiteChorus | German | 16 / 14 | +6 / +4 | 94.5 (78.8 to 107.5) | 61.5 (57.2 to 80.3) | +75.7 ms / +43.4 ms |
| Polylang | English | 26 / 18 | +16 / +8 | 71.3 (59.3 to 82.2) | 35.1 (32.4 to 47.4) | +52.5 ms / +17.0 ms |
| Polylang | German | 27 / 19 | +17 / +9 | 69.9 (59.2 to 85.4) | 34.0 (31.5 to 47.5) | +51.2 ms / +15.8 ms |
| TranslatePress | English | 21 / 21 | +11 / +11 | 27.5 (26.4 to 29.3) | 27.3 (25.6 to 32.5) | +8.8 ms / +9.2 ms |
| TranslatePress | German | no German sitemap |  |  |  |  |

### Admin post list

| Plugin | Language | Queries, cold / warm | Extra queries, cold / warm | Server time cold, ms | Server time warm, ms | Extra time, cold / warm |
| --- | --- | --- | --- | --- | --- | --- |
| Plain WordPress | English | 40 / 40 |  | 48.7 (46.6 to 52.6) | 48.3 (45.3 to 68.3) |  |
| SiteChorus | English | 56 (56 to 61) / 50 | +16 / +10 | 210.2 (170.8 to 254.7) | 65.4 (56.4 to 79.2) | +161.5 ms / +17.1 ms |
| Polylang | English | 55 / 49 | +15 / +9 | 95.3 (81.9 to 106.9) | 65.0 (58.1 to 72.5) | +46.6 ms / +16.6 ms |
| TranslatePress | English | 59 / 57 | +19 / +17 | 123.4 (106.7 to 178.6) | 57.9 (50.7 to 92.3) | +74.6 ms / +9.6 ms |

### Why SiteChorus needs more than 4 extra queries

SiteChorus's budget is 4 extra queries per front-end page when every request starts with an empty object cache, and on some pages above it needs more. A pass after the measured rounds, with WordPress's query log on, recorded which code ran each query. The last column is the rest of the extra queries: the change in the queries WordPress's own code ran with SiteChorus active. It is negative where SiteChorus's code ran a query that WordPress would otherwise have run itself later in the request.

| Page | Language | Extra queries, cold / warm | Run by SiteChorus's code, cold / warm | Change in WordPress's own, cold / warm |
| --- | --- | --- | --- | --- |
| Front page | English | 8 / 6 | 7 / 7 | 1 / -1 |
| Front page | German | 9 / 7 | 8 / 8 | 1 / -1 |
| Article | English | 9 / 7 | 8 / 8 | 1 / -1 |
| Article | German | 9 / 7 | 8 / 8 | 1 / -1 |
| Category archive | English | 8 / 6 | 7 / 7 | 1 / -1 |
| Category archive | German | 8 / 6 | 7 / 7 | 1 / -1 |
| Posts sitemap | English | 6 / 4 | 4 / 4 | 2 / 0 |
| Posts sitemap | German | 6 / 4 | 4 / 4 | 2 / 0 |

SiteChorus's own queries, by what they look up (per page, cold / warm when they differ):

- WordPress's script settings, read because SiteChorus registers its switcher's files on every request (`init` hook, `SiteChorus\Switcher\Assets::register`): front page 1, article 1, category archive 1, posts sitemap 1.
- which page is the front page in the language shown (`option_show_on_front` hook, `SiteChorus\Routing\FrontPages::filter_show_on_front` to `SiteChorus\Storage\IndexTable->counterparts`): front page 1.
- the languages of the posts and pages the menu links to, in one query (`wp_get_nav_menu_object` hook, `SiteChorus\Routing\Links::prime_menu_editions` to `SiteChorus\Content\EditionTerms->prime_menu_items`): front page 1, article 1, category archive 1.
- the language of one category or tag a link leads to, looked up on its own (`term_link` hook, `SiteChorus\Routing\Links::term_link` to `SiteChorus\Content\EditionTerms->edition_of`): front page 3, article 2, category archive 2.
- the languages of the categories or tags in a list of links, in one query (`term_link` hook, `SiteChorus\Routing\Links::term_link` to `SiteChorus\Content\EditionTerms->prime_relationships`): front page 1, article 2, category archive 2.
- the page's language versions, for its hreflang links (`wp` hook, `SiteChorus\Seo\Alternates::prime` to `SiteChorus\Storage\IndexTable->counterparts`): front page 1 (German only), article 1, category archive 1, posts sitemap 1.
- the menu's version in the language shown, with what its items link to, in one query (`wp_get_nav_menu_object` hook, `SiteChorus\Menus\MenuRendering::menu` to `SiteChorus\Menus\MenuLookup->query`): front page 1 (German only), article 1 (German only), category archive 1 (German only).
- the language of one post a link leads to, looked up on its own (`post_link` hook, `SiteChorus\Routing\Links::post_link` to `SiteChorus\Content\EditionTerms->edition_of`): article 1.
- the languages of the sitemap's posts, in one query (`posts_results` hook, `SiteChorus\Seo\Integrations\CoreSitemaps::prime_editions` to `SiteChorus\Content\EditionTerms->prime_relationships`): posts sitemap 1.
- the listed posts' language versions, for the sitemap's hreflang links (`template_redirect` hook, `SiteChorus\Seo\Integrations\SitemapRenderer->get_sitemap_xml` to `SiteChorus\Storage\IndexTable->counterparts`): posts sitemap 1.

Where WordPress's own queries change: SiteChorus registers its switcher's script and style on `init` (priority 5), so WordPress sets up its script and style lists before it registers its core block styles (`init`, priority 9). With a classic theme such as Twenty Twenty-One, WordPress registers those styles there only when its style list is already set up, so with SiteChorus it does, on the sitemap too. On a cold request that reads the cached list of the core block style files (the `wp_core_block_css_files` transient), finds it deleted and writes it again: 2 queries. And the script setting `can_compress_scripts`, which WordPress reads itself later on a page that prints scripts, is read by SiteChorus's code first, so WordPress's own code runs 1 query fewer there; the sitemap prints no scripts, so WordPress does not read it there.

## Time to first byte

Milliseconds as `curl` sees them, cold / warm median. WordPress holds a
front-end page of a classic theme such as Twenty Twenty-One in an output
buffer until the page is finished, to move styles printed late into the
page head, so there the first byte leaves near the end of the request. The
admin post list is sent while it is built, so its first byte comes well
before the request ends, and its time to first byte is lower than its
server time.

| Plugin | Language | Front page | Article | Category archive | Posts sitemap | Admin post list |
| --- | --- | --- | --- | --- | --- | --- |
| Plain WordPress | English | 60.5 / 28.2 | 63.6 / 35.0 | 72.3 / 37.1 | 19.1 / 18.3 | 22.8 / 22.8 |
| SiteChorus | English | 105.2 / 39.3 | 116.1 / 48.1 | 121.7 / 54.0 | 96.1 / 58.4 | 102.0 / 29.1 |
| SiteChorus | German | 109.9 / 42.2 | 110.2 / 48.2 | 121.1 / 58.0 | 94.7 / 61.7 |  |
| Polylang | English | 108.6 / 41.4 | 108.7 / 45.6 | 110.7 / 54.8 | 71.4 / 35.3 | 62.7 / 30.1 |
| Polylang | German | 103.6 / 41.3 | 105.3 / 44.9 | 119.1 / 55.5 | 70.1 / 34.1 |  |
| TranslatePress | English | 71.4 / 38.5 | 72.5 / 43.9 | 81.3 / 49.9 | 27.7 / 27.5 | 94.6 / 30.5 |
| TranslatePress | German | 152.4 / 52.5 | 160.5 / 59.8 | 106.1 / 73.4 |  |  |

## Outgoing requests

What each plugin tried to send during the measured requests. The labs
block requests to other hosts and log every attempt; requests to the lab
itself go through.

- **Plain WordPress**: nothing, in 375 measured requests.
- **SiteChorus**: nothing, in 675 measured requests.
- **Polylang**: nothing, in 675 measured requests.
- **TranslatePress**: nothing, in 600 measured requests.

## Machine and versions

- Processor: 11th Gen Intel(R) Core(TM) i9-11950H @ 2.60GHz, 8 cores (16 threads)
- Memory: 125.6 GB
- System: Ubuntu 24.04.4 LTS, kernel 6.17.0-35-generic
- PHP 8.3.6, OPcache on, with PHP's built-in web server and 4 workers per lab
- Database: MySQL 8.0.46, one server for every lab
- Run on 16 December 2026, from 10:54 to 10:57 UTC; load average (1 minute) 4.75 before and 7.86 after
- WordPress 7.1.4, theme Twenty Twenty-One 2.9
- SiteChorus 0.1.0, commit a9a73be
- Polylang 3.9.2
- TranslatePress 3.4.3

## Running it again

    composer run bench:compare

This runs `tools/bench-compare.sh`. It needs the development tools
(`composer install`), a database server for throwaway databases, and the
first time the internet: WP-CLI downloads WordPress and checks it against
the MD5 sum WordPress.org publishes for it, and the script downloads the
theme and the plugins at the versions `tools/lib.sh` pins, each checked
against the SHA-256 pinned there. Options:

- `--only=sitechorus,polylang,translatepress,wpml` measures some plugins
  only (plain WordPress always runs). Such a run prints its tables and
  keeps its raw results, but leaves this page alone, so this page always
  shows every plugin from one run.
- `--rounds=<n>` and `--samples=<cold>,<warm>` change how much is measured
  (3 rounds of 5 cold and 20 warm samples by default).
- `--keep` keeps the labs for a look afterwards.
- WPML is measured only from a local copy: set `SITECHORUS_WPML_DIR` to its
  folder (`sitepress-multilingual-cms`). It is never downloaded.

The raw results of each run go to `.lab/bench/compare-<date>.json`.
Another machine, PHP version or database server gives other absolute
numbers.
