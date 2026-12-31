<?php
/**
 * Address checks before content moves between editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_Term;

/**
 * Slugs are unique per edition, so moving a post or term into another
 * edition could put two objects at the same address there without ever
 * running WordPress's slug code. Every operation that changes an object's
 * edition asks this service first; a collision refuses the whole operation
 * with `sitechorus_slug_taken`, lists every conflict, and changes nothing.
 * Published slugs are never renamed.
 *
 * - A post collides with a post of the same type (and, for hierarchical
 *   types, the same parent) with the same slug in the target edition.
 * - A term collides with a term of the same taxonomy (and, for hierarchical
 *   taxonomies, the same parent) with the same slug or name there.
 *
 * Objects moving in the same operation count where they are going, so two
 * of them moving into one edition with the same slug collide too. Trashed
 * posts, auto-drafts and posts without a slug never collide. Neither do
 * site parts and other posts of a type visitors cannot open: they have no
 * address, and get a free slug when they move (`SitePartMoves`).
 *
 * @phpstan-type Move array{item:ContentObject,edition:string}
 * @phpstan-type Conflict array{object:array{kind:string,id:int},slug:string,edition:string,conflicts_with:array{kind:string,id:int}}
 */
final class AddressConflicts {

	/**
	 * Most slugs looked up per query.
	 */
	private const CHUNK = 500;

	/**
	 * Post statuses that never hold an address.
	 */
	public const NO_ADDRESS = array( 'trash', 'auto-draft', 'inherit' );

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Create the checker.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 */
	public function __construct( ?EditionRegistry $registry = null ) {
		$this->registry = $registry ?? new EditionRegistry();
	}

	/**
	 * Refuse a set of moves when any of them would collide.
	 *
	 * @param array $moves Objects and the editions they move to.
	 * @phpstan-param list<Move> $moves
	 * @throws ServiceError When an object would share an address with another in its new edition.
	 */
	public function refuse_collisions( array $moves ): void {
		$conflicts = $this->find( $moves );

		if ( array() === $conflicts ) {
			return;
		}

		$refusal = ServiceError::refused(
			'sitechorus_slug_taken',
			$this->message( $conflicts ),
			array( 'conflicts' => $conflicts )
		);
		throw $refusal;
	}

	/**
	 * Every collision a set of moves would cause.
	 *
	 * @param array $moves Objects and the editions they move to.
	 * @phpstan-param list<Move> $moves
	 * @return list<Conflict>
	 */
	public function find( array $moves ): array {
		if ( ! IndexTable::is_ready() ) {
			return array();
		}

		$moving = array();

		foreach ( $moves as $move ) {
			$moving[ $move['item']->ref->key() ] = true;
		}

		$posts = array();
		$terms = array();

		foreach ( $moves as $move ) {
			if ( $move['item']->ref->is_post() ) {
				$post = get_post( $move['item']->ref->id );

				if ( $post instanceof WP_Post && '' !== $post->post_name && ! in_array( $post->post_status, self::NO_ADDRESS, true ) && ! SitePartMoves::has_no_address( $post->post_type ) ) {
					$posts[ $move['edition'] . '|' . $post->post_type ][] = $post;
				}
			} else {
				$term = get_term( $move['item']->ref->id );

				if ( $term instanceof WP_Term ) {
					$terms[ $move['edition'] . '|' . $term->taxonomy ][] = $term;
				}
			}
		}

		$conflicts = array();

		foreach ( $posts as $key => $group ) {
			list( $edition, $post_type ) = explode( '|', $key, 2 );
			$conflicts                   = array_merge( $conflicts, $this->post_conflicts( $group, $post_type, $edition, $moving ) );
		}

		foreach ( $terms as $key => $group ) {
			list( $edition, $taxonomy ) = explode( '|', $key, 2 );
			$conflicts                  = array_merge( $conflicts, $this->term_conflicts( $group, $taxonomy, $edition, $moving ) );
		}

		return $conflicts;
	}

	/**
	 * Collisions of posts of one type moving into one edition.
	 *
	 * @param array              $posts     Moving posts.
	 * @phpstan-param list<WP_Post> $posts
	 * @param string             $post_type Post type.
	 * @param string             $edition   Target edition.
	 * @param array<string,bool> $moving  Keys of every moving object.
	 * @return list<Conflict>
	 */
	private function post_conflicts( array $posts, string $post_type, string $edition, array $moving ): array {
		global $wpdb;

		$hierarchical = is_post_type_hierarchical( $post_type );
		$names        = array_values( array_unique( array_map( static fn ( WP_Post $post ): string => $post->post_name, $posts ) ) );
		$staying      = array();

		foreach ( array_chunk( $names, self::CHUNK ) as $chunk ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A check before content moves; the placeholder lists are built from counts and their values come in one spread array.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_name, p.post_parent FROM {$wpdb->posts} AS p
					LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
					WHERE p.post_type = %s AND p.post_name IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')
					AND p.post_status NOT IN (' . implode( ', ', array_fill( 0, count( self::NO_ADDRESS ), '%s' ) ) . ')
					AND ( ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) )
					ORDER BY p.ID',
					( new IndexTable() )->name(),
					$post_type,
					...array_merge( $chunk, self::NO_ADDRESS, array( $edition, $this->is_main( $edition ) ) )
				),
				ARRAY_A
			);
			// phpcs:enable

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( ! isset( $moving[ ObjectRef::post( (int) $row['ID'] )->key() ] ) ) {
					$staying[] = array(
						'id'     => (int) $row['ID'],
						'name'   => (string) $row['post_name'],
						'parent' => (int) $row['post_parent'],
					);
				}
			}
		}//end foreach

		$conflicts = array();
		$seen      = array();

		foreach ( $posts as $post ) {
			$parent = $hierarchical ? (int) $post->post_parent : 0;
			$other  = null;

			foreach ( $staying as $row ) {
				if ( $row['name'] === $post->post_name && ( ! $hierarchical || $row['parent'] === $parent ) ) {
					$other = $row['id'];
					break;
				}
			}

			$place = $post->post_name . '|' . $parent;

			if ( null === $other && isset( $seen[ $place ] ) ) {
				$other = $seen[ $place ];
			}

			$seen[ $place ] ??= (int) $post->ID;

			if ( null !== $other ) {
				$conflicts[] = array(
					'object'         => ObjectRef::post( (int) $post->ID )->to_array(),
					'slug'           => $post->post_name,
					'edition'        => $edition,
					'conflicts_with' => ObjectRef::post( $other )->to_array(),
				);
			}
		}//end foreach

		return $conflicts;
	}

	/**
	 * Collisions of terms of one taxonomy moving into one edition.
	 *
	 * @param array              $terms    Moving terms.
	 * @phpstan-param list<WP_Term> $terms
	 * @param string             $taxonomy Taxonomy.
	 * @param string             $edition  Target edition.
	 * @param array<string,bool> $moving   Keys of every moving object.
	 * @return list<Conflict>
	 */
	private function term_conflicts( array $terms, string $taxonomy, string $edition, array $moving ): array {
		global $wpdb;

		$hierarchical = is_taxonomy_hierarchical( $taxonomy );
		$slugs        = array_values( array_unique( array_map( static fn ( WP_Term $term ): string => $term->slug, $terms ) ) );
		$names        = array_values( array_unique( array_map( static fn ( WP_Term $term ): string => $term->name, $terms ) ) );
		$staying      = array();

		foreach ( array_chunk( array_merge( $slugs, $names ), self::CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A check before content moves; $placeholders is built from a count and the values come in one spread array.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.term_id, t.slug, t.name, tt.parent FROM {$wpdb->terms} AS t
					INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = t.term_id
					LEFT JOIN %i AS ei ON ei.object_type = 'term' AND ei.object_id = t.term_id
					WHERE tt.taxonomy = %s AND ( t.slug IN ({$placeholders}) OR t.name IN ({$placeholders}) )
					AND ( ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) )
					ORDER BY t.term_id",
					( new IndexTable() )->name(),
					$taxonomy,
					...array_merge( $chunk, $chunk, array( $edition, $this->is_main( $edition ) ) )
				),
				ARRAY_A
			);
			// phpcs:enable

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( ! isset( $moving[ ObjectRef::term( (int) $row['term_id'] )->key() ] ) ) {
					$staying[ (int) $row['term_id'] ] = array(
						'id'     => (int) $row['term_id'],
						'slug'   => (string) $row['slug'],
						'name'   => (string) $row['name'],
						'parent' => (int) $row['parent'],
					);
				}
			}
		}//end foreach

		$conflicts = array();
		$placed    = array();

		foreach ( $terms as $term ) {
			$candidate = array(
				'id'     => (int) $term->term_id,
				'slug'   => $term->slug,
				'name'   => $term->name,
				'parent' => $hierarchical ? (int) $term->parent : 0,
			);
			$other     = null;

			foreach ( array_merge( array_values( $staying ), $placed ) as $row ) {
				if ( ( ! $hierarchical || $row['parent'] === $candidate['parent'] ) && ( $row['slug'] === $candidate['slug'] || self::same_name( $row['name'], $candidate['name'] ) ) ) {
					$other = $row['id'];
					break;
				}
			}

			$placed[] = $candidate;

			if ( null !== $other ) {
				$conflicts[] = array(
					'object'         => ObjectRef::term( $candidate['id'] )->to_array(),
					'slug'           => $candidate['slug'],
					'edition'        => $edition,
					'conflicts_with' => ObjectRef::term( $other )->to_array(),
				);
			}
		}//end foreach

		return $conflicts;
	}

	/**
	 * Whether two term names are the same for WordPress (case does not matter).
	 *
	 * @param string $first  Name.
	 * @param string $second Name.
	 * @return bool
	 */
	private static function same_name( string $first, string $second ): bool {
		return mb_strtolower( $first ) === mb_strtolower( $second );
	}

	/**
	 * 1 when an edition is the main edition, whose objects may have no index
	 * row yet, else 0, for SQL conditions.
	 *
	 * @param string $edition Edition ID.
	 * @return int
	 */
	private function is_main( string $edition ): int {
		return $this->registry->main()->id === $edition ? 1 : 0;
	}

	/**
	 * The refusal's sentence.
	 *
	 * @param array $conflicts Conflicts.
	 * @phpstan-param non-empty-list<Conflict> $conflicts
	 * @return string
	 */
	private function message( array $conflicts ): string {
		$first   = $conflicts[0];
		$edition = $this->registry->find( $first['edition'] )->name ?? $first['edition'];

		if ( count( $conflicts ) > 1 ) {
			return sprintf(
				/* translators: 1: Number of posts and terms, 2: Language name. */
				_n( '%1$d post or term would share its address with another %2$s one.', '%1$d posts and terms would share their addresses with other %2$s ones.', count( $conflicts ), 'sitechorus' ),
				count( $conflicts ),
				$edition
			);
		}

		$other   = $first['conflicts_with'];
		$address = $this->address( new ObjectRef( $other['kind'], $other['id'] ) );

		if ( ObjectRef::POST === $other['kind'] ) {
			/* translators: 1: Language name, such as "English", 2: Address, such as "/tomatoes/". */
			return sprintf( __( 'Another %1$s post already uses the address %2$s.', 'sitechorus' ), $edition, $address );
		}

		/* translators: 1: Language name, such as "German", 2: Address, such as "/de/category/garden/". */
		return sprintf( __( 'Another %1$s term, at %2$s, already uses this name or address.', 'sitechorus' ), $edition, $address );
	}

	/**
	 * The address of an object, relative to the site.
	 *
	 * @param ObjectRef $ref Object.
	 * @return string
	 */
	private function address( ObjectRef $ref ): string {
		if ( $ref->is_post() ) {
			$link = get_permalink( $ref->id );
		} else {
			$term = get_term( $ref->id );
			$link = $term instanceof WP_Term ? get_term_link( $term ) : '';
		}

		return is_string( $link ) && '' !== $link ? wp_make_link_relative( $link ) : '';
	}
}
