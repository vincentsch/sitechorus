# WP-CLI commands

SiteChorus adds `wp sitechorus` commands for languages, translation links,
the language index, coverage, translating posts yourself part by part,
taking a site over from Polylang, and exporting what SiteChorus knows
about your content.
They use the same rules and permissions as the admin screens and the API.

In these commands a language is called an edition, as in the API.

These are WP-CLI commands, run on the server as `wp sitechorus …`. The
separate `sitechorus` command-line tool talks to the API from anywhere and
has commands of its own (`sitechorus login`, `sitechorus content list` and
others). Where an API error's next step names a command, `next_step.cli` is
the `sitechorus` tool's and `next_step.wp_cli` the WP-CLI one, where WP-CLI
has that command.

## Output and exit codes

By default every command prints one JSON document with `schema_version`.
Commands that take `--format=table` (`editions list`, `status`, `coverage`,
`media texts`, `media versions`, `seo check`, `seo images`, `seo titles`, `menus list`, `site-texts list`, `sources list` and
`sources show`, `conflicts list`, `strings list`, `import polylang` and
`import show`) print a text table with it, and `settings get --format=yaml`
prints YAML; neither has `schema_version`. `export` prints the export's own
document, which has `format` instead. Errors of SiteChorus look like
this, with the same codes as the API:

```json
{
    "schema_version": 1,
    "error": {
        "code": "sitechorus_main_edition_must_be_live",
        "message": "The main language is always live, so it cannot be hidden.",
        "kind": "invalid",
        "details": {}
    }
}
```

| Exit code | Meaning |
| --- | --- |
| `0` | Success, including a dry run or a preview. |
| `1` | Invalid arguments or an unexpected failure (WP-CLI's own default), such as `sitechorus_export_failed` when the database did not answer in full. WP-CLI says what is wrong with the arguments as plain text, such as `Error: Parameter errors: missing --edition parameter`, not as JSON. Also a run that `--wait` stopped waiting for because it paused: the JSON holds the run as it is then, which has not finished (see Translation runs). |
| `2` | Refused by a SiteChorus rule, a validation or a permission check, for example `sitechorus_slug_taken` when `link` or `editions delete --reassign-to` would move a post or term to an address another one already uses in that language; `details.conflicts` lists each of them. |
| `3` | A language, post or term was not found. |

Without `--user`, the person at the server's command line is trusted, as with
every other WP-CLI command. With `--user=<login>`, the command runs as that
user and their SiteChorus permissions apply.

## Languages

```sh
wp sitechorus editions list [--format=json|table]
wp sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name> [--native-name=<name>] [--prefix=<prefix>|--domain=<domain>] [--direction=ltr|rtl] [--fallback-locale=<locale>] [--fallback-edition=<id>] [--flag=<code>] [--market=<json>] [--content-policy=<policy>] [--update-rule=publish|draft|flag_only] [--order=<n>] [--dry-run]
wp sitechorus editions update <id> [--language=<tag>] [--locale=<locale>] [--name=<name>] [--native-name=<name>] [--prefix=<prefix>|--domain=<domain>|--root] [--direction=ltr|rtl] [--fallback-locale=<locale>] [--fallback-edition=<id>] [--flag=<code>] [--market=<json>] [--content-policy=<policy>] [--update-rule=publish|draft|flag_only] [--auto-translate-new=<source|off>] [--order=<n>] [--main] [--dry-run]
wp sitechorus editions launch <id> [--dry-run]
wp sitechorus editions hide <id> [--dry-run]
wp sitechorus editions reorder <id>... [--dry-run]
wp sitechorus editions delete <id> [--reassign-to=<id>|--delete-content] [--apply]
wp sitechorus editions dismiss-offer <id> [--dry-run]
```

New languages start hidden at the prefix of their ID, for example `/de/`. The
main language is always live and cannot be hidden or deleted.

`--auto-translate-new=<source>` makes a language translate new pages and
posts of the main language by itself, a few minutes after they are
published, with a source that translates in runs (`unspar`,
`wordpress-ai`, `deepl`); `--auto-translate-new=off` turns it off. Turning it on
needs `--user`, because the runs start for that person, without a
confirmed estimate and within the source's monthly cap; turning it off
does not. Changing any other field keeps it. The output is the language,
whose `auto_translate_new` has the setting and its `sentence`, and the
table of `editions list` shows the source in its `auto_translate_new`
column:

```sh
wp sitechorus editions update en --auto-translate-new=unspar --user=lena
wp sitechorus editions update en --auto-translate-new=off
```

`--market` sets a language's market details as JSON, the whole market at
once; `--market=null` removes them, which is refused while the language
shows market pages. `--content-policy=market_pages` ("Show the original as
a market page") needs market details. Every language except the main one
can fall back to another (`--fallback-edition`), which decides where
missing market details and market pages come from (see
[Markets](developer/markets.md)):

```sh
wp sitechorus editions update de-at --fallback-edition=de --market='{"country":"AT","currency":"EUR","units":"metric","data":{"partner_tag":"at-21"}}'
wp sitechorus editions update de-at --content-policy=market_pages
```

Deleting a language previews by default. Run it without `--apply` first, read
the report, then run it again with `--apply`:

```sh
# French still has content: move it to English.
wp sitechorus editions delete fr --reassign-to=en
wp sitechorus editions delete fr --reassign-to=en --apply
```

- `--reassign-to` moves the language's posts and terms to another language.
  If a post's translations already include that language, the post is
  unlinked first.
- Templates, template parts, synced patterns and navigation menus have no
  address, so a slug the other language already uses does not stop the move:
  they get a free one, such as `de-header` or `main-menu-2`, and their entry
  in `moved` names it as `new_slug`. The other language goes on showing its
  own header, templates and menus.
- `--delete-content` unlinks the language's posts, moves them to the main
  language and to the trash, and deletes its terms. A post restored from the
  trash later is an ordinary post in the main language.
- A language another language falls back to cannot be deleted.
- The report names each item it moves or removes: every entry of `moved`,
  `trashed` and `deleted_terms` has `kind`, `id`, `type` (the post type or
  taxonomy), `title` (the title or name as it was before the change),
  `left_group` and `group_member`, in the preview and after `--apply`. For
  a move that leaves its translations, `group_member` (`id`, `title`) is
  the version already in the target language, which stays linked to the
  original; it is empty otherwise.
- The report's `summary` says what the delete would do in the preview and
  what it did after `--apply`: "Delete the language French." and "Move 4
  posts and terms to German." become "Deleted the language French." and
  "Moved 4 posts and terms to German."

`editions launch` and `editions hide` print what `POST /editions/{id}/launch`
and `/hide` answer, also without `--dry-run`: `facts` and `summary`. A
launch says what visitors can see now ("German is live at
example.com/de/.", "Visitors can see 12 of 30 pages and posts in German. …"),
with pages and posts (`facts.posts`) apart from categories and tags
(`facts.terms`), and when categories or tags have no version yet what
visitors see of them ("3 categories and tags have no German version yet,
so German pages leave them out, also in menus."). Hiding says what it
does: visitors get a 404 on the language's pages (`facts.public` counts
the published pages and posts), the switcher, the language links and the
sitemap leave it out, search engines drop its pages over time, and its
translations stay. A language that is already live or hidden changes
nothing: `changed` is false and the summary says "Nothing changed."

When a language's translation notes, glossary entries or market details
change, what needs attention (the Overview and `status`) offers to
translate its pages again (`notes_changed`). `editions dismiss-offer` is
its "Not now": it removes the offer for everyone and prints what `POST /editions/{id}/dismiss-offer`
answers, with a `summary` ("Nothing to dismiss." and `changed: false` when
there is no offer). A run that translates the language again removes it
too. In JSON, `editions list` shows each language's `translator_lines`,
the English lines every translation source gets for it.

## Market pages

```sh
wp sitechorus market-pages list --edition=<id> [--kind=post|term] [--format=json|table]
wp sitechorus market-pages leave-out <id> --edition=<id> [--undo] [--dry-run]
```

A language with market details that shows market pages shows the chosen
kinds of pages, and the archives of the chosen categories, tags and other
terms, of the nearest language of its fallback chain that shares its base
language, at its own address, where it has no version of its own. Choose
them under SiteChorus → Settings → Content or with `PATCH /settings`;
`settings get market_page_post_types` and `settings get
market_page_taxonomies` print them. `market-pages list` lists the pages and
posts, then the archives, as `GET /content?edition=<id>&status=market_page`
does; `--kind=post` and `--kind=term` list one of the two. Each item's
`translations.<id>.url` is its market address, and the table has one row per
item with `kind`, `id`, `type`, `title`, `edition` and `url`. `market-pages
leave-out`
leaves an original, and with it its whole group, out of a market language,
as `POST /content/post/{id}/market-page` does: its market address then
leads to its own address, and it is left untranslated there
(`left_untranslated_by: "market"`, `market_reason: "left_out"`). `--undo`
shows it there again, unless another page has its address in that language
(`sitechorus_slug_taken`, which names that page). The mark can be set before
the language shows market pages. A single archive cannot be left out.

```sh
wp sitechorus market-pages leave-out 41 --edition=de-at
# {"action": "market_page", "changed": true, "shown": false, "status": "left_untranslated",
#  "summary": ["/at/impressum/ now leads to /impressum/."], …}
```

## Adapted versions, pages in one language, equivalents

```sh
wp sitechorus adapt <id> --edition=<id> [--dry-run]
wp sitechorus set-role <id> <translation|adaptation|market_only|none> [--dry-run]
wp sitechorus equivalents set <id> <edition>=<post id|none>... [--dry-run]
```

`adapt` makes a draft of a post for a language whose text will differ from
the original on purpose, such as the Austrian version of a German guide. It
starts with the page that language shows now and keeps its address when it is
free there. No run and no automatic update ever writes an adapted version;
it still shows as outdated when its original changes, so you can bring the
change over yourself. `set-role` turns a translation into an adapted version
(`adaptation`) and back (`translation`); runs of the page it was made from
then update it again. For a post without versions,
`market_only` keeps it only in its own language, such as a legal page for
one country, and `none` ends that. `equivalents set` names the page that
stands for a post in another language without being its translation; the
language switcher leads there, and `none` removes one. All three take pages,
posts and other post types, not terms, and answer JSON with a `summary`, as
the API does (see "Markets" in [api.md](api.md)).

```sh
wp sitechorus adapt 41 --edition=de-at --dry-run
wp sitechorus set-role 98 translation
wp sitechorus set-role 60 market_only
wp sitechorus equivalents set 44 de-at=45 de-ch=none
```

## Translation links

```sh
wp sitechorus link <post|term> <member> <member>... [--dry-run]
wp sitechorus unlink <post|term> <id> [--apply]
wp sitechorus set-language <post|term> <id> --edition=<id> [--dry-run]
```

A member is a post ID or a term ID, optionally followed by `:<language>` to
move it to that language first.

```sh
# English post 12 exists; post 34 was written in German but is still marked as English.
wp sitechorus link post 12 34:de
# Link category 5 (English) with category 9, which becomes German.
wp sitechorus link term 5 9:de
# See what unlinking post 34 would do, then do it.
wp sitechorus unlink post 34
wp sitechorus unlink post 34 --apply
# Post 56 is not linked and was written in German.
wp sitechorus set-language post 56 --edition=de
```

`unlink` prints a `summary` in both modes: "Take "Kontakt" out of its
translations. Its language stays." in the preview, "Took "Kontakt" out of
its translations. It kept its language." after `--apply`, and whether the
group ended because no translations were left.

`set-language` changes the language of a post or term that is not linked to
translations, as `PATCH /content/{kind}/{id}` does. A linked one is refused
(exit code 2): unlink it first. So is one that would share its address with
another one in that language. A template, template part, synced pattern or
navigation menu has no address and gets a free slug there instead
(`new_slug`).

A group of translations has at most one post or term per language. If one of
the members already has translations, the others join them; two separate
groups are never merged. When the original is unlinked, the member in the
main language, or else the oldest, becomes the original.

`link` names every member and move by `type` and `title`, and its `summary`
says, also without `--dry-run`, what it did and what stayed the same: the
members with their languages, each move to another language, that the
texts and publication states did not change, that the addresses did not
change when nothing moved, and which page or post is Not checked yet now.

## Language index

```sh
wp sitechorus index rebuild [--dry-run]
```

The index is a fast copy of the language and translation links stored with
each post and term. Rebuilding it is always safe; the report lists how many
rows were added, removed and changed. A rebuild also recounts, for each
category and tag, how many published posts of its own language it has.

## Where the site stands

```sh
wp sitechorus status [--format=json|table]
wp sitechorus coverage [--by=edition|type] [--format=json|table]
```

`status` prints one short summary per language (up to date, outdated,
missing, drafts, not checked yet, words to translate, decisions waiting).
Its JSON also holds what the Overview screen and `GET /status` show:
`setup` (the setup checklist: add a language, translate, add the
switcher, go live, each with `done`, `current`, its sentence and its next
step; `null` with `--user` for someone who cannot manage SiteChorus),
`attention` (at most eight things that need a person, each a sentence with
its action), `running_jobs` and `warnings` (plain permalinks, missing
language files). `--format=table` lists the languages only.
`coverage` prints the same rows as `GET /coverage`: per language, or per
language and post type or taxonomy, with posts and terms in rows of their
own. In a language that shows market pages, the pages, posts and archives
of categories and tags it shows as market pages count in `market_pages`,
neither translated nor missing, and what it does not show in
`left_untranslated`. Its JSON also has `counted`: the post types and
taxonomies it counts and a sentence about what it leaves out (site parts
and unpublished originals), and `media`: per language, how many images the
content shows and how many of them miss a text there. `status` adds the same number as
`images_missing` to each language. A run's row in `attention` goes away
once its failed items are in order (translated by a later run, or marked as
up to date); `jobs dismiss` removes it before that.

## Media texts

```sh
wp sitechorus media texts 57 [--format=json|table]
wp sitechorus media set-texts 57 --edition=de --alt="Tomatenpflanzen im Hochbeet" --caption= [--dry-run]
```

`media texts` prints what `GET /media/{id}/texts` answers: the main
language's texts (the file's own fields) and each other language's own
texts, with `null` where the main language's text shows. `media set-texts`
sets the texts you name for one language other than the main one. An empty
value, as in `--caption=`, removes that text so the main language's shows;
texts you leave out stay as they are. Each text is at most 1,000
characters.

Runs fill image texts too: `translate` of posts with WordPress AI, DeepL or
UnSpar also fills the empty texts of their images, and `translate --kind=media`
translates images on their own (see "Translating with a translation
source"). A run never changes a text that is already stored.

### Image versions

```sh
wp sitechorus media versions 57 [--format=json|table]
wp sitechorus media set-version 57 --edition=en --image=58 [--dry-run]
wp sitechorus media remove-version 57 --edition=en [--dry-run]
```

An image version is another image from the media library that a
language's pages show wherever the image appears, with the image's own
texts in that language: use it for images with words in them, such as a
logo, a featured image with a headline or an infographic. `media versions`
prints what `GET /media/{id}/versions` answers: the languages with a
version (`versions`), the languages where this image stands in for another
one (`version_of`) and a `sentence`; the table has one row per language
with `shows` set to `version` or `instead of`. `media set-version` and
`media remove-version` print what `PUT` and `DELETE
/media/{id}/versions/{edition}` answer, with a `summary`. The main language
always shows the image itself, a version has no versions of its own, and
an image stands in for at most one image in each language
(`sitechorus_invalid_media_version` with `details.reason`, exit code 2).

## Menus

```sh
wp sitechorus menus list [--format=json|table]
wp sitechorus menus translate 12 --edition=de [--dry-run]
wp sitechorus menus unlink 12 --edition=de [--dry-run]
wp menu item update 812 --title="Besuch buchen"   # WordPress's own command
```

`menus list` prints what `GET /menus` answers: every menu with its theme
locations, its language and its versions, and for each version in
`untranslated` its labels, descriptions and title attributes that are still
the same as in the main menu; the table's `untranslated` column counts them.
`menus translate` makes a menu's version in a language, as
`POST /menus/{id}/translations` does, reports the items it left off because
their page has no translation yet, and lists in `items.untranslated` the
texts it copied that are still the same as in the main menu (on a dry run
with the main menu's item IDs). Set those texts with WordPress's own
`wp menu item update <item id> --title=<label>` (also `--description` and
`--attr-title`), or through `PUT /menus/{id}/texts/{edition}`. `menus
unlink` removes the link between a menu and its version; both menus stay.
Its `summary` says what it would do and, without `--dry-run`, what it did:
"Unlinked "Hauptmenü" from "Main menu". German pages now show "Main menu"
with its links mapped, and "Hauptmenü" stays as an ordinary menu."

## Site texts

```sh
wp sitechorus site-texts list [--format=json|table]
wp sitechorus site-texts set --edition=de blogdescription="Gemüse aus unserem Garten" blogname= [--dry-run]
```

`site-texts list` prints what `GET /site-texts` answers. `site-texts set`
sets the texts you name for one language other than the main one, each as
`<key>=<text>`; an empty text, as in `blogname=`, removes the language's own
so the main language's shows.

## Settings

```sh
wp sitechorus settings get [<field>] [--format=json|yaml]
wp sitechorus settings set [--keep-activity=<value>] [--keep-old-change-records=<value>] [--translatable-post-types=<types>] [--translatable-taxonomies=<taxonomies>] [--dry-run]
```

`settings get` prints what `GET /settings` answers, JSON by default, or
only one field such as `rule_sources`: the rules in effect that came from a
theme's or plugin's `wpml-config.xml`, with the file and the theme or plugin
that declared each (see [Plugins that ship
wpml-config.xml](developers.md#plugins-that-ship-wpml-configxml)),
`type_notes`: with WooCommerce, what a translated product and a translated
product category, tag, brand or attribute does not get, or
`bases_main`: the main language's words that each key of `bases`
translates, `front` included (the fixed words at the start of the
permalink structure). Change settings with `settings set`, `PATCH
/settings` or under SiteChorus → Settings.

`settings set` changes how long SiteChorus keeps records and which types
are translated, as `PATCH /settings` does, and prints its answer.

`--keep-activity` is `90_days`, `1_year` (the default), `2_years` or
`forever`, and Activity entries older than that are deleted once a day,
except the records of who erased personal data and who changed rights;
`--keep-old-change-records` is `3_months`, `1_year` (the default) or
`forever`, how long the copy of an original that a newer copy replaced is
kept (the current one always stays).
Any other value is refused with `sitechorus_invalid_setting` and exit code
2; without an option the command exits with 1. These are the settings of
SiteChorus → Settings → Data and privacy. The answer names the settings in
words, as Activity does ("Would change how long activity is kept." on a
dry run, "Changed how long activity is kept." after it), and its
`notes_changed` is empty: these settings change no language's translation
instructions.

`--translatable-post-types` and `--translatable-taxonomies` take names
separated by commas, or `default`. A list replaces the one before, so name
every type you want translated; `settings get translated_now` shows the
current ones. The default is every public type and the parts a site is
built from, without WooCommerce's products and the taxonomies only they
use. When you turn products on, the answer says what a translation of them
does not get:

```sh
wp sitechorus settings set --translatable-post-types=post,page,product --dry-run
# "summary": ["Would change which content is translated.",
#             "WooCommerce products: a translation gets no price, stock, variations or gallery, so visitors cannot buy it."]
wp sitechorus settings set --translatable-post-types=default
```

## Translation sources

```sh
wp sitechorus sources list [--format=json|table]
wp sitechorus sources show <id> [--format=json|table]
wp sitechorus sources set <id> [--monthly-cap=<n>|none] [--quality=economy|standard] [--auto-update=on|off] [--dry-run]
wp sitechorus sources test <id>
wp sitechorus sources deepl key [--dry-run] < deepl-key.txt
wp sitechorus sources deepl remove-key [--dry-run]
wp sitechorus sources unspar key [--dry-run] < unspar-key.txt
wp sitechorus sources unspar disconnect [--dry-run]
```

`sources list` and `sources show` print what `GET /sources` and `GET
/sources/{id}` answer and contact no provider; for UnSpar `show` includes the
team, credits, free words and this month's use from the last check, for
DeepL the saved key's last four characters and plan (never the key), the
plan's use as DeepL last reported it and, per language, which of the
translation notes DeepL follows.
`sources set` changes a source's monthly cap (in its unit: characters for
DeepL, credits for UnSpar, words for WordPress AI), UnSpar's quality or
automatic updates, as `PATCH /sources/{id}` does. `--auto-update=on` needs `--user`, because the
automatic runs start for that person: `wp sitechorus sources set unspar
--auto-update=on --user=lena`. It prints `fields`, the settings that
changed, and a `summary` with one sentence for each ("Set the monthly cap
of DeepL to 100,000 characters."; with `--dry-run` "Would set the monthly
cap of DeepL to 100,000 characters.", and "Nothing changed." when nothing
did). `sources deepl key`, `remove-key` and `unspar key` print the same,
naming a DeepL key by its last four characters at most ("Saved the DeepL
key ending in 3f9a."). `sources test` checks a source for real; for DeepL it reads the plan's
use and DeepL's languages, which use no characters, and prints "DeepL
accepted the key. 480,000 characters left on your DeepL plan." `sources
deepl key` checks a DeepL API key read from standard input with DeepL and
saves it only when DeepL accepts it (Free keys end in `:fx`; both Free and
paid keys work); it is stored encrypted and never printed, and with
`--dry-run` nothing is contacted or saved. `sources deepl remove-key`
forgets the key, the plan's use and the glossary IDs on this site without
contacting DeepL; glossaries SiteChorus made stay in the DeepL account.
`sources
unspar key` connects UnSpar with a team API key read from standard input,
so it stays out of the shell history; it is stored encrypted and never
printed. `sources unspar disconnect` ends this site's connection in UnSpar
(with a team key, UnSpar removes the site from its connected sites and the
key itself stays valid) and forgets it here. On a copy of the site, whose
connection belongs to another address, or for a connection that has
already ended, it only forgets it here and UnSpar is not asked. Its
`summary` says which, with `--dry-run` and without; when UnSpar did not
answer, `note` says what is left to do there. Connecting UnSpar
in the browser happens in wp-admin, under SiteChorus → Settings →
Translation sources.

## Language switcher

```sh
wp sitechorus switcher list
wp sitechorus switcher place header [--dry-run]
wp sitechorus switcher place menu [--menu=12] [--dry-run]
```

`switcher list` prints what `GET /switcher/placements` answers: every
switcher on the site (blocks in templates, template parts and posts, menu
items, Polylang's language switcher items after a Polylang import,
shortcodes), the `sentences` that say which languages' pages show it, and
where the setup would add one. A saved copy of the header is listed under
the language that owns it; a language without its own copy shows the main
language's. A switcher that the theme or a plugin prints from PHP is stored
nowhere, so `found` never lists it: `seen` names the last page that asked
for it (`how`, `url`, `at`), and `placed` is true when a switcher was found
or a page asked for one within the last 30 days. `switcher place` adds
it to the header of a block theme or to the end of a menu and its versions
in other languages, as `POST /switcher/placements` does; a switcher that is
already there changes nothing.

## Coming from Polylang

```sh
wp sitechorus import polylang --dry-run [--content-policy=hide|fallback] [--format=json|table]
wp sitechorus import polylang [--content-policy=hide|fallback] [--yes] [--format=json|table]
wp sitechorus import show <id> [--format=json|table]
wp sitechorus import resume <id> [--format=json|table]
```

`import polylang --dry-run` prints the report of `POST /imports/polylang`
with `dry_run: true`, and changes nothing. Without `--dry-run` the command
lists the changes outside SiteChorus (Polylang switched off, a menu placed
at a theme location, the address rules refreshed), asks for confirmation
unless you pass `--yes`, switches Polylang off and works through the import
here, with its progress on STDERR, then prints the import with its
verification. When Polylang was active, the import continues in a new
process without it. `import show` prints an import as `GET /imports/{id}`
does; `import resume` works through an interrupted import here.

`--content-policy` chooses what every language other than the main one
lists where its own page is missing: `hide` ("Leave it out", the default:
only its own pages, and the switcher links its home where a page has no
version) or `fallback` ("Show the original": the main language's page,
kept out of search engines). A language SiteChorus already has keeps its
own policy without the option. Feeds list only their language's posts
either way.

JSON is the default; `--format=table` prints the report's sections as text
for people: What you have, What stays the same, What will change, What is
not taken over, Skipped, What blocks the import and How to go back. The
whole move is described in [Migrating from Polylang](migrating-from-polylang.md).

## Export

```sh
wp sitechorus export > ~/sitechorus-export.json
wp sitechorus export --out=/home/me/sitechorus-export.json
wp sitechorus export | jq '.groups | length'
```

`export` prints what SiteChorus knows about the site's content as one
JSON document: your languages, which pages are translations of each other and
where they came from, the choices you made, translated texts and settings.
It is the document `GET /export` answers and "Download the export" under
SiteChorus → Settings → Data and privacy saves; its sections are listed in
[the API documentation](api.md#export). Keys, passwords, the sign-ins of
connected tools and people are never in it, and your pages, menus and images
themselves are in WordPress's own export (`wp export`). The command changes
nothing.

With `--out=<file>` it writes the document to that file instead and prints
its path (`file`) and size (`bytes`). Only the file's owner can read it. A
file with that name is replaced only once the new one is written in full:
the document goes to a hidden file in the same folder first, so a full disk
or a stopped command leaves the old file as it was. A command that is killed
can leave that hidden file behind; the next export with the same `--out`
removes it. A file that cannot be written ends the command with exit code 1
and a sentence that names it; so does a database that did not answer in full
(`sitechorus_export_failed`, printed as JSON).

Keep the file outside the folder visitors can reach, which is often the one
you run `wp` in: the export also names pages that are not published.

## Search engines

```sh
wp sitechorus seo check [--again] [--format=json|table]
wp sitechorus seo alternates https://example.com/de/tomaten/
wp sitechorus seo alternates https://example.com/ https://example.com/de/
wp sitechorus seo alternates https://staging.example.com/de/ --as-public
wp sitechorus seo links --edition=en
wp sitechorus seo images --edition=en [--format=json|table]
wp sitechorus seo titles --edition=en [--format=json|table]
wp sitechorus seo indexnow --notify=on|off [--dry-run]
```

`seo check` prints what `GET /seo/check` answers: what search engines may
get wrong about the site's languages, from the last finished SEO check. A
check reads what SiteChorus, WordPress and the active SEO plugin store,
opens no page and changes nothing; one runs by itself every day while the
site has a second language. `sentence` and `counts` sum it up, and each of
the `findings` has a `severity` (`error`, `warning` or `notice`), a
`message`, the first 20 of the pages, images or titles it is about
(`items`, with `count` for all of them) and one `next_step`. Before the
first check `status` is `never` and `findings` is null. `--again` checks now,
in this command, says how far it is on STDERR, stores the result for
everyone and prints it; a check that is queued or running gives way to it.
It needs none of WordPress's background tasks, so it also checks where
`POST /seo/check` is refused. The table has one row per finding with its
severity, its language, the sentence and the command or sentence of its
next step, and prints the `sentence` after them. The exit code is 0 with
and without findings. A check that stopped before its end reads `failed`,
with the findings of the check before and a `next_step`; when the check
`--again` runs stops, because a step threw or came more than two minutes
after the one before, the command says so on STDERR and exits 1, and
SiteChorus writes what a step threw to the site's error log. What each
finding means is described in [the SEO check's page](seo-check.md). The codes are
listed in [the API documentation](api.md#the-seo-check). Four of
them, `links_other_language`, `titles_shared`, `images_alt_missing` and
`images_version_missing`, are only about the languages besides the main
one; `seo links`, `seo titles` and `seo images` answer for the main language
too.

`seo alternates` prints what `GET /seo/alternates` answers for an address:
whether search engines may index the page (`indexable`, `reason`), whether
its head lists hreflang links (`hreflang`, `hreflang_reason`), its
canonical address, the links themselves (`alternates`) and `x_default`.
With several addresses the reports are listed in `pages`; an address that
is not a page of the site gets an `error` there instead. On a site that
asks search engines not to index it, every page answers `blog_not_public`
without links; `--as-public` reports the links, `x_default`, canonical and
robots answer the page would have if the site were public, and writes
nothing. Author archives list their versions on their first page where the
author has published posts of their own in another language; date and
search pages never do (`hreflang_reason` `request_type`). `request` names
the kind of page; it is `route` for a page your site serves from its own
rewrite rules and describes with the filter `sitechorus_own_routes`, so
this command shows whether the filter's answer arrives (see
[Markets](developer/markets.md#pages-from-your-own-rewrite-rules)).

`seo links` prints what `GET /seo/links` answers for a language: how many
links to this site its published pages and posts hold (content, excerpts
and translated custom fields), how many lead to its own pages
(`own_language`), to another language's page that has a version in it,
which visitors get instead (`mapped`), to another language's page without
one (`other_language`), to addresses that show no page, post or term
archive (`other_addresses`), and how many the background index has not
checked yet or found nothing at (`not_checked`), with a `sentence`. The
stored text never changes: links are mapped when a page is served. While
SiteChorus is still reading the links of existing pages, such as right
after an update, `index.state` is `building`, the sentence says first how
many pages are left, and the counts are not complete.

`seo images` prints what `GET /seo/images` answers for a language, with
every item at once (no `next_cursor`): how many images its own published
pages and posts show (`images`), how many have no alt text in it
(`alt_missing`) and how many have an image version in another language
but not in this one (`version_missing`), with a `sentence`, and in `items`
each image with something missing: `alt` (`translated`, `main_language`
or `none`), `version` and `version_missing`. The table lists the items and
prints the sentence after them. `index` says whether the images of every
page are listed, as in `seo links`.

`seo titles` prints what `GET /seo/titles` answers for a language, with
every item at once (no `next_cursor`): the titles that more than one of
its own published pages and posts use (`titles`), the pages that use them
(`pages`) and a `sentence`, and in `items` each shared title in title
order with its pages in ID order. Each page names the original it was
translated from (`original`, null for an original; its `title` is null
when the `--user` you name may not read it), and
`originals_differ` is true when the pages come from published originals
with different titles. The database compares the titles, so on WordPress's
usual database settings titles that differ only in case are one title.
The table has one row per page: the shared title, the page's ID, type and
title, and its original as "title (ID)", or "(from an original you may not
read) (ID)", and prints the sentence after them.

`seo indexnow --notify=on` tells search engines that take part in IndexNow,
such as Bing, about new and changed pages in your live languages a few
minutes after they change, at their market addresses too, and about a
language's pages when it goes live;
`--notify=off` stops it and drops what is waiting. It changes the setting
as `PATCH /settings` with `{ "indexnow": { "enabled": true } }` does and
prints `action`, `dry_run`, `changed`, the `summary` ("SiteChorus now tells
search engines about new and changed pages (IndexNow).") and the state as
`indexnow`; `--dry-run` shows the change without making it. `wp sitechorus
settings get indexnow` prints the state: whether it is on, the key file's
address (`key_url`; null when the `--user` you name may not manage
SiteChorus), another plugin that already sends IndexNow (`other_sender`),
what is waiting (`pending`), the last request (`last`) and a `sentence`,
which also says why nothing goes out, such as with plain permalinks.

## Translating a post yourself

```sh
wp sitechorus segments get <id> --edition=<id> [--kind=post|term] [--only=changed|missing|conflicts] > todo.json
wp sitechorus segments apply <id> --edition=<id> --file=<path|-> [--kind=post|term] [--status=draft|publish] [--edited-by-hand] [--dry-run]
wp sitechorus sync <id> [--edition=<id>] [--apply-pending|--discard-pending] [--dry-run]
wp sitechorus mark-up-to-date <id> --edition=<id> [--dry-run]
wp sitechorus mark-up-to-date --all-not-checked --edition=<id> [--dry-run]
wp sitechorus leave-untranslated <kind> <id> --edition=<id> [--undo] [--dry-run]
wp sitechorus conflicts list <id> --edition=<id> [--format=json|table]
wp sitechorus conflicts resolve <id> --edition=<id> --part=<key> --keep|--text=<text> [--dry-run]
```

`<id>` is the post the translation is made from, usually the original;
with `--kind=term` it is a term (a category, a tag), whose parts are its
name, its slug while the translation is missing, and its description. A
missing term translation is created from the parts; terms are not tracked
afterwards, so `sync`, `mark-up-to-date` and `conflicts` are for posts.
`mark-up-to-date --all-not-checked` marks every post translation in the
language that is not checked yet (such as the translations an import took
over) one by one, and counts those you may not edit as `skipped`; each item
names its `source_id` and `translation_id`. It writes one Activity line for
all of them ("Marked 52 German translations as up to date."), not one per
translation.
`mark-up-to-date <id>` warns when parts of the translation still have the
original's text, on the dry run and when it marks, and marks all the same
without asking a question, so scripts never wait:
"Warning: 46 parts still have the same text as the German original, such
as "Blutzucker messen und notieren". Check them side by side before you
mark the translation as up to date." A part counts when its text is
exactly one of the original's texts and has at least three words; between
two variants of one language nothing counts. The warning goes to standard
error, so the JSON stays readable; its `same_as_original` has the `count`
and the first 20 `parts` with their `key` and `text`. The exit codes stay
the same. `--all-not-checked` prints no warning.
`leave-untranslated` keeps an original in its own language for one other
language on purpose, so it is not missing there and "everything missing"
runs leave it out; `--undo` takes it back. Translating it on purpose still
works and takes the mark back.
`segments get` prints the whole `sitechorus.segments.v1` batch, every page
joined. Translate the texts of the parts that are not `locked` and send the
file back with `segments apply`; it also takes `{ "batch_id",
"source_fingerprint", "segments": [...] }` or a plain list of parts, and
sends them 200 at a time. It prints the parts `applied`, `skipped` (edited by
hand) and `rejected` with their codes and next steps, whether the removed and
moved parts and the changes outside the texts were carried out (`structure`),
the translation's status, and a
`summary` of what the parts did, one for all the requests it sent, with
`--dry-run` too: "Created a published German translation of "Contact".",
"Applied 250 parts.", "Rejected 1 part; see rejected for why." (a dry run
says "Create …", "Apply 250 parts."). When `--status` gives an existing
translation another status, `changed` is true and the `summary` names it.
A new translation is a draft unless you pass `--status=publish`; then
`next_step` says that visitors do not see drafts, and the same command
with `--status=publish` publishes it (the file's `slug` part is ignored
for a translation that exists, so nothing is rejected).
When no part could be applied it exits with 2 and the error
`sitechorus_segments_rejected`. A translation that is more public than its
original (the original is not published, or has a password that the
scheduled or published translation lacks) takes no parts, also not with
`--dry-run`: `segments apply`, `sync --update` and `conflicts resolve
--text` or `--take` exit with 2 and the error
`sitechorus_original_not_public`, whose next step says what to do first,
and nothing is written. A new translation keeps the original's password.

`sync` shows the status, the change set, the decisions and a text diff of
the original since the translation was made, for one language or for all;
with `--apply-pending` or `--discard-pending` it handles the update kept
under "Save updates as drafts". `conflicts resolve` settles a decision:
`--keep` the text edited by hand or `--text` a new one; `--take` (below)
translates the part anew, or removes a part the original no longer has.
With `--keep`, `--text`, or `--take` of a part the original no longer
has, its answer, also with `--dry-run`, says where the translation then stands
(`status`, `needs_update`, the decisions still open in `conflicts`, and a
sentence in `summary` such as "The German translation of "Planning the
beds" is then up to date.").

```sh
wp sitechorus segments get 41 --edition=de --only=changed > todo.json
# translate the texts in todo.json, then:
wp sitechorus segments apply 41 --edition=de --file=todo.json --dry-run
wp sitechorus segments apply 41 --edition=de --file=todo.json
wp sitechorus sync 41 --edition=de
```

## Theme and plugin texts

```sh
wp sitechorus strings scan [--background] [--dry-run]
wp sitechorus strings list [--edition=<id>] [--status=untranslated|translated|all] [--domain=<domain>] [--search=<words>] [--gettext-context=<words>] [--limit=<n>] [--cursor=<cursor>] [--format=json|table]
wp sitechorus strings set <id> <text>... --edition=<id> [--dry-run]
wp sitechorus translate [<id>...] --kind=string [--status=untranslated] --edition=<id> --source=wordpress-ai [--dry-run] [--yes] [--wait]
```

`strings scan` collects the texts of the active theme and plugins and the
texts your site adds with the filter `sitechorus_strings`, right away
(`--background` queues it as the Strings screen does). `strings list`
prints what `GET /strings` answers, with its `next_step`: before the first
scan it says to scan first (`wp sitechorus strings scan`), while a scan
runs to wait for it. `--gettext-context` lists only the texts whose gettext
context holds those words, without regard to case, as `context` does in
`GET /strings` (`--gettext-context=button` for button texts; WP-CLI keeps
`--context` for itself). `strings set` translates one text into
a language: one text, or one per plural form for a text with plural forms;
an empty text (`""`) removes the translation so the language pack's or the
original shows. Placeholders such as `%s` must stay. `translate
--kind=string` runs a translation source over texts: the IDs you name, or
every untranslated text with `--status=untranslated`.

```sh
wp sitechorus strings scan
wp sitechorus strings list --edition=de --status=untranslated --format=table
wp sitechorus strings list --edition=de --gettext-context=button
wp sitechorus strings set 412 "Weiterlesen" --edition=de
wp sitechorus strings set 415 "%d Kommentar" "%d Kommentare" --edition=de
wp sitechorus translate --kind=string --status=untranslated --edition=de --source=wordpress-ai --yes --wait
```

## Translating with a translation source

```sh
wp sitechorus translate [<id>...] --edition=<id>[,<id>] --source=<source> [--quality=economy|standard] [--kind=post|term|string|media] [--status=missing|outdated|draft|untranslated|up_to_date|any] [--again [--include-edited]] [--publish|--draft] [--dry-run] [--yes] [--wait]
wp sitechorus jobs list [--status=queued|running|done|cancelled|failed] [--limit=<n>] [--format=json]
wp sitechorus jobs show <run>
wp sitechorus jobs cancel <run> [--dry-run]
wp sitechorus jobs dismiss <run> [--dry-run]
wp sitechorus jobs retry <run> [--source=<source>] [--dry-run] [--yes] [--wait]
wp sitechorus sync <id> --edition=<id> --update [--source=<source>] [--dry-run] [--yes] [--wait]
wp sitechorus conflicts resolve <id> --edition=<id> --part=<key> --take [--source=<source>] [--quality=economy|standard] [--dry-run] [--yes] [--wait]
```

Sources: `manual` copies missing translations as drafts and sends nothing
anywhere; `wordpress-ai` translates with the AI provider connected in
WordPress 7.0 or later, with your key; `deepl` translates with DeepL and
the site's own DeepL key (`wp sitechorus sources deepl key`), counting
characters against the DeepL plan: its estimate counts characters, says
what is left on the plan, and warns when the run needs more; `unspar`
translates with UnSpar
once it is connected (`wp sitechorus sources show unspar`), in credits,
with `--quality=economy` (one pass) or `--quality=standard` (adds a review
pass; the default is the quality of the UnSpar card). UnSpar's estimate
comes from UnSpar: credits, free words and words translated before, and
`free_run` when the free words cover only a part. Every command estimates first. For a
paid source (WordPress AI, DeepL or UnSpar) it shows the estimate and asks before it starts,
unless you pass `--yes`; the run then starts with that estimate. `--dry-run`
prints the estimate and starts nothing. When an earlier run received texts
it could not apply, the estimate's `sentence` ends with what it reuses of
them ("186 parts use texts UnSpar sent on 23 November for an earlier run.
They cost nothing."), and `reused` holds the numbers. IDs are posts, or terms with
`--kind=term`. Without IDs, `translate` selects with `--status` what is
missing, outdated or still a draft in each language, posts and terms (or only
the `--kind` you name), one run per language. Terms run first, parents before
their children, so the new posts carry the new categories and tags. A term is
translated once: one that already has a translation is skipped
(`sitechorus_term_not_updated`); edit it directly. New translations are
published unless `--draft` (copies by hand are always drafts), never more
public than their original and with its password; existing ones keep their
publication state, and one that is more public than its original is skipped
(`sitechorus_original_not_public`). An adapted version is never written,
also when you name its original: the run leaves it to you
(`left_outdated`), and the estimate counts it in `adapted_left_out`. A
translation made from another translation, such as French made from German,
is left out of a run of the original, and the estimate counts it in
`indirect_left_out` with the post to run instead. A new
translation is saved as a draft until every part is written: when WordPress
removes HTML from a part because the person the run is for may not publish
it (on a network only super admins may), the item fails with
`sitechorus_html_removed`, the page stays a draft, and a retry by someone
who may publish any HTML writes the part without translating it again. It is
the same when WordPress removes something outside the parts, such as an
`<iframe>` between two paragraphs, also from a copy by hand: that retry puts
it back. `segments apply` names it in `html_removed`. An
update fails with the same code, and changes nothing, when WordPress would
remove HTML the page has or gets, such as an `<iframe>`; the texts received
stay with the item, so such a retry pays nothing again. An update that needs
no new text, because parts only moved or went or only something outside the
texts changed, sends nothing, asks nothing and needs no `--source`.

With `wordpress-ai`, `deepl` or `unspar`, a run of posts also fills the empty alt
text, caption, title and description of the images they show, as items of
their own (`object: { kind: "media", id }`); a text that is already stored
is never changed, and nothing is filled in the main language, whose texts
are the image's own. `--kind=media` translates images on their own: the IDs
you name, or with `--status=missing` the images that miss a text in each
language (one run for all languages). `manual` takes no images.

Runs work in the background through Action Scheduler. `--wait` works through
the run in the command itself and shows its progress on STDERR until it
ends, then prints the run with its items; `jobs show` prints them too, each
with what it translates (`object: { kind, id }`). While the source cannot
translate, a run pauses instead of failing its items: its status stays
`running`, and `paused` says why and when it tries again. A pause may last
a day, so `--wait` stops waiting there: it prints the run as it is then
(`status: running`, `paused` set), says on STDERR the pause sentence
("Paused: UnSpar cannot translate right now. …") and how to follow the run
(`wp sitechorus jobs show <run>`), and exits with code 1. The run goes on by
itself in the background; where WordPress's background tasks (Action
Scheduler) do not work yet, it goes on only once they do, and STDERR says
so. A command that starts a run for each language goes on with the next
language after a pause and exits 1 at the end. `jobs retry` starts a new
run for exactly the failed items of a run that are not in order yet (items a
later run translated, or whose page was marked as up to date, are left out).
`jobs dismiss` removes a run's row from what needs attention (the Overview
and `status`), for everyone; the run and its failed items stay, and so does
`jobs retry`. `sync --update` updates one
translation now; `conflicts resolve --take` translates one decided part
anew. Both use the source that last updated the translation unless you name
another.

```sh
wp sitechorus translate --edition=de --status=missing --source=wordpress-ai --dry-run
wp sitechorus translate --edition=de --status=missing --source=wordpress-ai --yes --wait
wp sitechorus translate 7 --kind=term --edition=de --source=wordpress-ai --yes
wp sitechorus translate --edition=en --status=missing --source=unspar --quality=standard --dry-run
wp sitechorus jobs list --status=failed
wp sitechorus jobs retry 01JD5A7K3Q8R2M4N6P8S0T2V4W --yes
wp sitechorus jobs dismiss 01JD5A7K3Q8R2M4N6P8S0T2V4W
wp sitechorus translate --kind=media --status=missing --edition=de --source=unspar --dry-run
wp sitechorus translate --edition=de --status=missing --source=deepl --dry-run
```

To translate a page afresh, move its version to the trash, then translate
the page: `translate` takes it as missing, makes a new translation, and
the old version is unlinked and stays in the trash.

```sh
wp post delete 233      # the English version of page 41; WordPress moves it to the trash
wp sitechorus translate 41 --edition=en --source=unspar --dry-run
```

### Translating again

`translate --again` translates the versions that exist again, every part
anew with today's notes and glossary, for example after a language's notes
changed: the IDs you name, or without IDs every post with a version in each
language (`--status=any`, the default, or `up_to_date`, `outdated` or
`draft`).

- Each is an update in which every part counts as changed: the source gets
  no current translation, parts edited by hand stay unless you add
  `--include-edited` (they are then translated and lose their lock), parts
  removed by hand stay removed, addresses never change, and the language's
  update rule decides how the new texts are written.
- Posts without a version, translations not checked yet and terms are
  skipped with their note, and adapted versions are left to you.
  `--kind=term`, `string` and `media` are refused,
  and so is `manual` (`sitechorus_again_unsupported`).
- The estimate counts the parts edited by hand in `edited_by_hand` and
  says `operation: "again"`, and its `summary` says what happens
  ("Translate 1 post into German again; it keeps its address and
  publication state.").
- `jobs retry` of such a run translates again too. Nothing translates
  again by itself.

```sh
wp sitechorus translate --again --edition=de --source=unspar --dry-run
wp sitechorus translate 41 42 --again --include-edited --edition=de --source=wordpress-ai --yes
```
