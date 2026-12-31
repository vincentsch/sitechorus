<?php
/**
 * What an address of this site shows, from WordPress's rewrite rules.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Storage\IndexTable;
use WP_MatchesMapRegex;
use WP_Post;
use WP_Rewrite;
use WP_Term;

/**
 * For `sitechorus_url()` and `wpml_permalink`, which themes and plugins
 * call with any address: the post, page, custom post type item or term
 * archive an address of this site shows, as an entry of the link index
 * (`post:<id>@<edition>` or `term:<id>@<edition>`), or null.
 *
 * The address's language is the one a request for it would be served in:
 * that of its domain, its prefix or an argument (`EditionDetector`). Its
 * path, with the language's translated bases read as the main ones, is
 * matched against WordPress's rewrite rules, pages and other hierarchical
 * types are found by their path in that language (`Routing\PagePaths`),
 * and posts and terms by their slug in that language. An address in a
 * market language whose slug no post there uses names the post of the
 * nearest language it shows market pages from, and one kept only in such a
 * language after those of the others; a date or an author in the address
 * tells two such posts with one slug apart. No redirect is followed: an
 * old slug, prefix or base shows nothing here. Later pages and feeds show
 * nothing to map. The answer is cached per address in the object cache
 * until posts, terms, the index, the translated bases (the front included)
 * or the permalink settings change; without a persistent object cache each
 * address costs a lookup once per request.
 */
final class AddressResolver {

	/**
	 * Answers of this request, by cache key.
	 *
	 * @var array<string,string|null>
	 */
	private static array $memo = array();

	/**
	 * Forget what this request looked up.
	 */
	public static function forget(): void {
		self::$memo = array();
	}

	/**
	 * What an address shows: an entry naming a post or term, or null.
	 *
	 * @param string $url Address.
	 * @return string|null
	 */
	public static function resolve( string $url ): ?string {
		$urls  = EditionUrls::current();
		$parts = null === LinkIndex::key_of( $url ) ? null : $urls->split_at_home( trim( $url ) );

		if ( null === $parts || ! IndexTable::is_ready() ) {
			return null;
		}

		$edition = $parts['edition'] ?? $urls->served_in( trim( $url ) ) ?? $urls->document()->main();
		$query   = (string) wp_parse_url( 'http://x/' . ltrim( $parts['tail'], '/' ), PHP_URL_QUERY );
		// What an address shows also depends on the languages its language shows market pages from, the translated bases and the permalink settings. The number after the prefix names the rule: answers found by an earlier one are not read.
		$key = 'address:2:' . md5( implode( ',', self::languages_of( $edition ) ) . "\0" . $parts['path'] . "\0" . $query ) . ':' . Bases::current()->fingerprint() . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' );

		if ( array_key_exists( $key, self::$memo ) ) {
			return self::$memo[ $key ];
		}

		$cached = wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_string( $cached ) ) {
			self::$memo[ $key ] = '' === $cached ? null : $cached;

			return self::$memo[ $key ];
		}

		$args = array();
		wp_parse_str( $query, $args );

		$entry = self::look_up( $edition, $parts['path'], $args );

		wp_cache_set( $key, $entry ?? '', IndexTable::CACHE_GROUP );
		self::$memo[ $key ] = $entry;

		return $entry;
	}

	/**
	 * Look an address up.
	 *
	 * @param Edition      $edition The address's language.
	 * @param string       $path    Path after the language's home.
	 * @param array<mixed> $args    Query arguments.
	 * @return string|null
	 */
	private static function look_up( Edition $edition, string $path, array $args ): ?string {
		global $wp_rewrite;

		$path = trim( $path, '/' );
		$vars = $args;

		if ( '' !== $path ) {
			if ( ! $wp_rewrite instanceof WP_Rewrite || ! $wp_rewrite->using_permalinks() ) {
				return null;
			}

			$vars = self::matched( Bases::current()->for_edition( $edition )->to_main( $path ), $edition, $wp_rewrite );

			if ( null === $vars ) {
				return null;
			}

			$vars += $args;
		}

		if ( isset( $vars['feed'] ) || isset( $vars['embed'] ) || (int) ( $vars['paged'] ?? 0 ) > 1 || (int) ( $vars['page'] ?? 0 ) > 1 ) {
			return null;
		}

		$ref = self::object_of( $vars, $edition );

		return null === $ref ? null : self::entry_of( $ref );
	}

	/**
	 * The query variables of the first rewrite rule that matches a path, as
	 * WordPress would parse it, with pages found in the address's language.
	 *
	 * @param string     $path       Path with the main bases.
	 * @param Edition    $edition    The address's language.
	 * @param WP_Rewrite $wp_rewrite Rewrite rules.
	 * @return array<mixed>|null
	 */
	private static function matched( string $path, Edition $edition, WP_Rewrite $wp_rewrite ): ?array {
		$rules = $wp_rewrite->wp_rewrite_rules();

		foreach ( is_array( $rules ) ? $rules : array() as $match => $query ) {
			if ( ! is_string( $match ) || ! is_string( $query ) ) {
				continue;
			}

			$matches = array();

			if ( 1 !== preg_match( "#^{$match}#", $path, $matches ) && 1 !== preg_match( "#^{$match}#", urldecode( $path ), $matches ) ) {
				continue;
			}

			// A verbose page rule matches only when such a page exists in the address's language, as WordPress checks it.
			if ( $wp_rewrite->use_verbose_page_rules && 1 === preg_match( '/pagename=\$matches\[([0-9]+)\]/', $query, $page ) && 0 === PagePaths::resolve( (string) ( $matches[ (int) $page[1] ] ?? '' ), 'page', $edition->id ) ) {
				continue;
			}

			$vars = array();
			wp_parse_str( (string) preg_replace( '!^.+\?!', '', WP_MatchesMapRegex::apply( $query, $matches ) ), $vars );

			return $vars;
		}//end foreach

		return null;
	}

	/**
	 * The post or term the query variables of an address ask for.
	 *
	 * @param array<mixed> $vars    Query variables.
	 * @param Edition      $edition The address's language.
	 * @return ObjectRef|null
	 */
	private static function object_of( array $vars, Edition $edition ): ?ObjectRef {
		$string = static fn ( string $name ): string => is_scalar( $vars[ $name ] ?? null ) ? trim( (string) $vars[ $name ] ) : '';

		foreach ( array( 'p', 'page_id' ) as $name ) {
			if ( (int) $string( $name ) > 0 ) {
				return ObjectRef::post( (int) $string( $name ) );
			}
		}

		if ( '' !== $string( 'pagename' ) ) {
			// WordPress asks for a hierarchical type without a query variable of its own by `pagename` too.
			$id = PagePaths::resolve( $string( 'pagename' ), '' === $string( 'post_type' ) ? 'page' : $string( 'post_type' ), $edition->id );

			return $id > 0 ? ObjectRef::post( $id ) : null;
		}

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( ! is_string( $type->query_var ) || '' === $type->query_var || '' === $string( $type->query_var ) ) {
				continue;
			}

			$id = $type->hierarchical ? PagePaths::resolve( $string( $type->query_var ), $type->name, $edition->id ) : self::post_by_slug( $string( $type->query_var ), $type->name, $edition );

			return $id > 0 ? ObjectRef::post( $id ) : null;
		}

		if ( '' !== $string( 'name' ) ) {
			$type = '' === $string( 'post_type' ) ? 'post' : $string( 'post_type' );
			$id   = self::post_by_slug( $string( 'name' ), $type, $edition, $vars );

			return $id > 0 ? ObjectRef::post( $id ) : null;
		}

		foreach ( array( 'cat', 'tag_id' ) as $name ) {
			if ( (int) $string( $name ) > 0 ) {
				return ObjectRef::term( (int) $string( $name ) );
			}
		}

		$taxonomies = array(
			'category_name' => 'category',
			'tag'           => 'post_tag',
		);

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( is_string( $taxonomy->query_var ) && '' !== $taxonomy->query_var && ! in_array( $taxonomy->name, $taxonomies, true ) ) {
				$taxonomies[ $taxonomy->query_var ] = $taxonomy->name;
			}
		}

		foreach ( $taxonomies as $name => $taxonomy ) {
			$value = $string( $name );

			// More than one term (`a,b` or `a+b`) is a listing of its own.
			if ( '' === $value || 1 === preg_match( '/[,+ ]/', $value ) ) {
				continue;
			}

			$id = self::term_at( $value, $taxonomy, $edition );

			return $id > 0 ? ObjectRef::term( $id ) : null;
		}

		return null;
	}

	/**
	 * The languages whose posts an address in a language may name, nearest
	 * first: the language, then those a market language shows market pages
	 * from. The public view, so the cached answer is the same for everyone.
	 *
	 * @param Edition $edition The address's language.
	 * @return list<string>
	 */
	private static function languages_of( Edition $edition ): array {
		return MarketPages::lookup_order( $edition, EditionUrls::current()->document(), true );
	}

	/**
	 * The published post of a type with a slug in a language, else in the
	 * nearest language it shows market pages from, or 0. One kept only in
	 * such a language comes after those of the others. A post with the date
	 * and the author the address names comes first.
	 *
	 * @param string       $slug      Slug.
	 * @param string       $post_type Post type.
	 * @param Edition      $edition   Language.
	 * @param array<mixed> $vars      Query variables of the address.
	 * @return int
	 */
	private static function post_by_slug( string $slug, string $post_type, Edition $edition, array $vars = array() ): int {
		// A lookup by slug is never limited to a language (WordPress ignores taxonomy queries for single posts), and languages may share a slug: the posts with it are read, and the one in the language is taken.
		$posts    = get_posts(
			array(
				'name'                   => sanitize_title_for_query( urldecode( $slug ) ),
				'post_type'              => $post_type,
				'post_status'            => 'publish',
				'numberposts'            => 50,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
			)
		);
		$editions = new ObjectEditions();
		$named    = array();
		$others   = array();

		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post && self::has_date_and_author( $post, $vars ) ) {
				$named[ (string) $editions->of_post( $post ) ] ??= (int) $post->ID;
			} elseif ( $post instanceof WP_Post ) {
				$others[ (string) $editions->of_post( $post ) ] ??= (int) $post->ID;
			}
		}

		foreach ( array( $named, $others ) as $found ) {
			$near = array_values( array_filter( array_map( static fn ( string $language ): int => $found[ $language ] ?? 0, self::languages_of( $edition ) ) ) );

			foreach ( count( $near ) > 1 ? $near : array() as $id ) {
				if ( ( $found[ $edition->id ] ?? 0 ) === $id || ! GroupMeta::is_market_only( ObjectRef::post( $id ) ) ) {
					return $id;
				}
			}

			if ( array() !== $near ) {
				return $near[0];
			}
		}

		return 0;
	}

	/**
	 * Whether a post has the date and the author an address names besides
	 * the slug. They tell a market language's post from one with the same
	 * slug that it shows as a market page.
	 *
	 * @param WP_Post      $post Post.
	 * @param array<mixed> $vars Query variables of the address.
	 * @return bool
	 */
	private static function has_date_and_author( WP_Post $post, array $vars ): bool {
		$parts = array(
			'year'     => 'Y',
			'monthnum' => 'm',
			'day'      => 'd',
			'hour'     => 'H',
			'minute'   => 'i',
			'second'   => 's',
		);

		foreach ( $parts as $name => $format ) {
			if ( is_numeric( $vars[ $name ] ?? null ) && (int) mysql2date( $format, $post->post_date, false ) !== (int) $vars[ $name ] ) {
				return false;
			}
		}

		$author = $vars['author_name'] ?? null;

		return ! is_string( $author ) || '' === $author || sanitize_title_for_query( urldecode( $author ) ) === get_the_author_meta( 'user_nicename', (int) $post->post_author );
	}

	/**
	 * The term whose archive an address shows, or 0: the one with the last
	 * part of the path as its slug in the address's language, else in the
	 * nearest language it shows archives from. Where both have one, below
	 * different parents, the whole path decides, as for visitors
	 * (`Query\QueryFilter`).
	 *
	 * @param string  $path     Path after the taxonomy's base.
	 * @param string  $taxonomy Taxonomy.
	 * @param Edition $edition  The address's language.
	 * @return int
	 */
	private static function term_at( string $path, string $taxonomy, Edition $edition ): int {
		$languages = self::languages_of( $edition );
		$term      = count( $languages ) > 1 && TermPaths::carry_parents( $taxonomy ) ? TermPaths::find( $path, $taxonomy, $languages ) : null;

		if ( null !== $term ) {
			return (int) $term->term_id;
		}

		$parts = explode( '/', trim( $path, '/' ) );

		foreach ( $languages as $language ) {
			$id = self::term_by_slug( (string) end( $parts ), $taxonomy, $language );

			if ( $id > 0 ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * The term of a taxonomy with a slug in a language, or 0.
	 *
	 * @param string $slug     Slug.
	 * @param string $taxonomy Taxonomy.
	 * @param string $edition  Language ID.
	 * @return int
	 */
	private static function term_by_slug( string $slug, string $taxonomy, string $edition ): int {
		$ids = get_terms(
			array(
				'taxonomy'               => $taxonomy,
				'slug'                   => sanitize_title_for_query( urldecode( $slug ) ),
				'hide_empty'             => false,
				'number'                 => 1,
				'fields'                 => 'ids',
				'edition'                => $edition,
				'update_term_meta_cache' => false,
			)
		);

		return is_array( $ids ) && isset( $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * The entry of a post or term of a translated type, with its own
	 * language; null for others.
	 *
	 * @param ObjectRef $ref Object.
	 * @return string|null
	 */
	private static function entry_of( ObjectRef $ref ): ?string {
		$types    = new TranslatableTypes();
		$editions = new ObjectEditions();

		if ( $ref->is_post() ) {
			$post    = get_post( $ref->id );
			$edition = $post instanceof WP_Post && $types->is_post_type( $post->post_type ) ? $editions->of_post( $post ) : null;
		} else {
			$term    = get_term( $ref->id );
			$edition = $term instanceof WP_Term && $types->is_taxonomy( $term->taxonomy ) ? $editions->of_term( $term ) : null;
		}

		return null === $edition ? null : LinkIndex::entry( $ref, $edition );
	}
}
