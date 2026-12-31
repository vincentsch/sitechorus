# Languages and addresses

Every language in SiteChorus has its own addresses, so visitors and search
engines can tell the language of a page from its address alone. This guide
covers where each language lives, the addresses of translations, what a
language shows where a page is not translated, the language switcher and
the bar that suggests the visitor's language.

## Hidden and live languages

The main language is the language your site had before SiteChorus. It is
always live and cannot be hidden or removed. Choosing a different main
language is not possible yet.

Every language you add starts hidden. Visitors and search engines get
"page not found" on its pages, and only people who work on translations see
it while they are logged in. "Go live" makes it public, and "Hide" takes it
back, see [Add your first language](first-language.md).

SiteChorus → Languages lists every language with its address, how much is
translated and whether it is hidden or live. Each language's page holds its
name, with the "Name in German itself" that visitors see, its address and
its other settings. "Order" sets its place in lists and the language
switcher with "Move up" and "Move down", and on the Languages screen you
can drag the rows. "Remove this language" moves its content to the main
language, where it stays on the site unlinked, or deletes it. Its versions
of templates, patterns and navigation menus move too, and your pages go on
showing the main language's own.

## Where each language lives

| Address | Example | For |
| --- | --- | --- |
| At the site address | `example.com/about/` | The main language, so your addresses stay as they are |
| With a prefix | `example.com/de/about/` | Most languages you add |
| On its own domain | `example.de/about/` | A language with a domain of its own |

- Only the main language can be at the site address. It can also have a
  prefix or a domain. Then the site address sends visitors on to the main
  language's home.
- A new language gets its ID as its prefix, such as `/de/`. A prefix is
  lowercase letters and numbers, optionally joined by hyphens. It cannot
  start with `wp-` or be a word WordPress uses in addresses, such as `feed`
  or `page`.
- A domain is a host name like `example.de`, without `https://` or a path.
  Point the domain at this WordPress first.
- A language of one region, such as German for Austria, gets its own
  address like any other, `/de-at/` by default. Choosing the region sets
  the language tag and WordPress's language files. Market details for
  countries are in [Selling into several countries](selling-into-several-countries.md).
- The ID of a language never changes. To use another ID, add a new
  language.

Change the address on the language's page under "Address". Old links
redirect to the new address on their own.

With plain permalinks, or permalinks that start with `/index.php/`, there
are no prefixes. Links then add the language at the end of the address,
such as `?edition=de`, and the Languages screen offers "Open the permalink
settings". Any other permalink structure gives each language its own
address.

## Links follow the language

Links to posts, pages and categories always lead to their own language.
Archives, feeds, search and page numbers stay in the language the visitor
is reading. A post opened at another language's address sends the visitor
on to its own address. Links inside a translation lead to the linked page's
version in the same language once that version is published, while the
editor keeps the addresses you typed.

Blog pages, category pages and search results list the current language
only, unless it [shows the original](#when-a-page-is-not-translated) where
a page is not translated. Feeds always list the current
language only. In the admin, post lists have a "Languages" column and an
"All languages" filter. While you edit a German post, WordPress offers you
the German categories and tags, and one you add there is German too.
WordPress's own REST API works under each prefix too, such as
`/de/wp-json/wp/v2/posts`, see
[the notes for developers](developers.md#core-rest-api).

## Addresses of translations

Each language has its own page addresses. A translation source translates
the address when it creates a translation, such as `/de/ueber-uns/` for
`/about-us/`. Updates and translating again keep the address. You can change
it in the editor, as for any page.

A translation can also keep the original's address, so `/contact/` and
`/de/contact/` can both exist. Both languages can have a page called `blog`,
and an English and a German category may share a name. Within one language,
WordPress's rules stay as they are. Moving a page into a language where
another page already has its address is refused, with every clash listed.

## Translated address parts

Settings → Addresses, "Translated address parts", holds the words WordPress
puts into addresses, for each language other than the main one:

- "Start of post addresses", the fixed words at the start of your
  permalink structure, such as `blog` in `/blog/%postname%/`. It shows only
  when your structure starts with fixed words.
- "Category base", "Tag base", and a base for each other kind of content you
  translate that has one, such as "Product base": `/de/kategorie/garten/`
  instead of `/de/category/garten/`.
- "Author base", "Search word" and "Page word".

An empty field keeps the main language's word, which the field shows in
grey. Words work only with readable addresses: "Readable addresses are off,
so these words do nothing until you turn them on." Two parts of one
language cannot share a word. For the API, see
[addresses per language](api.md#addresses-per-language).

## Old addresses keep working

Old addresses redirect permanently to the new ones:

- an address word you changed, and the main language's word in a language
  that translates it;
- a language's earlier prefix or domain;
- an earlier address of a post within its own language, also when its
  original in another language has that address word today.

WordPress keeps no earlier addresses for pages, categories and tags. For
those, use a redirect plugin such as Redirection. More in
[the notes for developers](developers.md#redirects).

## When a page is not translated

Each language chooses under "When a page is not translated" what happens
where a page has no version in it yet:

- **"Leave it out"**, the default: "Visitors on German pages only see
  German content." Lists leave the page out, and the switcher treats it as
  missing. Without a published translation of your static front page, the
  German home shows its latest posts.
- **"Show the original, hidden from search engines"**: lists, archives and
  search in German include the English original once, linked to its own
  address. A German category also lists the posts of its original
  category. Without a German front page, the German home shows the
  original one with "This page is not available in German yet. You are
  reading the English version." above it. Search engines are asked not to
  index German pages that show only English content.
- **"Show the original as a market page"** appears only for a language with
  market details, see
  [Selling into several countries](selling-into-several-countries.md#choosing-market-pages-and-archives).

Feeds are the same with every choice: a language's feeds list only its own
posts.

## Content for some languages only

The "Show in languages" block shows the blocks inside it only on pages in
the languages you tick in its settings, such as a legal notice only German
pages need. The block reads "Only in German" in the editor. In classic
content and widgets, the shortcode does the same:

```text
[sitechorus_show editions="de"]Impressum: …[/sitechorus_show]
```

`de` is the ID of a language. Separate several IDs with commas.

## The language switcher

The switcher links each language to this page's version in that language.
It never links to a draft. Visitors never see a hidden language in it.
People who work on translations see hidden languages marked "(hidden)".
The switcher shows nothing to a visitor who can see only one language.

### Add it in one step

While you set up your first language, the Overview offers "Add to the
header" on a block theme and "Add to the main menu" on a classic theme. It
adds the switcher in every language at once. If a switcher is already
there, nothing changes. From the command line, use
`wp sitechorus switcher place header` or `wp sitechorus switcher place menu`,
see [WP-CLI commands](cli.md#language-switcher).

### Place it yourself

- **Block.** Add the "Language switcher" block in the Site Editor or in any
  content. Its text size can be set like that of any text block.
- **Menu item.** In Appearance → Menus, the "SiteChorus" box has the
  "Language switcher" item. Choose its options in the item's settings after
  adding it. It uses your theme's own menu markup, with the languages as a
  submenu for the dropdown. Items made with Polylang keep working.
- **Shortcode.** Use `[sitechorus_switcher]` where blocks and menus do not
  work, such as a classic widget.
- **Template function.** `sitechorus_switcher()` returns the switcher's
  markup for themes to print, see
  [the notes for developers](developers.md#language-switcher).

### Options

All four ways take the same options. The first choice is the default.

| Option | Choices | In the shortcode |
| --- | --- | --- |
| Layout | List, Dropdown, Other languages only | `layout="list"`, `"dropdown"`, `"links"` |
| Names | In their own language, In the page's language, Language codes, Title of the page in that language | `names="native"`, `"translated"`, `"code"`, `"title"` |
| Flags | Hide flags, Show flags | `flags="off"`, `"on"` |
| Current language | Show it, Hide it | `current="show"`, `"hide"` |
| When a page is not translated | Link to that language's home page, Show the language greyed out, Leave the language out | `missing="home"`, `"disabled"`, `"hide"` |

Names in their own language are each language's "Name in German itself".
Flags show only when you turn them on. A language shows the flag chosen
under "Flag" on its page; with "None" there, it shows the usual flag of its
language. In a language set to "Leave it out", an archive without posts in
that language counts as not translated, so the switcher never sends anyone
to an empty month, category or author page.

Content of a type you do not translate, such as WooCommerce products, is
there in every language. With "Link to that language's home page", its
switcher leads to the same content in the other language, not to the home
page.

With names as titles, the switcher becomes a link to this page in the other
language, named by that version's own title. On `/services/`, this
shortcode shows "Leistungen", the title of the German page:

```text
[sitechorus_switcher names="title" current="hide" missing="hide"]
```

The dropdown works without JavaScript and with the keyboard. Each entry
tells browsers and screen readers its language, and screen readers hear
"Leistungen (Deutsch)" for a title.

## The suggestion bar

Settings → Addresses, "Suggest the visitor's language", turns on a small
bar. It is off by default. It shows "once after the page loads to visitors
whose browser prefers another of your languages. Never a redirect, never
for search engines." A visitor whose browser prefers German, reading an
English page, sees "This page is also available in German." with "Switch
to German" and "No thanks".

- "Position" puts the bar at the "Bottom", the default, or the "Top".
- "Sentence per language" takes your own sentence of up to 200 characters,
  with a "Preview". Without one, the bar uses SiteChorus's translation for
  that language, or English when it has none.
- It suggests only live languages, and only when the page has a version in
  that language. It reads that version from the page's language links for
  search engines, so it stays away while WordPress asks search engines not
  to index your site.
- Both buttons keep the bar away for that language for 90 days. The
  visitor's browser remembers this in its own storage, not in a cookie.
  Nothing is sent to your site, so every visitor gets the same page and
  caching keeps working.
- People who work on translations never see it while logged in, and
  neither do search engines or browsers without JavaScript.

Through the API, the bar can also suggest the language's home when the page
has no version there, and take your own button texts, see
[the language switcher in the API](api.md#language-switcher).

## No redirects by browser language

SiteChorus never sends visitors to the language of their browser. A visitor
who opens `/de/` gets the German page, and the English address gets the
English page. So search engines see what visitors see, and a shared link
opens in the language it was shared in. Visitors who want another language
use the switcher or the bar.
