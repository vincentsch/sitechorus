<?php
/**
 * Polylang's language functions, answered from the editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Polylang;

use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionSwitch;
use SiteChorus\Import\Polylang\PolylangRecord;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Routing\RequestEdition;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Switcher\Flags;
use stdClass;
use WP_Query;

/**
 * Languages are editions; a language's code is the edition ID, which the
 * importer keeps equal to Polylang's slug.
 *
 * - The current language is the request edition on the front end and in
 *   REST (detected from the address before WordPress parses the query),
 *   and none (false) in the admin, admin AJAX, WP-Cron and WP-CLI, as
 *   Polylang answers when no language is chosen, until code switches
 *   the language.
 * - Hidden editions count as languages only for people who may see them
 *   (and in WP-Cron and WP-CLI); for anyone else they do not exist.
 * - A language as an object is a plain `stdClass` (there is no
 *   `PLL_Language` class) with `term_id` (the Polylang number the
 *   importer recorded, 0 for editions made in SiteChorus), `name`,
 *   `slug`, `locale`, `w3c` (the language tag), `is_rtl` (0 or 1),
 *   `flag_url`, `home_url` and `is_default`.
 */
final class Languages {

	/**
	 * Fields `pll_current_language()` and its siblings answer.
	 */
	public const FIELDS = array( 'slug', 'locale', 'name' );

	/**
	 * The current language's field, or false when there is none.
	 *
	 * @param mixed $field `slug`, `locale` or `name`.
	 * @return string|false
	 */
	public static function current( mixed $field = 'slug' ): string|false {
		$edition = self::current_edition();

		return null === $edition ? false : self::field( $edition, $field );
	}

	/**
	 * The default language's field.
	 *
	 * @param mixed $field `slug`, `locale` or `name`.
	 * @return string|false
	 */
	public static function default_language( mixed $field = 'slug' ): string|false {
		return self::field( EditionUrls::current()->document()->main(), $field );
	}

	/**
	 * The edition of the current language, or null: the admin, WP-Cron and
	 * WP-CLI have one only while code has switched to it, with
	 * `pll_switch_language()` or `sitechorus_switch_edition()`.
	 *
	 * @return Edition|null
	 */
	public static function current_edition(): ?Edition {
		if ( ! RequestContext::has_request_edition() && RequestEdition::MAIN === CurrentRequest::request()->source ) {
			return null;
		}

		return CurrentRequest::edition();
	}

	/**
	 * A language's field: `slug` (the code), `locale` or `name` (its name
	 * in its own language); false for any other field.
	 *
	 * @param Edition $edition Edition.
	 * @param mixed   $field   Field.
	 * @return string|false
	 */
	public static function field( Edition $edition, mixed $field ): string|false {
		return match ( $field ) {
			'slug'   => $edition->id,
			'locale' => self::locale( $edition ),
			'name'   => '' !== $edition->native_name ? $edition->native_name : $edition->name,
			default  => false,
		};
	}

	/**
	 * A language by its code (or a language object with a `slug`), when the
	 * caller may see it.
	 *
	 * @param mixed $language Code or language object.
	 * @return Edition|null
	 */
	public static function find( mixed $language ): ?Edition {
		if ( is_object( $language ) && isset( $language->slug ) ) {
			$language = $language->slug;
		}

		if ( ! is_string( $language ) || '' === $language ) {
			return null;
		}

		$edition = EditionUrls::current()->document()->find( $language );

		return null !== $edition && self::visible( $edition ) ? $edition : null;
	}

	/**
	 * The language a function names, or the current one when it names none.
	 *
	 * @param mixed $language Code, language object or empty.
	 * @return Edition|null
	 */
	public static function named_or_current( mixed $language ): ?Edition {
		return ( '' === $language || null === $language || false === $language ) ? self::current_edition() : self::find( $language );
	}

	/**
	 * Whether the caller may see a language.
	 *
	 * @param Edition $edition Edition.
	 * @return bool
	 */
	public static function visible( Edition $edition ): bool {
		return $edition->is_live()
			|| EditionUrls::current()->document()->is_main( $edition->id )
			|| RequestContext::may_serve_hidden();
	}

	/**
	 * The languages the caller may see, in order.
	 *
	 * @return list<Edition>
	 */
	public static function editions(): array {
		return array_values( array_filter( EditionUrls::current()->document()->all(), array( self::class, 'visible' ) ) );
	}

	/**
	 * `pll_languages_list()`: the codes (`fields` `slug`, the default), names,
	 * locales or Polylang numbers (`term_id`) of the languages, or the
	 * language objects when `fields` is empty. `hide_empty` leaves out
	 * languages without published posts.
	 *
	 * @param mixed $args Arguments.
	 * @return list<mixed>
	 */
	public static function languages_list( mixed $args = array() ): array {
		$args      = wp_parse_args( is_array( $args ) || is_string( $args ) ? $args : array(), array( 'fields' => 'slug' ) );
		$editions  = self::editions();
		$fields    = $args['fields'];
		$languages = array();

		if ( ! empty( $args['hide_empty'] ) ) {
			$posts    = self::post_counts();
			$editions = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => ( $posts[ $edition->id ] ?? 0 ) > 0 ) );
		}

		foreach ( $editions as $edition ) {
			$language = self::object( $edition );

			if ( empty( $fields ) ) {
				$languages[] = $language;
			} elseif ( is_string( $fields ) && property_exists( $language, $fields ) ) {
				$languages[] = $language->$fields;
			}
		}

		return $languages;
	}

	/**
	 * A language as an object.
	 *
	 * @param Edition $edition Edition.
	 * @return stdClass
	 */
	public static function object( Edition $edition ): stdClass {
		$urls = EditionUrls::current();

		return (object) array(
			'term_id'    => self::number( $edition ),
			'name'       => self::field( $edition, 'name' ),
			'slug'       => $edition->id,
			'locale'     => self::locale( $edition ),
			'w3c'        => $edition->language,
			'is_rtl'     => 'rtl' === $edition->direction ? 1 : 0,
			'flag_url'   => (string) Flags::url( $edition ),
			'home_url'   => $urls->home( $edition ),
			'is_default' => $urls->document()->is_main( $edition->id ),
		);
	}

	/**
	 * The Polylang number of a language the importer recorded, 0 for none.
	 *
	 * @param Edition $edition Edition.
	 * @return int
	 */
	public static function number( Edition $edition ): int {
		return PolylangRecord::stored()->term_ids[ $edition->id ] ?? 0;
	}

	/**
	 * `pll_home_url()`: a language's home address; the current language's
	 * when none is named, and the site's home when there is none.
	 *
	 * @param mixed $language Code, language object or empty.
	 * @return string
	 */
	public static function home_url( mixed $language = '' ): string {
		$edition = self::named_or_current( $language );

		return null === $edition ? home_url( '/' ) : EditionUrls::current()->home( $edition );
	}

	/**
	 * `pll_switch_language()`: serve the rest of the request in a language.
	 * Later answers, front-end and REST queries, links and translations
	 * follow it, and the locale switches with `switch_to_locale()`.
	 *
	 * @param mixed $language Code or language object.
	 * @return bool False for a language the caller does not know.
	 */
	public static function switch_to( mixed $language ): bool {
		$edition = self::find( $language );

		if ( null === $edition ) {
			return false;
		}

		// The same switch as `sitechorus_switch_edition()`; Polylang has no way back, so what changed is not kept.
		EditionSwitch::enter( $edition );

		return true;
	}

	/**
	 * `pll_count_posts()`: the published posts of a language, by the
	 * archive arguments Polylang documents (`post_type`, default `post`,
	 * `m`, `year`, `monthnum`, `day`, `author`, `author_name`,
	 * `post_format`).
	 *
	 * @param mixed $language Code or language object.
	 * @param mixed $args     Arguments.
	 * @return int
	 */
	public static function count_posts( mixed $language, mixed $args = array() ): int {
		$edition = self::find( $language );

		if ( null === $edition ) {
			return 0;
		}

		$args  = is_array( $args ) ? $args : array();
		$query = array(
			'edition'                => $edition->id,
			'post_type'              => $args['post_type'] ?? 'post',
			'post_status'            => 'publish',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'suppress_filters'       => false,
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		foreach ( array( 'm', 'year', 'monthnum', 'day', 'author', 'author_name' ) as $name ) {
			if ( isset( $args[ $name ] ) && '' !== $args[ $name ] ) {
				$query[ $name ] = $args[ $name ];
			}
		}

		if ( isset( $args['post_format'] ) && '' !== $args['post_format'] ) {
			$query['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Polylang's documented argument names a post format.
				array(
					'taxonomy' => 'post_format',
					'field'    => 'slug',
					'terms'    => 'post-format-' . sanitize_key( (string) $args['post_format'] ),
				),
			);
		}

		return (int) ( new WP_Query( $query ) )->found_posts;
	}

	/**
	 * `pll_is_translated_post_type()`.
	 *
	 * @param mixed $post_type Post type.
	 * @return bool
	 */
	public static function is_translated_post_type( mixed $post_type ): bool {
		return is_string( $post_type ) && ( new TranslatableTypes() )->is_post_type( $post_type );
	}

	/**
	 * `pll_is_translated_taxonomy()`.
	 *
	 * @param mixed $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function is_translated_taxonomy( mixed $taxonomy ): bool {
		return is_string( $taxonomy ) && ( new TranslatableTypes() )->is_taxonomy( $taxonomy );
	}

	/**
	 * Published posts of translatable content types per edition, for
	 * `hide_empty` and `hide_if_empty`: one query, kept in the object
	 * cache until posts or the index change. A post the background
	 * assignment has not reached yet counts as the main edition.
	 *
	 * @return array<string,int>
	 */
	public static function post_counts(): array {
		global $wpdb;

		$types = array_values( array_filter( ( new TranslatableTypes() )->post_types(), array( TranslatableTypes::class, 'counts_as_content' ) ) );
		$main  = EditionUrls::current()->document()->main()->id;

		if ( array() === $types || ! IndexTable::is_ready() ) {
			return array();
		}

		$key    = 'polylang_language_posts:' . md5( implode( ',', $types ) . '|' . $main ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' );
		$cached = wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One count per edition, cached above; the IN list holds one placeholder per type.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE( i.edition, %s ) AS edition, COUNT(*) AS posts FROM %i AS p
				LEFT JOIN %i AS i ON i.object_type = 'post' AND i.object_id = p.ID
				WHERE p.post_status = 'publish' AND p.post_type IN ( {$in} )
				GROUP BY COALESCE( i.edition, %s )",
				array_merge( array( $main, $wpdb->posts, ( new IndexTable() )->name() ), $types, array( $main ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$counts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['edition'] ] = (int) $row['posts'];
		}

		wp_cache_set( $key, $counts, IndexTable::CACHE_GROUP );

		return $counts;
	}

	/**
	 * The locale WordPress uses for an edition.
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	private static function locale( Edition $edition ): string {
		return '' === $edition->locale ? get_locale() : $edition->locale;
	}
}
