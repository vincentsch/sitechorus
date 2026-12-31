<?php
/**
 * WPML's documented language hooks, answered from the editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Wpml;

use SiteChorus\Content\ContentLinks;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Switcher\Flags;
use SiteChorus\Switcher\Languages as LanguageNames;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use WP_Post;
use WP_Term;

/**
 * Language codes are edition IDs.
 *
 * - The current language is the request edition on the front end and in
 *   REST, and the main edition in the admin, WP-Cron and WP-CLI, as WPML's
 *   default admin language would be.
 * - Hidden editions exist only for people who may see them (and in WP-Cron
 *   and WP-CLI).
 * - Translations are the members of an object's translation group
 *   (`Content\Counterparts`, one cached query per object, shared with
 *   hreflang and the switcher). Objects of types that are not translatable
 *   are the same object in every language. A translatable object the
 *   background assignment has not reached yet is in the main edition.
 * - WPML's `trid` is a number shared by all translations of one item:
 *   here the object ID of the group's original (an object without a group
 *   has its own ID).
 */
final class Answers {

	/**
	 * `wpml_object_id` and `icl_object_id()`: the member of an object's
	 * group in a language (the current one by default).
	 *
	 * @param mixed $id                 Object ID.
	 * @param mixed $type               Post type, taxonomy, or `post`, `page`, `category`, `post_tag`.
	 * @param mixed $return_original    Whether to return the ID itself when there is no member in the language.
	 * @param mixed $language           Language code, or null for the current language.
	 * @return int|null
	 */
	public static function object_id( mixed $id, mixed $type = 'post', mixed $return_original = false, mixed $language = null ): ?int {
		$id       = is_numeric( $id ) ? (int) $id : 0;
		$fallback = ! empty( $return_original ) && $id > 0 ? $id : null;
		$kind     = self::kind( is_string( $type ) && '' !== $type ? $type : 'post' );

		if ( $id <= 0 || null === $kind ) {
			return null;
		}

		$own = self::edition_of( $kind, $id );

		if ( false === $own ) {
			return null;
		}

		// Not translatable: the same object in every language.
		if ( null === $own ) {
			return $id;
		}

		$edition = self::named_or_current( $language );

		if ( null === $edition ) {
			return $fallback;
		}

		if ( $own === $edition->id ) {
			return $id;
		}

		foreach ( ( new Counterparts() )->members( new ObjectRef( $kind, $id ) ) as $member ) {
			if ( $member['edition'] === $edition->id ) {
				return $member['id'];
			}
		}

		return $fallback;
	}

	/**
	 * `wpml_current_language`.
	 *
	 * @param mixed $value The filtered value.
	 * @return string
	 */
	public static function current_language( mixed $value = null ): string {
		unset( $value );

		return self::current()->id;
	}

	/**
	 * `wpml_default_language`.
	 *
	 * @param mixed $value The filtered value.
	 * @return string
	 */
	public static function default_language( mixed $value = null ): string {
		unset( $value );

		return EditionUrls::current()->document()->main()->id;
	}

	/**
	 * `wpml_active_languages`: the languages the viewer may see, keyed by
	 * code, with this page's version as `url` (or the language's home and
	 * `missing` 1 without one, as the switcher's targets decide).
	 * Arguments: `skip_missing` (leave out languages without a version),
	 * `link_empty_to` (the address of a language without a version,
	 * `{%lang}` for its code), `orderby` (`id`, `code`, `name`, else the
	 * languages' own order) and `order` (`asc`, `desc`).
	 *
	 * @param mixed $value The filtered value.
	 * @param mixed $args  Arguments, as an array or a query string.
	 * @return array<string,array<string,mixed>>
	 */
	public static function active_languages( mixed $value = null, mixed $args = '' ): array {
		unset( $value );

		$args    = wp_parse_args( is_array( $args ) || is_string( $args ) ? $args : array() );
		$skip    = ! empty( $args['skip_missing'] );
		$empty   = is_string( $args['link_empty_to'] ?? null ) ? trim( $args['link_empty_to'] ) : '';
		$current = self::current();
		$numbers = self::numbers();
		$entries = array();

		foreach ( self::targets( $skip ) as $target ) {
			$edition = $target['edition'];
			$missing = $target['missing'];
			$url     = $target['url'];

			if ( $missing && '' !== $empty ) {
				$url = str_replace( '{%lang}', $edition->id, $empty );
			}

			$entries[ $edition->id ] = array(
				'id'               => $numbers[ $edition->id ] ?? 0,
				'active'           => $edition->id === $current->id ? 1 : 0,
				'native_name'      => '' !== $edition->native_name ? $edition->native_name : $edition->name,
				'translated_name'  => LanguageNames::translated_name( $edition ),
				'language_code'    => $edition->id,
				'code'             => $edition->id,
				'default_locale'   => '' === $edition->locale ? get_locale() : $edition->locale,
				'url'              => $url,
				'country_flag_url' => (string) Flags::url( $edition ),
				'missing'          => $missing ? 1 : 0,
			);
		}//end foreach

		$orderby = is_string( $args['orderby'] ?? null ) ? $args['orderby'] : '';
		$field   = array(
			'id'   => 'id',
			'code' => 'language_code',
			'name' => 'translated_name',
		)[ $orderby ] ?? null;

		if ( null !== $field ) {
			uasort( $entries, static fn ( array $one, array $other ): int => is_int( $one[ $field ] ) ? $one[ $field ] <=> $other[ $field ] : strnatcasecmp( (string) $one[ $field ], (string) $other[ $field ] ) );
		}

		if ( 'desc' === strtolower( is_string( $args['order'] ?? null ) ? $args['order'] : '' ) ) {
			$entries = array_reverse( $entries, true );
		}

		return $entries;
	}

	/**
	 * `wpml_element_language_details`: an object's language, the language
	 * it was translated from (null for the original) and its `trid`.
	 *
	 * @param mixed $value The filtered value, returned for anything unknown.
	 * @param mixed $args  `element_id` and `element_type` (a post type or taxonomy, also as `post_<type>` or `tax_<taxonomy>`).
	 * @return mixed An object with `element_id`, `language_code`, `source_language_code` and `trid`, or null.
	 */
	public static function element_language_details( mixed $value = null, mixed $args = array() ): mixed {
		if ( ! is_array( $args ) ) {
			return $value;
		}

		$id   = is_numeric( $args['element_id'] ?? null ) ? (int) $args['element_id'] : 0;
		$type = is_string( $args['element_type'] ?? null ) && '' !== $args['element_type'] ? $args['element_type'] : 'post';
		$kind = self::element_kind( $type );

		if ( $id <= 0 || null === $kind ) {
			return null;
		}

		$own = self::edition_of( $kind, $id );

		if ( ! is_string( $own ) || null === self::find( $own ) ) {
			return null;
		}

		$ref     = new ObjectRef( $kind, $id );
		$meta    = GroupMeta::read( $ref );
		$members = ( new Counterparts() )->members( $ref );
		$by_id   = array_column( $members, 'edition', 'id' );
		$source  = null;
		$trid    = $id;

		if ( null !== $meta['group'] && count( $members ) > 1 && GroupMeta::ROLE_ORIGINAL !== $meta['role'] ) {
			$source = null === $meta['source_id'] ? null : ( $by_id[ $meta['source_id'] ] ?? null );

			foreach ( array_keys( $by_id ) as $member ) {
				if ( GroupMeta::ROLE_ORIGINAL === GroupMeta::read( new ObjectRef( $kind, (int) $member ) )['role'] ) {
					$trid = (int) $member;
					break;
				}
			}
		}

		return (object) array(
			'element_id'           => $id,
			'language_code'        => $own,
			'source_language_code' => $source,
			'trid'                 => $trid,
		);
	}

	/**
	 * `wpml_permalink`: the address of the same post, page or term archive
	 * in a language (the current one by default), as `sitechorus_url()`
	 * answers it. The address unchanged for a language the site does not
	 * have, and for addresses that show no post or term.
	 *
	 * @param mixed $url             Address.
	 * @param mixed $language        Language code, or null for the current language.
	 * @param mixed $full_resolution WPML's choice between a quick and a full answer; SiteChorus always answers fully.
	 * @return mixed
	 */
	public static function permalink( mixed $url, mixed $language = null, mixed $full_resolution = false ): mixed {
		unset( $full_resolution );

		if ( ! is_string( $url ) ) {
			return $url;
		}

		if ( null === $language || '' === $language || false === $language ) {
			return ContentLinks::url( $url );
		}

		$edition = is_string( $language ) ? EditionUrls::current()->document()->find( $language ) : null;

		return null === $edition ? $url : ContentLinks::url( $url, $edition->id );
	}

	/**
	 * The current language.
	 *
	 * @return Edition
	 */
	public static function current(): Edition {
		return RequestContext::has_request_edition() ? CurrentRequest::edition() : EditionUrls::current()->document()->main();
	}

	/**
	 * A language by its code, when the caller may see it.
	 *
	 * @param mixed $language Code.
	 * @return Edition|null
	 */
	public static function find( mixed $language ): ?Edition {
		if ( ! is_string( $language ) || '' === $language ) {
			return null;
		}

		$edition = EditionUrls::current()->document()->find( $language );

		return null !== $edition && self::visible( $edition ) ? $edition : null;
	}

	/**
	 * The language a hook names, or the current one when it names none.
	 *
	 * @param mixed $language Code, or empty.
	 * @return Edition|null
	 */
	private static function named_or_current( mixed $language ): ?Edition {
		return ( null === $language || '' === $language || false === $language ) ? self::current() : self::find( $language );
	}

	/**
	 * Whether the caller may see a language.
	 *
	 * @param Edition $edition Edition.
	 * @return bool
	 */
	private static function visible( Edition $edition ): bool {
		return $edition->is_live()
			|| EditionUrls::current()->document()->is_main( $edition->id )
			|| RequestContext::is_trusted()
			|| RequestContext::can_see_hidden();
	}

	/**
	 * WPML's language numbers: each edition's position, from 1.
	 *
	 * @return array<string,int>
	 */
	private static function numbers(): array {
		$numbers = array();

		foreach ( EditionUrls::current()->document()->all() as $position => $edition ) {
			$numbers[ $edition->id ] = $position + 1;
		}

		return $numbers;
	}

	/**
	 * Each language the viewer may see with its address and whether the
	 * page is missing in it: the switcher's targets on pages with a request
	 * edition, each language's home elsewhere.
	 *
	 * @param bool $skip_missing Whether languages without a version are left out.
	 * @return list<array{edition:Edition,url:string,missing:bool}>
	 */
	private static function targets( bool $skip_missing ): array {
		$urls  = EditionUrls::current();
		$found = array();

		if ( ! RequestContext::has_request_edition() ) {
			foreach ( $urls->document()->all() as $edition ) {
				if ( self::visible( $edition ) ) {
					$found[] = array(
						'edition' => $edition,
						'url'     => $urls->home( $edition ),
						'missing' => false,
					);
				}
			}

			return $found;
		}

		foreach ( Targets::current( new Options( 'list', 'native', 'off', 'show', $skip_missing ? 'hide' : 'home' ) ) as $target ) {
			$found[] = array(
				'edition' => $target->edition,
				'url'     => (string) ( $target->url ?? $urls->home( $target->edition ) ),
				'missing' => Target::HOME === $target->kind,
			);
		}

		return $found;
	}

	/**
	 * `post` or `term` for a WPML type: a post type, a taxonomy, or null.
	 *
	 * @param string $type Type.
	 * @return string|null
	 */
	private static function kind( string $type ): ?string {
		if ( 'any' === $type || post_type_exists( $type ) ) {
			return ObjectRef::POST;
		}

		return taxonomy_exists( $type ) ? ObjectRef::TERM : null;
	}

	/**
	 * `post` or `term` for a WPML element type, which may carry WPML's
	 * `post_` or `tax_` prefix.
	 *
	 * @param string $type Element type.
	 * @return string|null
	 */
	private static function element_kind( string $type ): ?string {
		if ( str_starts_with( $type, 'post_' ) && post_type_exists( substr( $type, 5 ) ) ) {
			return ObjectRef::POST;
		}

		if ( str_starts_with( $type, 'tax_' ) && taxonomy_exists( substr( $type, 4 ) ) ) {
			return ObjectRef::TERM;
		}

		return self::kind( $type );
	}

	/**
	 * An object's edition: its ID, null when its type is not translatable,
	 * false when it does not exist.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @return string|null|false
	 */
	private static function edition_of( string $kind, int $id ): string|null|false {
		$types    = new TranslatableTypes();
		$editions = new ObjectEditions();

		if ( ObjectRef::POST === $kind ) {
			$post = get_post( $id );

			if ( ! $post instanceof WP_Post ) {
				return false;
			}

			return $types->is_post_type( $post->post_type ) ? $editions->of_post( $post ) : null;
		}

		$term = get_term( $id );

		if ( ! $term instanceof WP_Term ) {
			return false;
		}

		return $types->is_taxonomy( $term->taxonomy ) ? $editions->of_term( $term ) : null;
	}
}
