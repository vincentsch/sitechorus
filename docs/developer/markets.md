# Markets

A language can carry the details of a market: its country, currency and
units, and any details of your own, such as a partner tag or a hotline. A
market language such as German (Austria) at `/at/` can then show the kinds
of pages you choose as market pages: the German page, at its own address,
with Austria's details, until it has a version of its own, such as an
adapted one that names Austrian shops. This page is for theme and plugin
developers. The API is described in [api.md](../api.md) ("Markets"), WP-CLI
in [cli.md](../cli.md).

Markets are optional. A site without market details never sees any of
this, and the functions below answer `null` or your default there: a price
is formatted without a currency, and the shortcode prints its default.

## Market details

Each language has `market` in `GET /editions/{id}`: `null` for a plain
language, else

```json
{ "country": "AT", "currency": "EUR", "units": "metric", "data": { "partner_tag": "at-21" } }
```

- `country`: two capital letters (ISO 3166-1), required. It may differ
  from the region of the language's tag.
- `currency`: three capital letters (ISO 4217), or `null`.
- `units`: `metric` (the default) or `imperial`.
- `data`: your own details, keyed by short lowercase keys (`a-z`, `0-9`
  and `_`, at most 64 characters), with text of at most 1,000 characters,
  numbers, or true and false.

Set them under Languages → the language → Market, with
`PUT /editions/{id}/market` (`DELETE` removes them), or with
`wp sitechorus editions update de-at --market='{"country":"AT"}'`. The
main language may have market details too: a German site's own shops are
Germany's.

Market details are public data. Anyone who may write a post can print any
of them with the shortcode or the block binding, and the block editor
receives all details of the post's language, so `data` must hold nothing
private, such as an API key for a partner feed or an internal note.

## The fallback chain

Every language except the main one has "Falls back to"
(`fallback_edition`). A language's chain is the language, the language it
falls back to, that language's fallback, and so on, then the main
language, each once: `de-ch → de-at → de → en`. For a visitor, the chain
skips languages they may not see, so a hidden German (Austria) never
fills in for German (Switzerland) on a public page.

The functions and hooks below walk this chain, so a detail or an answer
German (Switzerland) lacks comes from German (Austria) or German without
your code doing anything. Under "Show the original, hidden from search
engines" (`content_policy: fallback`), listings fill in from the whole
chain as well.

## Functions for themes

All of them work on the request's language by default, or on the
language you name. They return values as stored: escape them when you
print them.

| Function | Answers |
| --- | --- |
| `sitechorus_edition(): string` | The ID of the language the request is served in (or the language code switched to, see below), such as `de-at`. |
| `sitechorus_market( ?string $edition = null ): ?array` | `{ edition, country, currency, units, data }`. Each field, and each key of `data`, comes from the nearest language of the chain that has it, so `data` merges along the chain, the nearer language winning. `null` when no language of the chain has market details. |
| `sitechorus_market_value( string $key, mixed $default = null, ?string $edition = null ): mixed` | `country`, `currency`, `units` or a key of `data`, from the nearest language of the chain that has it, else `$default`. |
| `sitechorus_market_entity( string $key, ?string $edition = null ): mixed` | The first answer of the filter `sitechorus_market_entity` that is not `null`, asked for each language of the chain in order. |
| `sitechorus_market_link( string $url, string $placement = '', ?string $edition = null ): string` | The address the filter `sitechorus_market_link` makes of `$url`, asked along the chain until one changes it; `$url` when none does. |
| `sitechorus_legal_page( string $role, ?string $edition = null ): ?int` | The first published page the filter `sitechorus_legal_page` names, asked along the chain, or `null`. |
| `sitechorus_format_price( mixed $amount, ?string $currency = null, ?string $edition = null ): string` | The amount (a number or a numeric string) in the language's format, in the currency you name or else the market's (below). |
| `sitechorus_format_number( mixed $number, int $decimals = 0, ?string $edition = null ): string` | The number (a number or a numeric string) in the language's format. |
| `sitechorus_convert_unit( mixed $value, string $unit, ?string $edition = null ): array` | `{ value, unit }` as the filter `sitechorus_convert_unit` converts it, asked along the chain; unchanged when no language answers. |
| `sitechorus_market_module( string $type, array $args = array(), ?string $edition = null ): string` | The HTML the filter `sitechorus_market_module` answers, asked along the chain, as your site wrote it; `''` when no language answers. |
| `sitechorus_switch_edition( string $edition ): bool` | Serve the rest of the code in another language (below). |
| `sitechorus_restore_edition(): bool` | Undo the latest switch. |

```php
$market = function_exists( 'sitechorus_market' ) ? sitechorus_market() : null;

if ( null !== $market && 'imperial' === $market['units'] ) {
	echo esc_html( sprintf( '%s °F', number_format_i18n( $celsius * 9 / 5 + 32 ) ) );
}

$hotline = function_exists( 'sitechorus_market_value' ) ? sitechorus_market_value( 'hotline', '' ) : '';
echo esc_html( $hotline );
```

## Hooks

Your site decides its commercial facts; SiteChorus asks for them along the
chain. Each of the first three filters is asked once per language of the
chain, nearest first, with that language's ID, so answer only for the
languages you know and return what you were given for the others.

### `sitechorus_market_entity`

Something your site names per market, such as its shops, its credit bureau
or its regulator. Arguments: `null` (or an earlier answer), your key, the
language ID.

```php
add_filter(
	'sitechorus_market_entity',
	function ( $entity, string $key, string $edition ) {
		$shops = array(
			'de'    => array( 'Bohnenkontor' ),
			'de-at' => array( 'Wiener Mahlstube' ),
		);

		return null === $entity && 'shops' === $key ? ( $shops[ $edition ] ?? null ) : $entity;
	},
	10,
	3
);

$shops = sitechorus_market_entity( 'shops' ); // German (Switzerland) without shops of its own gets Austria's or Germany's.
```

### `sitechorus_market_link`

An address with the market's own tags, such as a partner link. Arguments:
the address, where the link sits (your own words), the language ID. The
first language whose answer changes the address wins.

```php
add_filter(
	'sitechorus_market_link',
	function ( string $url, string $placement, string $edition ): string {
		$tag = sitechorus_market_value( 'partner_tag', null, $edition );

		return 'offers' === $placement && is_string( $tag ) ? add_query_arg( 'partner', rawurlencode( $tag ), $url ) : $url;
	},
	10,
	3
);

echo esc_url( sitechorus_market_link( 'https://shop.example/grinders', 'offers' ) );
```

### `sitechorus_legal_page`

A market's legal page, by a role in your own words (`imprint`,
`privacy`). Arguments: `null` (or an earlier answer), the role, the
language ID. Only a published page counts; otherwise the next language of
the chain is asked.

```php
add_filter(
	'sitechorus_legal_page',
	function ( $page, string $role, string $edition ) {
		$imprints = array(
			'de'    => 12,
			'de-at' => 48,
		);

		return null === $page && 'imprint' === $role ? ( $imprints[ $edition ] ?? null ) : $page;
	},
	10,
	3
);

$imprint = sitechorus_legal_page( 'imprint' );

if ( null !== $imprint ) {
	printf( '<a href="%s">%s</a>', esc_url( get_permalink( $imprint ) ), esc_html( get_the_title( $imprint ) ) );
}
```

### `sitechorus_switcher_target`

Where a language switcher entry leads for a language where the page has
neither a version nor an equivalent. It is asked before the switcher's
`missing` option (the language's home, a greyed entry, or nothing).
Arguments: `null`, the page's post or term (`null` for other pages, such
as a date archive), the entry's language ID, the page's language ID. An
address of the site wins; anything else is ignored.

```php
add_filter(
	'sitechorus_switcher_target',
	function ( ?string $url, $object, string $target, string $current ): ?string {
		// Lead from a product that is not sold in Switzerland to the Swiss shop page.
		if ( 'de-ch' === $target && $object instanceof WP_Post && 'product' === $object->post_type ) {
			return sitechorus_url( home_url( '/shop/' ), 'de-ch' );
		}

		return $url;
	},
	10,
	4
);
```

## Prices, numbers and units

Formats follow the language, the currency follows the market.
`sitechorus_format_price()` writes an amount in the language's WordPress
locale, in the currency you name, else the `currency` of the nearest
language of the chain that has one:

```php
echo esc_html( sitechorus_format_price( 1299 ) );
// "1.299,00 €" in German, "€ 1.299,00" in German (Austria),
// "CHF 1’299.00" in German (Switzerland) with Swiss francs.

echo esc_html( sitechorus_format_price( 49, 'USD' ) ); // The currency you name wins.
echo esc_html( sitechorus_format_number( 1234.5, 1 ) ); // "1.234,5" in German.
```

- With PHP's `intl`, the strings are what `NumberFormatter` writes for the
  locale, with the spaces and apostrophes the installed ICU chooses. Do not
  compare them with fixed strings in your tests.
- Without `intl`, the amount gets WordPress's separators and the code:
  "1.299,00 EUR". WordPress takes the separators from the language files
  of the language it serves (the request's, or the one
  `sitechorus_switch_edition()` switched to); without them it writes
  "1,299.00 EUR".
- Without `intl`, a price has its currency's own decimals, as ICU writes
  them: "1.299 JPY", "12,346 KWD", two for most currencies.
- Both forms round halves up: to the currency's decimals for a price, to
  the decimals you ask for a number. An amount is read as a PHP float
  first, so one a float cannot hold exactly, such as 1.005, may round down
  on some systems, and digits beyond a float's precision are lost. Pass
  amounts already rounded where the last cent matters.
- With no currency anywhere, the number alone.
- Nothing throws, whatever your theme passes in any argument, also
  without `strict_types`: a string that is not a number, such as "on
  request", comes back as given, and `null`, `true`, `false`, an array or
  an object give `''`. So `sitechorus_format_price( $product->get_sale_price() )`
  prints nothing for a product without a sale price.
  `sitechorus_convert_unit()` gives such a value back in its own unit,
  the same way, without asking the filter. The other arguments fall back
  the same way: a currency that is not a three-letter code counts as none
  given, decimals that are not a number count as 0 (a numeric string
  such as "2" counts as 2), a unit that is a number or a boolean is taken
  as text and anything else as `''`, and a language that is not text
  means the current one.
- A named language works as for `sitechorus_market()`: its own details
  always count, also while it is hidden, so you can render a market before
  it goes live.

SiteChorus ships no unit conversions. Your site answers the filter
`sitechorus_convert_unit` (`null`, the value, the unit, the language ID),
asked once per language of the chain, nearest first; the first answer that
is an array with a numeric `value` and a non-empty `unit` counts:

```php
add_filter(
	'sitechorus_convert_unit',
	function ( $converted, float $value, string $unit, string $edition ) {
		if ( null !== $converted || 'kg' !== $unit || 'imperial' !== sitechorus_market_value( 'units', 'metric', $edition ) ) {
			return $converted;
		}

		return array(
			'value' => round( $value * 2.20462, 1 ),
			'unit'  => 'lb',
		);
	},
	10,
	4
);

$weight = sitechorus_convert_unit( 1.2, 'kg' );
echo esc_html( sitechorus_format_number( $weight['value'], 1 ) . ' ' . $weight['unit'] );
```

## The shortcode and the block binding

For one detail in a page, without code:

- **The shortcode** `[sitechorus_market key="hotline" default=""]` prints
  the detail of the page's language, along its chain, as text, else
  `default`. A detail that is true or false prints `default` too: a flag is
  for your code, not for readers. Numbers print as stored;
  `sitechorus_format_number()` formats them.
- **The block binding** `sitechorus/market` ("Market details" in the
  block editor) fills a block attribute with a detail. In the editor, a
  bound block shows the value of the post's own language, so a German page
  shows German's hotline and an Austrian page Austria's partner tag; its
  list of fields names the details that language can read.

Both follow the language the page is served in. Read through core REST
without a prefix (`/wp-json/wp/v2/posts/12`), an Austrian post's
`content.rendered`, and anything made from it such as an excerpt, carries
the main language's details; read it under the language's prefix
(`/at/wp-json/wp/v2/posts/12`) for Austria's.

A pattern with a paragraph bound to `hotline` and a button bound to a
`shop_url` detail:

```html
<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"sitechorus/market","args":{"key":"hotline"}}}}} -->
<p>Call us</p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button {"metadata":{"bindings":{"url":{"source":"sitechorus/market","args":{"key":"shop_url"}}}}} -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://shop.example/">To the shop</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->
```

The attributes WordPress lets a source fill: a paragraph's and a heading's
`content`, a button's `text` and `url`, an image's `url`, `alt`, `title`
and `caption`, the `url` of a navigation link and of a navigation submenu,
and from WordPress 7.1 a list item's `content`.

- Text attributes get the detail as text, escaped once: a detail never
  becomes markup.
- A link (`url`) gets the detail only when WordPress takes it as an
  address as it is: `esc_url_raw()` leaves it unchanged once the spaces
  around it are gone. That includes `https://shop.example/at/`, a path,
  and `tel:`, `mailto:`, `sms:` and `ftp:` addresses; an address WordPress
  would change, such as one with `[`, leaves the block's own link. The
  block editor shows the same verdict as the page.
- A missing detail, a flag, a detail that is not an address for a link,
  and attributes that take no detail (an image's `id`, a button's
  `linkTarget` and `rel`) leave the block as you wrote it.

## Modules

A module is a piece of a page that differs per market, such as a shipping
note or a list of payment options. Your site answers the filter
`sitechorus_market_module` (`''`, the module's type, your arguments, the
language ID), asked once per language of the chain, nearest first; the
first answer that is a non-empty string is the module. German (Austria)
without a shipping note of its own shows German's:

```php
add_filter(
	'sitechorus_market_module',
	function ( string $html, string $type, array $args, string $edition ): string {
		if ( '' !== $html || 'shipping_note' !== $type || 'de' !== $edition ) {
			return $html;
		}

		return '<p class="shipping-note">' . esc_html__( 'Ships from Germany in 2 to 4 days.', 'my-theme' ) . '</p>';
	},
	10,
	4
);

echo wp_kses_post( sitechorus_market_module( 'shipping_note' ) );
```

SiteChorus returns your HTML as given: your filter escapes what it builds.
A fragment cache that holds a module puts `sitechorus_edition()` in its key
(see "Caching").

## Core REST writes in a market's language

Under a language's prefix, core REST writes create posts and terms in that
language. A tool that writes without a prefix, such as a publishing tool
that sends `POST /wp-json/wp/v2/posts`, gets the main language, unless the
filter `sitechorus_rest_edition` names another one. It is asked once for
each core REST request that creates a post or a term (a `POST` to the
collection of a translatable post type or taxonomy) without a language
prefix or domain, with `null`, the `WP_REST_Request` and the `WP_User`.
This example gives each application password its language:

```php
add_filter(
	'sitechorus_rest_edition',
	function ( $edition ) {
		// The application passwords that write for a market, by their UUID
		// (`wp user application-password list <user> --fields=uuid,name`).
		$languages = array(
			'0c8d3f6e-2b1a-4f5c-9e7d-6a4b3c2d1e0f' => 'de-at',
			'7e1f2a3b-4c5d-4e6f-8a9b-0c1d2e3f4a5b' => 'de-ch',
		);
		$password  = rest_get_authenticated_app_password();

		return null === $edition && is_string( $password ) ? ( $languages[ $password ] ?? null ) : $edition;
	}
);
```

- The answer counts under the same rule as a write under the language's
  prefix: any live language, and a hidden one only for users who may see
  hidden languages (editors and administrators by default). WordPress
  still checks that the user may create the post or term. Any other answer
  is ignored, and the main language applies.
- The filter is asked before WordPress checks the user's rights, so it is
  also asked for requests WordPress then refuses.
- Each request of a batch (`/batch/v1`) is asked on its own.
- Updates never move a post or term to another language, and SiteChorus's
  own API, the admin, WP-Cron, WP-CLI and XML-RPC are never asked.
- Answer only for the requests you mean, as the example does with
  application passwords. A filter that answers by user, or for every
  request, also decides the language of what the block editor creates. A
  category or tag added in a post's sidebar is the exception: it gets the
  post's language, and the filter is not asked.

## How translations are written for a market

A market language's translation notes name its market's country as where
the readers live ("The readers live in this country or region:
Austria."), unless Settings → General → Translation notes names another
place for it. Its tag's region comes next, then "In many countries". When
measurements are adapted (`original_first` or `readers_first`), the notes
add "The readers use metric units." or "The readers use imperial units.".
Every translation source gets these lines, and `translator_lines` in
`GET /editions/{id}` shows them. DeepL, which takes at most ten
instructions of 300 characters, gets the units sentence joined to the
readers' line as one instruction, so market details leave no less room
for your own instructions. Changing a language's market details
changes its lines when the country or units change, and the Overview
then offers to translate its pages again; nothing is translated by
itself.

## Market gaps

Some setups do less than they seem to. The Overview's "Your site" card,
`GET /status` (`warnings[]`) and `wp sitechorus status` name each of them
once, for people who manage SiteChorus, and the SEO check (Search engines,
`GET /seo/check`) names each as a finding of the same code, hidden
languages included, with the same sentence and action:

| Gap | Says | Settled by |
| --- | --- | --- |
| `market_currency_unusual` | "German (Switzerland) uses German's currency, Euro, but Switzerland usually uses Swiss Franc.", or for a currency of its own "German (Switzerland) uses Euro, but Switzerland usually uses Swiss Franc." | Giving the language its country's usual currency under Languages → the language → Market (`PUT /editions/{id}/market`). |
| `market_pages_no_kinds` | "German (Austria) shows no market pages yet: no kind of page is chosen." | Choosing post types or taxonomies under Settings → Content → Market pages (`market_page_post_types`, `market_page_taxonomies` in `PATCH /settings`). |
| `market_pages_no_source` | "German (Austria) shows no market pages yet: none of the languages it falls back to is in German. …" | Choosing a language of the same base language under "Falls back to" (`fallback_edition` in `PATCH /editions/{id}`). |

Taking details along the chain is what the chain is for, so a borrowed
detail is no gap: German (Austria) taking German's euro and hotline is
fine, and its Market group says so where each detail is edited ("Uses
German's currency, Euro.", "Uses German's hotline."). A currency is
different: German (Switzerland) taking German's euro formats its prices in
euros, which is rarely what a Swiss market wants. A language that uses no
currency, and a country without a usual currency in the bundled table,
give no gap. Finding the gaps reads the languages and the settings only.

## Switching languages in code

Cron jobs, WP-CLI commands and REST handlers that render for a market
switch first:

```php
if ( sitechorus_switch_edition( 'de-at' ) ) {
	$html = render_offers(); // Austria's details, links and texts.
	sitechorus_restore_edition();
}
```

A switch changes:

- the language SiteChorus answers for: `sitechorus_edition()`, the market
  functions and hooks above, the language switcher, and the language of
  posts and terms your code creates;
- links: `get_permalink()` answers market addresses (see below),
  `sitechorus_url()` without a language leads to the page in the language
  switched to, and so do links in content;
- WordPress's locale, so `__()` answers in the language. In cron jobs and
  WP-CLI commands this takes the language's WordPress language files:
  without them, texts stay in the site's language there. Texts translated
  under SiteChorus → Strings do not load there.

Queries, `home_url()` and archive links follow a switch on pages only. In
cron jobs, WP-CLI commands and REST requests without a language's prefix or
domain, a query that names no language lists every language, and in cron
jobs and WP-CLI commands also the hidden ones. So always name the language
there, above all when you cache the result for visitors:

```php
if ( sitechorus_switch_edition( 'de-at' ) ) {
	$guides = get_posts(
		array(
			'post_type' => 'guide',
			'edition'   => 'de',
		)
	);

	foreach ( $guides as $guide ) {
		echo esc_url( get_permalink( $guide ) ); // /at/… for a market page, else the guide's own address.
	}

	sitechorus_restore_edition();
}
```

German (Austria)'s market pages are German posts, so they come with
`'edition' => 'de'`. `'edition' => 'de-at'` lists only the posts written for
German (Austria).

Switches stack: each `sitechorus_restore_edition()` undoes exactly what its
switch changed. Switching to a language the site does not have answers
`false`, and so does a hidden language for someone who may not see it. Cron
jobs and WP-CLI commands see every language, so they can render a market
before it goes live. There a hidden language also fills in along the chain:
German (Switzerland) gets the details of a hidden German (Austria) it falls
back to, which its visitors do not. Polylang's `pll_switch_language()` makes
the same switch.

## Market pages

A language shows market pages when it has market details, its setting
"When a page is not translated" is "Show the original as a market page"
(`content_policy: market_pages`) and it is not the main language. You
choose which kinds of pages are market pages under Settings → Content →
Market pages (`market_page_post_types`; none by default): typically
products, buying guides and comparison pages, whose offers differ per
market. Archives of categories and other terms are chosen there too
("Market term archives" below).

A post is shown in German (Austria) as a market page when:

- its type is chosen;
- German (Austria) has no published version of it (a draft does not
  count);
- its original is not left out of German (Austria) ("Leave out of German
  (Austria)" in the editor, the Translations screen or the API), which
  applies to the page in every language and stays when another page
  becomes the original;
- it is the nearest published version along German (Austria)'s chain
  among the languages that share its base language: German (Austria)
  shows the German page, never the English one. A market language whose
  chain has no language of its base language shows no market pages;
- no other page has that address. Slugs are unique within a language
  only, so German (Austria) can have a page `kontakt` of its own beside
  the German page `kontakt` that is not a version of it. `/at/kontakt/`
  shows German (Austria)'s page, and the German page stays at its own
  address until you link the two as versions or change one of the slugs.
  Where permalinks are the post name alone (`/%postname%/`), a post of
  German (Austria) keeps a page out in the same way. German (Switzerland)
  falling back to German (Austria) and then to German shows its own page at
  `/ch/kontakt/`, else the Austrian one, else the German one. An Austrian
  page kept only in German (Austria) ("Pages only in one language" below)
  is in the way there only: German (Switzerland) then shows the German one.

Then:

- **Its address** is the post's own path under the market's prefix or
  domain: `/at/kaffeemuehlen-ratgeber/` for `/de/kaffeemuehlen-ratgeber/`.
  While German (Austria) is served, or your code switched to it,
  `get_permalink()` answers that address. `sitechorus_url( $url, 'de-at' )`
  maps to it, and `sitechorus_url()` with a market address leads to the
  page's version in the language you name. When several languages have a
  page with the same slug, a market address leads to German (Austria)'s
  own, else to the one its chain reaches first. A page kept only in one of
  those other languages comes last.
- **Its request** is served there, not redirected, in German (Austria):
  its locale, `<html lang>`, `sitechorus_edition()` and the market
  functions. Paginated posts and comment pages work the same, and a comment
  posted there returns there. While German (Austria) is hidden, its market
  pages answer 404 to visitors, as all its pages do.
- **Search engines** see a page of its own: it is indexed, its canonical
  and `og:url` are the market address, it is in German (Austria)'s
  sitemap, and its alternates name it with German (Austria)'s own tag
  (`de-AT`). This holds under WordPress alone and under The SEO Framework,
  Yoast SEO and Rank Math. A sitemap is the same for everyone: someone
  logged in who may see hidden languages reads the entries and addresses a
  visitor reads.
- **Listings** of German (Austria) (its home, post type archives, its
  archives of categories, tags and other terms, search, date archives,
  secondary queries and previous and next links) list its own posts and its
  market pages. Feeds stay strict.
- **Menus and navigation blocks** link the nearest version along the
  chain: a market page or market term archive at its market address, any
  other page, post, category or tag at its own address. A menu version made
  for German (Austria) keeps the items it shows.
- **Links in content** lead to the market page or market term archive where
  there is one.
- **The language switcher** treats a market page as German (Austria)'s
  version of the page.

A page of a kind that is not chosen, or that is left out, keeps its own
address: `/at/impressum/` then leads to `/impressum/` (301). A version made
for German (Austria), a translation or an adapted version (below), replaces
its market page as soon as it is published. If it has another slug, the
market page's address leads to it (301), so visitors and search engines
stay in the market.

## Market term archives

The archive of a category, tag or other term can be shown the same way:
`/at/category/kaffeemuehlen/` with the mills German (Austria) shows, until
German (Austria) has a version of the category. Choose the taxonomies in the
same card, under "Archives of" (`market_page_taxonomies`; none by default).
A term's archive is shown in German (Austria) when:

- its taxonomy is chosen;
- German (Austria) has no version of the term;
- it is the nearest version along German (Austria)'s chain among the
  languages that share its base language;
- no other term has that address there. A category `angebote` of German
  (Austria) that is not linked to the German category `angebote` keeps
  `/at/category/angebote/` to itself;
- it lists something there: at least one post of German (Austria) or one
  market page, in the term itself or, as WordPress counts, in its child
  terms. Nobody finds an empty archive in German (Austria).

Such an archive is served in German (Austria) and has everything a market
page has: its own canonical address, its place in the sitemap, the
language links and the switcher. Translated bases apply (`/at/rubrik/…`,
where the category base of German (Austria) is `rubrik`). An archive that is
not shown keeps its own address, and its address in German (Austria) leads
there: with a temporary redirect (302) while the archive only has nothing to
show there yet, because the address answers itself the day a post in it is
shown in German (Austria), and with a permanent one (301) when its taxonomy
is not chosen.

Feeds list a language's own posts only. So an archive German (Austria) shows
whose posts are all market pages names no feed in the page's head, as its
feed would be empty; once German (Austria) has a post of its own in it, the
head names the feed again.

Where addresses carry parent terms, two terms count as having the same
address when their slugs and those of their parents are the same, five
levels deep. Terms nested deeper on both sides count as having the same
address as well, so the German term keeps its own address in that doubtful
case.

A version of the term that German (Austria) has itself lists the market
pages too. German (Austria)'s "Handkaffeemühlen", linked to the German
"Handmühlen", shows its own posts and the German products shown as market
pages. So you only need a version of a term where its name, text or address
should differ.

Lists of terms, such as the Categories block or `get_terms()`, keep to
German (Austria)'s own terms, as in every language. To list the German ones
too, name both languages. `get_term_link()` leads to each archive where
German (Austria) shows it:

```php
get_terms( array( 'taxonomy' => 'category', 'edition' => array( 'de-at', 'de' ) ) );
```

A single term cannot be left out of a market. Your SEO plugin's own
settings still decide which taxonomies its sitemaps list: Rank Math lists
only categories until you turn others on, and The SEO Framework lists no
terms at all.

## Pages from your own rewrite rules

A product catalog, a product finder or a price comparison is often no post:
your site serves it from a rewrite rule of its own. Under `/at/` such a page
works without any help, because SiteChorus serves the request in German
(Austria) and your code asks `sitechorus_edition()`. But only your site knows
which languages have the page, so without your answer it gets no language
links, no place in a sitemap, and the switcher leads to the other language's
home. WordPress even takes it for the home page.

The filter `sitechorus_own_routes` tells SiteChorus. Add one entry for each
kind of page, under a short name (lowercase letters, digits and `_`), with
three functions:

| Function | Answers |
| --- | --- |
| `versions( WP $wp ): ?array` | `null` when the page being served is not of this kind. Otherwise the page's absolute address in every language that has it, by language ID, its own language included. |
| `count( string $edition ): int` | How many pages of this kind the sitemap of a language lists. |
| `entries( string $edition, int $offset, int $limit ): array` | Those pages, from `$offset`, at most `$limit`, each as `{ url, lastmod?, versions? }`. |

Here is a complete small catalog, as a plugin: one page for each product and
language, with that language's offers.

```php
<?php
/**
 * Plugin Name: Example catalog
 */

// Which language has offers for which product.
function example_catalog(): array {
	return array(
		'filter-grinder' => array(
			'de'    => array( 'Bohnenkontor' => '89 €' ),
			'de-at' => array( 'Wiener Mahlstube' => '94 €' ),
		),
		'hand-grinder'   => array(
			'de' => array( 'Bohnenkontor' => '35 €' ),
		),
	);
}

// The products a language has offers for.
function example_catalog_products( string $language ): array {
	return array_keys( array_filter( example_catalog(), fn ( array $offers ): bool => isset( $offers[ $language ] ) ) );
}

// Where the catalog is in each language. Switching answers false for a
// language the visitor may not see, which is then left out.
function example_catalog_bases(): array {
	static $bases = null;

	if ( null === $bases ) {
		$bases = array();

		foreach ( array( 'de', 'de-at' ) as $language ) {
			if ( sitechorus_switch_edition( $language ) ) {
				$bases[ $language ] = home_url( '/catalog/' );
				sitechorus_restore_edition();
			}
		}
	}

	return $bases;
}

// The address of a product's page in each language that has offers for it.
function example_catalog_versions( string $product ): array {
	$bases = array_intersect_key( example_catalog_bases(), example_catalog()[ $product ] ?? array() );

	return array_map( fn ( string $base ): string => $base . $product . '/', $bases );
}

add_filter(
	'sitechorus_own_routes',
	function ( array $routes ): array {
		$routes['catalog'] = array(
			'versions' => function ( WP $wp ): ?array {
				$product = $wp->query_vars['example_product'] ?? '';

				return '' === $product ? null : example_catalog_versions( $product );
			},
			'count'    => fn ( string $language ): int => count( example_catalog_products( $language ) ),
			'entries'  => fn ( string $language, int $offset, int $limit ): array => array_map(
				fn ( string $product ): array => array(
					'url'      => example_catalog_versions( $product )[ $language ],
					'lastmod'  => '2026-12-01',
					'versions' => example_catalog_versions( $product ),
				),
				array_slice( example_catalog_products( $language ), $offset, $limit )
			),
		);

		return $routes;
	}
);

// The pages themselves: /catalog/filter-grinder/ and /at/catalog/filter-grinder/.
add_action( 'init', fn () => add_rewrite_rule( '^catalog/([^/]+)/?$', 'index.php?example_product=$matches[1]', 'top' ) );
add_filter( 'query_vars', fn ( array $names ): array => array_merge( $names, array( 'example_product' ) ) );

// No page in a language without offers for the product.
add_action(
	'wp',
	function (): void {
		global $wp_query;

		$product = get_query_var( 'example_product' );

		if ( '' !== $product && ! in_array( $product, example_catalog_products( sitechorus_edition() ), true ) ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}
);

add_filter(
	'template_include',
	function ( string $template ): string {
		$product = get_query_var( 'example_product' );

		if ( '' === $product || is_404() ) {
			return $template;
		}

		get_header();
		echo '<main><h1>' . esc_html( $product ) . '</h1><ul>';

		foreach ( example_catalog()[ $product ][ sitechorus_edition() ] as $shop => $price ) {
			echo '<li>' . esc_html( $shop . ': ' . $price ) . '</li>';
		}

		echo '</ul></main>';
		get_footer();

		return '';
	}
);
```

Save the permalinks once after adding the rule, as for any rewrite rule.
Then `/at/catalog/filter-grinder/`:

- names itself as its canonical address and in `og:url`, also when The SEO
  Framework, Yoast SEO or Rank Math prints them;
- lists the languages you answered in its language links (`hreflang`), and
  the switcher leads there;
- is in the sitemaps of both languages, with its alternates. WordPress lists
  it in `/at/wp-sitemap-sitechorusroutes-catalog-1.xml`, Yoast SEO and Rank
  Math in `/at/routes-catalog-sitemap.xml`, both named in the language's
  index. The SEO Framework's sitemap takes no such pages, so under it
  WordPress's sitemaps stay on for them alone, and `robots.txt` names both.
  Yoast SEO and Rank Math keep no cached sitemap while you declare such
  pages: they would renew it only when a post or term changes;
- answers `"request": "route"` in `GET /seo/alternates` and
  `wp sitechorus seo alternates <address>`, where you can check all of this.

Some things stay your site's own:

- **Print no canonical address of your own** on these pages, and remove code
  that sets one through your SEO plugin. SiteChorus prints it, so the page
  and its language links always agree.
- **The title, the description and whether search engines may index the
  page** are yours. WordPress and the SEO plugins see the home page there,
  so set them, for example with `pre_get_document_title`, `wp_robots` and
  your plugin's filters. SiteChorus does not read that choice back: for a
  page you mark `noindex`, answer its own address alone and leave it out of
  `count` and `entries`, so no other page and no sitemap names it.
- **A page that should have no versions**, such as a filtered or sorted view,
  answers its own address alone, in its own language.
- **IndexNow** is not told about these pages.

Add the filter when your plugin loads, before `init`: WordPress sets its
sitemaps up during `init`, and whether they list these pages is decided then,
once per request. Kinds added later are left out of that request's sitemaps
(and of `robots.txt` under The SEO Framework), and SiteChorus says so once
when `WP_DEBUG` is on. If another plugin keeps WordPress's sitemaps from
taking SiteChorus's provider (`sitechorusroutes`), SiteChorus says that too.
The filter runs once per request; adding or removing a callback of it later
counts.

`count` must say how many entries `entries` lists for the language: the
sitemap index makes its pages from it, and a page counted but not listed
answers 404. `entries` lists only pages that are open to everyone: a route
page behind a password is marked `password_protected` in its head, but only
your site knows which entries are, so leave them out yourself. `count` and
`entries` run for every request of such a sitemap, so read from a table or a
cache in a large catalog. Every address must be an absolute address of your
site in the language you give it for; others are ignored, and so is an answer
whose own address is not the one being served. SiteChorus reports such
mistakes when `WP_DEBUG` is on. A function that fails is written to the PHP
error log, and the page is shown as without it.

Give later pages of a list a query variable of your own. With WordPress's
`paged`, WordPress answers 404 as soon as its own posts have no such page.

## What the counts say

A market page has the status `market_page` in German (Austria), also when it
or its kind is marked to be left untranslated, because visitors see it. So has
a term whose archive is shown there. What German (Austria) has no version of
and does not show is `left_untranslated` there with
`left_untranslated_by: "market"` (or `item` or `type`, when it or its kind is
marked), and `market_reason` says why:

| `market_reason` | What it means | What to do |
| --- | --- | --- |
| `type` | Its kind of page, or its taxonomy, is not chosen for market pages. | Choose it under Settings → Content. |
| `left_out` | The page is left out of this language. | "Show in German (Austria)". |
| `address` | Another page or term has its address there; `taken_by` names it. | Link the two as versions, or change one slug. |
| `empty` | Nothing in the archive of the term is shown there. | Nothing, until there is something to show. |

None of them is missing, and runs of "everything missing" and automatic
translation leave them alone.

## IndexNow

When "Tell search engines about new and changed pages" is on, a changed page
is sent at its own address and at its address in every market language that
shows it. When a market language goes live, its own pages and archives are
sent first, then its market pages and market term archives.

A live market language sends its market pages and market term archives once
more when it starts showing pages of another language: when a language it
shows pages from goes live (German (Austria) goes live, and German
(Switzerland), which falls back to it, now shows its pages), when you choose
another kind of pages or archives under Market pages, when its policy becomes
"Show the original as a market page", or when its fallback chain gains a
language of its base language. Its home and its own pages are not sent again.

Not sent, and found by search engines in the sitemap instead: pages from your
own rewrite rules, a page you show again in a market language ("Show in
German (Austria)"), and category, tag and other term archives when a page in
them changes. Archives go out only with a launch.

## Adapted versions

An adapted version is a version whose text differs from its original on
purpose: German (Austria)'s version of a credit guide that names the
Austrian bureau where the German one names the German bureau. For visitors
and search engines it is a version like any other. Once it is published it
replaces the market page at the same address, and the language links, the
sitemap, menus, links and the language switcher use it.

The difference is who keeps it up to date:

- **No run and no automatic update ever writes it.** A run leaves it alone
  before anything is sent or charged, and its estimate says "1 adapted
  version is left to you."
- **It still shows as outdated** when its original changes. "What changed"
  lists the parts; change what applies to your market, then choose "Mark as
  up to date". Nothing in it waits for a decision, because nothing
  overwrites your text. "Translate this part" takes one part from a
  translation source when you ask for exactly that part.
- **It adds no words to translate** to the Overview or `GET /coverage`.

Make one with "Adapt…" in the editor or on the Translations screen, with
`wp sitechorus adapt 41 --edition=de-at`, or with
`POST /content/post/{id}/translations` and `"role": "adaptation"`. It is a
draft with the text German (Austria)'s visitors have now, which is the page
its market page shows, and with the same slug when German (Austria) has it
free. Until you publish it, the market page stays. A child page keeps its
parent's part of the address only when the parent has a version in German
(Austria) too, so adapt the parent first; the dialog says which address it
gets.

A translation can become an adapted version and the other way round ("Make
it an adapted version", "Make it a translation",
`POST /content/post/{id}/role`, `wp sitechorus set-role`). Made a
translation again, the next run of the page it was made from brings it up to
date, and the parts you wrote stay as they are.

That page is not always the original. When the original is English, German
(Austria)'s version is made from the German translation, since that is what
its market page showed. It then follows the German page: it becomes outdated
when the German page changes, a run of the German page updates it, and so do
automatic updates when someone edits the German page. A run of the English
original, or of everything that is outdated, leaves it out, because English
would replace what the German page says. The Translate dialog says so ("1
German (Austria) translation was made from German. Update it from its German
page.") and links to "What changed", where "Update" takes the changes from
the German page. When a run updates the German page itself, no automatic
update follows for German (Austria): review it there too.

Another market never shows an adapted version made for this one by
accident: each market shows the nearest published version along its own
chain. German (Switzerland) falling back to German shows the German
original, and shows Austria's adapted version only when you chose "Falls
back to: German (Austria)".

## Pages only in one language

Some pages exist for one market on purpose: an Austrian legal page,
"Shipping to Austria". Write the page in German (Austria) and choose "Keep
only in German (Austria)" in the editor or on the Translations screen
(`wp sitechorus set-role 60 market_only`, or
`POST /content/post/{id}/role` with `"role": "market_only"`). Then no other
language counts it as missing or lists it, no market shows it as a market
page, it has no language links, and runs leave it alone unless they name
it. Giving it a version ends this: copying it, translating it or linking it
to another page.

It has its address in its own language only. Where German (Switzerland)
falls back to German (Austria) and then to German, a German page with the
same path is the market page there. Without one, the Swiss address leads to
the Austrian page's own.

Link the right legal page per market with `sitechorus_legal_page()` (above),
not with translations: the German and the Austrian imprint are two pages,
not two versions of one.

## Equivalents

An equivalent is another page that stands for this one in a language
without being its translation: the review of an Austrian shop for the
review of a German one. The language switcher leads there when the page has
neither a version nor a market page in that language. Search engines are
never told, so the pages keep no language links to each other.

Set it under "Equivalent in other languages" in the editor, with
`wp sitechorus equivalents set 41 de-at=98`, or with
`PUT /content/post/{id}/equivalents` and `{ "de-at": 98 }` (`null` removes
it). The other page leads back as well, unless it already has an equivalent
in this page's language. Only posts have equivalents, not categories or
tags.

An equivalent belongs to one version of a page. Its translations do not take
it over, and nothing is guessed: a translation can have another equivalent,
or none.

The order in which the switcher looks for a page is: the version in that
language, the market page, the equivalent, the filter
`sitechorus_switcher_target` (above), and then the switcher's `missing`
option. With `home`, content of a type that is not translated leads to
itself at that language's address, not to the home.

## Caching

One post now renders at two addresses with different offers.

- **Page caches** key by address. Each market has its own address, and
  SiteChorus sets no cookies and never redirects by country or browser
  language, so page caches need nothing.
- **Fragment caches** (transients, the object cache, a plugin's own
  cache) that hold market output must put `sitechorus_edition()` in their
  key:

  ```php
  function my_offers_html(): string {
  	$key  = 'my_offers_' . ( function_exists( 'sitechorus_edition' ) ? sitechorus_edition() : 'default' );
  	$html = get_transient( $key );

  	if ( false === $html ) {
  		$html = render_offers(); // Uses sitechorus_market_entity() and sitechorus_market_link().
  		set_transient( $key, $html, HOUR_IN_SECONDS );
  	}

  	return $html;
  }
  ```

- **Code outside a page request**, such as a cron job that warms that
  cache, switches first with `sitechorus_switch_edition()` and names the
  language in its queries (see "Switching languages in code").

## Not done yet

- A single category, tag or other term cannot be left out of a market, and
  terms have no adapted versions, no equivalents and cannot be kept in one
  language.
- IndexNow is not told about pages from your own rewrite rules, nor about
  posts that become market pages only because a setting changed.
- Titles and robots of pages from your own rewrite rules stay with your
  site or its SEO plugin.
