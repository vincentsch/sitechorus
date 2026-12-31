# Notes for theme and plugin developers

SiteChorus keeps each language in its own posts and terms. In the code and
the API a language is called an edition. This page describes what changes for
code that runs on a site with SiteChorus.

## The language of a request

Every front-end request is served in one language, the request edition. It
is decided once, when the plugin loads, in this order:

1. the request's domain, when a language has a domain of its own;
2. the first part of the path, when it is a language's prefix (`/de/...`);
3. the `edition` URL argument, or `lang`, but only when neither a domain nor
   a prefix matched. This is how languages work with plain permalinks.
   `/de/?edition=en` is a German request;
4. the main language.

The admin, admin AJAX, WP-Cron, WP-CLI and XML-RPC use the main language.

The request edition decides the locale (through `determine_locale`, so
WordPress, themes and plugins load its translation files), `<html lang>` and
`dir`, the address in links, and which posts and terms listings show.

`sitechorus_edition()` answers its ID (`de`, `de-at`). Code that renders
for another language outside a page request, such as a cron job, switches
with `sitechorus_switch_edition( 'de' )` and back with
`sitechorus_restore_edition()`, and names the language in its queries (see
[Markets](developer/markets.md#switching-languages-in-code)).

## Addresses

A prefix is removed from the path before WordPress parses the request, so
WordPress's own rewrite rules, and those of other plugins, work under every
prefix. On the front end, `home_url()` returns the request edition's home
(`https://example.com/de`, or its domain). In the admin, in WP-Cron and in
core REST internals it returns the site's real home address.

Links to posts, pages, custom post types and terms always use the object's
own language, in every context, including the admin and REST responses.
Archive, feed, search, pagination and author links follow the request
edition.

With plain permalinks, languages other than the main one carry
`?edition=<id>` in their links instead of a prefix. `home_url( '/' )` carries
it too; `home_url()` without a path does not, so code that appends paths to it
keeps working.

### Links in content

A translation keeps the addresses its original's links have. When a post is
served, a link in its content, its excerpt or a translated custom field to
a post, page, custom post type item or term archive of another language
leads to that page's version in the post's own language, when that version
is a published post or a term. The query string and the fragment are kept.
Links to other sites, to pages without such a version and to other
addresses of the site (the home when it lists posts, post type, author and
date archives, files) stay as they are. The post's own language decides,
also in REST answers and feeds, and the rule is the same in every language,
the main one included. A post of a hidden language maps its links only for
people who may see it, and in cron jobs and WP-CLI commands.

Only what is served changes: the stored text keeps the addresses as
written, so the editor, exports and the site with SiteChorus deactivated
show them as they are. SiteChorus works out in the background which page
each address shows (the post meta `_sitechorus_links`, filled when a post
is saved, see "Background work"), so serving a page costs no extra
database query. A target translated, unpublished or moved later needs no
save of the linking page. `GET /seo/links` (`wp sitechorus seo links
--edition=<id>`) counts where a language's links lead, and says when the
background work has not read every page yet (`index`).

Addresses in theme templates and plugins are not content. Get the same
answer for them with `sitechorus_url()`:

```php
// The same page in the current page's language (or in the language you name).
$url = sitechorus_url( 'https://example.com/de/kontakt/' );
$url = sitechorus_url( 'https://example.com/contact/', 'de' );

echo '<a href="' . esc_url( $url ) . '">';
```

It returns an address, not markup, so escape it where you print it. It
returns the address unchanged when it shows no post, page or term archive,
when there is no published version in that language, when the address
belongs to another site, and when the language is hidden and the visitor
may not see it. An address the current page links to in its content is
answered from the page's own record; any other address costs a lookup
through WordPress's rewrite rules, which is cached per address in the
object cache.

### Slugs

A slug only has to be unique within one language. Posts of the same type
and parent may share a slug when they are in different languages
(`/tomatoes/` and `/de/tomatoes/`), and terms of one taxonomy may share a
slug and a name. Within a language WordPress's rules stay as they are. A new
post or term gets its language before its slug is made: the request's
prefix or domain, or the language SiteChorus's own services create it in.

On the front end, lookups by slug find the current language's object first:
single posts by name, pages by path (`get_page_by_path()` itself is not
changed; SiteChorus resolves the path of the main query before WordPress
does), and terms by slug, including `get_term_by( 'slug', … )` in themes.
A lookup of a single post by slug returns one post: a published one first,
then the current language's. An object found only in another language is
redirected to its own address.

### Translated bases

Each language other than the main one can translate the address bases of
taxonomies and post types (`/de/c/garten/` instead of
`/de/category/garten/`) and the author, search and pagination words, through
the `bases` setting. No rewrite rules are added: while WordPress parses a
request, the translated base is mapped back to the main one, so rules of
other plugins keep matching, and `$wp->request` and `$_SERVER['REQUEST_URI']`
hold the visitor's address again afterwards. Term, post type, archive,
author, search and pagination links (`get_pagenum_link()`,
`paginate_links()`) get the translated bases through their usual filters, at
priority 20. Code that builds such addresses by hand from
`$wp_rewrite->front` or the base options gets the main bases, which redirect
to the translated ones.

A language can also translate the front: the fixed words at the start of
the permalink structure (`thema` of `/thema/%postname%/`), stored as
`front` in its `bases`. Every address WordPress builds with the front then
starts with the language's word: posts, year, month and day archives,
author archives, and the categories, tags, custom taxonomies and custom
post types whose rewrite uses the front (`with_front`), each with its own
translated base after it (`/en/topic/category/<slug>/`). Parts without a
translation of their own follow too (`/en/topic/author/<name>/`). Pages,
search and the home's feeds never carry the front, and neither do types
whose rewrite leaves it out. Post and date links get the front through
`post_link`, `year_link`, `month_link` and `day_link`, also at priority
20; `post_link` keeps the `%postname%` placeholder of the editor's sample
permalink. `$wp_rewrite->front` itself never changes, so code that reads it
gets the main language's front, whose addresses redirect. The front works
only with readable addresses and a structure that starts with fixed words;
otherwise a stored front is kept and does nothing. `GET /settings` lists
what each key translates in `bases_main`. Within a language no two parts
may have the same address, the front included, so a search word or a base
at the root can never take the front's word.

### Redirects

Old addresses keep working with a 301: a main or earlier base in a language
that translates it (the main front and earlier fronts included), a previous
prefix or domain of a language, and old post slugs (WordPress's
`_wp_old_slug`, looked up in the current language only, a published post
first, and before a request is sent to a post of another language that has
the slug today).
WordPress keeps no old slugs for pages and terms; use a redirect plugin such
as Redirection for those.

### Rewrite rules with a language prefix

Under a prefix, WordPress matches the rest of the address against the
rewrite rules, because the language's home address ends in the prefix.
Rules your theme or a snippet wrote with the prefix keep working anyway:
on a request under `/de/`, a rule such as

```php
add_rewrite_rule( '^de/blog/?$', 'index.php?page_id=' . $german_posts_page . '&lang=de', 'top' );
```

is read as `^blog/?$` in its own place among the rules, so `/de/blog/`
serves that page even when its slug is still `blog-2`. With shared slugs
you can rename such a page to `blog` and drop the rule.

## Listings

Front-end post queries (main and secondary `WP_Query` instances) for
translatable post types list the request edition, and so do term queries for
translatable taxonomies. Objects of other types, such as attachments, are
never left out. Singular lookups by ID or slug are not limited (by slug they
prefer the current language); SiteChorus redirects them to the object's own
address instead. Where permalinks are the post name alone (`/%postname%/`),
a page and a post can have the same address: within a language the page
answers, as in WordPress, and a post of the current language comes before a
page of another one. On admin screens, in WP-Cron and in WP-CLI a query that
names no language lists every language, the hidden ones included, also after
`sitechorus_switch_edition()`.

Pass `edition` (or `lang`) to choose the languages of one query yourself:

```php
new WP_Query( array( 'edition' => 'de' ) );          // German posts
new WP_Query( array( 'edition' => array( 'de', 'fr' ) ) );
new WP_Query( array( 'edition' => 'all' ) );         // every language
get_terms( array( 'taxonomy' => 'category', 'edition' => 'en' ) );
```

The argument changes only that query, never the locale or the request
edition. Hidden languages stay out of every query for visitors who may not see
them, also with `edition => 'all'`, and comments on their posts stay out of
comment queries. Comment lists are not limited to the request edition.

`'lang' => ''` lists every language the caller may see, as code written for
Polylang expects, in `WP_Query`, `get_posts()`, `get_terms()` and
`get_categories()`. It counts only when your code passes the key itself;
`edition => ''` still means no argument:

```php
get_posts( array( 'lang' => '' ) );                  // every language
get_terms( array( 'taxonomy' => 'category', 'lang' => 'en' ) ); // English, also on a German page
```

### Languages that show originals

When a language's setting "When a page is not translated" is "Show the
original, hidden from search engines" (`content_policy` `fallback`), its
front-end listings (main and secondary queries, search, date archive lists,
previous and next post links) list the language's posts plus, for each
translation group without a published post in that language, the group's
post in the nearest language of its fallback chain: the language it falls
back to, that language's fallback, and so on, then the main language. Posts
without a group in those languages are listed too, except those kept only in
their own language (see [Markets](developer/markets.md)). Each group appears once,
and listed originals link to their own address. A category or tag archive of
that language also lists the posts of its counterpart term (and its children
for hierarchical taxonomies). A query that passes `edition` lists exactly the
languages it names, without originals. Feeds never fill up: under either
policy, a language's feeds list only its own posts.

Templates, template parts, synced patterns and navigation posts always work
this way, whatever the setting: a German `header` template part replaces the
main language's, and without one the main language's shows (not the theme
file). Outside the front end and a language's REST address (the site editor),
template queries find the main language's templates only, so each template
is listed once.

### Queries that skip filters

WordPress skips every query filter for queries with `suppress_filters`, and
`get_posts()` sets it by default. Such queries are not limited to the request
edition. Pass `suppress_filters => false` when you want SiteChorus to limit
them:

```php
get_posts( array( 'numberposts' => 5, 'suppress_filters' => false ) );
```

A query that names languages (`edition` or `lang`) is limited even with
`suppress_filters`: `get_posts( array( 'lang' => 'de' ) )` lists German posts.
SiteChorus adds a taxonomy condition on its language taxonomy to such
queries (it never turns `suppress_filters` off, which would run other
plugins' filters too). This differs from the usual limit in two ways:

- a post the background assignment has not reached yet (right after
  activation) has no language term, so it is missing when you ask for the
  main language;
- types that are not translated, such as attachments and, by default,
  WooCommerce's products, have no language term either, so they drop out of
  `post_type => 'any'` queries that name a language.

Polylang also limits queries that name no language to the current one;
SiteChorus leaves them unlimited, as WordPress does.

Hidden languages do not depend on query filters alone: SiteChorus checks
singular requests and core REST reads directly.

### Child pages

On a page in a language other than the main one, a query for the children
of a page lists the children of that page's version in the page's language.
On a German page, the children of the English "Services" page are the German
service pages, the children of "Leistungen":

```php
get_posts( array( 'post_type' => 'page', 'post_parent' => 137 ) );
```

This covers `post_parent` and `post_parent__in` in `WP_Query` and
`get_posts()` (also with `suppress_filters`), `get_pages()` with `parent`,
and the Page List block's parent page. A parent is replaced only when it
has a published version in the page's language; queries that name a
language (`edition` or `lang`), pages in the main language and the admin
are never changed.

Not covered: `child_of` in `get_pages()` and `wp_list_pages()`. WordPress
applies `child_of` in PHP after its query, where no filter can change it.
Use `parent` (direct children) or a `post_parent` query instead, or pass
the parent's version yourself with `pll_get_post()` or the `edition` field.

## Core REST API

Under a prefix or domain, core REST routes work in that language:
`/de/wp-json/wp/v2/posts` and `/de/wp-json/wp/v2/categories` list German
items only, and posts and terms created there are German. `?rest_route=`
requests behave the same with the prefix in front. Requests without a prefix
list every language, so existing integrations keep seeing all content.
Hidden languages are left out of collections, and a single post or term of a
hidden language is a 404, for people who may not see hidden languages.

Posts and terms created without a prefix are in the main language, unless
the filter `sitechorus_rest_edition` (`null`, the `WP_REST_Request`, the
`WP_User`) names another language for the request, such as the language a
publishing tool's application password writes for
([example](developer/markets.md#core-rest-writes-in-a-markets-language)).
WordPress still checks the user's rights, a hidden language counts only for
users who may see hidden languages, and existing posts and terms never move.
Answer only for the requests your filter means, such as those of one
application password. The categories and tags someone adds in the block
editor's sidebar come through the same routes, but name their post, so they
get its language and your filter is not asked.

The parameter `sitechorus_post` names that post. With the ID of a post,
`GET /wp/v2/categories?sitechorus_post=42` lists the categories of the
post's language, together with those the post already has, and
`POST /wp/v2/tags?sitechorus_post=42` makes a tag in its language. It works
on the collection of every translatable taxonomy of the post's type,
without a language prefix, for a user who may edit the post. Everywhere
else it is ignored, and the answer is the same as without it.

In PHP, a tag given by name to `wp_update_post()` (`tags_input`,
`tax_input`) is the one of that name the post already has, in whatever
language, else the one in the post's language, else a new one in it. The
same goes for `wp_insert_post()` when the language of the new post is
known, such as under a prefix. A name stands for one tag: when the post
has two of the same name, in two languages, only one of them stays. For a
post in a hidden language, a save by someone who may not see that language
also keeps the tags the post has, but finds and makes others as WordPress
does. `wp_set_post_terms()` does not say that it is saving a post, so give
it term IDs.

## Media texts and image versions

Media files are one post in every language. Texts for other languages live
in the attachment meta `_sitechorus_media_texts`; read and change them with
`GET /media/{id}/texts` and `PUT /media/{id}/texts/{edition}`, not directly.
On front-end pages in a language other than the main one, SiteChorus filters
`wp_get_attachment_image_attributes` (only an alt that is the attachment's
own; an `alt` you pass to `wp_get_attachment_image()` is kept),
`wp_content_img_tag` (images in content with a `wp-image-<id>` class and no
alt text), `wp_get_attachment_caption`, `get_the_excerpt`, `the_title` and
`single_post_title` for attachments, `the_content` on attachment pages, and
the captions of the `[gallery]` shortcode. Reads of the alt text meta
(`get_post_meta( $id, '_wp_attachment_image_alt', true )`) get the
language's alt text too, through `get_post_metadata`, so SEO plugins that
read it for their image descriptions print it; code that reads
`post_excerpt` or `post_title` directly gets the main language's texts.

**Image versions.** Texts are enough for most images. An image with words
in it (a logo, a featured image with a headline, an infographic) can also
have an image version per language: another image from the media library
that the language's pages show wherever the image appears. Set it in the
image's Languages box, with `PUT /media/{id}/versions/{edition}` or with
`wp sitechorus media set-version`. A version swaps the file and keeps the
image: WordPress keeps rendering the image's ID, so the version shows with
the image's texts in that language, and the image's texts are what runs
fill and coverage counts. On front-end pages of the language, SiteChorus
filters:

- `wp_get_attachment_url` and `wp_get_attachment_metadata` (priority 99),
  which give the version's address and size data for the image, so
  everything built from the image's ID shows the version's file, sizes and
  `srcset`: `wp_get_attachment_image()` and its URL functions, featured
  images, `[gallery]`, attachment pages, `get_custom_logo()` and the site
  logo block, `get_site_icon_url()`, and SEO plugins' images built from an
  ID. Read `wp_get_attachment_metadata( $id, true )` for the image's own
  data, or call the functions for the version's ID.
- `wp_content_img_tag` (priority 11), which rebuilds an image in content
  from the version: found by its `wp-image-<id>` class or by its address
  (any size of the image's file, `-scaled` included), with the version's
  `src` in the same size, `width`, `height`, `srcset` and `sizes`, keeping
  the class and an alt text written in the content. A `width` written in
  the content by hand stays, with the height of the version's shape. An
  image that had no
  `width` and `height` then gets the `loading` and `fetchpriority`
  WordPress gives sized images. A tag that already shows one of the
  version's files stays as it is, so the second pass block themes make
  over the whole template's images changes nothing.
- `wpseo_opengraph_image`, `wpseo_opengraph_image_type`, `_width`,
  `_height` and `wpseo_twitter_image` (Yoast SEO), and
  `wpseo_should_save_indexable`, so Yoast never stores a page record it
  built on a page that shows the version of an image the record names,
  `rank_math/opengraph/{facebook,twitter}/image_array` (Rank Math, the type
  only) and `the_seo_framework_custom_image_details` (The SEO Framework's
  custom image).

The admin, the editors, the REST API, WP-Cron and WP-CLI see the image
itself, and so does the main language. Which images have versions is one
small autoloaded option, `sitechorus_media_versions`, read with the
autoloaded options, so a site without versions makes no query for it; a
page about to show a versioned image loads its images and their versions
in one batch on `wp`. Versions through `wpml_object_id` or `pll_get_post`
and in core REST answers are not supported: those return the image itself.

`GET /seo/images?edition=<id>` (`wp sitechorus seo images`) lists the
images on a language's pages that miss their alt text in it, or that have
an image version in another language but not in this one.

Translation runs fill the texts of the images a post's pages show (the
featured image, `[gallery ids="…"]` images, and images in the content with
a `wp-image-<id>` class and no alt text of their own) as items of their
own, kind `media`. A run writes a text only where the image has none in
that language at the moment it writes, and never changes or removes a
stored one; every stored text counts as a person's. Each post caches the
list of those images in the post meta `_sitechorus_images`, written when
its words are counted (on save, when its featured image changes, and in
the background count after an update); coverage reads it, runs work the
list out fresh.

## Menus and site texts

Classic menus have versions per language, linked in term meta:
`_sitechorus_menu_versions` on the main menu (`{ "de": 57 }`) and
`_sitechorus_menu_of` on each version (`{ "menu": 12, "edition": "de" }`).
Make and unlink them with the API or `wp sitechorus menus`, not directly. On
front-end pages of another language, `wp_get_nav_menu_object()` returns the
menu's version in that language, so theme locations, the Navigation Menu
widget and your own `wp_nav_menu()` calls show it. Menu items that link to a
post or term read the object ID (`_menu_item_object_id`) of the translation
the visitor may follow, so WordPress builds the link, the title and the
`current-menu-item` classes from it; items no visitor may follow are left
out of `wp_get_nav_menu_items()` and their children read the nearest
remaining ancestor as `_menu_item_menu_item_parent`. Item IDs never change.
In a language that shows market pages, an item whose target has no version
there links the nearest version along its fallback chain among the
languages of its base language: a market page, or the archive of a category
or tag the language shows, at its market address, anything else at its own
address.
Navigation blocks get the same mapping through
`block_core_navigation_render_inner_blocks`. A version's labels,
descriptions and title attributes start as copies of the main menu's;
`GET /menus` lists those still the same (`untranslated`), and
`PUT /menus/{id}/texts/{edition}` or WordPress's own `wp menu item update`
changes them.

A new translation of a post carries the versions of its original's
categories, tags and other translated terms. A term without a version in
that language yet waits in the post meta `_sitechorus_waiting_term` (one
row per term, the original's term ID), and the post gets the version as
soon as the term has one, through WordPress's term functions, so the
`set_object_terms` action and term counts follow as for any change.

The site title (`blogname`), the tagline (`blogdescription`) and other
registered texts read as the language's text on its front-end pages and
feeds through `option_{name}` filters; the admin, REST, WP-Cron and WP-CLI
read the stored options. Register a text of your plugin, an option name or a
path into an array option, with:

```php
add_filter(
	'sitechorus_translatable_options',
	function ( array $options ): array {
		$options[] = array(
			'key'   => 'my_plugin_settings/homepage_title',
			'label' => 'Home page title',
		);

		return $options;
	}
);
```

Register it while plugins load (before `init` priority 100). Only string
values are translated.

## Theme and plugin texts

SiteChorus → Strings translates the texts your theme or plugin shows
through gettext, per language. A scan reads your shipped `.pot` file when
there is one (in `languages/` or your Domain Path), and otherwise your PHP
files (`__()`, `_e()`, `_x()`, `_ex()`, `_n()`, `_nx()`, `esc_html__()`,
`esc_attr__()`, `esc_html_e()`, `esc_attr_e()`, `esc_html_x()`,
`esc_attr_x()`), your JavaScript (`__`, `_x`, `_n`, `_nx` from
`@wordpress/i18n`), your `block.json` and your `theme.json`. Files are read
with `token_get_all()` and never run. Only calls whose text, context and
text domain are literal strings are found: texts you build at runtime
(`__( $label, 'my-theme' )`, `__( 'Hello ' . $name, 'my-theme' )`) are not.
Ship a `.pot` file, or register such texts as below, to make them
translatable here. Must-use plugins are not scanned; register their texts
with the filter below.

Texts of your site's own code are registered with the filter
`sitechorus_strings`; every scan picks them up and lists them under "Texts
you added":

```php
add_filter(
	'sitechorus_strings',
	function ( array $texts ): array {
		$texts[] = array( 'text' => 'Opening hours' );
		$texts[] = array( 'text' => 'Closed', 'context' => 'opening hours' );

		return $texts;
	}
);

// Where the text shows:
echo esc_html__( 'Opening hours', 'sitechorus-site' );
echo esc_html_x( 'Closed', 'opening hours', 'sitechorus-site' );
```

The text domain is `sitechorus-site` unless an entry names its own
`domain`. Translations are compiled into
`wp-content/languages/sitechorus/<site>/<language>/<domain>.l10n.php` and
loaded on that language's pages before the language pack, so a translation
made here wins and survives pack updates. `<site>` is the site's table
prefix without its trailing underscore (`wp` on most sites, `wp_2` for the
second site of a network), so sites that share one code base or one
network each keep their own files. When a deployment replaces
`wp-content/languages`, the next visit of Strings (or `GET /strings`,
`wp sitechorus strings list`) writes the files again from the catalogue.

## Language switcher

Place the switcher with the "Language switcher" block, the "Language
switcher" menu item under Appearance → Menus, the shortcode or the template
function. All four take the same options and render the same entries:

```php
echo sitechorus_switcher( array( 'layout' => 'dropdown', 'flags' => 'on' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- The markup is escaped.
```

```text
[sitechorus_switcher layout="links" names="code"]
```

A link to "this page in the other language", named by that version's own
title, is the switcher with `names="title"`:

```text
[sitechorus_switcher names="title" current="hide" missing="hide"]
```

| Option | Default | Choices |
| --- | --- | --- |
| `layout` | `list` | `list`, `dropdown` (a `<details>` element that works without JavaScript), `links` (the other languages only) |
| `names` | `native` | `native` ("Deutsch"), `translated` (in the page's language), `code` ("DE"), `title` (the title of the version the entry links to, such as "Leistungen") |
| `flags` | `off` | `off`, `on` |
| `current` | `show` | `show`, `hide` |
| `missing` | `home` | when the page has no version in a language: `home`, `disabled` (greyed, not a link), `hide` |

Before `missing` applies, an equivalent page leads there, and then the
filter `sitechorus_switcher_target` may name an address of the site (see
[Markets](developer/markets.md)). A market page is the market language's
version of the page. With `home`, content of a type that is not translated,
such as a WooCommerce product, leads to itself at the other language's
address.

With `names: title` an entry shows a post's or page's title, a term's name,
the static front page's or posts page's title, or for a home that lists
posts the site title in that language. Other archives (post type, date,
author) and entries that lead to a home because the page has no version
there show the language's own name. Its accessible name adds the language,
for example "Leistungen (Deutsch)". The entries come from the page that
was asked for (the queried object), never from the global `$post`, so
archives link to the archive's version.

A switcher printed from PHP counts as placed. When a front-end page calls
`sitechorus_switcher()`, `pll_the_languages()` (through the Polylang
layer, also with `raw` for a switcher the theme builds from the entries),
or prints the shortcode or the block from code (a widget,
`do_shortcode()`), SiteChorus notes it, also while the switcher prints
nothing because the visitor can see only one language, as before a
language goes live. The setup checklist's switcher step, the launch facts
and `GET /switcher/placements` (`seen`) then count it as placed. The note
is one small autoloaded option (`sitechorus_switcher_seen`), written at
most once a day; it counts while the theme that printed it is active and
for 30 days after, so a theme that stops printing the switcher stops
counting by itself. Feeds, embeds, the admin, REST requests, WP-Cron and
WP-CLI never write it.

Every entry is a list item with the classes `sitechorus-switcher__item`,
`lang-item`, `lang-item-{id}` (the language ID, such as `lang-item-de`) and,
for the page's language, `current-lang`; its link carries `lang`,
`hreflang` and, where the direction differs from the page's, `dir`. Themes
written for Polylang's switcher keep working. In a classic menu the
switcher uses the theme's own menu markup: one menu item per language, or
for `dropdown` a parent item with the languages as its submenu.

Replace the bundled flags (SVG, 4 × 3) with the filter
`sitechorus_flag_url`:

```php
add_filter(
	'sitechorus_flag_url',
	function ( string $url, \SiteChorus\Editions\Edition $edition ): string {
		return get_theme_file_uri( 'flags/' . $edition->id . '.svg' );
	},
	10,
	2
);
```

The stylesheet (`sitechorus-switcher`) loads only on pages with a switcher
and has no colours of its own. The suggestion bar's colours come from the
custom properties `--sitechorus-suggest-bg` and `--sitechorus-suggest-fg`.

The suggestion bar sets no cookie. "No thanks" is remembered in the
visitor's browser, in `localStorage` (the key `sitechorus:suggest:` and the
language tag, one per suggested language), for 90 days;
nothing is sent to the site, so the same page can be cached for every
visitor.

## Markets

A language can carry market details (country, currency, units and details
of your own), and a market language such as German (Austria) can show the
kinds of pages and archives you choose as market pages: the German page at
`/at/…`, with Austria's details, indexed at that address. Pages your site
serves from its own rewrite rules, such as a product catalog, join in with
one filter. [developer/markets.md](developer/markets.md)
describes it all, with examples and what fragment caches need.

The functions: `sitechorus_edition()`, `sitechorus_market()`,
`sitechorus_market_value()`, `sitechorus_market_entity()`,
`sitechorus_market_link()`, `sitechorus_legal_page()`,
`sitechorus_market_module()`, `sitechorus_format_price()`,
`sitechorus_format_number()`, `sitechorus_convert_unit()`,
`sitechorus_switch_edition()` and `sitechorus_restore_edition()`. The
shortcode `[sitechorus_market key="…"]` and the block binding source
`sitechorus/market` print one detail as text. The first five filters below
are asked once per language of the fallback chain, nearest first:

| Filter | Arguments | Answer |
| --- | --- | --- |
| `sitechorus_market_entity` | `null`, your key, language ID | Something your site names per market, such as its shops |
| `sitechorus_market_link` | address, placement, language ID | The address with the market's tags, such as a partner link |
| `sitechorus_legal_page` | `null`, role, language ID | The ID of the market's page for a role, such as `imprint` |
| `sitechorus_market_module` | `''`, type, your arguments, language ID | The market's HTML for a module, such as a shipping note, escaped by your site |
| `sitechorus_convert_unit` | `null`, value, unit, language ID | `{ value, unit }` converted for the market; SiteChorus ships no conversions |
| `sitechorus_switcher_target` | `null`, the page's post or term, the entry's language ID, the page's language ID | Where a switcher entry leads for a language where the page has neither a version nor an equivalent |
| `sitechorus_own_routes` | an empty array | The pages your site serves from its own rewrite rules: their address in each language, how many there are and which ones, for canonical addresses, language links, the switcher and the sitemaps |
| `sitechorus_rest_edition` | `null`, `WP_REST_Request`, `WP_User` | The language of the posts and terms a core REST request creates without a prefix (see "Core REST API") |

## Show in languages

The "Show in languages" block (`sitechorus/show-in`) shows the blocks inside
it only on pages in the languages chosen in its settings, for example a
footer with a legal notice that only German pages need. The shortcode does
the same in classic content and widgets:

```text
[sitechorus_show editions="de,de-at"]Impressum: …[/sitechorus_show]
```

The language is the request's: the page's language, a feed's, or a REST
request's under a language's prefix (unprefixed REST requests are in the main
language). IDs that are no language are ignored, and an empty list shows
nothing. The check reads only what the request already knows, so it adds no
database query, and it loads no script or style on the front end. The same
shortcode cannot be nested in itself, as with every WordPress shortcode.

## Static front page and posts page

On the front end, the `page_on_front` and `page_for_posts` options return the
request edition's translation of the stored pages. Without a published
translation of the front page, that language's home shows its latest posts;
without one of the posts page, there is no posts page in that language.

Languages that show originals (`content_policy` `fallback`) instead return
the page of the nearest language of the fallback chain: its home shows the
original front page, and the original posts page answers at its own slug
under the language's address (`/de/journal/`, also the language's
`get_post_type_archive_link( 'post' )`) with the language's listing. The
front page gets one line above its content, in the visitor's language, inside
`<p class="sitechorus-fallback-notice" lang="de">`, and the content is wrapped
in `<div class="sitechorus-fallback-content" lang="en">`. Change or remove the
line (return an empty string) with the filter:

```php
add_filter(
	'sitechorus_fallback_notice',
	function ( string $html, \SiteChorus\Editions\Edition $edition, WP_Post $original ): string {
		return $html;
	},
	10,
	3
);
```

A market language whose market pages include pages shows the front page and
the posts page the same way, as market pages: indexed, at its own address,
and without the line.

`SiteChorus\Content\PageFacts::current()` tells whether the page stands in
for a missing one (`stand_in`) and whether an archive lists anything of its
own language (`own_content`).

## Search engines

Without an SEO plugin, SiteChorus prints in `wp_head`: `content-language`
with the language's tag; on single posts and pages, edition homes, posts
pages, term, post type and author archives (first pages only) whose page
and at least one other language's version may be indexed, `<link
rel="alternate" hreflang>` for each indexable version plus `x-default`. An
author's archive in another language counts as indexable where that author
has published posts of their own in that language; date and search pages
never print hreflang. It prints a self canonical with the page number on
homes listing posts, posts pages, term, post type, author and date archives
once at least two languages are live (WordPress
prints the one of single posts and pages; on a site with one live
language, whatever it has hidden, archives keep the canonical tags they
would have without SiteChorus); and `og:locale` with one
`og:locale:alternate` per indexable version, also only with two live
languages. Through `wp_robots` it asks search engines not to index (`noindex,
follow`) another language's front page or posts page shown in place of a
missing one, archives without posts of their own language, and pages of a
hidden language seen by people who can translate; such pages get no
canonical address. Content that is not translated is one page under every
language, so its canonical address is the one in the main language
everywhere, no sitemap of another language lists it, and it prints no
hreflang: its single posts, its archives and the archives of its taxonomies,
unless a translated type uses the taxonomy too
(`SiteChorus\Seo\SharedContent`). A market page is a page of its own for
search engines: indexed at its market address, which is its canonical
address, and listed with its language's own tag and in its language's
sitemap. So is the archive of a category, tag or other term a market
language shows. A page your site serves from its own rewrite rules gets a
canonical address, language links and a place in the sitemaps when the
filter `sitechorus_own_routes` describes it; without that, WordPress takes
it for the home page (see [Markets](developer/markets.md)).

Read the same answers in your code:

```php
$page = \SiteChorus\Seo\Alternates::current();

$page->verdict->indexable;  // Whether search engines may index the page.
$page->verdict->reason;     // Why not: stand_in, no_own_content, hidden_edition, password_protected, shared_content, …
$page->canonical();         // The canonical address: the main language's for shared_content, null when kept out.
$page->exclusion();         // Why it lists no hreflang links, or null.
$page->hreflang();          // The versions listed, each with ->url, ->edition, ->hreflang().
$page->versions();          // The page in every language the visitor may see, also without hreflang.
```

An integration for another SEO plugin tells SiteChorus what the plugin
keeps out of search engines, and whether it prints the canonical address
and the Open Graph locales itself, by implementing
`SiteChorus\Seo\IndexabilityAdapter` and returning it from the
`sitechorus_indexability_adapter` filter.

### SEO plugins

With The SEO Framework, Yoast SEO or Rank Math active, SiteChorus works
through the plugin: its sitemaps answer at each live language's home
(`/de/sitemap.xml` for The SEO Framework, `/de/sitemap_index.xml` for Yoast
SEO and Rank Math) and list only that language's indexable posts and terms
(a market language's market pages and archives among them, at their market
addresses) and authors; `robots.txt` lists every live language's sitemap; canonical
addresses, the schema's `inLanguage` and the Open Graph locales follow the
page's language; pages SiteChorus keeps out of search engines get
`noindex` through the plugin's robots tag. Yoast SEO's and Rank Math's
sitemap entries carry `xhtml:link` alternates; The SEO Framework offers no
way to add them, so there the hreflang links in each page's head are the
signal. Pages from your own rewrite rules get a sitemap of their own in the
index of Yoast SEO and Rank Math. The SEO Framework's sitemap takes none, so
under it WordPress's sitemaps stay on for those pages alone, and `robots.txt`
names both. The plugin's sitemap cache is off while more than one language is
live.

The plugin's homepage title, description and social texts are site texts
(`GET /site-texts`), and its title and description fields of posts and
terms (`seo/title`, `seo/description`, `seo/og_title`,
`seo/og_description`, `seo/twitter_title`, `seo/twitter_description`) are
parts like any other: translated, written back through the plugin, and on
posts tracked, so an edited English SEO description makes the German page
outdated with that one part. Template variables such as `%%title%%` are
kept. A new translation copies the robots settings and social image, maps
the primary category, and never copies a custom canonical address, a
redirect or a focus keyphrase. `GET /` names the plugin in
`features.seo`. When the installed version of the plugin lacks something
SiteChorus needs, SiteChorus leaves the plugin alone and Site Health says
so.

The SEO check (`GET /seo/check`, `wp sitechorus seo check`) reads the same
fields for what takes a page out of its versions' language links: a custom
canonical address, a redirect (The SEO Framework and Yoast SEO keep one
with a post; Rank Math's table of redirects is not read) and `noindex`. It
also finds SEO titles and descriptions that are still the original's text.
It stores its result in the option `sitechorus_seo_check`, changes nothing,
and is described in [the API documentation](api.md#the-seo-check). It runs
on Action Scheduler (hook `sitechorus_seo_check`), in steps of about 20
seconds that look at 200 pages, terms or images at a time, so a large site
stays within the time and memory of one request. Without a ready Action
Scheduler a start over the API or the screen is refused, and
`wp sitechorus seo check --again` checks in its own process. A step that
throws, an action Action Scheduler reports as failed or timed out, a
check without a step for half an hour while none of its actions waits or
runs, and, for one WP-CLI works through, a step more than two minutes
after the one before end as `failed`, which is stored and final: an action
of the check that runs late changes nothing. A check whose action only
waits for the site's scheduled tasks is late, not failed. SiteChorus
writes what a step threw to the site's error log.

WordPress's sitemaps are per language: `/wp-sitemap.xml` for the main
language and `/de/wp-sitemap.xml` (or the language's domain) for each other
live one, each listing that language's indexable posts (market pages
included), terms whose archives list posts there, authors whose archives
list posts there and the pages your site describes with
`sitechorus_own_routes`, with `xhtml:link` alternates. `robots.txt` lists
every live language's sitemap. Hidden languages have none.

### IndexNow

When a person turns on "Tell search engines about new and changed pages"
(Settings → Addresses, `{ "indexnow": { "enabled": true } }` in `PATCH
/settings`, or `wp sitechorus seo indexnow --notify=on`), SiteChorus sends
the addresses of published and changed pages in live languages, in every
market language that shows them too, and a language's addresses when it goes
live, to `https://api.indexnow.org/indexnow`
from the background action `sitechorus_indexnow_send` (Action Scheduler,
group `sitechorus`), a few minutes after the change and at most once every
10 minutes. Page views, admin screens and saves never contact IndexNow.
It never sends a page with a password, nor an address on a host that is
not the home of a live language, such as one a `post_link` filter makes.
The request follows no redirect.
While an import from Polylang runs, the addresses of a language that goes
live wait until the import is done, so they include the pages it moves in.

The key file proves that the addresses are the site's: while the setting
is on, `https://<host>/<key>.txt` (under the site's home path, on the
site's own host and on every language domain) answers 200 with the
32-character key as `text/plain`, `X-Robots-Tag: noindex` and no cookie.
SiteChorus answers it on `parse_request`, so it needs pretty permalinks:
with plain ones SiteChorus sends nothing, and the setting says so.
A physical file of that name, a cache or a security plugin that blocks
`.txt` addresses keeps IndexNow from reading it; IndexNow then refuses
the addresses with 403, and the setting says so. The key is made once,
the first time the setting is turned on, and kept when it is turned off;
it is stored in the option `sitechorus_indexnow`. Whoever has it can send
addresses in the site's name, so the API, the screens and WP-CLI give the
file's address only to people with the capability `sitechorus_manage`.

When another plugin already sends IndexNow for every saved page, translations
included, SiteChorus leaves saved pages to it and still tells search
engines when a language goes live. It recognizes Microsoft's IndexNow
plugin and Rank Math with its Instant Indexing module. Name another
sender, or none, with the filter `sitechorus_indexnow_sender`, which gets
the name SiteChorus found (or null) and returns a plugin name or null:

```php
add_filter(
	'sitechorus_indexnow_sender',
	static function ( ?string $sender ): ?string {
		return function_exists( 'my_indexnow_submit' ) ? 'My IndexNow' : $sender;
	}
);
```

The name shows in Settings → Addresses and as `indexnow.other_sender` in
`GET /settings`.

## Code written for Polylang

Themes, plugins and snippets written for Polylang keep working after the
import (see [Migrating from Polylang](migrating-from-polylang.md)). While
Polylang is not active, SiteChorus defines Polylang's documented public
functions and answers them from its own data. A language's code is the
language ID, which the import keeps equal to Polylang's code (`en`, `de`).

The functions are defined on `plugins_loaded`, before other plugins'
callbacks run, and only when Polylang is not loaded (`POLYLANG_VERSION` is
not defined and `pll_current_language()` does not exist). With Polylang
active SiteChorus defines nothing and changes nothing of Polylang's. Turn
the layer off from a plugin or must-use plugin:

```php
add_filter( 'sitechorus_polylang_compat', '__return_false' );
```

SiteChorus never defines `PLL()`, `POLYLANG_VERSION` or any `PLL_*` class.
SEO plugins switch their own Polylang integrations on when they see those;
SiteChorus works with The SEO Framework, Yoast SEO and Rank Math directly.

| Function | What it answers |
| --- | --- |
| `pll_current_language( $field = 'slug' )` | The request's language on the front end and in REST, known as soon as the plugin loads. False in the admin, admin AJAX, WP-Cron and WP-CLI (until code switches the language). `$field`: `slug`, `locale` or `name` (the language's own name); any other field is false. |
| `pll_default_language( $field = 'slug' )` | The main language. |
| `pll_languages_list( $args )` | `fields`: `slug` (default), `name`, `locale`, `term_id` (Polylang's number the import kept, 0 for languages added in SiteChorus), or empty for objects. `hide_empty` leaves out languages without published posts. |
| `pll_get_post( $id, $lang = '' )`, `pll_get_term()` | The translation in a language, the current one by default; 0 when there is none (as Polylang 3.4 and later answer). |
| `pll_get_post_translations( $id )`, `pll_get_term_translations()` | The object and its translations by language code. Drafts are included; equivalents are not translations. |
| `pll_get_post_language( $id, $field = 'slug' )`, `pll_get_term_language()` | The object's language; false when its type is not translated. |
| `pll_set_post_language( $id, $lang )`, `pll_set_term_language()` | Set the language; true when the object is in it afterwards. |
| `pll_save_post_translations( $arr )`, `pll_save_term_translations()` | Link the objects (IDs by language code) as translations of each other, each assigned its key's language first; returns the translations afterwards, false when refused. |
| `pll_insert_post()`, `pll_update_post()`, `pll_insert_term()`, `pll_update_term()` | WordPress's insert and update functions in a language, with `lang` and `translations` as Polylang documents them. |
| `pll__()`, `pll_e()`, `pll_esc_html__()`, `pll_esc_attr__()`, `pll_esc_html_e()`, `pll_esc_attr_e()` | A text in the current language from SiteChorus → Strings (text domain `polylang`), the original without a translation. No query per call. |
| `pll_translate_string( $string, $lang )` | A text in a given language. |
| `pll_register_string( $name, $string, $context, $multiline )` | In the admin and WP-CLI, adds texts that are new to SiteChorus → Strings ("Texts you added"); writes nothing on the front end. |
| `pll_home_url( $lang = '' )` | A language's home address. |
| `pll_the_languages( $args )` | The language switcher's entries as `<li>` items (see below). |
| `pll_switch_language( $lang )` | Serve the rest of the request in a language, the same switch as `sitechorus_switch_edition()`: later answers and links follow it, and on pages also queries and texts ([what follows where](developer/markets.md#switching-languages-in-code)). False for an unknown language, and for a hidden one the caller may not see. |
| `pll_count_posts( $lang, $args )` | Published posts of a language, by `post_type` (default `post`), `m`, `year`, `monthnum`, `day`, `author`, `author_name` and `post_format`. |
| `pll_is_translated_post_type()`, `pll_is_translated_taxonomy()` | Whether SiteChorus translates the type. |

A language as an object (`pll_languages_list( array( 'fields' => '' ) )`)
is a plain `stdClass`, not a `PLL_Language`, with `term_id`, `name`,
`slug`, `locale`, `w3c` (the language tag), `is_rtl` (0 or 1), `flag_url`,
`home_url` and `is_default`.

The functions that change content are code calls: they run as SiteChorus
itself (the trusted command line under WP-CLI), like Polylang's, whoever is
logged in, so a must-use plugin that sets the language on
`transition_post_status` inside another plugin's REST request works. Every
content rule still applies: one translation per language, posts only with
posts of the same type and terms with terms of the same taxonomy, no
language change for a linked object. A refused call returns false (or the
`WP_Error` of WordPress's own insert and update functions), never throws,
and the reason is in SiteChorus → Activity. Page and post translations
linked this way start as "Not checked yet"; linked terms are up to date.

`pll_the_languages()` renders the entries of SiteChorus's language switcher
(the same targets, names, flags and accessible labels) with Polylang's
classes: `lang-item`, `lang-item-{code}`, `current-lang`,
`lang-item-{number}` (Polylang's number) and `lang-item-first`. It supports
`echo`, `raw` (the entries keyed by code, with `id` (Polylang's number),
`order`, `slug`, `locale`, `is_rtl`, `direction`, `name`, `label`, `url`,
`flag`, `is_current`, `has_translations`, `is_empty`, `item_classes`,
`classes`, `link_classes` and the older names `current_lang` and
`no_translation`),
`show_flags`, `show_names`, `display_names_as`, `hide_if_empty` (default
on), `hide_if_no_translation`, `hide_current`, `force_home` and `dropdown`,
and Polylang 3.9's `layout` and `show_labels`. Other arguments are ignored.

Polylang's language switcher menu items keep working: SiteChorus renders
them like its own menu item, with the item's Polylang options, Polylang's
entry classes, the current language as a link to the page itself, and
`pll-parent-menu-item` and the language's `lang-item-{number}` on a
dropdown's parent. The items
are never changed, so their IDs stay and going back to Polylang works.

Where SiteChorus answers differently from Polylang:

- Queries without a language under `suppress_filters` are not limited to
  the current language (see "Queries that skip filters").
- `pll_the_languages( array( 'dropdown' => 1 ) )` renders SiteChorus's own
  dropdown (a `<details>` element that works without JavaScript), not a
  `<select>`, and lists render without Polylang's `<nav>` wrapper. As in
  Polylang, the current language links to the page itself, and it is
  marked with `aria-current`. `post_id` is ignored: entries are always
  those of the current page.
- A switcher never shows a flag alone: without names it shows the language
  codes ("DE").
- Media files have no language: `pll_get_post_language()` is false for
  attachments, and their texts per language are SiteChorus's media texts.
- Hidden languages (Polylang Pro's inactive languages after the import)
  exist only for people who may see them: they are left out of lists,
  translations and answers for visitors.
- Saving translations adds to a group and never removes or replaces a
  member; a language already taken in the group refuses the call. Unlink
  the old translation first.
- Polylang's string groups and the multiline flag are not stored: a text is
  listed once, whatever group registered it.
- The site title and tagline are site texts in SiteChorus;
  `pll__()` and `pll_translate_string()` still answer them.

## Code written for WPML

Many themes, page builders and plugins ask WPML for the current language or
for an object's translation through WPML's documented hooks. While WPML is
not active, SiteChorus answers those hooks from its own data, so such code
works without any change. A language's code is the language ID (`en`,
`de`).

The hooks are registered on `plugins_loaded`, before other plugins'
callbacks run, and only when WPML is not loaded (`ICL_SITEPRESS_VERSION` is
not defined). While Polylang is active, as it is between activating SiteChorus
and the import, Polylang answers WPML's hooks itself and SiteChorus leaves
them to it. Each answers only when code calls it. Turn the layer off from
a plugin or must-use plugin:

```php
add_filter( 'sitechorus_wpml_compat', '__return_false' );
```

SiteChorus never defines `ICL_LANGUAGE_CODE`, `ICL_SITEPRESS_VERSION` or the
`SitePress` class. Many plugins switch their whole WPML integration on when
they see them and would then call WPML internals that do not exist. Code
that needs the current language should ask `wpml_current_language`.

| Hook or function | What it answers |
| --- | --- |
| `apply_filters( 'wpml_object_id', $id, $type, $return_original_if_missing, $lang )` | The object's translation in a language, the current one by default. `$type` is a post type or taxonomy (`post`, `page`, `category`, `post_tag` and custom ones). Without a translation: the original ID when `$return_original_if_missing` is true, else null. Objects of types SiteChorus does not translate (media, menus) are the same in every language, so their own ID comes back. |
| `icl_object_id( $id, $type, $return_original, $lang )` | The same, as WPML's old function. Defined only when nothing else defines it. |
| `apply_filters( 'wpml_current_language', null )` | The request's language on the front end and in REST. In the admin, WP-Cron and WP-CLI the main language, as WPML's default admin language would be. |
| `apply_filters( 'wpml_default_language', null )` | The main language. |
| `apply_filters( 'wpml_active_languages', null, $args )` | The languages, keyed by code, each with `id` (its position, from 1), `active` (1 for the current language), `native_name`, `translated_name`, `language_code`, `code`, `default_locale`, `url`, `country_flag_url` and `missing`. `url` is this page's version in that language, or the language's home with `missing` 1, as the language switcher decides; in the admin every language links to its home. `$args` (array or query string): `skip_missing` (leave out languages without a version), `link_empty_to` (the address of a language without a version, `{%lang}` for its code), `orderby` (`id`, `code`, `name`, else the languages' own order) and `order` (`asc`, `desc`). |
| `apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $id, 'element_type' => $type ) )` | An object with `element_id`, `language_code`, `source_language_code` (null for the original) and `trid`. `$type` is a post type or taxonomy, also as WPML's `post_page` or `tax_category`. Null for an object that does not exist or whose type is not translated. |
| `do_action( 'wpml_register_single_string', $context, $name, $value )` | In the admin and WP-CLI, adds a text that is new to SiteChorus → Strings ("Texts you added", text domain `wpml`, with `$context` as its context); writes nothing on the front end. |
| `apply_filters( 'wpml_translate_single_string', $original, $context, $name, $lang )` | The text in a language, the current one by default, from SiteChorus → Strings; the original without a translation. No query per call. |
| `apply_filters( 'wpml_permalink', $url, $lang, $full_resolution )` | The address of the same post, page or term archive in a language, the current one by default, as `sitechorus_url()` answers it (see "Links in content"). Unchanged for a language the site does not have and for addresses that show no post or term, where WPML would still change the language part of the address. |

Where SiteChorus answers differently from WPML:

- `trid`, WPML's number shared by all translations of one item, is the ID
  of the item's original. Every member of a translation group has the same
  `trid`; an item without translations has its own ID.
- For terms, `element_id` is the term ID (WPML uses the term taxonomy ID
  there; on current WordPress sites the two are almost always equal).
- Texts are found by context and original text. WPML's `$name` is not
  stored, so a text whose original changed is a new text.
- Hidden languages exist only for people who may see them (and in WP-Cron
  and WP-CLI): they are left out of lists and answers for visitors.
- Language `id`s are positions in SiteChorus's list of languages, not
  WPML's numbers.
- Nothing else of WPML's API is defined: no `icl_*` functions besides
  `icl_object_id()`, no `wpml_*` hooks besides those above, no WPML tables.

## Plugins that ship wpml-config.xml

Many themes and plugins ship a `wpml-config.xml` in their root folder that
declares which of their custom fields, types, taxonomies, block attributes
and option values hold text to translate, and which data to copy as it is.
SiteChorus reads the file of the active theme, its parent theme and each
active plugin, and uses what they declare as defaults. A person's own
choice under SiteChorus → Settings → Content always wins.

| Section | What SiteChorus does |
| --- | --- |
| `<custom-fields>` | `action="translate"`: the field's text is translated as a part. `copy` and `copy-once`: the value is copied into new translations (the same here, because SiteChorus copies custom fields only when a translation is made). `ignore`: neither. |
| `<custom-term-fields>` | `copy` and `copy-once`: copied into new term translations. `translate` is listed as not supported: terms have no custom fields as parts. |
| `<custom-types>`, `<taxonomies>` | `translate="1"` adds the type or taxonomy to the ones translated by default, also when it is not public. Once a person chooses a list under Settings → Content, that list is used as it is. It has no effect on WooCommerce's products (see below). |
| `<gutenberg-blocks>` | For `<gutenberg-block type="…" translate="1">`, each top-level `<key name="…"/>` is a translated block attribute. Inner HTML (`<xpath>`) follows SiteChorus's own block rules. Nested keys, wildcards, regular expressions and link keys are listed as not supported. |
| `<admin-texts>` | Each option name and nested key path becomes a site text, translated per language under SiteChorus → Languages like the site title. A value longer than 1,000 characters, and keys with wildcards, are listed as not supported. |
| Others | `<shortcodes>`, `<language-switcher-settings>` and every other section are listed as ignored. |

When the files are read:

- on theme switch, plugin activation and deactivation, after updates, and
  on the first admin page or WP-CLI command after SiteChorus itself was
  updated or the theme or active plugins changed without these events (on
  the other sites of a network after a network activation). Nothing is
  parsed on a page request.
- Each file is at most 1 MB and is parsed without network access, DTDs or
  entities; a file that declares entities is refused. A file that cannot
  be read is skipped and named in the stored result, never fatal.
- When two files declare different rules for the same name, the first one
  read wins: the parent theme, the theme, then the plugins in the order
  WordPress lists them.
- The files of Yoast SEO, Rank Math and The SEO Framework are not used:
  SiteChorus works with these plugins directly (see "SEO plugins"), and
  their files would translate or copy the same fields a second time. For
  the same reason no file decides the custom fields of the active SEO
  plugin.

What wins:

1. A custom field in one of the person's lists (`translatable_meta_keys`,
   `copied_meta_keys`, `ignored_meta_keys`) gets that rule.
2. Otherwise the file's rule.
3. Otherwise the field is left alone.

The file rules are never written into the settings: saving Settings →
Content without changes keeps them as the file's, and changing one makes it
the person's own. Settings → Content marks rules that came from a file with
"From Garden Shop Extras's WPML settings". `GET /settings` and
`wp sitechorus settings get` list them in the read-only `rule_sources`,
each with the file and the theme or plugin that declared it. The filters
below still adjust the result: `sitechorus_translatable_meta_keys` for
custom fields, `sitechorus_translatable_block_attributes`,
`sitechorus_translatable_options` and
`sitechorus_copyable_term_meta_keys`.

## WooCommerce's products

Every public post type and taxonomy is translated by default, except
WooCommerce's products and the taxonomies only they use: product
categories, tags, brands, attributes (`pa_*`) and any other plugin's
taxonomy for products. A taxonomy that posts or another translated type use
too stays translated. A translation is a new post, and SiteChorus copies no
price, stock, variations or gallery into it.

SiteChorus knows WooCommerce's `product` type by the action
`woocommerce_register_post_type`, which WooCommerce runs right before it
registers the type, and only when the site has no `product` type yet. A
`product` type of your own, registered by a theme or plugin, is translated
by default like any other type.

A person can choose products under Settings → Content, with
`translatable_post_types` in `PATCH /settings` or with
`wp sitechorus settings set --translatable-post-types=post,page,product`.
A `wpml-config.xml` that declares `product` does not turn them on. To read
what applies, use `translated_now` and `type_notes` of `GET /settings`.

Products chosen only for market pages (`market_page_post_types`) belong to
the main language, or to the one you give them, and are
`left_untranslated` in the others, whose lists show them as their
`content_policy` says. Market languages that share the product's base
language show the same post at their own address, so its price and stock
stay in one place. Products that are neither translated nor market pages
have no language, every language lists them, and search engines find them at
their address in the main language.

WooCommerce asks for its cart, checkout, account, shop, terms, refund and
privacy pages through `woocommerce_get_<page>_page_id` and
`woocommerce_privacy_policy_page_id`. In every language but the main one
SiteChorus answers with the page's published version in the request's
language, or the page a market language shows, so `wc_get_page_id()`,
`wc_get_cart_url()` and `is_checkout()` are right there, also under
`/de/wp-json/wc/store/v1/`. The admin, WP-CLI and scheduled tasks get the
stored page. The link of a language's shop page is the product archive in
that language (`/de/shop/`). `wc_get_page_id( 'shop' )` answers with the
stored page until WordPress has read the request, because WooCommerce takes
the archive's address from it.

Where products were translated before WooCommerce's were left out (or a
type of your own that WooCommerce replaced), SiteChorus adds them to
`translatable_post_types` on the next admin page, so they stay linked.

## Background work

SiteChorus does its longer work in the background, never while pages are
shown to visitors. It needs WordPress's scheduled tasks for that; when they
are off (`DISABLE_WP_CRON`) and nothing else runs them, the Overview says so
and `GET /status` reports `site.scheduled_tasks.stalled` (see
[scheduled-tasks.md](scheduled-tasks.md)). These are every scheduled hook it uses, so you can see
them in Tools → Scheduled Actions or with `wp cron event list`, and leave
them alone in cleanups.

WP-Cron events, scheduled when SiteChorus is activated and removed when it
is deactivated:

| Hook | When | What it does |
| --- | --- | --- |
| `sitechorus_run_upkeep` | hourly | Drops estimates that expired, and gives work that waits without its background action (it was lost, or Action Scheduler was not ready) a new one: runs, the import from Polylang, automatic updates, automatic translations of new pages and posts, IndexNow sends, and the next batch of `sitechorus_assign_main_edition` and of `sitechorus_index_links` |
| `sitechorus_prune_idempotency_keys` | daily | Removes `Idempotency-Key` records that expired |
| `sitechorus_prune_oauth` | daily | Removes expired tokens and codes of connected tools, and tools that registered and never logged in |
| `sitechorus_prune_baselines` | daily | Removes the versions translations were made from that are no longer kept, and Activity entries older than the site keeps them (Settings → Data and privacy). Also forgets where a tool registered from once no login uses it, the marks of items left untranslated in languages that are gone, and the counts of a personal data erasure that stopped half-way more than a day ago. Starts the daily SEO check when the site has a second language |

Action Scheduler actions, all in the group `sitechorus` (the bundled
Action Scheduler is used when no other plugin brings one):

| Hook | Arguments | What it does |
| --- | --- | --- |
| `sitechorus_run_job` | `[ run ID ]` | Works through a translation run, one batch per action |
| `sitechorus_auto_update` | `[ source, language ]`, or `[ source, language, 'retry' ]` for the pages that are tried again | Starts the automatic update run of one source and language (see "Translation sources") |
| `sitechorus_auto_translate_new` | `[ source, language ]`, or `[ source, language, 'retry' ]` for the posts that are tried again | Starts the automatic translation of the new pages and posts of one source and language (see "Translation sources") |
| `sitechorus_import_polylang` | `[ import ID ]` | Takes the site over from Polylang, one batch per action |
| `sitechorus_scan_strings` | none | Reads the theme's and plugins' texts for Strings, about 20 seconds per action |
| `sitechorus_seo_check` | `[ check ID ]` | Checks what search engines may get wrong about the site's languages, about 20 seconds per action |
| `sitechorus_count_words` | none | Counts the words of posts that existed before SiteChorus, and lists the images their pages show, in small batches |
| `sitechorus_index_links` | none | Works out which page each address in posts' links shows, for posts saved since and, after an update, every post of a translated type that existed before, in batches of 25 posts; when a post is published, posts with a link that led nowhere are tried again, and when a page is kept only in its own language, or no longer, or a page whose slug another one has too is published, taken offline or deleted, posts with links to its address in a market language |
| `sitechorus_indexnow_send` | none | While "Tell search engines about new and changed pages (IndexNow)" is on, sends the addresses of new and changed pages in the live languages to IndexNow, five minutes after a change and at most once every ten minutes (see [Telling search engines about changes](seo.md#telling-search-engines-about-changes-indexnow)) |
| `sitechorus_assign_main_edition` | none | Gives posts and terms without a language the main language, in small batches; it stands still while the site waits for the import from Polylang and while an import runs, and never replaces a language set meanwhile |

The import from Polylang handles about 200 posts and terms per batch. The
filter `sitechorus_import_batch_size` changes that number, for example for a
host with short time limits:

```php
add_filter( 'sitechorus_import_batch_size', fn (): int => 50 );
```

Until the background count reaches a post, the offer to translate a
language's pages again (Needs attention, `GET /status` and the language's
page) counts the post's words on the spot and stores them, for about two
seconds per page load. Posts left over count the words of their raw title,
excerpt and content for that load, until a later load or the background
count stores their own. The filter `sitechorus_word_count_budget` changes
those seconds:

```php
add_filter( 'sitechorus_word_count_budget', fn (): float => 1.0 );
```

## Connected tools

Tools log in to the SiteChorus API with OAuth 2.1 (see [api.md](api.md)).
Two filters adjust the OAuth server for hosting setups:

- `sitechorus_client_ip` (string): the IP address SiteChorus records for a
  connection and rate-limits OAuth requests by. It is `REMOTE_ADDR` by
  default; sites behind a reverse proxy can return the real client address
  here. Only valid IP addresses are accepted.
- `sitechorus_oauth_rate_limits` (array): requests allowed per window for the
  `token`, `device` and `register` endpoints, per `ip` and per `client`, as
  `array( count, seconds )`. The defaults are 60 per minute per address and
  600 per minute per client for tokens, 20 and 200 for device logins, and 10
  registrations per hour per address.

Bearer tokens log a request in only for `sitechorus/v1` routes. They are not a
WordPress login, so `current_user_can()` in your own REST routes, pages and
screens is never affected by them.

## WordPress Abilities

SiteChorus registers 21 abilities with WordPress's Abilities API, in the
category `sitechorus`, so AI agents can work on the site the way the
`sitechorus` CLI's MCP tools do: `sitechorus/get-status`,
`sitechorus/list-editions`, `sitechorus/create-edition`,
`sitechorus/launch-edition`, `sitechorus/get-coverage`,
`sitechorus/list-content`, `sitechorus/get-content`,
`sitechorus/get-segments`, `sitechorus/apply-segments`,
`sitechorus/get-sync`, `sitechorus/mark-up-to-date`,
`sitechorus/resolve-conflict`, `sitechorus/estimate-job`,
`sitechorus/create-job`, `sitechorus/get-job`, `sitechorus/cancel-job`,
`sitechorus/list-sources`, `sitechorus/link-translations`,
`sitechorus/list-strings`, `sitechorus/set-string` and
`sitechorus/place-switcher`. Each one runs the matching route of the API as
the logged-in WordPress user and answers what that route answers; writes
take `dry_run`, and `idempotency_key` runs a write at most once.

The same permissions apply as for the API. Visitors who are not logged in
and subscribers may run none. People who may translate may run all of them
except `sitechorus/create-edition`, `sitechorus/launch-edition` and
`sitechorus/place-switcher`, which need the right to manage languages.
Failures carry the API's error code, the request ID and the next step, and
their message ends with what to do next.

Two rules are stricter than the API, so an agent always asks the person
first:

- `sitechorus/create-job` with a paid translation source, and a take with a
  paid source in `sitechorus/resolve-conflict`, need `confirm_estimate`: the
  ID of an estimate the person has seen. This holds even when the site
  starts paid runs without a confirmed estimate.
- `sitechorus/launch-edition`, `sitechorus/mark-up-to-date` and
  `sitechorus/resolve-conflict` change the site only with `confirm: true`;
  with `dry_run: true` they show what they would do.

The abilities are listed and run by WordPress's own `wp-abilities/v1`
routes for logged-in people who may use them, and they are marked public
for WordPress's MCP adapter. An agent connected through the adapter's
default server finds them with its discover tool and runs them with its
execute tool by name, for example `sitechorus/get-status`. The agent works
as a WordPress user: through the adapter's STDIO server in WP-CLI
(`wp mcp-adapter serve --server=mcp-adapter-default-server --user=<login>`)
or with an application password over HTTP. SiteChorus's OAuth tokens log in
only to the SiteChorus API, not to the abilities: a token's login lasts for
its own request, so a later request in the same PHP process, to the
abilities or any other route, never runs as the token's user. An ability
your code runs while a token's login is current is refused
(`ability_invalid_permissions`).
`sitechorus/apply-segments` takes at most 200 parts per call, as its route
does. `sitechorus/get-segments` answers at most 1,000 parts per call: when
its `next_cursor` is not null, call it again with `cursor` set to it for
the rest.

An application password carries every right of its user, while a token can
be limited to reading. To offer fewer abilities, answer the filter
`sitechorus_abilities` when the abilities are registered:

- `all` (the default): every ability;
- `read`: only the ten that change nothing (`sitechorus/get-status`,
  `sitechorus/list-editions`, `sitechorus/get-coverage`,
  `sitechorus/list-content`, `sitechorus/get-content`,
  `sitechorus/get-segments`, `sitechorus/get-sync`, `sitechorus/get-job`,
  `sitechorus/list-sources` and `sitechorus/list-strings`);
- `none`: no ability and no `sitechorus` category.

Any other answer, `false` too, counts as `none`, so a mistake never offers
more. `read` only limits the abilities offered: the same application
password still changes everything its user may change through the
SiteChorus API (`sitechorus/v1`) and WordPress's own routes. For a tool
that may only read, connect it with a token limited to reading. The filter
has no setting or screen; add it in a small plugin or the theme's
`functions.php`:

```php
add_filter( 'sitechorus_abilities', fn () => 'read' );
```

## Content formats

SiteChorus translates posts part by part and writes back only the parts it
translates; every other byte of a post stays as it was. It reads four
formats:

- **Blocks**: posts with block markup.
- **Classic HTML**: posts written in the classic editor or as HTML.
- **Markdown**: posts written with Githuber MD, version 1 or 2 (post meta
  `_is_githuber_markdown`). The Markdown in `post_content_filtered` is
  translated, and Githuber MD renders the translated HTML when the
  translation is saved. While Githuber MD is not active, such posts are not
  translated (`sitechorus_format_unavailable`).
  A page that is edited in another way by now keeps that flag and its old
  Markdown. So one built with LiveCanvas, one with blocks, one moved to the
  rich editor (`_is_githuber_markdown_enabled` is `no`) and one of a post
  type that is taken out of Githuber MD's settings are read by their
  content, and lose the old Markdown when SiteChorus saves a text to them.
  So is a post with the flag that has finished HTML in `post_content` and
  an empty `post_content_filtered`.
  Pages in another format that SiteChorus copies or saves get
  `_is_githuber_markdown_enabled` = `no`, so that Githuber MD's editor
  does not open them as Markdown.
- **LiveCanvas**: pages edited with LiveCanvas (post meta
  `_lc_livecanvas_enabled`). Sections and editable regions are kept exactly;
  only the text inside them is translated.

Code, shortcodes, URLs and email addresses are never translated. Links,
bold text and other inline markup reach translators as numbered markers
(`Ein <1>wichtiger</1> Satz.`) that must come back unchanged.

Filters:

- `sitechorus_content_format` (string `blocks`, `markdown`, `livecanvas` or
  `html`; `WP_Post $post`): the format SiteChorus reads and writes a post in.
- `sitechorus_translatable_shortcodes` (array of tags; default `caption` and
  `wp_caption`): shortcodes whose enclosed text is translated. Every other
  shortcode is kept as it is, with its content.
- `sitechorus_translatable_block_attributes` (array of attribute names;
  string `$block_name`): text attributes stored in a block's comment that are
  translated. By default these are the attributes the block type registers
  with `"role": "content"`, without a `source`, of type `string`, except
  addresses, IDs, link targets and similar values.
- `sitechorus_translatable_meta_keys` (array of meta keys; string
  `$post_type`; `WP_Post $post`): the custom fields whose text is translated.
  The default is the `translatable_meta_keys` setting plus the fields a
  theme's or plugin's `wpml-config.xml` translates and the person has not
  decided otherwise (see "Plugins that ship wpml-config.xml").

## Keeping translations in step

Each translation remembers which version of each part of the post it was
made from. When the original changes, SiteChorus knows which parts changed,
were added, moved or removed, and the translation shows as outdated. An
update translates only those parts: moved parts keep their translation and
move, removed parts go, and new parts are inserted in their place. What
changed outside the texts (a link's address, a code block, an image, a form,
a heading's level, a section's classes) is carried over without translating
anything, unless someone changed the same in the translation.

Text a person changed or deleted in a translation counts as edited by hand
and is never overwritten by an update. When the original of such a part
changes later, the part needs a decision: keep the text, write a new one, or
take a new translation.

A person can also translate versions that exist again, every part anew with
the language's current notes and glossary: "Translate again" in the
Translate dialog, the Translations screen's row and bulk action, `again:
true` in `POST /jobs`, or `wp sitechorus translate --again`. It works as an
update in which every part counts as changed. The source gets no current
translation, parts edited by hand stay unless the person includes them
(`include_edited`, `--include-edited`; they are then translated and no
longer count as edited by hand), parts removed by hand stay removed,
addresses never change, and the language's update rule decides whether the
new texts are written at once or wait as an update. Terms, translations not
checked yet and posts without a version are skipped. Translating again is
never automatic: automatic updates and automatic translations of new pages
and posts never do it. When a language's translation notes, glossary
entries or market details change, Needs attention offers to translate its
pages again (`notes_changed` in `GET /status`), and for a change of the
notes or the glossary the answer of `PATCH /settings` names the languages.

To translate a page afresh, move its version to the trash, then translate
the page. A version in the trash counts as missing: the run, the copy or
the parts you send make a new translation, and the old post is unlinked and
stays in the trash. This needs the right to edit the old post, which a run
checks before it sends anything.

What SiteChorus stores:

- the tables `{prefix}sitechorus_records` (one row per tracked translation,
  with its cached status) and `{prefix}sitechorus_baselines` (what each
  translation was made from; the current, the previous and one waiting
  update per translation are kept, older ones are removed daily);
- the post meta `_sitechorus_words`: the number of translatable words of a
  post, updated when it is saved and filled in for existing posts in the
  background after an upgrade.

Statuses are worked out when a post or its translation is saved, never while
pages are shown to visitors. Uninstalling with "Delete data on uninstall"
removes the tables, the meta and the daily cleanup.

When a person's save of a published original (also of only its SEO fields,
and a scheduled original publishing) leaves a translation of it outdated,
SiteChorus fires the action `sitechorus_translation_outdated` with the
translation's post ID, the original's post ID and the language ID. It fires
once per translation whose state was worked out again because the original
changed; SiteChorus's own writes to translations never fire it. Automatic
updates listen to it:

```php
add_action(
	'sitechorus_translation_outdated',
	function ( int $translation, int $original, string $edition ): void {
		my_plugin_flag_for_review( $translation, $original, $edition );
	},
	10,
	3
);
```

## Translation sources

A translation source is a class implementing `SiteChorus\Sources\Source`
(`id`, `label`, `capabilities`, `is_ready`, `estimate`, `submit`, `poll`).
Runs, estimates, confirmation and monthly caps work the same for every
source. Register one with the filter `sitechorus_sources`, which receives the
sources keyed by ID:

```php
add_filter( 'sitechorus_sources', function ( array $sources ): array {
	$sources['my-translator'] = new My_Translator_Source();
	return $sources;
} );
```

- IDs are lowercase letters, digits and hyphens, at most 40 characters, and
  match their key. An entry that is not a source, or has an invalid ID, is
  skipped and written to the PHP error log; it never breaks the site.
- `is_ready()` without `$verify` must not contact any service: discovery,
  `GET /sources` and admin screens call it. With `$verify` (a test, an
  estimate or a run a person started) it may.
- `submit()` answers with the texts per part key, or throws a
  `SourceFailure` that says whether the call was charged: `no` (refused
  before any work), `unclear` (it may have been processed; SiteChorus never
  sends it again) or `yes` (an unusable answer). Only uncharged rate limits
  and "service unavailable" failures marked `retryable` are tried again.
- An uncharged failure with `SourceFailure::REASON_NO_ANSWER` as its
  `reason` in the details says that the service is down. Once its tries are
  used up, the run pauses instead of failing its items, and tries again
  after 5, 15, 30 and 60 minutes, then every hour for a day, or later when
  the details name the seconds to wait in `retry_after`:

  ```php
  throw SourceFailure::not_charged(
      'sitechorus_source_failed',
      'My Translator did not answer.',
      true,
      array(
          'reason'      => SourceFailure::REASON_NO_ANSWER,
          'retry_after' => 600,
      )
  );
  ```
- A source whose capabilities say `paid` needs a confirmed estimate for runs
  and respects the monthly cap in its `unit`.
- Every source gets the same notes for a language: the batch's
  `document['notes']['lines']` lists the fixed English lines SiteChorus
  writes from the language's translation notes, in this order: the form of
  address, where its readers live, the units they use (for a language with
  market details), how to write measurements, facts that hold in one
  country, numbers and dates, and last the site's own instructions, which
  refine the rest. Send them to the service as they
  are; `form_of_address` and `instructions` are there too for a source
  that needs them on their own. `GET /editions/{id}` shows the same lines
  as `translator_lines`.
- SiteChorus checks every text a source answers before it writes it. In a
  part that is written as it comes, which a theme or a block may print
  without escaping (custom fields, SEO fields, slugs, theme and plugin
  texts, image texts and block settings), the answer keeps only the markup
  the original's part renders. Both are read as a browser reads them,
  with WordPress's HTML API, so a tag with `>` inside a quoted value is
  read whole, and markup inside the original's comments, a `textarea`, a
  `noscript`, a `script` or an attribute value is not the original's.
  Nor is a start tag WordPress's HTML processor builds no element from (a
  `body` or `frameset` in the content), one inside a `template`, whose
  content a page never runs, or one in a `select` that browsers reading it
  the older way ignore (an `img` or a `div`: only `option`, `optgroup`,
  `hr`, `script` and `template` count there, also on WordPress 7.1, whose
  processor builds every element in a `select` as newer browsers do), so
  an answer cannot bring such a tag to life by moving it. `frameset`,
  `frame`, `html` and `body` tags never stay, not even the original's own:
  the check reads a text as a page's content, where browsers ignore them,
  but where the text starts a document a `frameset` with nothing before it
  replaces the page, and in a page a `body` or `html` tag adds its
  attributes to the page's own elements.
  Elements WordPress allows in posts are kept when the original's part
  has them, with the attributes WordPress allows there that the original
  has on them, written anew from their values as a browser reads them and
  run through `wp_kses()`, so `javascript&#58` in a link is caught as
  `javascript:` is; their values stand between the quotation marks the
  original uses (`"`, else `'`, else none, with spaces, `=` and the like
  written as entities), so the rule for quotation marks below reads them
  as it reads the original. Anything else (an `iframe`, an `svg`, an
  attribute a post may not carry, and every `on…`, `data-…` and `style`
  attribute) stays only on a start tag exactly like one of the
  original's, and
  `script`, `style`, `iframe`, `noscript` and the like only whole and as
  in the original. A placeholder stands in an attribute value only where
  the original has it in the same attribute of the same element. Comments
  stay only where the original's part has one, with their text written
  so nothing in it can end them. Other markup is removed and the part is
  written; characters such as "5 < 10", "AT&T" or an address in angle
  brackets that the original has come back as written. A `<` or `&` of
  the answer's text that would start a tag or a character reference once
  a tag next to it is removed is written as `&lt;` or `&amp;`, and so is
  a `<` in front of a placeholder unless the original has the same text
  from that `<` to the next `>` (`<%2$s>`). Elements the answer leaves
  open are closed; an unclosed comment, `script`, `noscript` or
  `textarea`, and `plaintext`, go with what follows them. While a
  `select` is open, `svg`, `math` and every element whose content is no
  markup or is text (`script`, `style`, `noscript`, `textarea` and the
  like) go: browsers with the newer `select` build `svg` and `math` in
  it, where a `style` holds markup, while WordPress 6.9's HTML processor
  drops them, and older browsers build no `style` there and read its
  content as markup. Last, the result is read again from scratch, as
  tokens and as the page a browser builds (where `<svg><style>` holds
  markup): if it keeps anything the rule would not, or leaves open what
  the original does not, the part keeps the answer's text without any
  markup. Tags and comments are removed, the content of `script`,
  `style`, `noscript`, `title` and the like goes, a `textarea`'s text
  stays, and `<`, `>` and `&` are written as entities. An original that
  WordPress's HTML processor cannot read (misnested tags such as
  `<p><b>x</p>y</b>`) gives the result nothing to compare with; its
  answer keeps its markup when every tag, comment and element without
  markup is the original's byte for byte and in the same order, the text
  between them has no `<`, and each piece of it is empty, only spaces,
  or more exactly where the original's is, which is all a browser's tree
  building reads of text. Character references such as `&nbsp;` or
  `&amp;` are fine; a piece with `&Tab;`, `&NewLine;` or the number of a
  tab, line break, form feed, carriage return or space (`&#32;`) is not
  compared, because whether it is only spaces then depends on reading the
  reference. Empty and only spaces stay apart: after `<p><b>x</p>`,
  spaces build a new `b` that a following `div` goes into. Neither may
  have an `svg`, `math`, `select`, `noscript`, `plaintext`, `pre`,
  `listing`, `frameset` or `frame`, or an unfinished tag. The answer's own
  characters all stay, private-use characters of icon fonts included;
  bytes that are not UTF-8 are replaced with U+FFFD, and NUL goes. The
  check takes time in proportion to the answer's length, so an answer more
  than eight times as long as its original and more than 16 KB longer is
  not read: the part fails with `sitechorus_text_too_long` and keeps its
  old text, and the failed item's `details.reason` is `answer_size`, so
  its next step is a retry rather than shortening the text as for a text
  over a part's limit. Eight times covers words up to twice as long in the
  translation and three bytes a character for Hindi, Thai, Tamil or
  Chinese after an original in Latin letters; the 16 KB cover a short
  original with a long translation.
- An answer for such a part that a theme could run as a link is refused:
  one that starts, after spaces or control characters, with
  `javascript:`, `vbscript:` or a `data:` address whose media type a
  browser runs or shows as a page (`text/html`, any XML type such as
  `image/svg+xml`, a script type, `multipart/…`, or one a browser sniffs
  such as `unknown/unknown`), as a browser reads a link (character
  references decoded as in an attribute value, then control characters
  and spaces dropped at the start and tabs and line breaks everywhere),
  so also `&#106;avascript:`, `&#106avascript:`, `&#1;javascript:` or
  `java&#13;script:`, unless the original starts with the same scheme.
  `data:` with another type, such as `data:image/png;base64,…` or
  `data:,text`, is not refused; nor is
  "Data: 2023/2024". "JavaScript: Eine Einführung" is refused, so such a
  part is translated by hand. An answer that adds a `"` or a `'` followed
  later by an attribute that runs code or loads something (`on…`,
  `style`, `href`, `src` and the other address attributes, `srcset`,
  `srcdoc`, `http-equiv`) and `=` is refused too, unless the original's
  part has that quotation mark itself; "Die Formel "E=mc2"" passes. When
  PHP gives up on a pattern for a very long answer, the part is refused
  as well. A refused part keeps its old text and the item fails with
  `sitechorus_unsafe_text`, so a retry asks for it again; a run never
  keeps a refused text for reuse. Other parts (page content, titles,
  excerpts, term names) are escaped where they land, so a source cannot
  add elements there. The rule holds for every run, whoever started it,
  and for texts a run reuses from an earlier one.
- A source that can translate theme and plugin texts sets `strings: true`
  in its `SourceCapabilities` (the last argument; false by default). Only
  such sources are offered for texts. A text's parts are one text, or one
  per plural form, with its `%s` placeholders as markers such as `<1/>`
  that the answer must keep.

UnSpar talks to `https://app.unspar.com`. To try it against a local UnSpar,
define its address before SiteChorus loads, in `wp-config.php` or a
mu-plugin:

```php
define( 'SITECHORUS_UNSPAR_URL', 'http://unspar.test' );
```

Against any address but the production one, the one-click connection also
works on a site without HTTPS. Every UnSpar request goes through
`wp_remote_request()`, so `pre_http_request` sees each one.

DeepL calls go to `https://api-free.deepl.com` for Free keys (they end in
`:fx`) and to `https://api.deepl.com` for every other key. To point them at
a local fake or a proxy, define the address the same way:

```php
define( 'SITECHORUS_DEEPL_URL', 'http://127.0.0.1:8123/fake-deepl' );
```

Any `https://` address works. `http://` works only on this computer
(`127.0.0.1`, `[::1]` or `localhost`), because every call carries the DeepL
key; any other address, such as `http://deepl.example.com` or an `ftp://`
one, is ignored and the calls go to DeepL's own hosts, so a typo never
sends the key in clear text. SiteChorus asks DeepL for the plan's use at
most once a minute per site before estimates (also when DeepL did not
answer); saving a key and the card's Test always ask.

Runs work in the background on Action Scheduler (hook `sitechorus_run_job`,
group `sitechorus`) as the person who started them. They are stored in the
tables `{prefix}sitechorus_jobs` and `{prefix}sitechorus_job_items`; expired
estimates are removed by the hourly WP-Cron event `sitechorus_run_upkeep`.

A source that translates in runs (every runnable source but By hand) offers
automatic updates, off until someone turns them on. Then a changed original
queues its outdated translations that the source made (their origin is
`machine:<source>`) in the option `sitechorus_auto_updates`, and one action
`sitechorus_auto_update` per source and language (arguments `[ source,
language ]`, group `sitechorus`) starts one update run five minutes after
the latest save, never later than 30 minutes after the first. The filter
`sitechorus_auto_update_delay` changes the five minutes (seconds; it gets
the source and the language):

```php
add_filter( 'sitechorus_auto_update_delay', fn (): int => 15 * MINUTE_IN_SECONDS );
```

A language can also translate new pages and posts by itself, off until a
person who may manage languages and start runs turns it on for it, with a
source that translates in runs (the language's `auto_translate_new`: the
source, who turned it on and since when; `PATCH /editions/{id}` or `wp
sitechorus editions update <id> --auto-translate-new=<source|off>`). Then a
page or post of the main language that becomes published (a scheduled one
when it goes live, never a draft, a pending or a private post) is queued
in the option `sitechorus_auto_translations`, and one action
`sitechorus_auto_translate_new` per source and language (arguments
`[ source, language ]`, group `sitechorus`) starts one run five minutes
after the latest new post, never later than 30 minutes after the first.
The run translates the posts that are still new by then, with their
categories and tags that have no version in that language yet and that no
other run is making there already, publishes the translations like their
originals and never changes an existing translation. Publishing itself
never contacts the source. The filter
`sitechorus_auto_translate_new_delay` changes the five minutes (seconds; it
gets the source and the language):

```php
add_filter( 'sitechorus_auto_translate_new_delay', fn (): int => 2 * MINUTE_IN_SECONDS );
```

When the source does not answer, cannot be reached or asks to slow down,
the pages and posts of either feature stay in their option and are tried
again after 5, 15, 30 and 60 minutes, then every hour, for up to a day,
by an action of their own (a third argument, `retry`). When and how often
each was tried is in the options `sitechorus_auto_updates_tries` and
`sitechorus_auto_translations_tries`. What a person has to solve first is
not tried again. Those pages and posts, and what the source did not
translate for a day, are kept in the option
`sitechorus_auto_update_problems`, and Needs attention names them until
each is in order.
