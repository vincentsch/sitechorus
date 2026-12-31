# Migrating from Polylang

SiteChorus can take a site over from Polylang in one step: its languages,
which page, post, category and tag is in which language, which ones are
translations of each other, the menus of each language and the translated
texts. Every ID stays as it is, and so does every address, except with
the two Polylang settings that [What changes](#what-changes) names. The
language codes stay Polylang's (`en`, `de`, …), and Polylang's data is
never changed or deleted, so you can go back. The import switches the
Polylang plugin off when it starts; its data stays.

## Activating SiteChorus next to Polylang

Activating SiteChorus while Polylang is active is safe: nothing changes
until you import. Until the import starts, SiteChorus leaves the site to
Polylang. Every address answers as before, with the same language, title
and links, and the editing screens show only Polylang's language boxes.
Right after activation, the Plugins screen shows people who manage
SiteChorus a notice once: "SiteChorus found Polylang. Nothing changes for
visitors until you import." with "Preview the import". The Overview shows
the import and nothing else, such as "Polylang data found: 2 languages,
212 linked pages and posts and 2 menus." The SiteChorus API and WP-CLI keep
working; `GET /status` has the warning `waiting_for_import`.

If you switched Polylang off yourself without importing, SiteChorus runs as
usual. The Overview offers the import under "Coming from Polylang", with
"Preview the import" and "Not now". After "Not now" it says "Noted. You can
still import from Polylang later from the Languages screen." As long as
Polylang's data is there, the Languages screen shows people who manage
SiteChorus "This site has Polylang data." with the link "Import from
Polylang". Once an import has finished, activating Polylang again never
puts SiteChorus back into waiting.

## What is taken over

| In Polylang | In SiteChorus |
| --- | --- |
| Each language | A language with Polylang's code as its ID, its name in its own language, its WordPress language files, direction, flag and order. The default language is the main one. |
| The language in addresses | "Directory" mode becomes prefixes such as `/de/`, with the default language at the site address when Polylang hid its prefix. Subdomains and domains become each language's own domain. |
| Inactive languages (Polylang Pro) | Hidden languages, which only people who work on translations see. Every other language is live. |
| The language of each page, post, category and tag | The same language. Items without a language join the main language, as new content does. |
| Translations of each other | Linked translations with the same members. The page in the main language is the original (without one, the earliest published page). Each published page and post translation starts as "Not checked yet"; one that is not published shows as Draft. Category and tag translations count as up to date. |
| Translated post types and taxonomies | Translated in SiteChorus too, also WooCommerce products, which SiteChorus does not translate by default. |
| The menus of each language at a theme location | The main language's menu stays at its location; the menus of the other languages become its versions. Menus and menu items keep their IDs. |
| Language switcher menu items | Kept as they are and shown as SiteChorus's language switcher, with their options. The setup checklist's switcher step is done. |
| Translated site title and tagline | The site title and tagline of that language. |
| Other translated texts (Strings translations) | The theme and plugin texts of SiteChorus, under the text domain `polylang`. |
| Translated media files | SiteChorus gives media files no language: the alt text, caption, title and description of a translated file become the original file's texts in that language. The extra files stay in the media library. |

## What is not taken over

- **The browser redirect.** SiteChorus never sends visitors to their
  browser's language. It can suggest their language instead (Settings →
  Addresses, "Suggest the visitor's language").
- **Synchronisation.** Polylang can keep categories, custom fields, page
  order and more the same between translations. SiteChorus does not keep
  them in step; its copy rules apply when a person copies a page.
- **Menus of other themes.** Only the active theme's menus are taken over.
- **Polylang Pro and add-on data** that SiteChorus has no use for, such as
  Polylang for WooCommerce's settings. The preview names what it found.

Where SiteChorus already holds links a person made, they stay, and the
preview lists every page that differs from Polylang with both sides.

## What changes

- Pages tell browsers their language with the short code: `en-US` becomes
  `en`, `de-DE` becomes `de`. The language links for search engines stay
  `en` and `de`.
- What each language lists where a page is not translated is your choice
  in the preview, one per language. "Leave it out", the default: German
  lists show only German pages, as with Polylang, and where a page has no
  German version, the switcher links the German home. "Show the original":
  German lists show the English page where a German one is missing, and
  search engines are asked not to index German pages that show only
  English content. Feeds always list
  only the posts of their own language. You can change the choice later on
  SiteChorus → Languages.
- Themes and plugins that ask WordPress for the site's language
  (`get_locale()`) get the page's language, as with Polylang: `de_DE` on
  German pages, so an SEO plugin's `og:locale` and a theme's labels follow
  the page.
- With Polylang's "language from the content" mode or its `/language/`
  base, addresses get a prefix such as `/de/`. Links with `?lang=de` keep
  working. The preview says for each language which addresses
  change.
- The import switches Polylang off when it starts, places the main
  language's menu at its theme location when another menu is there, and
  refreshes WordPress's address rules.

## Before you start: back up

Make a backup of the database (and the `wp-content` folder) first, with your
host's tool or `wp db export`. The import changes nothing of Polylang, but a
backup lets you go back to the minute. If you can, try the import on a copy
of your site first, such as a staging site.

## The preview

On SiteChorus → Overview, "Coming from Polylang" says what SiteChorus found.
"Preview the import" shows the report: What you have, what each language
lists (the choice above), What stays the same, What will change, What is
not taken over and How to go back. If something blocks the import, such as
a language code SiteChorus cannot use, the preview says what to do instead
of offering "Import".

From the command line, or through the API:

```sh
wp sitechorus import polylang --dry-run --format=table
wp sitechorus import polylang --dry-run --content-policy=fallback
curl -s -u "$USER:$APP_PASSWORD" -X POST -H "Content-Type: application/json" \
  -d '{"dry_run": true, "content_policies": {"de": "hide"}}' "$SITE/wp-json/sitechorus/v1/imports/polylang"
```

`--content-policy` sets one choice for every language; through the API,
`content_policies` takes one per language code (`hide` or `fallback`).
Without a choice, a new language gets `hide`, and a language SiteChorus
already has keeps its own.

## The import

In wp-admin, "Import" asks once more and names the two things that matter:
Polylang will be switched off, and nothing is deleted. The import then runs
in the background; you can leave the page and come back. It takes about a
minute on a typical site (the preview says how long for yours). Polylang is
switched off when it starts, so during it some pages of the other languages
may not show yet; they come back as the import places them. At the end
SiteChorus checks itself against Polylang and shows the result, with the
problems it found and what to do about each. Like all background work, the
import relies on WordPress's scheduled tasks (see
[Scheduled tasks](scheduled-tasks.md)); the WP-CLI command below works
through it in the terminal instead.

```sh
wp sitechorus import polylang --yes
```

`wp sitechorus import polylang` asks for confirmation unless you pass
`--yes`, works through the import in the terminal and prints the result with
its verification. Through the API, `POST /imports/polylang` with
`{"dry_run": false}` starts it and `GET /imports/{id}` follows it (see the
[API](api.md#coming-from-polylang)). The separate `sitechorus` tool runs
the same import from your own computer with `sitechorus import polylang`;
it needs a login with the Manage permission (see
[The command line and logging in tools](logging-in.md)).

The import works through about 200 posts and terms per batch, and every
step is safe to repeat, also on databases whose tables use MyISAM. Running
the import again changes nothing once everything matches. A batch that was
cut off starts again by itself a minute later, and
`wp sitechorus import resume <id>` continues an interrupted import in the
terminal. `wp sitechorus import show <id>` shows where an import stands. A
step that fails ends the import as failed, with the step and the reason,
and is not tried again by itself.

### Items with two languages

A page, post, category or tag can end up with two languages when two
requests give it a language each at the same moment, for example someone
saving it while the import placed it. Visitors see it in the first of the
two in alphabetical order. The preview counts these items: "The import
leaves each only one: its language in Polylang where the import takes it
over or where that ends a duplicate, otherwise the one visitors see."

An item linked to other translations follows a stricter rule, because a
set of translations has only one version per language:

- When no other translation in its set has the language visitors see, or
  the import moves the one that has it to another language, the item keeps
  that language, unless Polylang puts the item in its other language.
- When another translation in its set has the language visitors see too,
  the item moves to its other language, if that is its language in
  Polylang and no other translation in the set has it.
- In every other case both languages stay.

An item that is not linked also keeps both languages when its language in
Polylang would give it the address of another page in that language. Items
the import does not take over, such as items in the trash or of a type
Polylang never translated, keep the language visitors see, as long as
SiteChorus translates their type and no other translation in their set has
that language; otherwise both stay. The preview counts exactly these
changes. Activity names each change, such as "… had two languages. It is
now in German only." or "Moved … to German (it was in English). It had two
languages."

What the import cannot settle, its check reports as "… has two languages:
…", with the step that settles it:

- an item linked to translations: choose its language in its Translations
  box (to give it another language than the one visitors see, unlink it
  there first);
- any other item: `wp sitechorus set-language` or
  `PATCH /content/{kind}/{id}`;
- an item in the trash: restore it first;
- an item of a type SiteChorus no longer translates: add the type under
  SiteChorus → Settings → Content, "What gets translated", then start the
  import again.

## Afterwards: check the site

- Open the site and a few pages in each language, the menus and the
  language switcher.
- On a site that asks search engines not to index it ("Discourage search
  engines", as staging sites often do), SiteChorus prints no language links
  (hreflang) at all, and the Overview says so. To check the links a page
  would carry once the site is public, use
  `wp sitechorus seo alternates <address> --as-public` or
  `GET /seo/alternates?url=<address>&as_public=true`; neither changes
  anything.
- SiteChorus → Languages shows every language with its address and state.
- Polylang does not record which version of the original a translation
  was made from. So imported page and post translations start as "Not
  checked yet" (or as Draft when they are not published), and SiteChorus
  cannot show what changed before the import. The Overview lists them under
  Needs attention, such as "136 German translations came from Polylang and
  are not checked yet.", with "Check them" and "Mark all as up to date".
  Mark each one as up to date once you checked it; until then SiteChorus
  does not update it. From the command line,
  `wp sitechorus mark-up-to-date --all-not-checked --edition=de` marks
  all of one language; add `--dry-run` to see first what it would do.
- Your theme, plugins and snippets that call Polylang's `pll_*` functions
  keep working, and so do the language switcher items in your menus. See
  [Code written for Polylang](developers.md#code-written-for-polylang) for
  the functions SiteChorus answers and where its answers differ.

## Going back

Deactivate SiteChorus and activate Polylang again. Polylang's languages,
translations, menus and texts were never changed, so the site works as it
did before the import, with one exception: when the import placed the main
language's menu at a theme location (the preview names it), that menu
stays there. Put the menu you had back under Appearance → Menus, "Manage
Locations", if you want it.

## Coming from WPML

SiteChorus has no import from WPML. It answers WPML's common hooks for the
current language and an item's translations while WPML is not active, and
reads the `wpml-config.xml` files of themes and plugins, so code written
for WPML keeps working. See
[Code written for WPML](developers.md#code-written-for-wpml) and
[Plugins that ship wpml-config.xml](developers.md#plugins-that-ship-wpml-configxml).
