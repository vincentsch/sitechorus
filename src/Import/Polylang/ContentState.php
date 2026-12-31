<?php
/**
 * What SiteChorus holds now for posts and terms, read in bulk.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use wpdb;

/**
 * Every object's SiteChorus edition (from the edition taxonomies) and
 * group (from the group meta), read with four queries, so the importer
 * compares Polylang's data with SiteChorus's without loading objects one
 * by one.
 */
final class ContentState {

	/**
	 * Editions by kind and object ID.
	 *
	 * @var array<string,array<int,string>>
	 */
	private array $editions = array(
		'post' => array(),
		'term' => array(),
	);

	/**
	 * Every language term's edition by kind and object ID, for the objects
	 * that have more than one.
	 *
	 * @var array<string,array<int,list<string>>>
	 */
	private array $all_editions = array(
		'post' => array(),
		'term' => array(),
	);

	/**
	 * Groups by kind and object ID.
	 *
	 * @var array<string,array<int,string>>
	 */
	private array $groups = array(
		'post' => array(),
		'term' => array(),
	);

	/**
	 * Members by kind and group.
	 *
	 * @var array<string,array<string,list<int>>>
	 */
	private array $members = array(
		'post' => array(),
		'term' => array(),
	);

	/**
	 * Read the state.
	 *
	 * @param wpdb|null $db Database connection.
	 */
	public function __construct( ?wpdb $db = null ) {
		global $wpdb;

		$db = $db ?? $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk read of every post's edition for the import.
		$posts = $db->get_results( $db->prepare( 'SELECT tr.object_id, t.slug FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s', $db->term_relationships, $db->term_taxonomy, $db->terms, EditionTerms::POST_TAXONOMY ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk read of every term's edition; the object is the term's term taxonomy ID.
		$terms = $db->get_results( $db->prepare( 'SELECT own.term_id, t.slug FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id INNER JOIN %i AS own ON own.term_taxonomy_id = tr.object_id WHERE tt.taxonomy = %s', $db->term_relationships, $db->term_taxonomy, $db->terms, $db->term_taxonomy, EditionTerms::TERM_TAXONOMY ), ARRAY_A );

		foreach ( is_array( $posts ) ? $posts : array() as $row ) {
			$this->remember_edition( 'post', (int) $row['object_id'], (string) $row['slug'] );
		}

		foreach ( is_array( $terms ) ? $terms : array() as $row ) {
			$this->remember_edition( 'term', (int) $row['term_id'], (string) $row['slug'] );
		}

		foreach ( array(
			'post' => array( $db->postmeta, 'post_id' ),
			'term' => array( $db->termmeta, 'term_id' ),
		) as $kind => $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk read of every group membership for the import.
			$rows = $db->get_results( $db->prepare( 'SELECT %i AS object_id, meta_value FROM %i WHERE meta_key = %s ORDER BY 1', $table[1], $table[0], GroupMeta::GROUP ), ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$group = (string) $row['meta_value'];

				if ( '' === $group ) {
					continue;
				}

				$this->groups[ $kind ][ (int) $row['object_id'] ] = $group;
				$this->members[ $kind ][ $group ][]               = (int) $row['object_id'];
			}
		}
	}

	/**
	 * Keep an object's edition. An object that was given two language terms
	 * (two requests wrote at the same moment) counts as the one the site
	 * reads, the first in alphabetical order as in EditionTerms::edition_of(),
	 * so the import and its verification never see another language than
	 * visitors do; every one of its languages is kept too, so the
	 * verification reports it and the import leaves it one.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @param string $slug Edition ID.
	 */
	private function remember_edition( string $kind, int $id, string $slug ): void {
		$known = $this->editions[ $kind ][ $id ] ?? null;

		if ( null !== $known && $known !== $slug ) {
			$all = array_values( array_unique( array_merge( $this->all_editions[ $kind ][ $id ] ?? array( $known ), array( $slug ) ) ) );
			sort( $all );
			$this->all_editions[ $kind ][ $id ] = $all;
		}

		if ( null === $known || strcmp( $slug, $known ) < 0 ) {
			$this->editions[ $kind ][ $id ] = $slug;
		}
	}

	/**
	 * An object's edition, or null when it has none yet.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @return string|null
	 */
	public function edition( string $kind, int $id ): ?string {
		return $this->editions[ $kind ][ $id ] ?? null;
	}

	/**
	 * Every edition an object has a language term of, in alphabetical
	 * order: one, none, or more when two requests gave it one each.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @return list<string>
	 */
	public function editions( string $kind, int $id ): array {
		if ( isset( $this->all_editions[ $kind ][ $id ] ) ) {
			return $this->all_editions[ $kind ][ $id ];
		}

		return isset( $this->editions[ $kind ][ $id ] ) ? array( $this->editions[ $kind ][ $id ] ) : array();
	}

	/**
	 * The objects with more than one language term, posts first, each kind
	 * in ID order: what the import's verification reports and the parity
	 * checks expect none of.
	 *
	 * @return list<array{kind:string,id:int,editions:list<string>}>
	 */
	public function with_two_languages(): array {
		$found = array();

		foreach ( $this->all_editions as $kind => $objects ) {
			ksort( $objects );

			foreach ( $objects as $id => $editions ) {
				$found[] = array(
					'kind'     => $kind,
					'id'       => $id,
					'editions' => $editions,
				);
			}
		}

		return $found;
	}

	/**
	 * An object's group when it has other members, else null.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @return string|null
	 */
	public function group( string $kind, int $id ): ?string {
		$group = $this->groups[ $kind ][ $id ] ?? null;

		return null !== $group && count( $this->members[ $kind ][ $group ] ?? array() ) > 1 ? $group : null;
	}

	/**
	 * Members of a group.
	 *
	 * @param string $kind  `post` or `term`.
	 * @param string $group Group ID.
	 * @return list<int>
	 */
	public function members( string $kind, string $group ): array {
		return $this->members[ $kind ][ $group ] ?? array();
	}
}
