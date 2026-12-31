# Selling into several countries

Some sites speak one language to several countries: a German shop guide
that also sells into Austria and Switzerland, with other shops, other
prices and another hotline in each. SiteChorus calls each such country a
market. This page explains in plain words how to set one up. The details
for theme and plugin developers, with code, are in
[Markets for developers](developer/markets.md).

## What a market is

A market is a language with the details of a country: the country itself,
its currency, its units (metric or imperial) and any details of your own,
such as a hotline or a partner tag for shop links. German (Austria) at
`/at/` is a market: the same German pages, but Austrian prices, Austrian
shops and the Austrian imprint.

A market language does not need a translation of every page. It can show
your German pages at its own address, with its own details, until you
write a version for Austria. Visitors at `/at/` stay at `/at/`.

## Adding a market

1. Open SiteChorus → Languages → "Add a language", choose German, and
   under "Add a region or market" choose Austria in "Which region?". This
   also works when German is on your site already. The new language is
   German (Austria), with Austria's WordPress language files. Its address
   is `/de-at/` unless you choose another one under "Change address"; this
   page uses `/at/`.
2. On its page, open "Add a region or market". Under "Market", choose the
   country ("Choosing a country adds market details."), the currency and
   the units, and add your own details under "Extra details", such as
   `hotline`.
3. Under "Falls back to", choose the language it takes the rest from, such
   as German. Details German (Austria) lacks come from there, and its
   Market group says which ones: "Uses German's currency, Euro." under
   Currency, "Uses German's hotline." under Extra details. A value of its
   own, even the same one, takes their place.
4. Click "Save". From then on the page offers the choices for market pages
   below.

Your theme or plugins show the details: prices in each market's currency,
the market's hotline, links with the market's partner tag. Without any
code, you can also bind a paragraph or a button to a detail in the block
editor ("Market details"), or write the shortcode
`[sitechorus_market key="hotline"]` into a page. Each market then shows its
own value. In the editor, a German page shows German's hotline and an
Austrian page Austria's.

## Choosing market pages and archives

Choose "Show the original as a market page" under "When a page is not
translated" on the language's page. Then choose which kinds of pages it
shows that way under Settings → Content → "Market pages": for example
pages and products, and the archives of categories or of your product
types. Other posts stay at their German address, and links lead there.

With WooCommerce, a market can show your products without a translation,
when they are written in its language. On a site whose main language is
German, check "Products" and "Product categories" here and leave them
unchecked under "What gets translated". German (Austria) then shows each
product at an address under `/at/`. It is the same product, with one price
and one stock, while a translated product would be a second page without a
price (see [WooCommerce
products](ways-to-translate.md#woocommerce-products)). A language that
shows no market pages, such as English, then treats your products like any
page without a translation: "When a page is not translated" on its page
decides whether its lists show them.

An archive, such as a category, is shown in German (Austria) only while
something in it is shown there. Until then its address under `/at/` leads
to the German archive, so no visitor finds an empty page.

Search engines see a market page as a page of German (Austria): it has its
own address, its own language links and its own place in the sitemap.

Where German (Austria) does not show a page or an archive, the Translations
screen and the editor say why next to "Not in this market", for example
"Left out of German (Austria)." or "Nothing in it is shown in German
(Austria).", with the step that changes it.

## Pages your site builds itself

Some pages are not WordPress pages or posts: a product catalog, a price
comparison or a product finder that your theme or a plugin builds from its
own data. They already open under `/at/` with Austria's details. Once your
developer tells SiteChorus where each of them lives in each language (see
[Pages from your own rewrite rules](developer/markets.md#pages-from-your-own-rewrite-rules)),
search engines see them as pages of each market too: each names its own
address, links its versions in the other languages and has a place in each
language's sitemap, and the language switcher leads to its other version.

## Adapting a page

When a page needs other words for Austria, for example the names of
Austrian shops, choose "Adapt…" in the editor or on the Translations
screen. SiteChorus asks "Adapt for German (Austria)?", and "Make a draft"
gives you a draft with the text Austrian visitors see now. Change what
applies to Austria and publish it: it replaces the market page at the same
address. Translation runs never update an adapted page; they leave it to
you. When the German page changes, the adapted page shows as outdated, and
"What changed" lists the parts, so you decide what applies to Austria.

## Keeping a page in one country

Some pages are for one market only, such as an Austrian imprint or
"Shipping to Austria". Write the page in German (Austria) and, under "More"
in the editor, choose "Keep only in German (Austria)". This works for a page
that has no versions in other languages. No other language lists it or
counts it as missing, and runs leave it alone unless they name it. If
German (Switzerland) shows the pages of Austria and then those of Germany,
it shows a German page with the same address instead.

A German page that is wrong for Austria, such as the German imprint, can be
left out: choose "Leave out of German (Austria)" in the editor. Its address
under `/at/` then leads to the German page.

## Equivalents

Sometimes another page stands for this one in a market without being its
translation: the review of an Austrian shop for the review of a German
shop. Set it under "Equivalent in other languages" in the editor. The
language switcher then leads from one to the other. Search engines are
not told, because the pages say different things.

Choose an equivalent for each version separately. If the German review has
an English translation, the translation does not take over the German
review's equivalent: open it and choose its own, for example the English
version of the Austrian review.

## What the Overview reports

The "Your site" card of the Overview names setups that do less than they
seem to. Each comes with one link that leads to the fix:

- **"German (Switzerland) uses German's currency, Euro, but Switzerland
  usually uses Swiss Franc."** German (Switzerland) has no currency of its
  own, so it shows prices in German's euros. Choose "Edit German
  (Switzerland)" and choose its currency under "Market". When it has a
  currency of its own that the country does not usually use, the sentence
  reads "German (Switzerland) uses Euro, but Switzerland usually uses Swiss
  Franc." If the market sells in euros on purpose, you can leave it.
  Details a market takes from the language it falls back to, such as German
  (Austria) using German's euro and hotline, are how markets are meant to
  work, so they are not named here.
- **"German (Austria) shows no market pages yet: no kind of page is
  chosen."** Choose the kinds of pages and archives under Settings →
  Content → "Market pages" ("Choose kinds of pages").
- **"German (Austria) shows no market pages yet: none of the languages it
  falls back to is in German. Choose one under "Falls back to"."** Choose
  a German language under "Falls back to" ("Edit German (Austria)").

Only people who manage SiteChorus see these. A site without markets never
sees them.

## What search engines see

- Each market has its own addresses (`/at/…`), and search engines index
  each market's pages there, market pages and archives included. Content
  that is neither translated nor shown as market pages is listed once, at its
  address in your main language ([Content you do not
  translate](seo.md#content-you-do-not-translate)).
- The language links (hreflang) name each market's version, so a reader
  in Austria finds the Austrian page.
- SiteChorus never sends visitors to another market by their country or
  their browser's language. The language switcher lets them choose, and
  the suggestion bar ("Suggest the visitor's language", Settings →
  Addresses) never suggests another market of the language a visitor is
  reading.
- A hidden market, such as German (Switzerland) before you launch it, is
  invisible to visitors and search engines until it goes live.
