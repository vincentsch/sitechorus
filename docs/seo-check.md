# The SEO check

The SEO check says what search engines may get wrong about your site's
languages. It reads what SiteChorus, WordPress and your SEO plugin store,
opens no page and changes nothing. You find it in wp-admin under
SiteChorus → Overview, in the "Search engines" card ("Open the check"),
in `GET /seo/check`, in `wp sitechorus seo check` and in the `sitechorus`
tool's `sitechorus seo check`. In the API's answer, each finding links to
its section on this page.

SiteChorus checks once a day by itself while the site has a language
besides the main one. "Check now" or "Check again" on the Search engines
screen starts a check in the background, and `wp sitechorus seo check
--again` checks at once in the terminal. The findings about your SEO
plugin's fields come only with The SEO Framework, Yoast SEO or Rank Math
active. Four findings, `links_other_language`, `titles_shared`,
`images_alt_missing` and `images_version_missing`, are only about the
languages besides the main one.

Findings come in three kinds: a problem (`error`) is something search
engines get wrong now, a finding to look at (`warning`) is something they
likely get wrong or a part of the site they leave out, and a finding that
is good to know (`notice`) is often on purpose. The screen shows them in
the cards "Problems", "Worth a look" and "Good to know", and the sentence
on the Overview's card counts the first two: "Checked today at 09:12: 2
problems, 3 to look at."

## When a check stops

### `failed`

The last check stopped before it was done: a step of it ran into an
error, WordPress's background tasks reported that it failed, or it went
half an hour without a step while nothing of it waited or ran. A check
that `wp sitechorus seo check --again` works through also stops when a
step comes more than two minutes after the one before. The findings you
see are from the check before, if there was one. Check again; if it stops
again, look in the site's error log, where SiteChorus writes the error a
step ran into.

A check whose next step only waits for the site's scheduled tasks, for
example on a site whose server runs them once an hour, has not stopped:
it goes on when they run.

When WordPress's background tasks are not ready, as on a network site
where they never ran, "Check now" and "Check again" start nothing and say
so. `wp sitechorus seo check --again` needs no background tasks, so it
checks there too.

## Problems

### `alternate_redirects`

Your SEO plugin redirects pages elsewhere, but their versions in other
languages list them as their versions, so search engines miss the links
back. Only pages of live languages that another version lists count.
Remove the redirect, or unlink the page from its translations. Redirects
kept in Rank Math's own table of redirects are not read.

### `canonical_conflict`

Pages name another address as their canonical address in your SEO plugin,
often their original in another language, so search engines treat them as
copies and ignore their language links. Only pages of live languages that
another version lists count. Remove the canonical address in each page's
SEO settings.

### `site_not_public`

WordPress asks search engines not to index this site, so SiteChorus adds
no language links. Turn off "Discourage search engines from indexing this
site" under Settings → Reading when the site is ready.

## Worth a look

### `hidden_language_linked`

Published pages of your live languages link to pages of a language that
is still hidden, so visitors and search engines get an error there. A
link counts when its address is one of the hidden language's, or when it
leads to one of its pages. A link that SiteChorus leads to a version in
the linking page's own language does not count. Make the language live,
or change the links.

### `links_other_language`

Links on a language's pages lead to pages in other languages that have no
published version in this one. The pages that hold the links are the
language's own published pages and posts: its translations and the pages
written in it. A link to a page with a version in this language does not
count, because visitors get that version. Only the languages besides the
main one are checked. For a market language that shows market pages, the
finding says "own pages", because a market page is its original and its
links count under the original's language. Translate the pages the links
lead to, or change the links; `wp sitechorus seo links --edition=<language>`
has the counts, also for the main language.

### `seo_text_untranslated`

Published translations in a language besides the main one still have the
SEO title or description of their original in your SEO plugin, so search
results show them in the original's language. A text counts when it is
the same as the original's and has at least three words, not counting the
plugin's variables. Social titles and descriptions are not compared, and
neither are two variants of one language, such as German and German
(Austria), whose texts are meant to agree. Translate the SEO title and
description side by side, or translate the pages again.

### `adapted_seo_text_untranslated`

Adapted versions still have the SEO title or description of the page they
were adapted from, in that page's language. An adapted version from a
variant of its own language, such as German (Austria) from German, is not
compared. An adapted version is written for its market and is not
translated again, so write its own SEO title and description in your SEO
plugin.

### `titles_shared`

Several published pages of one language use the same title, so search
results cannot tell them apart. The titles compared are those of the
language's own published pages and posts: its translations and the pages
written in it. Titles in other languages are not compared, so a
translation may have its original's title. Empty titles are left out, and
titles that differ only in capital letters usually count as the same.
Only the languages besides the main one are checked. When the pages come
from originals with different titles, the finding says so: their
translations lost a difference. For a market language, it counts its own
pages; a market page is checked under its original's language. Give each
page its own title; `wp sitechorus seo titles --edition=<language>` lists
them all.

### `x_default_hidden`

The language that search engines get as the default version (x-default)
is still hidden, so pages get no x-default link until it goes live. Make
that language live, or choose another one under Settings → Addresses.

### `scheduled_tasks_off`

WordPress's scheduled tasks are off on this site and more than an hour
overdue, so SiteChorus's background work waits. Turn the scheduled tasks
on, or add a server cron job, as [Scheduled tasks](scheduled-tasks.md)
describes.

### `market_currency_unusual`

A market language uses a currency that its country does not usually use,
often one it takes from the language it falls back to, so its prices show
in that currency. Choose the market's currency in the Market group of the
language's page; when the market sells in that currency on purpose, you
can leave it.

### `market_pages_no_kinds`

Market languages are set to show market pages, the pages of the language
they fall back to, at their own addresses, but no kind of page and no
archive is chosen for that, so they show none yet. Choose them under
Settings → Content, "Market pages".

### `market_pages_no_source`

A market language is set to show market pages, but none of the languages
it falls back to is in its own language, so it has no pages to show. Choose
one, such as German for German (Austria), under "Falls back to" on the
language's page.

## Good to know

### `edition_hidden`

A language is hidden, so search engines see none of its pages yet. Go
live when it is ready.

### `images_alt_missing`

Images on a language's pages have no alt text in that language. The
images are those the language's own published pages and posts show:
featured images, gallery images and images in the content. An image whose
alt text is written in the content is left out, because that alt text is
part of the page and is translated with it. An image counts when its
Languages box has no alt text for this language, also when the main
language's alt text shows there instead. Only the languages besides the
main one are checked. Translate the image texts;
`wp sitechorus seo images --edition=<language>` lists them all.

### `images_version_missing`

Images on a language's pages have a version in another language, but not
in this one. SiteChorus cannot see words inside an image, so this is the
gap it can name. The images are those the language's own published pages
and posts show, and the finding names the other language when only one
has a version. Only the languages besides the main one are checked, as
the main language's pages show the image itself. If an image shows text,
add a version in this language in the image's Languages box.

### `index_building`

SiteChorus is still reading the links or the images of your pages, such
as right after an update, so the findings about them are not complete
yet. Check again when it is done. While WordPress's scheduled tasks do
not run, nothing finishes the reading, so the next step is to turn them
on.

### `shared_content`

Some of your content is not translated, such as WooCommerce products, so
every language shows the same pages. Search engines list them once, at
their addresses in your main language ([Content you do not
translate](seo.md#content-you-do-not-translate)). If that is intended,
there is nothing to do. What is translated is chosen under Settings →
Content, "What gets translated".

### `version_noindex`

Your SEO plugin keeps a version out of search engines while its original is
in them, so the original lists no such version. The page's own robots
setting or one of the plugin's general settings may do it. If the page is
ready, let search engines index it in your SEO plugin.

### `x_default_missing`

No language is the default version for search engines (x-default). Choose
one under Settings → Addresses, "Default version for search engines".
