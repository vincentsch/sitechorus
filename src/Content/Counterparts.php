<?php
/**
 * The versions of posts and terms in the other editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Markets\SamePath;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Term;

/**
 * The members of objects' translation groups, for everything that points to
 * an object's versions in other editions: hreflang, the sitemaps'
 * alternates, the switcher and the fallback listings of term archives.
 *
 * One query loads every member of the asked objects' groups, posts and
 * terms together, with what their addresses and search engine rules need,
 * and puts it in WordPress's own caches: posts as full rows with their
 * parent pages, terms as full rows with their parent terms, and the
 * edition relationships of both, so the members' links ask nothing more.
 * Terms also bring their own counts, posts their "Leave out of" marks, and
 * both the editions with another post or term at their path, which the
 * market rule reads. The members are remembered for
 * the request and in the object cache until posts, terms or the index
 * change; a cached answer only fills WordPress's caches for objects they
 * lost.
 *
 * @phpstan-type CounterpartMember array{id:int,edition:string,role:string,status:string|null,own:int|null,term_taxonomy_id:int,parent:int,marks:list<string>,same_path:list<string>}
 */
final class Counterparts {

	/**
	 * Members by site and object key, for this request.
	 *
	 * @var array<string,list<CounterpartMember>>
	 */
	private static array $memo = array();

	/**
	 * Index table.
	 *
	 * @var IndexTable
	 */
	private IndexTable $index;

	/**
	 * Edition taxonomies.
	 *
	 * @var EditionTerms
	 */
	private EditionTerms $terms;

	/**
	 * Create the loader.
	 *
	 * @param IndexTable|null   $index Index table.
	 * @param EditionTerms|null $terms Edition taxonomies.
	 */
	public function __construct( ?IndexTable $index = null, ?EditionTerms $terms = null ) {
		$this->index = $index ?? new IndexTable();
		$this->terms = $terms ?? new EditionTerms();
	}

	/**
	 * Forget what this request loaded.
	 */
	public static function forget(): void {
		self::$memo = array();
	}

	/**
	 * The members of one object's group, the object included: only the
	 * object when it has no group, none when it has no edition yet.
	 *
	 * @param ObjectRef $ref Object.
	 * @return list<CounterpartMember>
	 */
	public function members( ObjectRef $ref ): array {
		return $this->of( array( $ref ) )[ $ref->key() ] ?? array();
	}

	/**
	 * The members of several objects' groups, with at most one query for
	 * the posts and terms among them together. Members carry their
	 * edition, for posts their status (`own` null), for terms their own
	 * count (`status` null) and term taxonomy ID, and their parent's ID.
	 *
	 * @param ObjectRef[] $refs Objects.
	 * @phpstan-param list<ObjectRef> $refs
	 * @return array<string,list<CounterpartMember>> By object key: only the object itself when it has no group; an empty list when it has no index row (no edition yet, or not translatable).
	 */
	public function of( array $refs ): array {
		$found   = array();
		$missing = array();

		foreach ( $refs as $ref ) {
			$memo_key = self::memo_key( $ref );

			if ( isset( self::$memo[ $memo_key ] ) ) {
				$found[ $ref->key() ] = self::$memo[ $memo_key ];
			} else {
				$missing[ $ref->key() ] = $ref;
			}
		}

		if ( array() === $missing ) {
			return $found;
		}

		if ( ! IndexTable::is_ready() ) {
			foreach ( $missing as $key => $ref ) {
				$found[ $key ] = array();
			}

			return $found;
		}

		foreach ( $this->load( array_values( $missing ) ) as $key => $members ) {
			$found[ $key ]                                    = $members;
			self::$memo[ get_current_blog_id() . ':' . $key ] = $members;
		}

		return $found;
	}

	/**
	 * Load the members of objects: from the object cache, else with one
	 * query for the posts and terms among them together.
	 *
	 * @param ObjectRef[] $refs Objects.
	 * @phpstan-param list<ObjectRef> $refs
	 * @return array<string,list<CounterpartMember>>
	 */
	private function load( array $refs ): array {
		$cache_keys = array();
		$compared   = SamePath::cache_key();

		foreach ( $refs as $ref ) {
			$cache_keys[ $ref->key() ] = self::cache_key( $ref ) . $compared;
		}

		$cached  = wp_cache_get_multiple( array_values( $cache_keys ), IndexTable::CACHE_GROUP );
		$found   = array();
		$hits    = array(
			ObjectRef::POST => array(),
			ObjectRef::TERM => array(),
		);
		$to_load = array(
			ObjectRef::POST => array(),
			ObjectRef::TERM => array(),
		);

		foreach ( $refs as $ref ) {
			$entry = self::cached_members( $cached[ $cache_keys[ $ref->key() ] ] ?? false );

			if ( null !== $entry ) {
				$found[ $ref->key() ]              = $entry;
				$hits[ $ref->kind ][ $ref->key() ] = $entry;
			} else {
				$to_load[ $ref->kind ][] = $ref->id;
			}
		}

		foreach ( $hits as $kind => $entries ) {
			if ( array() !== $entries ) {
				$this->refill( $kind, $entries );
			}
		}

		if ( array() === $to_load[ ObjectRef::POST ] && array() === $to_load[ ObjectRef::TERM ] ) {
			return $found;
		}

		$rows   = $this->index->counterparts( $to_load[ ObjectRef::POST ], $to_load[ ObjectRef::TERM ] );
		$loaded = $this->remember( ObjectRef::POST, array_values( array_filter( $rows, static fn ( array $row ): bool => ObjectRef::POST === ( $row['sitechorus_kind'] ?? null ) ) ) )
			+ $this->remember( ObjectRef::TERM, array_values( array_filter( $rows, static fn ( array $row ): bool => ObjectRef::TERM === ( $row['sitechorus_kind'] ?? null ) ) ) );

		foreach ( $to_load as $kind => $ids ) {
			foreach ( $ids as $id ) {
				$key           = $kind . ':' . $id;
				$found[ $key ] = $loaded[ $key ] ?? array();
				wp_cache_set( $cache_keys[ $key ], $found[ $key ], IndexTable::CACHE_GROUP );
			}
		}

		return $found;
	}

	/**
	 * Members read back from the object cache, or null when the entry is
	 * missing or not a list of members.
	 *
	 * @param mixed $entry Cached entry.
	 * @return list<CounterpartMember>|null
	 */
	private static function cached_members( mixed $entry ): ?array {
		if ( ! is_array( $entry ) ) {
			return null;
		}

		$members = array();

		foreach ( $entry as $member ) {
			if ( ! is_array( $member ) || ! is_int( $member['id'] ?? null ) || ! is_string( $member['edition'] ?? null ) ) {
				return null;
			}

			// Entries stored before members carried their role, marks and the editions with another post at their path are loaded again.
			if ( ! is_string( $member['role'] ?? null ) || ! is_array( $member['marks'] ?? null ) || ! is_array( $member['same_path'] ?? null ) ) {
				return null;
			}

			$members[] = array(
				'id'               => $member['id'],
				'edition'          => $member['edition'],
				'role'             => $member['role'],
				'status'           => is_string( $member['status'] ?? null ) ? $member['status'] : null,
				'own'              => is_int( $member['own'] ?? null ) ? $member['own'] : null,
				'term_taxonomy_id' => (int) ( $member['term_taxonomy_id'] ?? 0 ),
				'parent'           => (int) ( $member['parent'] ?? 0 ),
				'marks'            => array_values( array_map( 'strval', $member['marks'] ) ),
				'same_path'        => array_values( array_map( 'strval', $member['same_path'] ) ),
			);
		}//end foreach

		return $members;
	}

	/**
	 * Put the rows of a query into WordPress's caches and group the members
	 * by the object they were asked for.
	 *
	 * @param string                    $kind `post` or `term`.
	 * @param list<array<string,mixed>> $rows Rows from the index table.
	 * @return array<string,list<CounterpartMember>>
	 */
	private function remember( string $kind, array $rows ): array {
		$objects  = array();
		$editions = array();
		$members  = array();

		$columns = array_flip( ObjectRef::POST === $kind ? IndexTable::POST_COLUMNS : IndexTable::TERM_COLUMNS );

		foreach ( $rows as $row ) {
			$id = ObjectRef::POST === $kind ? (int) $row['ID'] : (int) $row['term_id'];

			if ( ! isset( $objects[ $id ] ) ) {
				$fields         = (object) array_intersect_key( $row, $columns );
				$objects[ $id ] = ObjectRef::POST === $kind ? new WP_Post( $fields ) : new WP_Term( $fields );
			}

			$relationship                = ObjectRef::POST === $kind ? $id : (int) $row['term_taxonomy_id'];
			$editions[ $relationship ] ??= array();

			if ( null !== $row['sitechorus_edition_term'] ) {
				$editions[ $relationship ][ (int) $row['sitechorus_edition_term'] ] = (string) $row['sitechorus_edition_slug'];
			}

			if ( 1 !== (int) $row['sitechorus_member'] ) {
				continue;
			}

			$key = $kind . ':' . (int) $row['sitechorus_of'];

			$members[ $key ][ $id ] = array(
				'id'               => $id,
				'edition'          => (string) $row['sitechorus_edition'],
				'role'             => (string) ( $row['sitechorus_role'] ?? '' ),
				'status'           => ObjectRef::POST === $kind ? (string) $row['post_status'] : null,
				'own'              => ObjectRef::TERM === $kind ? max( 0, (int) ( $row['sitechorus_own'] ?? 0 ) ) : null,
				'term_taxonomy_id' => ObjectRef::TERM === $kind ? (int) $row['term_taxonomy_id'] : 0,
				'parent'           => ObjectRef::POST === $kind ? (int) $row['post_parent'] : (int) $row['parent'],
				'marks'            => IndexTable::marks_from( $row['sitechorus_marks'] ?? null ),
				'same_path'        => IndexTable::marks_from( $row['sitechorus_same_path'] ?? null ),
			);
		}//end foreach

		if ( ObjectRef::POST === $kind ) {
			$posts = array_values( array_filter( $objects, static fn ( $item ): bool => $item instanceof WP_Post ) );
			update_post_cache( $posts );
			$this->terms->remember_post_editions( $editions );
		} else {
			update_term_cache( array_values( array_filter( $objects, static fn ( $item ): bool => $item instanceof WP_Term ) ) );
			$this->terms->remember_term_editions( $editions );
		}

		$grouped = array();

		foreach ( $members as $key => $by_id ) {
			ksort( $by_id );
			$grouped[ $key ] = array_values( $by_id );
		}

		return $grouped;
	}

	/**
	 * Fill WordPress's caches for members (and their parents) a cached
	 * answer names but WordPress's caches lost; nothing is asked when they
	 * are all there.
	 *
	 * @param string                                $kind  `post` or `term`.
	 * @param array<string,list<CounterpartMember>> $found Members by object key.
	 */
	private function refill( string $kind, array $found ): void {
		$ids           = array();
		$relationships = array();

		foreach ( $found as $members ) {
			foreach ( $members as $member ) {
				$ids[ $member['id'] ] = $member['id'];

				if ( $member['parent'] > 0 ) {
					$ids[ $member['parent'] ] = $member['parent'];
				}

				$relationships[] = ObjectRef::POST === $kind ? $member['id'] : $member['term_taxonomy_id'];
			}
		}

		if ( array() === $ids ) {
			return;
		}

		if ( ObjectRef::POST === $kind ) {
			_prime_post_caches( array_values( $ids ), false, false );
			$this->terms->prime_relationships( EditionTerms::POST_TAXONOMY, $relationships );
		} else {
			_prime_term_caches( array_values( $ids ), false );
			$this->terms->prime_relationships( EditionTerms::TERM_TAXONOMY, $relationships );
		}
	}

	/**
	 * The member of a group in an edition, or null.
	 *
	 * @param array[] $members Members.
	 * @phpstan-param list<CounterpartMember> $members
	 * @param string  $edition Edition ID.
	 * @return CounterpartMember|null
	 */
	public static function in_edition( array $members, string $edition ): ?array {
		foreach ( $members as $member ) {
			if ( $member['edition'] === $edition ) {
				return $member;
			}
		}

		return null;
	}

	/**
	 * Memo key of an object on the current site.
	 *
	 * @param ObjectRef $ref Object.
	 * @return string
	 */
	private static function memo_key( ObjectRef $ref ): string {
		return get_current_blog_id() . ':' . $ref->key();
	}

	/**
	 * Object cache key of an object's members.
	 *
	 * @param ObjectRef $ref Object.
	 * @return string
	 */
	private static function cache_key( ObjectRef $ref ): string {
		return 'counterparts:' . $ref->key() . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' );
	}
}
