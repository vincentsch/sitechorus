<?php
/**
 * Validates translated address bases.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Settings;

use SiteChorus\Editions\EditionValidator;

/**
 * Checks a change of the `bases` setting and works out the earlier values
 * that keep redirecting (`bases_previous`). A change replaces the whole
 * entry of each edition it names; editions it does not name keep theirs.
 * Every problem is collected with its field, so a request learns about all
 * of them at once.
 *
 * - Keys are non-main edition IDs; the main edition always uses WordPress's
 *   own permalink settings.
 * - Each entry may have `taxonomies` and `post_types` (by name, for every
 *   translatable one with a rewrite base) and `author`, `search`, `page`
 *   and `front` (the fixed start of the permalink structure).
 * - A value is one or more lowercase slug segments joined by slashes, at
 *   most 100 characters. An empty value, or the main base itself, means
 *   "the same as the main edition".
 * - Within one edition no two parts have the same address: their full
 *   paths are compared, the front included (`topic/author` for the author
 *   base under a translated front), also counting the main bases of the
 *   parts it does not translate. The front claims the main front as well,
 *   whose addresses keep redirecting. No base starts with an edition
 *   prefix or a word WordPress reserves for its own addresses.
 * - When a base changes, its previous value is kept (at most five, newest
 *   first) unless something in that edition now has that address.
 *
 * @phpstan-import-type EditionBases from Settings
 * @phpstan-import-type PreviousBases from Settings
 * @phpstan-type Problem array{code:string,field:string,message:string}
 */
final class BasesInput {

	/**
	 * Longest base, in characters.
	 */
	public const MAX_LENGTH = 100;

	/**
	 * Problems found.
	 *
	 * @var list<Problem>
	 */
	private array $problems = array();

	/**
	 * Create the checker.
	 *
	 * @param string                     $main        Main edition ID.
	 * @param array                      $editions    Every edition ID.
	 * @param array                      $prefixes    Prefixes editions use now.
	 * @param array<string,list<string>> $main_bases  Main bases by settings key (`taxonomies.category`, `author`, ..., `front`).
	 * @param array<string,string>       $base_fronts What stands in front of each main base in its address, by settings key (`thema/` when WordPress puts the front in front of it).
	 * @phpstan-param list<string> $editions
	 * @phpstan-param list<string> $prefixes
	 */
	public function __construct(
		private readonly string $main,
		private readonly array $editions,
		private readonly array $prefixes,
		private readonly array $main_bases,
		private readonly array $base_fronts = array()
	) {
	}

	/**
	 * Problems found by the checks.
	 *
	 * @return list<Problem>
	 */
	public function problems(): array {
		return $this->problems;
	}

	/**
	 * The new bases and earlier bases after a change.
	 *
	 * @param mixed                       $value    Input for `bases`.
	 * @param array<string,EditionBases>  $bases    Current bases.
	 * @param array<string,PreviousBases> $previous Current earlier bases.
	 * @return array{0:array<string,EditionBases>,1:array<string,PreviousBases>}
	 */
	public function apply( mixed $value, array $bases, array $previous ): array {
		if ( ! is_array( $value ) || ( array_is_list( $value ) && array() !== $value ) ) {
			$this->problem( 'bases', __( 'The bases must be an object with an entry per language ID.', 'sitechorus' ) );
			return array( $bases, $previous );
		}

		foreach ( $value as $edition => $entry ) {
			$edition = (string) $edition;
			$field   = 'bases.' . $edition;

			if ( ! in_array( $edition, $this->editions, true ) ) {
				/* translators: %s: Language ID. */
				$this->problem( $field, sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $edition ) );
				continue;
			}

			if ( $edition === $this->main ) {
				$this->problem( $field, __( 'The main language always uses the permalink settings of WordPress. Translate the bases of the other languages.', 'sitechorus' ) );
				continue;
			}

			$flat = $this->entry( $entry, $field );

			if ( null === $flat ) {
				continue;
			}

			$old = self::flatten( $bases[ $edition ] ?? array() );

			$bases[ $edition ]    = self::unflatten( $flat );
			$previous[ $edition ] = $this->previous( $old, $flat, self::flatten_previous( $previous[ $edition ] ?? array() ) );

			if ( array() === $bases[ $edition ] ) {
				unset( $bases[ $edition ] );
			}

			if ( array() === $previous[ $edition ] ) {
				unset( $previous[ $edition ] );
			}
		}//end foreach

		return array( $bases, $previous );
	}

	/**
	 * An edition's entry as values by settings key, or null when it is invalid.
	 *
	 * @param mixed  $entry Input.
	 * @param string $field Field path.
	 * @return array<string,string>|null
	 */
	private function entry( mixed $entry, string $field ): ?array {
		if ( null === $entry ) {
			return array();
		}

		if ( ! is_array( $entry ) || ( array_is_list( $entry ) && array() !== $entry ) ) {
			$this->problem( $field, __( 'Each language\'s bases must be an object.', 'sitechorus' ) );
			return null;
		}

		$before = count( $this->problems );
		$flat   = array();

		foreach ( $entry as $group => $value ) {
			$group = (string) $group;

			if ( in_array( $group, Settings::TYPE_BASES, true ) ) {
				if ( null === $value ) {
					continue;
				}

				if ( ! is_array( $value ) || ( array_is_list( $value ) && array() !== $value ) ) {
					$this->problem( $field . '.' . $group, __( 'List the bases by name, as an object.', 'sitechorus' ) );
					continue;
				}

				foreach ( $value as $name => $base ) {
					$key = $group . '.' . $name;

					if ( ! isset( $this->main_bases[ $key ] ) ) {
						$this->problem(
							$field . '.' . $key,
							'taxonomies' === $group
								/* translators: %s: Taxonomy name. */
								? sprintf( __( '"%s" is not a translated taxonomy with its own address base.', 'sitechorus' ), (string) $name )
								/* translators: %s: Post type name. */
								: sprintf( __( '"%s" is not a translated post type with its own address base or archive.', 'sitechorus' ), (string) $name )
						);
						continue;
					}

					$this->value( $base, $key, $field, $flat );
				}
			} elseif ( in_array( $group, Settings::SINGLE_BASES, true ) ) {
				$this->value( $value, $group, $field, $flat );
			} else {
				/* translators: %s: Field name. */
				$this->problem( $field . '.' . $group, sprintf( __( 'Bases have no field called "%s". Use taxonomies, post_types, author, search, page or front.', 'sitechorus' ), $group ) );
			}//end if
		}//end foreach

		$this->check_unique( $flat, $field );

		return count( $this->problems ) === $before ? $flat : null;
	}

	/**
	 * Check one base and add it when it is set.
	 *
	 * @param mixed                $value Input.
	 * @param string               $key   Settings key.
	 * @param string               $field Field path of the edition.
	 * @param array<string,string> $flat  Values so far, by key.
	 */
	private function value( mixed $value, string $key, string $field, array &$flat ): void {
		if ( null === $value || '' === $value ) {
			return;
		}

		$path = $field . '.' . $key;

		if ( ! is_string( $value ) ) {
			$this->problem( $path, __( 'A base must be text, or empty for the same base as the main language.', 'sitechorus' ) );
			return;
		}

		$value = trim( $value, '/' );

		if ( ! self::is_slug_path( $value ) ) {
			/* translators: %d: Most characters allowed. */
			$this->problem( $path, sprintf( __( 'A base must be lowercase words with hyphens, like "kategorie", optionally with slashes between them, and at most %d characters.', 'sitechorus' ), self::MAX_LENGTH ) );
			return;
		}

		$first = explode( '/', $value )[0];

		if ( EditionValidator::is_reserved_address_word( $first ) ) {
			/* translators: %s: Base. */
			$this->problem( $path, sprintf( __( 'WordPress uses "%s" in its own addresses. Choose another base.', 'sitechorus' ), $first ) );
			return;
		}

		if ( in_array( $first, $this->prefixes, true ) ) {
			/* translators: %s: Base. */
			$this->problem( $path, sprintf( __( 'A language uses "%s" as its prefix. Choose another base.', 'sitechorus' ), $first ) );
			return;
		}

		if ( in_array( $value, $this->main_bases[ $key ] ?? array(), true ) ) {
			// The main base itself: the same as no translation.
			return;
		}

		$flat[ $key ] = $value;
	}

	/**
	 * Refuse two parts with the same address within an edition: their full
	 * paths are compared, the front included, counting the main bases of
	 * the parts it does not translate. So no base can take the front's
	 * address (the search word `thema` under `/thema/%postname%/` would catch
	 * every post), and a translated front never equals another part's.
	 *
	 * @param array<string,string> $flat  Translated values by key.
	 * @param string               $field Field path of the edition.
	 */
	private function check_unique( array $flat, string $field ): void {
		$used = $this->addresses( $flat );

		foreach ( $flat as $key => $value ) {
			// The front's own main path is its address in the main language, never another part's.
			$own = 'front' === $key ? array( $value ) : $this->paths_of( $key, array( $value ), $flat );

			foreach ( $own as $path ) {
				$others = array_values( array_diff( $used[ $path ] ?? array(), array( $key ) ) );

				if ( array() !== $others ) {
					/* translators: 1: Base, 2: Settings key of the other base, such as "taxonomies.post_tag". */
					$this->problem( $field . '.' . $key, sprintf( __( 'The base "%1$s" is already used by %2$s in this language. Every base must be different.', 'sitechorus' ), $value, $others[0] ) );
					break;
				}
			}
		}
	}

	/**
	 * Which parts each address of an edition belongs to after a change, by
	 * full path: every part with its translated value or its main bases,
	 * and the front with its translation and its main path, whose addresses
	 * keep redirecting.
	 *
	 * @param array<string,string> $flat Translated values by key.
	 * @return array<string,list<string>>
	 */
	private function addresses( array $flat ): array {
		$used = array();

		foreach ( $this->main_bases as $key => $mains ) {
			if ( 'front' === $key ) {
				foreach ( array_unique( array_merge( isset( $flat['front'] ) && array() !== $mains ? array( $flat['front'] ) : array(), $mains ) ) as $path ) {
					$used[ $path ][] = $key;
				}

				continue;
			}

			foreach ( $this->paths_of( $key, isset( $flat[ $key ] ) ? array( $flat[ $key ] ) : $mains, $flat ) as $path ) {
				$used[ $path ][] = $key;
			}
		}

		return $used;
	}

	/**
	 * The full paths of a part with some of its words in an edition: what
	 * stands in front of the part's base, with the edition's front in place
	 * of the main front, then the word.
	 *
	 * @param string               $key   Settings key.
	 * @param array                $words Words of the part.
	 * @phpstan-param list<string> $words
	 * @param array<string,string> $flat  Translated values by key, for the edition's front.
	 * @return list<string>
	 */
	private function paths_of( string $key, array $words, array $flat ): array {
		$main_front = $this->main_bases['front'][0] ?? '';
		$before     = $this->base_fronts[ $key ] ?? '';

		if ( '' !== $main_front && isset( $flat['front'] ) && str_starts_with( $before, $main_front . '/' ) ) {
			$before = $flat['front'] . substr( $before, strlen( $main_front ) );
		}

		return array_values( array_unique( array_map( static fn ( string $word ): string => $before . $word, $words ) ) );
	}

	/**
	 * Earlier values after a change: the old value goes first, the new one is
	 * no longer earlier, and values whose address something in the edition
	 * now has are dropped.
	 *
	 * @param array<string,string>       $old      Old values by key.
	 * @param array<string,string>       $current  New values by key.
	 * @param array<string,list<string>> $previous Earlier values by key.
	 * @return PreviousBases
	 */
	private function previous( array $old, array $current, array $previous ): array {
		$used = $this->addresses( $current );

		$keys = array_unique( array_merge( array_keys( $old ), array_keys( $previous ) ) );
		$flat = array();

		foreach ( $keys as $key ) {
			$values = $previous[ $key ] ?? array();
			$before = $old[ $key ] ?? '';

			if ( '' !== $before && ( $current[ $key ] ?? '' ) !== $before ) {
				array_unshift( $values, $before );
			}

			$values = array_values(
				array_filter(
					array_unique( $values ),
					fn ( string $value ): bool => ! isset( $used[ 'front' === $key ? $value : ( $this->paths_of( $key, array( $value ), $current )[0] ?? $value ) ] ) && ! in_array( explode( '/', $value )[0], $this->prefixes, true )
				)
			);

			if ( array() !== $values ) {
				$flat[ $key ] = array_slice( $values, 0, Settings::PREVIOUS_BASES_LIMIT );
			}
		}

		return self::unflatten_previous( $flat );
	}

	/**
	 * Whether a value is slug segments joined by slashes.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function is_slug_path( string $value ): bool {
		if ( '' === $value || strlen( $value ) > self::MAX_LENGTH || strtolower( $value ) !== $value ) {
			return false;
		}

		foreach ( explode( '/', $value ) as $segment ) {
			if ( '' === $segment || sanitize_title( $segment ) !== $segment ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Bases by settings key.
	 *
	 * @param array $entry Bases of an edition.
	 * @phpstan-param EditionBases $entry
	 * @return array<string,string>
	 */
	public static function flatten( array $entry ): array {
		$flat = array();

		foreach ( Settings::TYPE_BASES as $group ) {
			foreach ( $entry[ $group ] ?? array() as $name => $value ) {
				$flat[ $group . '.' . $name ] = $value;
			}
		}

		foreach ( Settings::SINGLE_BASES as $key ) {
			if ( isset( $entry[ $key ] ) ) {
				$flat[ $key ] = $entry[ $key ];
			}
		}

		return $flat;
	}

	/**
	 * Earlier bases by settings key.
	 *
	 * @param array $entry Earlier bases of an edition.
	 * @phpstan-param PreviousBases $entry
	 * @return array<string,list<string>>
	 */
	private static function flatten_previous( array $entry ): array {
		$flat = array();

		foreach ( Settings::TYPE_BASES as $group ) {
			foreach ( $entry[ $group ] ?? array() as $name => $values ) {
				$flat[ $group . '.' . $name ] = $values;
			}
		}

		foreach ( Settings::SINGLE_BASES as $key ) {
			if ( isset( $entry[ $key ] ) ) {
				$flat[ $key ] = $entry[ $key ];
			}
		}

		return $flat;
	}

	/**
	 * Bases of an edition from values by settings key.
	 *
	 * @param array<string,string> $flat Values by key.
	 * @return EditionBases
	 */
	private static function unflatten( array $flat ): array {
		$groups = array();
		$single = array();

		foreach ( $flat as $key => $value ) {
			$parts = explode( '.', $key, 2 );

			if ( isset( $parts[1] ) ) {
				$groups[ $parts[0] ][ $parts[1] ] = $value;
			} else {
				$single[ $key ] = $value;
			}
		}

		$entry = $groups + $single;

		/**
		 * Rebuilt from checked values.
		 *
		 * @var EditionBases $entry
		 */
		return $entry;
	}

	/**
	 * Earlier bases of an edition from values by settings key.
	 *
	 * @param array<string,list<string>> $flat Values by key.
	 * @return PreviousBases
	 */
	private static function unflatten_previous( array $flat ): array {
		$groups = array();
		$single = array();

		foreach ( $flat as $key => $values ) {
			$parts = explode( '.', $key, 2 );

			if ( isset( $parts[1] ) ) {
				$groups[ $parts[0] ][ $parts[1] ] = $values;
			} else {
				$single[ $key ] = $values;
			}
		}

		$entry = $groups + $single;

		/**
		 * Rebuilt from checked values.
		 *
		 * @var PreviousBases $entry
		 */
		return $entry;
	}

	/**
	 * Record a problem.
	 *
	 * @param string $field   Field path.
	 * @param string $message Plain sentence.
	 */
	private function problem( string $field, string $message ): void {
		$this->problems[] = array(
			'code'    => 'sitechorus_invalid_setting',
			'field'   => $field,
			'message' => $message,
		);
	}
}
