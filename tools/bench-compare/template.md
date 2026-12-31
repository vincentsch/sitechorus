# Benchmark against other multilingual plugins

This page compares the same small two-language site under {{compared}},
with plain WordPress in English as the reference. It counts the database
queries and measures the server time of a few pages, cold and warm, on one
machine, on {{date}}. The script `tools/bench-compare.sh` wrote this page
from that run. Another machine gives other absolute numbers, so compare the
rows of one run with each other.

{{wpml}}

## In short

{{reading}}

"Extra" compares with plain WordPress on the same page in English, the page
a site without a multilingual plugin serves. A time difference counts as
about the same when each median lies within the other's range, from the
lowest to the highest sample.

## What was measured

- **The site**: {{size}} English is the main language and German the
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
- **Samples**: {{samples}}. Requests go one at a time.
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
{{sitemaps}}
{{titles}}
{{translatepress}}
- No lab has WordPress's German language files, so texts from WordPress and
  the theme stay English on the German pages in every lab.

## Results per page

Queries per request, cold / warm; the range follows when a count varies.
Server times in milliseconds: the median, with the lowest and highest
sample in brackets.

{{tables}}

{{budgetnote}}

## Time to first byte

Milliseconds as `curl` sees them, cold / warm median. WordPress holds a
front-end page of a classic theme such as Twenty Twenty-One in an output
buffer until the page is finished, to move styles printed late into the
page head, so there the first byte leaves near the end of the request. The
admin post list is sent while it is built, so its first byte comes well
before the request ends, and its time to first byte is lower than its
server time.

{{ttfb}}

## Outgoing requests

What each plugin tried to send during the measured requests. The labs
block requests to other hosts and log every attempt; requests to the lab
itself go through.

{{outgoing}}

## Machine and versions

{{machine}}
{{versions}}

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
