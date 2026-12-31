<?php
/**
 * Polylang's functions that read languages and translations of content.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Polylang;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Routing\EditionUrls;
use WP_Post;
use WP_Term;

/**
 * Translations are the members of an object's translation group, read
 * with `Content\Counterparts` (one cached query per object, shared with
 * hreflang and the switcher). Equivalents are not translations. Members
 * in languages the caller may not see are left out. A translatable object
 * the background assignment has not reached yet is in the main language.
 */
final class Translations {

	/**
	 * `pll_get_post()` and `pll_get_term()`: the translation of an object in
	 * a language (the current one by default). As Polylang 3.4 and later
	 * answer: 0 when there is no translation, the object has no language
	 * or the language does not exist.
	 *
	 * @param string $kind     `post` or `term`.
	 * @param mixed  $id       Object ID.
	 * @param mixed  $language Code, language object or empty for the current language.
	 * @return int
	 */
	public static function of( string $kind, mixed $id, mixed $language = '' ): int {
		$edition = Languages::named_or_current( $language );

		if ( null === $edition ) {
			return 0;
		}

		return self::all( $kind, $id )[ $edition->id ] ?? 0;
	}

	/**
	 * `pll_get_post_translations()` and `pll_get_term_translations()`: the
	 * object and its translations, by language code, in language order.
	 *
	 * @param string $kind `post` or `term`.
	 * @param mixed  $id   Object ID.
	 * @return array<string,int>
	 */
	public static function all( string $kind, mixed $id ): array {
		$id = self::id( $id );

		if ( $id <= 0 ) {
			return array();
		}

		$ref     = new ObjectRef( $kind, $id );
		$members = ( new Counterparts() )->members( $ref );

		if ( array() === $members ) {
			$edition = self::edition_id( $kind, $id );

			return null === $edition ? array() : array( $edition => $id );
		}

		$found = array();

		foreach ( $members as $member ) {
			$found[ $member['edition'] ] = $member['id'];
		}

		$ordered = array();

		foreach ( Languages::editions() as $edition ) {
			if ( isset( $found[ $edition->id ] ) ) {
				$ordered[ $edition->id ] = $found[ $edition->id ];
			}
		}

		return $ordered;
	}

	/**
	 * `pll_get_post_language()` and `pll_get_term_language()`: an object's
	 * language field (`slug`, `locale` or `name`).
	 *
	 * @param string $kind  `post` or `term`.
	 * @param mixed  $id    Object ID.
	 * @param mixed  $field Field.
	 * @return string|false False for an object without a language.
	 */
	public static function language( string $kind, mixed $id, mixed $field = 'slug' ): string|false {
		$edition = self::edition_id( $kind, self::id( $id ) );
		$found   = null === $edition ? null : EditionUrls::current()->document()->find( $edition );

		if ( null === $found || ! Languages::visible( $found ) ) {
			return false;
		}

		return Languages::field( $found, $field );
	}

	/**
	 * The edition of a post or term, or null when it does not exist or its
	 * type is not translatable.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @return string|null
	 */
	public static function edition_id( string $kind, int $id ): ?string {
		if ( $id <= 0 ) {
			return null;
		}

		$editions = new ObjectEditions();

		if ( ObjectRef::POST === $kind ) {
			$post = get_post( $id );

			return $post instanceof WP_Post ? $editions->of_post( $post ) : null;
		}

		$term = get_term( $id );

		return $term instanceof WP_Term ? $editions->of_term( $term ) : null;
	}

	/**
	 * Whether an object exists and its type is translatable.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @return bool
	 */
	public static function is_translatable( string $kind, int $id ): bool {
		$types = new TranslatableTypes();

		if ( ObjectRef::POST === $kind ) {
			$post = $id > 0 ? get_post( $id ) : null;

			return $post instanceof WP_Post && $types->is_post_type( $post->post_type );
		}

		$term = $id > 0 ? get_term( $id ) : null;

		return $term instanceof WP_Term && $types->is_taxonomy( $term->taxonomy );
	}

	/**
	 * An object ID from what code passed: a number, or a post or term object.
	 *
	 * @param mixed $id ID or object.
	 * @return int
	 */
	public static function id( mixed $id ): int {
		if ( $id instanceof WP_Post ) {
			return (int) $id->ID;
		}

		if ( $id instanceof WP_Term ) {
			return (int) $id->term_id;
		}

		return is_numeric( $id ) ? (int) $id : 0;
	}
}
