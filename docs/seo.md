# Search engines

Every translation is a real page with its own address, so search engines
index it like any other page. SiteChorus adds what tells them which pages
are versions of each other and which language each one is in. It does
this on its own, and works through The SEO Framework, Yoast SEO or Rank
Math when one of them is active.

## Language links and x-default

Search engines use language links (hreflang) to show readers the version
of a page in their language. SiteChorus adds them to the head of a page
when search engines may index it and at least one version in another live
language may be indexed too. The links name each such version, the page
itself included, and they always go both ways: when the German page names
the English one, the English page names the German one.

Single posts and pages, the front page and each language's home, the
posts page, the archives of categories, tags and post types, and author
archives where the author has published posts of their own get language
links. So do [pages your site builds itself](selling-into-several-countries.md#pages-your-site-builds-itself)
once they are described. Only the first page counts: page 2 and later of
a list, and the later pages of a post split into pages, get none. Date
archives, search results and error pages never do. A page that search
engines may not index is never part of language links, such as a page of
a hidden language, a draft or a page with a password. The pages you set
under "Equivalent in other languages" are not language links either, and
[content you do not translate](#content-you-do-not-translate) has none.

The `x-default` link names the version for readers whose language you do
not have. By default it is the version in your main language. Under
SiteChorus → Settings → Addresses, "Default version for search engines"
lets you choose another language, or "None" ("Search engines choose a
version themselves."). A hidden language can be chosen too: it "Applies
when French goes live. Until then, pages have no x-default link." A page
without a version in the chosen language has no x-default link.

While "Discourage search engines from indexing this site" is on under
Settings → Reading, as on many staging sites, SiteChorus adds no language
links at all. The Overview then says "Search engines are asked not to
index this site, so language links are off."

## Canonical addresses

A page's canonical address is its own address, in its own language. A
German translation never names its English original as its canonical
address, so search engines treat both as pages of their own. WordPress
prints it on single posts and pages. On lists, such as a category archive
or the posts page, SiteChorus prints it with the page number, like
`/de/blog/page/2/`, once at least two languages are live. With an SEO
plugin, the plugin prints it, in the page's language.

SiteChorus asks search engines not to index these pages (`noindex`),
gives them no canonical address and leaves them out of the sitemaps:

- the pages of a hidden language, which only people who may translate or
  manage SiteChorus can open
- a front page or posts page that a language shows in place of one it
  does not have
- archives that list nothing of their own language

Where a language lists the original in place of a missing translation
("Show the original, hidden from search engines"), the original keeps its
own address and stays indexed there.

## Content you do not translate

A kind of content you leave out of translation, such as [WooCommerce
products](ways-to-translate.md#woocommerce-products), is the same page in
every language: `/product/garden-shears/` and `/de/product/garden-shears/`
show one product with one text. Visitors can open it in every language,
with that language's menus. Search engines would see copies, so SiteChorus
tells them to list it once, at its address in your main language:

- the page names that address as its canonical address in every language
- the sitemaps of the other languages leave it out
- it has no language links, because there is no version in another language
- with IndexNow, a change is sent once, for that address

The same goes for the archive of such content, for the archives of its
categories and tags, and for their later pages. When your languages have
their own domains, the canonical address is on your main language's domain.
A canonical address you enter in your SEO plugin stays.

Not affected are products or other content that a market language shows as
market pages: each market's address is a page of its own there. A category
that a translated kind of content uses too keeps an address for each
language, because it lists each language's own posts.

## The language of each page

The `<html>` element of every page names its language and text direction
(`rtl` for right-to-left languages), and a `content-language` tag names
the language too. On sites with at least two live languages, the pages
that can have language links get `og:locale` and one `og:locale:alternate`
for each version in another language. With an SEO plugin, the language of
its structured data (`inLanguage`) follows the page.

Themes and plugins that ask WordPress for the site's language
(`get_locale()`) get the page's language on the front end, so an SEO
plugin's `og:locale` and your theme's labels follow the page. The admin
keeps each person's own language.

## A sitemap for each language

Each live language has its own sitemaps, and they list only that
language's pages, posts and archives that search engines may index.
[Content you do not translate](#content-you-do-not-translate) is in the
main language's sitemaps only.
WordPress's own are at `/wp-sitemap.xml` for the main language and at
`/de/wp-sitemap.xml` (or the language's own domain) for each other one.
The SEO Framework's are at `/de/sitemap.xml`, those of Yoast SEO and Rank
Math at `/de/sitemap_index.xml`. `robots.txt` lists the sitemaps of every
live language, and a hidden language has none.

In WordPress's sitemaps and in those of Yoast SEO and Rank Math, each
entry also names its versions in the other languages. The SEO Framework's
sitemaps cannot hold them, so there the language links in each page's head
do that job. A language that shows market pages lists them at its own
addresses ([What search engines see](selling-into-several-countries.md#what-search-engines-see)).
Feeds work per language too: a language's feeds list only its own posts,
also when it shows originals where a page is not translated.

## Translated addresses

A translation can have an address in its own language, such as
`/de/tomaten/` for `/tomatoes/`, or keep the original's: an address only
has to be unique within one language. A new translation can get its
address translated with the rest of its parts, and later updates from the
original never change it. Under Settings → Addresses, "Translated address
parts" turns `/de/category/` into `/de/kategorie/`, for example, and old
addresses redirect.

When you change the address of a post, the old address redirects to the
new one in the same language. WordPress keeps no old addresses for pages,
categories and tags, so use a redirect plugin for those.
[Languages and addresses](addresses.md) has the details.

## Links in every language

A translation keeps the links its original has. When a page is served, a
link in its content, its excerpt or a translated custom field to a page of
another language leads to that page's version in the page's language, when
that version is published. Whatever follows `?` or `#` stays. Links to
other sites, to pages without a version in that language and to addresses
that show no page, post or category, such as files, stay as they are.

Only what visitors and search engines get changes. The stored text keeps
each address as you wrote it, so the editor, exports and your site without
SiteChorus show the links as written. SiteChorus works out in the
background where each link leads after a page is saved, so a page you
translate later needs no new save of the pages that link to it.
`wp sitechorus seo links --edition=de` counts where the links of German
pages lead.

## Image texts in every language

Images show their texts in the page's language. On an image's edit screen
in the media library, the Languages box has "Alt text", "Caption", "Title"
and "Description" for each language besides the main one. An empty field
shows the main language's text. A translation run can fill in missing
image texts too ([Ways to translate](ways-to-translate.md)). An alt text
you write in an image block is part of the page and is translated with it.

For an image with words in it, such as a logo or an infographic, "Image
for German pages" in the same box chooses the image German pages show
wherever this one appears, with this image's texts. Your SEO plugin's
social images follow that version too.
`wp sitechorus seo images --edition=de` lists the images on German pages
that have no German alt text, or a version in another language but none
in German.

## The SEO Framework, Yoast SEO and Rank Math

SiteChorus works with these three SEO plugins. With one of them active:

- each language has its own sitemaps, and the plugin's sitemap cache stays
  off while more than one language is live
- canonical addresses, robots rules, structured data and Open Graph
  locales follow the page's language
- the plugin's SEO title and description, and its social titles and
  descriptions, are parts of the page: they are translated with it, and on
  pages and posts SiteChorus tracks them, so an edited English SEO
  description makes the German page outdated. Variables such as
  `%%title%%` stay as they are.
- the plugin's homepage title, description and social texts can be set per
  language in the "Your site" card of SiteChorus → Strings, as "Homepage
  title (Yoast SEO)" and so on

A new translation copies the robots settings and the social image, and
gets the translation of the primary category. It never copies a custom
canonical address, a redirect or a focus keyphrase.

When the installed version of the plugin lacks something SiteChorus needs,
SiteChorus leaves the plugin alone and prints the language links itself,
and Tools → Site Health says "SiteChorus cannot work with" the plugin. Its
sitemaps, titles and descriptions are then the same in every language
until you update both plugins
([Notes for theme and plugin developers](developers.md#seo-plugins)).

## Telling search engines about changes (IndexNow)

With IndexNow, Bing and other search engines that use it learn about new
and changed pages within minutes instead of on their next visit. It is off
by default. To turn it on, check "Tell search engines about new and
changed pages (IndexNow)" under SiteChorus → Settings → Addresses, "Tell
search engines about changes", and choose "Save". Clear the box and save
to turn it off, or use `wp sitechorus seo indexnow --notify=on|off`
([WP-CLI commands](cli.md#search-engines)).

While it is on, SiteChorus sends the addresses of public pages in live
languages: a page or post when it is published, when its password is
removed, and when its title, text, excerpt or address changes while it is
published, also at its address in each live market language that shows it.
Content you do not translate is sent once, at its address in the main
language.
When a language goes live, it sends the language's home, archives and
published pages and posts that search engines may index. When a live market
language starts to show market pages, it sends their addresses in that
language. It never sends drafts, pages with a password, pages of a hidden
language or pages search engines may not index, and nothing about pages you
unpublish or delete. Turning it on sends nothing about the pages you
already have.

SiteChorus sends from the background a few minutes after a change, so
changes made together go out together: at most one request every 10
minutes for each domain of your site, with up to 10,000 addresses, to
`api.indexnow.org`, which passes them on to every search engine that takes
part. A request holds your site's domain, the addresses, the key and the
address of the key file. Page views, admin screens and saves never contact
IndexNow.

The first time you turn it on, SiteChorus makes a key, and
`https://example.com/<key>.txt` shows it, so IndexNow can check that the
addresses are yours. Only people who manage SiteChorus see that address,
because whoever has the key can send addresses in your site's name.
Turning IndexNow off drops what waits to be sent and keeps the key.

The card "Tell search engines about changes" says what happened last, such
as "Told search engines about 3 new or changed pages.", and SiteChorus →
Activity records the requests. It also says when nothing goes out, because
"Discourage search engines from indexing this site" is on or your site uses
plain permalinks or permalinks that start with `/index.php/`, which leave
the key file without an address. When IndexNow could not read the key file,
the card names its address: open it, it must show the key. A security
plugin or a cache may block it.

When Microsoft's IndexNow plugin, or Rank Math with its Instant Indexing
module, already tells search engines about new and changed pages,
SiteChorus leaves that to it. It then sends only when a language goes live
or a live market language starts to show market pages ([Notes for theme and
plugin developers](developers.md#indexnow)).

## Checking your site

`wp sitechorus seo alternates https://example.com/de/tomaten/` shows what
one page tells search engines, and why: whether they may index it, its
canonical address, its language links and its `x-default`. On a site that
asks search engines not to index it, add `--as-public` to see what the
page will have once the site is public. It changes nothing, and the API
answers the same at `GET /seo/alternates?url=` ([the API guide](api.md#search-engines)).

For the whole site, open the "Search engines" card on SiteChorus →
Overview and choose "Open the check". The card shows once your site has a
second language, to people who may translate. The check says what search
engines may get wrong about your languages, each finding with one next
step. SiteChorus checks once a day by itself, and "Check now" or "Check
again" starts a new check. Checking changes nothing.
[The SEO check](seo-check.md) explains every finding.
