<?php
/**
 * Template functions for themes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

use SiteChorus\Content\ContentLinks;
use SiteChorus\Editions\EditionSwitch;
use SiteChorus\Markets\MarketDetails;
use SiteChorus\Markets\MarketFormats;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Placements;
use SiteChorus\Switcher\Switcher;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'sitechorus_switcher' ) ) {
	/**
	 * The language switcher's markup for the current page, for theme
	 * templates: `echo sitechorus_switcher( array( 'layout' => 'dropdown' ) );`.
	 * The options are those of the block and the shortcode: `layout`
	 * (`list`, `dropdown`, `links`), `names` (`native`, `translated`,
	 * `code`), `flags` (`off`, `on`), `current` (`show`, `hide`) and
	 * `missing` (`home`, `disabled`, `hide`). Empty on sites with one
	 * language, and while the visitor can see only one language.
	 *
	 * A front-end page that calls it counts as placing the switcher in the
	 * setup checklist, also while it prints nothing for the visitor.
	 *
	 * @param array<string,mixed> $args Options.
	 * @return string Escaped markup.
	 */
	function sitechorus_switcher( array $args = array() ): string {
		Placements::note( 'template_function' );

		return Switcher::render( Options::from_array( $args ) );
	}
}//end if

if ( ! function_exists( 'sitechorus_url' ) ) {
	/**
	 * The address of the same post, page or term archive in a language,
	 * for theme templates and plugins, by the rule SiteChorus maps links in
	 * content with: the version in that language when it is a published
	 * post or a term.
	 *
	 *     <a href="<?php echo esc_url( sitechorus_url( 'https://example.com/de/kontakt/' ) ); ?>">
	 *
	 * Returns an address, not markup, so escape it with `esc_url()` where you
	 * print it. The address comes back unchanged when it shows no post, page
	 * or term archive, has no published version in the language, belongs
	 * to another site, or when the language is hidden and the visitor may
	 * not see it. The query string and the fragment are kept. An address
	 * the current page links to in its content is answered from the page's
	 * link index; any other address costs a lookup through WordPress's
	 * rewrite rules, cached per address in the object cache.
	 *
	 * @param string      $url     An address of this site, in any language.
	 * @param string|null $edition Language ID; by default the current page's language, or the one code switched to.
	 * @return string
	 */
	function sitechorus_url( string $url, ?string $edition = null ): string {
		return ContentLinks::url( $url, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_edition' ) ) {
	/**
	 * The ID of the language the request is served in, or the one code
	 * switched to with `sitechorus_switch_edition()`: `de-at`. Put it in the
	 * key of every fragment cache that holds output for a market.
	 *
	 * @return string
	 */
	function sitechorus_edition(): string {
		return CurrentRequest::edition()->id;
	}
}//end if

if ( ! function_exists( 'sitechorus_market' ) ) {
	/**
	 * A language's market details: `edition`, `country`, `currency`,
	 * `units` and `data`. Each of them, and each key of `data`, comes from
	 * the nearest language of the language's fallback chain where it is
	 * set, so a market without a currency answers the currency of the
	 * language it falls back to. Null when no language of the chain has
	 * market details. Values are returned as stored: escape them where you
	 * print them.
	 *
	 * @param string|null $edition Language ID; by default the current one.
	 * @return array<string,mixed>|null
	 */
	function sitechorus_market( ?string $edition = null ): ?array {
		return MarketDetails::of( $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_market_value' ) ) {
	/**
	 * One market detail, `country`, `currency`, `units` or a key of `data`
	 * (`sitechorus_market_value( 'hotline' )`), from the nearest language
	 * of the fallback chain that has it, else `$default`. Returned as
	 * stored: escape it where you print it.
	 *
	 * @param string      $key     Detail.
	 * @param mixed       $default Value when no language of the chain has it.
	 * @param string|null $edition Language ID; by default the current one.
	 * @return mixed
	 */
	function sitechorus_market_value( string $key, mixed $default = null, ?string $edition = null ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- The documented name of the argument.
		return MarketDetails::value( $key, $default, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_market_entity' ) ) {
	/**
	 * Something your site names per market, such as its shop or regulator:
	 * asks the filter `sitechorus_market_entity` (`null`, `$key`,
	 * `$edition_id`) for each language of the fallback chain in order and
	 * returns the first answer that is not null.
	 *
	 * @param string      $key     What is asked for, in your site's own words.
	 * @param string|null $edition Language ID; by default the current one.
	 * @return mixed
	 */
	function sitechorus_market_entity( string $key, ?string $edition = null ): mixed {
		return MarketDetails::entity( $key, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_market_link' ) ) {
	/**
	 * An address with a market's own tags, such as a partner link: asks the
	 * filter `sitechorus_market_link` (`$url`, `$placement`, `$edition_id`)
	 * along the fallback chain until one changes the address, and returns
	 * it, or the address given when none does. Escape it with `esc_url()`
	 * where you print it.
	 *
	 * @param string      $url       Address.
	 * @param string      $placement Where the link sits, in your site's own words.
	 * @param string|null $edition   Language ID; by default the current one.
	 * @return string
	 */
	function sitechorus_market_link( string $url, string $placement = '', ?string $edition = null ): string {
		return MarketDetails::link( $url, $placement, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_market_module' ) ) {
	/**
	 * A module your site swaps per market, such as a box of offers or a
	 * partner form: asks the filter `sitechorus_market_module` (`''`,
	 * `$type`, `$args`, `$edition_id`) for each language of the fallback
	 * chain in order and returns the first answer that is a non-empty
	 * string, as given, else an empty string. The HTML is your site's own:
	 * escape it in the filter, where you build it. A fragment cache of the
	 * module puts `sitechorus_edition()` in its key.
	 *
	 * @param string              $type    The module, in your site's own words (`offers`).
	 * @param array<string,mixed> $args    What your module needs, passed to the filter as given.
	 * @param string|null         $edition Language ID; by default the current one.
	 * @return string
	 */
	function sitechorus_market_module( string $type, array $args = array(), ?string $edition = null ): string {
		return MarketDetails::module( $type, $args, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_format_price' ) ) {
	/**
	 * A price in the language's conventions and the market's currency:
	 * "1.299,00 €" in German, "€ 1.299,00" in German (Austria) and
	 * "CHF 1’299.00" in German (Switzerland), with the spaces and symbols
	 * the installed ICU of PHP's `intl` chooses. The currency is the one
	 * given, else the market's along the language's fallback chain; without
	 * one anywhere, the number alone. Without `intl` it writes the number
	 * with WordPress's `number_format_i18n()`, the currency's own number of
	 * decimals and the code: "1.299,00 EUR", "1.299 JPY", in the separators
	 * of the language WordPress is serving. Nothing throws, whatever is
	 * passed: a string that is not a number, such as "on request", comes
	 * back as given, and `null`, `true`, `false`, an array or an object
	 * give `''`; a currency that is no three-letter code counts as none
	 * given, and a language that is not text as the current one. Escape
	 * the result where you print it.
	 *
	 * @param float|int|string $amount   Amount.
	 * @param string|null      $currency ISO 4217 code (`EUR`); by default the market's.
	 * @param string|null      $edition  Language ID; by default the current one.
	 * @return string
	 */
	function sitechorus_format_price( mixed $amount, mixed $currency = null, mixed $edition = null ): string {
		return MarketFormats::price( $amount, $currency, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_format_number' ) ) {
	/**
	 * A number in the language's conventions, with as many decimals as you
	 * ask for: "1.299" in German, "1’299" in German (Switzerland). Uses
	 * PHP's `intl` where it is installed, else WordPress's
	 * `number_format_i18n()`. Nothing throws, whatever is passed: a string
	 * that is not a number comes back as given, and `null`, `true`,
	 * `false`, an array or an object give `''`; decimals that are not a
	 * number count as 0 (a numeric string such as "2" counts as its
	 * number), and a language that is not text as the current one. Escape
	 * the result where you print it.
	 *
	 * @param float|int|string $number   Number.
	 * @param int|string       $decimals Decimals.
	 * @param string|null      $edition  Language ID; by default the current one.
	 * @return string
	 */
	function sitechorus_format_number( mixed $number, mixed $decimals = 0, mixed $edition = null ): string {
		return MarketFormats::number( $number, $decimals, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_convert_unit' ) ) {
	/**
	 * A value in the unit a market uses: asks the filter
	 * `sitechorus_convert_unit` (`null`, `$value`, `$unit`, `$edition_id`)
	 * for each language of the fallback chain in order and returns the first
	 * answer that is an array with a numeric `value` and a `unit`, else the
	 * value in its own unit. SiteChorus ships no conversions: your site
	 * answers the filter for the units it converts. Nothing throws, whatever
	 * is passed: a value that is not a number is not converted and the
	 * filter is not asked; it comes back in its own unit as the formatting
	 * functions give it, a string as given and `''` for `null`, booleans,
	 * arrays and objects. A unit that is a number or a boolean is taken as
	 * text (`false` as `''`), and `null`, an array or an object as `''`; a
	 * language that is not text counts as the current one.
	 *
	 * @param float|int|string $value   Value.
	 * @param string|null      $unit    Its unit, in your site's own words (`mg/dL`).
	 * @param string|null      $edition Language ID; by default the current one.
	 * @return array{value:float|string,unit:string} The value is a float, or a string for a value that is not a number.
	 */
	function sitechorus_convert_unit( mixed $value, mixed $unit, mixed $edition = null ): array {
		return MarketFormats::convert_unit( $value, $unit, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_legal_page' ) ) {
	/**
	 * A market's legal page, such as its imprint: asks the filter
	 * `sitechorus_legal_page` (`null`, `$role`, `$edition_id`) along the
	 * fallback chain and returns the first published page's ID, or null.
	 *
	 * @param string      $role    The page's role, in your site's own words (`imprint`, `privacy`).
	 * @param string|null $edition Language ID; by default the current one.
	 * @return int|null
	 */
	function sitechorus_legal_page( string $role, ?string $edition = null ): ?int {
		return MarketDetails::legal_page( $role, $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_switch_edition' ) ) {
	/**
	 * Serve the rest of the code in another language, for cron jobs, WP-CLI
	 * commands and REST handlers that render for a market: the language
	 * SiteChorus answers for, links (market pages included), the market
	 * functions and WordPress's locale follow it. Queries follow it on pages
	 * only: elsewhere name the language in them (`'edition' => 'de'`), or
	 * they list every language. Switch back with
	 * `sitechorus_restore_edition()`; switches nest. False for an unknown
	 * language, and for a hidden one when the code runs for someone who may
	 * not see it.
	 *
	 * @param string $edition Language ID.
	 * @return bool
	 */
	function sitechorus_switch_edition( string $edition ): bool {
		return EditionSwitch::push( $edition );
	}
}//end if

if ( ! function_exists( 'sitechorus_restore_edition' ) ) {
	/**
	 * Undo the latest `sitechorus_switch_edition()`, exactly what it
	 * changed. False when no switch is open.
	 *
	 * @return bool
	 */
	function sitechorus_restore_edition(): bool {
		return EditionSwitch::pop();
	}
}//end if
