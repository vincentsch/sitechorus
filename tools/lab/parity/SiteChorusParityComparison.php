<?php
/**
 * The comparison behind tools/lab/parity/compare.php.
 *
 * @package SiteChorus\Tools
 */

/**
 * Compares two recordings of the same site (before and after a move) field
 * by field and address by address. Every difference is a problem unless it
 * is one the move is meant to make (`allowance()`):
 *
 * - `x-default` added to an hreflang set, and `og:locale:alternate` added;
 * - `<html lang>` (and the switcher's language attributes) from a locale
 *   form such as `de-DE` to the language tag `de`;
 * - the `pll_language` cookie gone;
 * - the German home's title and description changed (it gets its own);
 * - no hreflang on date archives, nor on author archives whose author has
 *   no posts of their own in the other language (SiteChorus lists hreflang
 *   for pages with their own content only: translated posts, terms, homes,
 *   post type archives and authors' archives), nor on a German listing
 *   that lists nothing and is kept out of search engines;
 * - only when the import chose "Show the original" (`--content-policy=
 *   fallback`; the default `hide` lists German posts only, as Polylang
 *   did): German listings listing English posts in addition (stand-ins for
 *   posts German does not have); a German listing that had no posts of its
 *   own and now lists only stand-ins kept out of search engines (its robots
 *   answer, canonical and hreflang), and links to such a listing where
 *   Polylang linked the German home instead (the switcher,
 *   `pll_the_languages()`). Feeds never list stand-ins.
 *
 * The theme's answers are compared as data: maps (such as
 * `pll_get_post_translations()`) without regard to the order of their keys.
 * Switcher entries are compared without the notes only screen readers read
 * ("(home page)"), which are SiteChorus's own accessible label.
 *
 * With `strict`, nothing is allowed: the two recordings must be the same,
 * as after going back.
 *
 * A check file in tools/lab/parity/checks/ returns named checks:
 * `name => array( 'items' => list<string>, 'reuse' => 'http'|'lab',
 * 'fields' => list<string>, 'run' => callable )`. `fields` are the
 * recorded fields whose differences the check reports; `run` (optional)
 * takes the comparison and returns more problems and its evidence:
 * `array( 'evidence' => string, 'problems' => list<string> )`.
 */
final class SiteChorusParityComparison {

	/**
	 * Fields never compared: the lab's SiteChorus answers, taken out of pages.
	 */
	private const IGNORED = array( 'helpers' );

	/**
	 * The language prefix of the other language.
	 */
	public const GERMAN = '/de/';

	/**
	 * Differences found, once computed.
	 *
	 * @var list<array{path:string,field:string,before:mixed,after:mixed,allowed:string|null}>|null
	 */
	private ?array $diffs = null;

	/**
	 * German listings that list only English stand-ins after the move and
	 * listed nothing before (or were not linked), once computed.
	 *
	 * @var list<string>|null
	 */
	private ?array $stand_in_listings = null;

	/**
	 * Create the comparison.
	 *
	 * @param array<string,mixed> $before   Recording before.
	 * @param array<string,mixed> $after    Recording after.
	 * @param bool                $strict   Whether nothing may differ.
	 * @param array<string,mixed> $manifest Seed manifest, when the site is a lab.
	 */
	public function __construct( public readonly array $before, public readonly array $after, public readonly bool $strict = false, public readonly array $manifest = array() ) {
	}

	/**
	 * Pages of a recording.
	 *
	 * @param string $which `before` or `after`.
	 * @return array<string,array<string,mixed>>
	 */
	public function pages( string $which ): array {
		$recording = 'before' === $which ? $this->before : $this->after;

		return is_array( $recording['pages'] ?? null ) ? $recording['pages'] : array();
	}

	/**
	 * One page of a recording.
	 *
	 * @param string $which `before` or `after`.
	 * @param string $path  Path.
	 * @return array<string,mixed>|null
	 */
	public function page( string $which, string $path ): ?array {
		return $this->pages( $which )[ $path ] ?? null;
	}

	/**
	 * Every difference between the recordings, each with the reason it is
	 * allowed or null.
	 *
	 * @return list<array{path:string,field:string,before:mixed,after:mixed,allowed:string|null}>
	 */
	public function differences(): array {
		if ( null !== $this->diffs ) {
			return $this->diffs;
		}

		$diffs  = array();
		$before = $this->pages( 'before' );
		$after  = $this->pages( 'after' );

		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $path ) {
			$path = (string) $path;

			if ( ! isset( $before[ $path ] ) || ! isset( $after[ $path ] ) ) {
				$diffs[] = array(
					'path'    => $path,
					'field'   => '@address',
					'before'  => isset( $before[ $path ] ) ? 'recorded' : 'not reached',
					'after'   => isset( $after[ $path ] ) ? 'recorded' : 'not reached',
					'allowed' => ! $this->strict && ! isset( $before[ $path ] ) && in_array( $path, $this->stand_in_listings(), true ) ? 'German listing with stand-ins, now linked' : null,
				);
				continue;
			}

			foreach ( array_unique( array_merge( array_keys( $before[ $path ] ), array_keys( $after[ $path ] ) ) ) as $field ) {
				$field = (string) $field;

				if ( in_array( $field, self::IGNORED, true ) ) {
					continue;
				}

				$old = self::normalised( $field, $before[ $path ][ $field ] ?? null );
				$new = self::normalised( $field, $after[ $path ][ $field ] ?? null );

				if ( $old !== $new ) {
					$diffs[] = array(
						'path'    => $path,
						'field'   => $field,
						'before'  => $old,
						'after'   => $new,
						'allowed' => $this->strict ? null : $this->allowance( $path, $field, $old, $new ),
					);
				}
			}
		}//end foreach

		$old_probe = $this->before['probes']['accept_language_de'] ?? null;
		$new_probe = $this->after['probes']['accept_language_de'] ?? null;

		if ( $old_probe !== $new_probe ) {
			$diffs[] = array(
				'path'    => '/ (Accept-Language: de)',
				'field'   => '@probe',
				'before'  => $old_probe,
				'after'   => $new_probe,
				'allowed' => $this->strict || ! is_array( $old_probe ) || ! is_array( $new_probe ) ? null : $this->allowance( '/', 'probe', $old_probe, $new_probe ),
			);
		}

		$this->diffs = $diffs;

		return $diffs;
	}

	/**
	 * Why a difference is one the move is meant to make, or null.
	 *
	 * @param string $path  Path.
	 * @param string $field Field.
	 * @param mixed  $before_value   Value before.
	 * @param mixed  $after_value   Value after.
	 * @return string|null
	 */
	public function allowance( string $path, string $field, mixed $before_value, mixed $after_value ): ?string {
		switch ( $field ) {
			case 'hreflang':
				if ( is_array( $before_value ) && is_array( $after_value ) && isset( $after_value['x-default'] ) && ! isset( $before_value['x-default'] ) ) {
					$rest = $after_value;
					unset( $rest['x-default'] );

					if ( $rest === $before_value ) {
						return 'x-default added';
					}
				}

				if ( array() === $after_value && $this->is_date_or_author_archive( $path ) ) {
					return 'no hreflang on date and author archives';
				}

				if ( array() === $after_value && $this->quiet_empty_listing( $path ) ) {
					return 'no hreflang on an empty listing kept out of search engines';
				}

				return $this->quiet_stand_in_listing( $path ) ? 'stand-in listing kept out of search engines' : null;
			case 'og_locale_alternate':
				return array() === $before_value && is_array( $after_value ) && array() !== $after_value ? 'og:locale:alternate added' : null;
			case 'lang':
				return is_string( $before_value ) && self::language_tag( $before_value ) === $after_value ? 'language tag from the locale' : null;
			case 'switchers':
				if ( self::with_language_tags( $before_value ) === $after_value ) {
					return 'language tags from the locale';
				}

				return self::with_language_tags( $before_value ) === $this->without_stand_in_links( $after_value ) ? 'links to German listings with stand-ins' : null;
			case 'answers':
				return $before_value === $this->without_stand_in_links( $after_value ) ? 'links to German listings with stand-ins' : null;
			case 'cookies':
				return $this->without_language_cookie( $before_value ) === $after_value ? 'language cookie gone' : null;
			case 'probe':
				$before_value['cookies'] = $this->without_language_cookie( $before_value['cookies'] ?? array() );

				return $before_value === $after_value ? 'language cookie gone' : null;
			case 'title':
			case 'description':
				return self::GERMAN === $path ? 'German home has its own ' . $field : null;
			case 'articles':
			case 'items':
				return $this->only_stand_ins_added( $path, $before_value, $after_value ) ? 'English stand-ins listed' : null;
			case 'child_lists':
				if ( ! is_array( $before_value ) || ! is_array( $after_value ) || count( $before_value ) !== count( $after_value ) ) {
					return null;
				}

				foreach ( $before_value as $index => $list ) {
					if ( $list !== $after_value[ $index ] && ! $this->only_stand_ins_added( $path, $list, $after_value[ $index ], true ) ) {
						return null;
					}
				}

				return 'English stand-ins listed';
			case 'robots':
			case 'canonical':
				return $this->quiet_stand_in_listing( $path ) ? 'stand-in listing kept out of search engines' : null;
			case 'content_links':
				return $this->links_follow_the_language( $path, $before_value, $after_value ) ? 'links in content lead to the page\'s language' : null;
		}//end switch

		return null;
	}

	/**
	 * Whether a page's content links are the same before and after the move
	 * but for links that lead, after it, to the version in the page's own
	 * language of the page they led to (named in that page's hreflang before
	 * the move), with the same query and fragment: SiteChorus leads links in
	 * content to the page's language when it serves a page.
	 *
	 * @param string $path         Path of the page.
	 * @param mixed  $before_value Its content links before.
	 * @param mixed  $after_value  Its content links after.
	 * @return bool
	 */
	public function links_follow_the_language( string $path, mixed $before_value, mixed $after_value ): bool {
		if ( ! is_array( $before_value ) || ! is_array( $after_value ) || count( $before_value ) !== count( $after_value ) ) {
			return false;
		}

		$language = strtolower( substr( (string) ( $this->page( 'after', $path )['lang'] ?? '' ), 0, 2 ) );

		foreach ( array_values( $before_value ) as $index => $link ) {
			$moved = array_values( $after_value )[ $index ];

			if ( $moved === $link ) {
				continue;
			}

			if ( ! is_string( $link ) || ! is_string( $moved ) || '' === $language ) {
				return false;
			}

			$target  = $this->page( 'before', (string) preg_replace( '/[?#].*$/s', '', $link ) );
			$version = null;

			foreach ( is_array( $target['hreflang'] ?? null ) ? $target['hreflang'] : array() as $tag => $address ) {
				if ( strtolower( substr( (string) $tag, 0, 2 ) ) === $language ) {
					$version = (string) $address;
				}
			}

			if ( null === $version || $moved !== $version . (string) preg_replace( '/^[^?#]*/s', '', $link ) ) {
				return false;
			}
		}//end foreach

		return true;
	}

	/**
	 * A recorded value as it is compared: the theme's answers decoded, maps
	 * with their keys in order; switcher entries without the notes only
	 * screen readers read.
	 *
	 * @param string $field Field.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	private static function normalised( string $field, mixed $value ): mixed {
		if ( 'switchers' === $field && is_array( $value ) ) {
			// Notes only screen readers read are the switcher's own accessible label.
			foreach ( $value as $where => $entries ) {
				foreach ( is_array( $entries ) ? $entries : array() as $index => $entry ) {
					unset( $value[ $where ][ $index ]['notes'] );
				}
			}

			return $value;
		}

		if ( 'answers' !== $field || ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $name => $answer ) {
			$decoded        = is_string( $answer ) ? json_decode( $answer, true ) : null;
			$value[ $name ] = self::sorted_maps( null === $decoded && 'null' !== $answer ? $answer : $decoded );
		}

		return $value;
	}

	/**
	 * A value with the keys of every map in it sorted (lists keep their order).
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function sorted_maps( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$value = array_map( array( self::class, 'sorted_maps' ), $value );

		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}

		return $value;
	}

	/**
	 * German listings that, after the move, list only English stand-ins and
	 * listed nothing before or were not linked at all.
	 *
	 * @return list<string>
	 */
	public function stand_in_listings(): array {
		if ( null !== $this->stand_in_listings ) {
			return $this->stand_in_listings;
		}

		$found = array();

		foreach ( $this->pages( 'after' ) as $path => $page ) {
			$path   = (string) $path;
			$before = $this->page( 'before', $path );

			if ( 200 === $page['status'] && is_array( $page['articles'] ?? null ) && array() !== $page['articles'] && ( null === $before || array() === ( $before['articles'] ?? null ) ) && $this->only_stand_ins_added( $path, array(), $page['articles'] ) ) {
				$found[] = $path;
			}
		}

		$this->stand_in_listings = $found;

		return $found;
	}

	/**
	 * A value with every link to a German listing with stand-ins put back
	 * to the German home, where Polylang linked.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function without_stand_in_links( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( array( $this, 'without_stand_in_links' ), $value );
		}

		return is_string( $value ) && in_array( $value, $this->stand_in_listings(), true ) ? self::GERMAN : $value;
	}

	/**
	 * Run check files.
	 *
	 * @param string[] $files Check files.
	 * @phpstan-param list<string> $files
	 * @return array<string,array{items:list<string>,reuse:string,evidence:string,problems:list<string>,allowed:list<string>}>
	 */
	public function run( array $files ): array {
		$results = array();
		$claimed = array();

		foreach ( $files as $file ) {
			$named = require $file;

			foreach ( is_array( $named ) ? $named : array() as $name => $check ) {
				$fields           = array_values( $check['fields'] ?? array() );
				$claimed          = array_merge( $claimed, $fields );
				$results[ $name ] = $this->result( $check, $fields );
			}
		}

		$unclaimed = array();

		foreach ( $this->differences() as $diff ) {
			if ( ! in_array( $diff['field'], $claimed, true ) && null === $diff['allowed'] ) {
				$unclaimed[] = self::sentence( $diff );
			}
		}

		$results['everything-else'] = array(
			'items'    => array( 'all' ),
			'reuse'    => 'http',
			'evidence' => 'Fields no other check compares.',
			'problems' => $unclaimed,
			'allowed'  => array(),
		);

		return $results;
	}

	/**
	 * A check's result.
	 *
	 * @param array<string,mixed> $check  Check.
	 * @param string[]            $fields Fields it compares.
	 * @phpstan-param list<string> $fields
	 * @return array{items:list<string>,reuse:string,evidence:string,problems:list<string>,allowed:list<string>}
	 */
	private function result( array $check, array $fields ): array {
		$problems = array();
		$allowed  = array();
		$compared = 0;

		foreach ( $this->pages( 'before' ) as $path => $page ) {
			foreach ( $fields as $field ) {
				if ( array_key_exists( $field, $page ) ) {
					++$compared;
				}
			}
		}

		foreach ( $this->differences() as $diff ) {
			if ( ! in_array( $diff['field'], $fields, true ) ) {
				continue;
			}

			if ( null === $diff['allowed'] ) {
				$problems[] = self::sentence( $diff );
			} else {
				$allowed[] = $diff['path'] . ' ' . $diff['field'] . ': ' . $diff['allowed'];
			}
		}

		$evidence = sprintf( '%d values compared at %d addresses', $compared, count( $this->pages( 'before' ) ) );

		if ( isset( $check['run'] ) && is_callable( $check['run'] ) ) {
			$more     = (array) ( $check['run'] )( $this );
			$problems = array_merge( $problems, array_values( array_map( 'strval', (array) ( $more['problems'] ?? array() ) ) ) );
			$evidence = trim( $evidence . '; ' . (string) ( $more['evidence'] ?? '' ), '; ' );
		}

		return array(
			'items'    => array_values( array_map( 'strval', (array) ( $check['items'] ?? array() ) ) ),
			'reuse'    => (string) ( $check['reuse'] ?? 'http' ),
			'evidence' => $evidence,
			'problems' => $problems,
			'allowed'  => $allowed,
		);
	}

	/**
	 * A difference as a sentence.
	 *
	 * @param array{path:string,field:string,before:mixed,after:mixed,allowed:string|null} $diff Difference.
	 * @return string
	 */
	public static function sentence( array $diff ): string {
		$show = static function ( mixed $value ): string {
			$text = is_string( $value ) ? $value : (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

			return strlen( $text ) > 300 ? substr( $text, 0, 297 ) . '...' : $text;
		};

		return sprintf( '%s %s: before %s, after %s', $diff['path'], $diff['field'], $show( $diff['before'] ), $show( $diff['after'] ) );
	}

	/**
	 * The language tag of a locale-style tag (`de-DE` gives `de`).
	 *
	 * @param string $tag Tag.
	 * @return string
	 */
	public static function language_tag( string $tag ): string {
		return strtolower( explode( '-', str_replace( '_', '-', $tag ) )[0] );
	}

	/**
	 * Switcher entries with their language attributes as language tags.
	 *
	 * @param mixed $switchers Recorded switchers.
	 * @return mixed
	 */
	private static function with_language_tags( mixed $switchers ): mixed {
		if ( ! is_array( $switchers ) ) {
			return $switchers;
		}

		foreach ( $switchers as $where => $entries ) {
			foreach ( is_array( $entries ) ? $entries : array() as $index => $entry ) {
				foreach ( array( 'hreflang', 'lang' ) as $attribute ) {
					if ( is_string( $entry[ $attribute ] ?? null ) && '' !== $entry[ $attribute ] ) {
						$switchers[ $where ][ $index ][ $attribute ] = self::language_tag( $entry[ $attribute ] );
					}
				}
			}
		}

		return $switchers;
	}

	/**
	 * Cookie names without the language cookie.
	 *
	 * @param mixed $cookies Names.
	 * @return mixed
	 */
	private function without_language_cookie( mixed $cookies ): mixed {
		return is_array( $cookies ) ? array_values( array_diff( $cookies, array( 'pll_language' ) ) ) : $cookies;
	}

	/**
	 * Whether a German listing or feed lists, after the move, what it listed
	 * before plus only posts that are English (stand-ins), each once. A
	 * list with a limit (`$limited`, such as a page builder's latest posts)
	 * may lose its oldest entries to newer stand-ins, never get shorter.
	 *
	 * @param string $path    Path.
	 * @param mixed  $before_value     IDs or paths before.
	 * @param mixed  $after_value     IDs or paths after.
	 * @param bool   $limited Whether the list has a limit.
	 * @return bool
	 */
	public function only_stand_ins_added( string $path, mixed $before_value, mixed $after_value, bool $limited = false ): bool {
		if ( ! str_starts_with( $path, self::GERMAN ) || ! is_array( $before_value ) || ! is_array( $after_value ) ) {
			return false;
		}

		$before_value = array_map( 'strval', $before_value );
		$after_value  = array_map( 'strval', $after_value );

		// A list with a limit may lose its oldest entries to newer stand-ins; it never gets shorter.
		$kept = $limited && count( $after_value ) >= count( $before_value ) ? array_values( array_intersect( $before_value, $after_value ) ) : $before_value;

		if ( count( $after_value ) !== count( array_unique( $after_value ) ) || array() !== array_diff( $kept, $after_value ) ) {
			return false;
		}

		$added = array_diff( $after_value, $before_value );

		foreach ( $added as $id ) {
			if ( 'en' !== ( is_numeric( $id ) ? $this->language_of_post( (int) $id ) : self::language_tag( (string) ( $this->page( 'after', $id )['lang'] ?? '' ) ) ) ) {
				return false;
			}
		}

		return array() !== $added;
	}

	/**
	 * Whether a page is a date or author archive, by its body classes.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public function is_date_or_author_archive( string $path ): bool {
		$types = $this->page( 'after', $path )['types'] ?? array();

		return is_array( $types ) && array() !== array_intersect( array( 'date', 'author' ), $types );
	}

	/**
	 * Whether a German listing lists nothing, before and after the move, and
	 * is kept out of search engines (`noindex`) after it. SiteChorus prints
	 * hreflang only on pages search engines may index; Polylang printed it
	 * there too.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public function quiet_empty_listing( string $path ): bool {
		$old = $this->page( 'before', $path );
		$new = $this->page( 'after', $path );

		return str_starts_with( $path, self::GERMAN ) && null !== $old && null !== $new
			&& array() === ( $old['articles'] ?? null ) && array() === ( $new['articles'] ?? null )
			&& str_contains( (string) ( $new['robots'] ?? '' ), 'noindex' );
	}

	/**
	 * Whether a German listing had no posts of its own before and lists only
	 * English stand-ins after, kept out of search engines (`noindex`).
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public function quiet_stand_in_listing( string $path ): bool {
		$old = $this->page( 'before', $path );
		$new = $this->page( 'after', $path );

		if ( null === $old || null === $new || array() !== ( $old['articles'] ?? null ) || ! is_array( $new['articles'] ?? null ) ) {
			return false;
		}

		return $this->only_stand_ins_added( $path, $old['articles'], $new['articles'] ) && str_contains( (string) ( $new['robots'] ?? '' ), 'noindex' );
	}

	/**
	 * The language of a post as its own page answers after the move
	 * (`<html lang>` as a language tag), or an empty text when it was not
	 * recorded.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function language_of_post( int $post_id ): string {
		foreach ( $this->pages( 'after' ) as $page ) {
			if ( ( $page['post_id'] ?? 0 ) === $post_id && in_array( 'single', $page['types'] ?? array(), true ) ) {
				return self::language_tag( (string) ( $page['lang'] ?? '' ) );
			}
		}

		return '';
	}
}
