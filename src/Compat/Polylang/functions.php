<?php
/**
 * Polylang's documented public functions, answered by SiteChorus while
 * Polylang is not active. Loaded by `Layer`; each function translates its
 * arguments, calls one SiteChorus class and shapes the result as Polylang
 * documents it. Developer notes: docs/developers.md, "Code written for
 * Polylang".
 *
 * @package SiteChorus
 */

declare(strict_types=1);

use SiteChorus\Compat\Polylang\Languages;
use SiteChorus\Compat\Polylang\LanguageSwitcher;
use SiteChorus\Compat\Polylang\Strings;
use SiteChorus\Compat\Polylang\Translations;
use SiteChorus\Compat\Polylang\Writes;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.NamingConventions.NoReservedKeywordParameterNames -- Polylang's own public function names and parameter names, which code written for Polylang calls.

if ( ! function_exists( 'pll_the_languages' ) ) {
	/**
	 * The language switcher of the current page.
	 *
	 * @param array<string,mixed>|string $args Polylang's switcher arguments.
	 * @return string|array<string,array<string,mixed>> Markup (empty when echoed), or the entries with `raw`.
	 */
	function pll_the_languages( $args = '' ) {
		return LanguageSwitcher::the_languages( $args );
	}
}

if ( ! function_exists( 'pll_current_language' ) ) {
	/**
	 * The current language.
	 *
	 * @param string $field `slug`, `locale` or `name`.
	 * @return string|false False when no language is chosen (admin, cron, WP-CLI) or for another field.
	 */
	function pll_current_language( $field = 'slug' ) {
		return Languages::current( $field );
	}
}

if ( ! function_exists( 'pll_default_language' ) ) {
	/**
	 * The default language.
	 *
	 * @param string $field `slug`, `locale` or `name`.
	 * @return string|false False for another field.
	 */
	function pll_default_language( $field = 'slug' ) {
		return Languages::default_language( $field );
	}
}

if ( ! function_exists( 'pll_get_post' ) ) {
	/**
	 * A post's translation.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $lang    Language code, the current language by default.
	 * @return int 0 when it is not translated.
	 */
	function pll_get_post( $post_id, $lang = '' ) {
		return Translations::of( 'post', $post_id, $lang );
	}
}

if ( ! function_exists( 'pll_get_term' ) ) {
	/**
	 * A term's translation.
	 *
	 * @param int    $term_id Term ID.
	 * @param string $lang    Language code, the current language by default.
	 * @return int 0 when it is not translated.
	 */
	function pll_get_term( $term_id, $lang = '' ) {
		return Translations::of( 'term', $term_id, $lang );
	}
}

if ( ! function_exists( 'pll_home_url' ) ) {
	/**
	 * A language's home address.
	 *
	 * @param string $lang Language code, the current language by default.
	 * @return string
	 */
	function pll_home_url( $lang = '' ) {
		return Languages::home_url( $lang );
	}
}

if ( ! function_exists( 'pll_register_string' ) ) {
	/**
	 * Offer a text for translation on the Strings screen (admin and WP-CLI only).
	 *
	 * @param string $name      Label.
	 * @param string $string    Text.
	 * @param string $context   Group.
	 * @param bool   $multiline Whether the text has several lines.
	 * @return void
	 */
	function pll_register_string( $name, $string, $context = 'polylang', $multiline = false ) {
		Strings::register( $name, $string, $context, $multiline );
	}
}

if ( ! function_exists( 'pll__' ) ) {
	/**
	 * A text in the current language.
	 *
	 * @param string $string Text.
	 * @return string
	 */
	function pll__( $string ) {
		return Strings::translate( $string );
	}
}

if ( ! function_exists( 'pll_esc_html__' ) ) {
	/**
	 * A text in the current language, escaped for HTML.
	 *
	 * @param string $string Text.
	 * @return string
	 */
	function pll_esc_html__( $string ) {
		return esc_html( Strings::translate( $string ) );
	}
}

if ( ! function_exists( 'pll_esc_attr__' ) ) {
	/**
	 * A text in the current language, escaped for an attribute.
	 *
	 * @param string $string Text.
	 * @return string
	 */
	function pll_esc_attr__( $string ) {
		return esc_attr( Strings::translate( $string ) );
	}
}

if ( ! function_exists( 'pll_e' ) ) {
	/**
	 * Print a text in the current language.
	 *
	 * @param string $string Text.
	 * @return void
	 */
	function pll_e( $string ) {
		echo wp_kses_post( Strings::translate( $string ) );
	}
}

if ( ! function_exists( 'pll_esc_html_e' ) ) {
	/**
	 * Print a text in the current language, escaped for HTML.
	 *
	 * @param string $string Text.
	 * @return void
	 */
	function pll_esc_html_e( $string ) {
		echo esc_html( Strings::translate( $string ) );
	}
}

if ( ! function_exists( 'pll_esc_attr_e' ) ) {
	/**
	 * Print a text in the current language, escaped for an attribute.
	 *
	 * @param string $string Text.
	 * @return void
	 */
	function pll_esc_attr_e( $string ) {
		echo esc_attr( Strings::translate( $string ) );
	}
}

if ( ! function_exists( 'pll_translate_string' ) ) {
	/**
	 * A text in a given language.
	 *
	 * @param string $string Text.
	 * @param string $lang   Language code.
	 * @return string
	 */
	function pll_translate_string( $string, $lang ) {
		return Strings::translate_into( $string, $lang );
	}
}

if ( ! function_exists( 'pll_is_translated_post_type' ) ) {
	/**
	 * Whether a post type is translated.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	function pll_is_translated_post_type( $post_type ) {
		return Languages::is_translated_post_type( $post_type );
	}
}

if ( ! function_exists( 'pll_is_translated_taxonomy' ) ) {
	/**
	 * Whether a taxonomy is translated.
	 *
	 * @param string $tax Taxonomy.
	 * @return bool
	 */
	function pll_is_translated_taxonomy( $tax ) {
		return Languages::is_translated_taxonomy( $tax );
	}
}

if ( ! function_exists( 'pll_languages_list' ) ) {
	/**
	 * The languages.
	 *
	 * @param array<string,mixed> $args `fields` (`slug`, `name`, `locale`, `term_id`, or empty for objects) and `hide_empty`.
	 * @return list<mixed>
	 */
	function pll_languages_list( $args = array() ) {
		return Languages::languages_list( $args );
	}
}

if ( ! function_exists( 'pll_get_post_language' ) ) {
	/**
	 * A post's language.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   `slug`, `locale` or `name`.
	 * @return string|false
	 */
	function pll_get_post_language( $post_id, $field = 'slug' ) {
		return Translations::language( 'post', $post_id, $field );
	}
}

if ( ! function_exists( 'pll_get_term_language' ) ) {
	/**
	 * A term's language.
	 *
	 * @param int    $term_id Term ID.
	 * @param string $field   `slug`, `locale` or `name`.
	 * @return string|false
	 */
	function pll_get_term_language( $term_id, $field = 'slug' ) {
		return Translations::language( 'term', $term_id, $field );
	}
}

if ( ! function_exists( 'pll_set_post_language' ) ) {
	/**
	 * Set a post's language.
	 *
	 * @param int    $id   Post ID.
	 * @param string $lang Language code.
	 * @return bool Whether the post is in the language now.
	 */
	function pll_set_post_language( $id, $lang ) {
		return Writes::set_language( 'post', $id, $lang );
	}
}

if ( ! function_exists( 'pll_set_term_language' ) ) {
	/**
	 * Set a term's language.
	 *
	 * @param int    $id   Term ID.
	 * @param string $lang Language code.
	 * @return bool Whether the term is in the language now.
	 */
	function pll_set_term_language( $id, $lang ) {
		return Writes::set_language( 'term', $id, $lang );
	}
}

if ( ! function_exists( 'pll_get_post_translations' ) ) {
	/**
	 * A post and its translations, by language code.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,int>
	 */
	function pll_get_post_translations( $post_id ) {
		return Translations::all( 'post', $post_id );
	}
}

if ( ! function_exists( 'pll_get_term_translations' ) ) {
	/**
	 * A term and its translations, by language code.
	 *
	 * @param int $term_id Term ID.
	 * @return array<string,int>
	 */
	function pll_get_term_translations( $term_id ) {
		return Translations::all( 'term', $term_id );
	}
}

if ( ! function_exists( 'pll_save_post_translations' ) ) {
	/**
	 * Link posts as translations of each other.
	 *
	 * @param array<string,int> $arr Post IDs by language code.
	 * @return array<string,int>|false The translations afterwards, false when refused.
	 */
	function pll_save_post_translations( $arr ) {
		return Writes::save_translations( 'post', $arr );
	}
}

if ( ! function_exists( 'pll_save_term_translations' ) ) {
	/**
	 * Link terms as translations of each other.
	 *
	 * @param array<string,int> $arr Term IDs by language code.
	 * @return array<string,int>|false The translations afterwards, false when refused.
	 */
	function pll_save_term_translations( $arr ) {
		return Writes::save_translations( 'term', $arr );
	}
}

if ( ! function_exists( 'pll_count_posts' ) ) {
	/**
	 * The published posts of a language.
	 *
	 * @param string              $lang Language code.
	 * @param array<string,mixed> $args `post_type`, `m`, `year`, `monthnum`, `day`, `author`, `author_name`, `post_format`.
	 * @return int
	 */
	function pll_count_posts( $lang, $args = array() ) {
		return Languages::count_posts( $lang, $args );
	}
}

if ( ! function_exists( 'pll_switch_language' ) ) {
	/**
	 * Serve the rest of the request in a language.
	 *
	 * @param string $lang Language code.
	 * @return bool False for an unknown language.
	 */
	function pll_switch_language( $lang ) {
		return Languages::switch_to( $lang );
	}
}

if ( ! function_exists( 'pll_insert_post' ) ) {
	/**
	 * Insert a post in a language.
	 *
	 * @param array<string,mixed> $postarr  Arguments of `wp_insert_post()`, plus `translations`.
	 * @param string              $language Language code.
	 * @return int|WP_Error
	 */
	function pll_insert_post( $postarr, $language ) {
		return Writes::insert_post( $postarr, $language );
	}
}

if ( ! function_exists( 'pll_update_post' ) ) {
	/**
	 * Update a post, its language and its translations.
	 *
	 * @param array<string,mixed> $postarr Arguments of `wp_update_post()`, plus `lang` and `translations`.
	 * @return int|WP_Error
	 */
	function pll_update_post( $postarr ) {
		return Writes::update_post( $postarr );
	}
}

if ( ! function_exists( 'pll_insert_term' ) ) {
	/**
	 * Insert a term in a language.
	 *
	 * @param string              $term     Term name.
	 * @param string              $taxonomy Taxonomy.
	 * @param string              $language Language code.
	 * @param array<string,mixed> $args     Arguments of `wp_insert_term()`, plus `translations`.
	 * @return array<string,mixed>|WP_Error
	 */
	function pll_insert_term( $term, $taxonomy, $language, $args = array() ) {
		return Writes::insert_term( $term, $taxonomy, $language, $args );
	}
}

if ( ! function_exists( 'pll_update_term' ) ) {
	/**
	 * Update a term, its language and its translations.
	 *
	 * @param int                 $term_id Term ID.
	 * @param array<string,mixed> $args    Arguments of `wp_update_term()`, plus `lang` and `translations`.
	 * @return array<string,mixed>|WP_Error
	 */
	function pll_update_term( $term_id, $args = array() ) {
		return Writes::update_term( $term_id, $args );
	}
}

// phpcs:enable
