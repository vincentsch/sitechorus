# Add your first language

This guide takes one new language from start to finish. The example is an
English site that adds German at `/de/`. The Overview in SiteChorus leads a
new site through the same steps. Its checklist "Set up SiteChorus" has four
steps: "Add a language", "Translate your content", "Add the language
switcher" and "Go live". People who manage SiteChorus see it until a
language besides the main one is live.

## What your site needs

| What | Version |
| --- | --- |
| WordPress | 6.9 or newer |
| PHP | 8.2 or newer |
| Translating with WordPress AI | WordPress 7.0 or newer |

On an older WordPress or PHP, SiteChorus stays switched off and the admin
says what to update, for example "Ask your host to update PHP."

SiteChorus works with the block editor, the classic editor, Markdown
written with Githuber MD, and LiveCanvas. On a multisite network, each site
sets up its own languages.

SiteChorus is free. There is no Pro version and no license key, and you
need no account. You can translate every page by hand. WordPress AI, DeepL
and UnSpar are optional, and each of them works with your own key or
account for that service.

## Install SiteChorus

1. Download [sitechorus.zip](https://github.com/vincentsch/sitechorus/releases/latest/download/sitechorus.zip),
   the newest release.
2. In your WordPress admin, open Plugins → Add Plugin → Upload Plugin,
   choose the file and click "Install Now".
3. Click "Activate Plugin".

SiteChorus is waiting for its review by the WordPress.org plugin directory.
Once it is listed there, WordPress finds it in its own plugin search and
shows new versions on the Plugins screen. Until then, you update by
uploading the newer zip the same way, and WordPress asks before it replaces
the version you have.

After you activate it, the Plugins screen says once to people who manage
SiteChorus: "SiteChorus is ready. Add a language, translate your content and
go live. Visitors see nothing until you say so." "Get started" opens
SiteChorus → Overview.

Activating changes nothing for visitors:

- Your site's language becomes the main language. It keeps the addresses
  your site has today, at the site address, and it is always live.
- Every post, page, category and tag you have belongs to the main language.
  On a large site this happens in the background, and nothing disappears
  while it runs.
- SiteChorus contacts no outside service on its own. Page loads and admin
  screens make no requests.

If Polylang runs on your site, SiteChorus leaves the site to it and offers
the import instead. See [Migrating from Polylang](migrating-from-polylang.md).

## How a new language starts

Every language you add starts hidden. A hidden language is there for you,
but not for your visitors:

- Visitors and search engines get "page not found" on its pages.
- It is not in the language switcher, in the sitemaps or in the language
  links for search engines.
- People who work on translations can open its pages while they are logged
  in. By default these are administrators and editors. Settings → General,
  "Who can translate", changes that.

Creating or publishing a translation does not change this. The language
stays hidden until you make it live in the last step.

## 1. Add a language

Click "Add a language" in the first step of the checklist. The same button
is on SiteChorus → Languages.

1. Search for German by its English name, its own name ("Deutsch") or its
   tag (`de`). Common languages are listed first.
2. Pick it. The dialog shows the address German will get, such as
   `example.com/de/`, hidden until you go live.
3. To change the address, open "Change address". You can type another
   prefix, or choose "On its own domain" for a domain such as `example.de`.
   Point the domain at this WordPress first.
4. For a language of one region, such as German for Austria, open "Add a
   region or market" and pick it under "Which region?". Its address then
   starts with `/de-at/`.
5. Click "Add German".

When WordPress's language files for German are missing and your site can
install them, the dialog also shows the ticked box "Install WordPress's
language files for the new language". Leave it ticked, and WordPress
downloads them from WordPress.org when you add the language. WordPress,
your theme and your plugins then show their own texts in German. If files
are missing later, the Languages screen says so and offers "Install".

SiteChorus says "Added German. It stays hidden until you make it live." The
step now reads "German, hidden at /de/." German has the ID `de`, which never
changes. You meet it in shortcodes and commands.

[Languages and addresses](addresses.md) explains every kind of address.
You can add market details after adding the language, see
[Selling into several countries](selling-into-several-countries.md). From
the command line, use `wp sitechorus editions create`, see
[WP-CLI commands](cli.md#languages).

## 2. Translate your content

The second step counts what is missing in German, for example "Posts,
pages, categories and tags: 48 items, about 31,000 words. Translate them in
one run, or page by page in the editor." It has two buttons:

- "Translate" opens the Translate dialog for everything missing. You choose
  how to translate, see an estimate and start a run. Nothing is
  translated until you click the button.
- "I will translate by hand" tells SiteChorus that you copy pages into
  German from Translations or the editor, translate them and publish them.

The dialog offers "By hand", "WordPress AI", "DeepL" and "UnSpar". A coding
agent translates from the terminal instead. You can mix them and change
your mind at any time. [Ways to translate](ways-to-translate.md) covers
each one.

To translate one page, open it in the editor. The "Translations" panel
lists each language with its state, such as Missing, and "Translate…"
opens the same dialog for that page. "By hand" copies the page into German
as a draft, which you translate in the editor or side by side. The other
sources show an estimate first, and you choose "Publish right away" or
"Save as drafts".

A translation is its own page, with its own address under `/de/`, its own
title and its own SEO fields. A new translation is never more public than
its original: a translation of a draft stays a draft.

What the step counts:

- Published posts, pages, categories and tags. A draft of an original is
  not missing in German.
- Every public kind of content, unless Settings → Content, "What gets
  translated", says otherwise. A kind set to "Keep in English" is not
  missing in other languages.
- Not [WooCommerce products](ways-to-translate.md#woocommerce-products),
  unless you choose them there.
- Not the items you leave in English on purpose with "Leave untranslated"
  on the Translations screen. "Translate after all" undoes it.
- Not templates, patterns and navigation menus. They are site parts,
  translated where they are used.

Images are not copied. Each image stays one file in the media library and
gets its alt text, caption, title and description in each language. An
image with words in it can show another image in German, chosen in the
image's "Languages" box.

The step is done when nothing is missing and no draft is left: "48 of 48
items are translated into German."

## 3. Add the language switcher

The third step offers what fits your theme:

- "Add to the header" puts the "Language switcher" block right after the
  first Navigation block in a block theme's header, or at the header's end
  when it has none, in the header of every language. Next to a Navigation
  block it gets that block's text size, which you can change in the Site
  Editor.
- "Add to the main menu" adds the "Language switcher" item at the end of a
  classic theme's main menu and of that menu's versions in other languages.
- "Place it myself" leaves it to you: the block, the menu item or the
  shortcode `[sitechorus_switcher]`.

If a switcher is already there, nothing changes. The step is also done when
SiteChorus finds a switcher on your site, also one your theme prints
itself. From the command line, `wp sitechorus switcher place header` does
the same, see [WP-CLI commands](cli.md#language-switcher).

Visitors never see a hidden language in the switcher. While German is
hidden, the switcher shows nothing to visitors, since they can see only one
language. You see German in it, marked "(hidden)". The options are in
[Languages and addresses](addresses.md#the-language-switcher).

You can add the switcher and go live as soon as one page or post is
published in German, even while other pages are still missing.

## Check German while it is hidden

Stay logged in and open the step's link "Open /de/". You see the German
pages as visitors will see them later, while visitors still get "page not
found" there. The admin bar shows "Languages: German" with this page in
your other languages, such as "English · Original". A language without a
version of the page offers "Translate…".

Before you go live, translate what surrounds your pages too:

- Menus of a classic theme: in Appearance → Menus, the SiteChorus box has a
  "Languages" section with "Make the German version".
- The site title and tagline: the "Your site" card on the Strings screen.
  Where a field is empty, the English one shows.
- Texts of your theme and plugins: the Strings screen.

## 4. Go live

Click "Go live" in the last step, or next to German on the Languages
screen. Before it changes anything, SiteChorus asks "Make German live?" and
says what visitors and search engines will get. It starts with "German
becomes visible at example.com/de/.", counts the pages and posts visitors
will see in German and says what happens to the missing ones. When the
switcher is not on your site yet, it offers "Add it first".

It counts the way the Overview does, so what you keep in English on purpose
is not missing. When no page or post is published in German yet, it warns
you: "Publish at least one translation first, or go live anyway."

Click "Go live". SiteChorus says "German is live. Visitors can see it now."
Visitors can now open the German pages you have published, while drafts
stay private. The switcher lists German, and search engines can find the
German pages through the language links and the German sitemap.

"Hide" on the Languages screen takes a language back. Visitors then get
"page not found" on its pages until you make it live again, and your
translations stay. From the command line, use `wp sitechorus editions launch de`
and `wp sitechorus editions hide de`, see [WP-CLI commands](cli.md#languages).
The `sitechorus` tool has `sitechorus editions launch de`, see
[The command line and logging in tools](logging-in.md).

## After the first language

Once a language is live, the Overview shows "How far your site is
translated, and what needs you." A language you add later starts hidden
again and gets a card, such as "French: 1 of 38 translated" with "Hidden.
Visitors and search engines do not see it yet." The card has "Translate"
while pages are missing, and "Go live" once a page or post is published in
French.

Next, tell translation sources about your readers in
[Translation notes](translation-notes.md), and keep translations in step
with their originals with [What changed](what-changed.md).
[Search engines](seo.md) and [the SEO check](seo-check.md) cover search.
Runs need WordPress's scheduled tasks, and the Overview says when they do
not run, see [Scheduled tasks](scheduled-tasks.md).
