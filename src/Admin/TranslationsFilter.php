<?php
/**
 * The filter of the Translations screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;

/**
 * What the Translations screen shows, read from its query: the language
 * ("In language", remembered per person), the status chip, the content
 * type, the title search and the "More filters" (changed after, author,
 * the languages of the originals). The same filter is the `GET /content`
 * query of the list and the `{ filter }` selection the header's
 * "Translate…" sends, so the dialog translates exactly what the list
 * shows. A link can also name the originals to list (`include`), which
 * the header then sends by ID; the chips and the filter form end that.
 */
final class TranslationsFilter {

	/**
	 * User meta that remembers the language a person filtered by last.
	 */
	public const META_EDITION = '_sitechorus_translations_edition';

	/**
	 * Chips in the order of `ux.md` 5.3. `decision` is the "Needs a
	 * decision" chip (`conflicts=true`); `all` lists every original;
	 * `market_page` the pages a language shows as market pages, which only
	 * a language that shows market pages offers.
	 */
	public const CHIPS = array( 'all', 'missing', 'outdated', 'decision', 'draft', 'unknown_baseline', 'up_to_date', 'market_page', 'left_untranslated' );

	/**
	 * The query arguments `from_args()` reads.
	 */
	public const ARGS = array( 'edition', 'status', 'type', 'search', 'author', 'changed_after', 'source_edition', 'include' );

	/**
	 * Create a filter.
	 *
	 * @param Edition|null $edition       Language the list is about; null when the site has one language.
	 * @param string       $chip          One of `CHIPS`.
	 * @param string       $kind          `post`, `term` or empty for every kind.
	 * @param string       $type          Post type or taxonomy, empty for every one.
	 * @param string       $search        Text in the title.
	 * @param int          $author        Author's user ID, 0 for anyone.
	 * @param string       $changed_after Date (`Y-m-d`, site time zone), empty for any time.
	 * @param array        $sources       Languages of the originals (`source_edition`), the main one included; empty for every language.
	 * @phpstan-param list<string> $sources
	 * @param array        $included      The only originals to list, by post ID; empty for every one.
	 * @phpstan-param list<int> $included
	 */
	public function __construct(
		public readonly ?Edition $edition,
		public readonly string $chip = 'all',
		public readonly string $kind = '',
		public readonly string $type = '',
		public readonly string $search = '',
		public readonly int $author = 0,
		public readonly string $changed_after = '',
		public readonly array $sources = array(),
		public readonly array $included = array()
	) {
	}

	/**
	 * The filter of a request's query arguments. Unknown values fall back
	 * to the defaults, so a stale bookmark still shows a list.
	 *
	 * @param array<string,mixed>    $args     Query arguments by name (`ARGS`), unslashed.
	 * @param EditionRegistry        $registry Editions.
	 * @param int                    $user_id  Who looks, for the remembered language; 0 for none.
	 * @param TranslatableTypes|null $types    Translatable types.
	 * @return self
	 */
	public static function from_args( array $args, EditionRegistry $registry, int $user_id = 0, ?TranslatableTypes $types = null ): self {
		$types   = $types ?? new TranslatableTypes();
		$string  = static fn ( string $name ): string => is_string( $args[ $name ] ?? null ) ? sanitize_text_field( $args[ $name ] ) : '';
		$main    = $registry->main();
		$asked   = $registry->find( $string( 'edition' ) );
		$named   = array_map( 'trim', explode( ',', $string( 'source_edition' ) ) );
		$sources = array();
		$ids     = array_filter( array_map( 'intval', array_filter( explode( ',', $string( 'include' ) ), 'ctype_digit' ) ) );
		$ids     = array_slice( array_values( array_unique( $ids ) ), 0, ContentCatalog::MAX_INCLUDE );

		// The languages of the originals, in display order; the main language is one like any other here.
		foreach ( $registry->all() as $known ) {
			if ( in_array( $known->id, $named, true ) ) {
				$sources[] = $known->id;
			}
		}

		if ( null === $asked && $user_id > 0 ) {
			$remembered = get_user_meta( $user_id, self::META_EDITION, true );
			$asked      = is_string( $remembered ) ? $registry->find( $remembered ) : null;
		}

		// The main language is the list's language only for the versions in it of originals in other languages, as the offer to translate it again asks, and for named originals.
		$into_main = null !== $asked && $asked->id === $main->id && ( array() !== $ids || ( array() !== $sources && ! in_array( $main->id, $sources, true ) ) );

		if ( null === $asked || ( $asked->id === $main->id && ! $into_main ) ) {
			$asked = null;

			foreach ( $registry->all() as $edition ) {
				if ( $edition->id !== $main->id ) {
					$asked = $edition;
					break;
				}
			}
		}

		$chip = $string( 'status' );
		$chip = in_array( $chip, self::CHIPS, true ) ? $chip : 'all';
		$kind = '';
		$type = '';

		if ( 1 === preg_match( '/^(post|term):([a-z0-9_-]+)$/', $string( 'type' ), $match ) ) {
			$known = ObjectRef::POST === $match[1] ? $types->is_post_type( $match[2] ) : $types->is_taxonomy( $match[2] );

			if ( $known ) {
				$kind = $match[1];
				$type = $match[2];
			}
		}

		$author  = ctype_digit( $string( 'author' ) ) ? (int) $string( 'author' ) : 0;
		$changed = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $string( 'changed_after' ) ) ? $string( 'changed_after' ) : '';

		return new self( $asked, $chip, $kind, $type, $string( 'search' ), $author, $changed, $sources, $ids );
	}

	/**
	 * The filter a form sent back as a query string (`back`), so a bulk
	 * action returns to the list it came from. Each value is sanitized as
	 * from_args() reads it; unknown values fall back to the defaults.
	 *
	 * @param string          $back     Query string, such as `edition=de&status=missing`.
	 * @param EditionRegistry $registry Editions.
	 * @return self
	 */
	public static function from_back( string $back, EditionRegistry $registry ): self {
		$parsed = array();
		$args   = array();
		wp_parse_str( $back, $parsed );

		foreach ( $parsed as $name => $value ) {
			if ( is_string( $name ) && is_string( $value ) ) {
				$args[ $name ] = $value;
			}
		}

		return self::from_args( $args, $registry );
	}

	/**
	 * The filter as a query string for a form's `back` field.
	 *
	 * @return string
	 */
	public function back(): string {
		// Spaces as "+", the type's ":" and the commas between languages as they are, so the usual filters keep no percent-encoded characters, which a text field's sanitizing strips.
		return str_replace( array( '%3A', '%2C' ), array( ':', ',' ), http_build_query( $this->args(), '', '&', PHP_QUERY_RFC1738 ) );
	}

	/**
	 * Remember the language for the person's next visit.
	 *
	 * @param int $user_id User ID.
	 */
	public function remember( int $user_id ): void {
		if ( $user_id > 0 && null !== $this->edition && get_user_meta( $user_id, self::META_EDITION, true ) !== $this->edition->id ) {
			update_user_meta( $user_id, self::META_EDITION, $this->edition->id );
		}
	}

	/**
	 * The same filter with another chip, over every original again.
	 *
	 * @param string $chip One of `CHIPS`.
	 * @return self
	 */
	public function with_chip( string $chip ): self {
		return new self( $this->edition, $chip, $this->kind, $this->type, $this->search, $this->author, $this->changed_after, $this->sources );
	}

	/**
	 * Whether posts only can match: an author or a date limits the list to posts.
	 *
	 * @return bool
	 */
	public function posts_only(): bool {
		return 'decision' === $this->chip || $this->author > 0 || '' !== $this->changed_after || array() !== $this->included;
	}

	/**
	 * The `GET /content` filters of the list (`modified_after` as UTC in
	 * MySQL format, as `ContentCatalog` reads it).
	 *
	 * @return array<string,string>
	 */
	public function content_filters(): array {
		$filters = $this->api_filter();

		if ( isset( $filters['modified_after'] ) ) {
			$filters['modified_after'] = gmdate( 'Y-m-d H:i:s', (int) rest_parse_date( $filters['modified_after'] ) );
		}

		return $filters;
	}

	/**
	 * The filters as the API takes them: the `filter` of a run's selection
	 * and the query of `GET /content` (`modified_after` in ISO 8601).
	 *
	 * @return array<string,string>
	 */
	public function api_filter(): array {
		if ( null === $this->edition ) {
			return array();
		}

		$filter = array( 'edition' => $this->edition->id );

		if ( 'decision' === $this->chip ) {
			$filter['conflicts'] = 'true';
		} else {
			$filter['status'] = 'all' === $this->chip ? ContentCatalog::STATUS_ANY : $this->chip;
		}

		if ( '' !== $this->type ) {
			$filter[ ObjectRef::POST === $this->kind ? 'post_type' : 'taxonomy' ] = $this->type;
		}

		if ( '' !== $this->search ) {
			$filter['search'] = $this->search;
		}

		if ( $this->author > 0 ) {
			$filter['author'] = (string) $this->author;
		}

		if ( '' !== $this->changed_after ) {
			$start = date_create_immutable( $this->changed_after . ' 00:00:00', wp_timezone() );

			if ( false !== $start ) {
				$filter['modified_after'] = $start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
			}
		}

		if ( array() !== $this->sources ) {
			$filter['source_edition'] = implode( ',', $this->sources );
		}

		if ( array() !== $this->included ) {
			// Every named original, whatever language it is written in.
			if ( 'all' === $this->chip ) {
				unset( $filter['edition'], $filter['status'] );
			}

			$filter['kind']    = ObjectRef::POST;
			$filter['include'] = implode( ',', $this->included );
		}

		return $filter;
	}

	/**
	 * The query arguments that show this filter again, without the defaults.
	 *
	 * @return array<string,string>
	 */
	public function args(): array {
		$args = array();

		if ( null !== $this->edition ) {
			$args['edition'] = $this->edition->id;
		}

		if ( 'all' !== $this->chip ) {
			$args['status'] = $this->chip;
		}

		if ( '' !== $this->type ) {
			$args['type'] = $this->kind . ':' . $this->type;
		}

		foreach ( array(
			'search'         => $this->search,
			'author'         => $this->author > 0 ? (string) $this->author : '',
			'changed_after'  => $this->changed_after,
			'source_edition' => implode( ',', $this->sources ),
			'include'        => implode( ',', $this->included ),
		) as $name => $value ) {
			if ( '' !== $value ) {
				$args[ $name ] = $value;
			}
		}

		return $args;
	}

	/**
	 * The query of `GET /content` for the command-line disclosure.
	 *
	 * @return string
	 */
	public function api_query(): string {
		return http_build_query( $this->api_filter(), '', '&', PHP_QUERY_RFC3986 );
	}
}
