<?php
/**
 * How many images need texts in each language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Media;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use wpdb;

/**
 * Counts per language the images whose own texts the site's published
 * content shows, by the rule runs follow: for an original (or an unlinked
 * post) without a translation in that language, the images the original
 * shows; for one with a translation, the images both show. Originals left
 * untranslated there on purpose are left out, as runs leave them out.
 * `missing` are those of them that lack, in that language, a text the main
 * language has (`MediaParts::to_fill()`).
 *
 * Reads the lists cached with the word counts (`_sitechorus_images`), so a
 * post the background count has not reached yet adds no image until it
 * has. Images are counted, not their words.
 */
final class MediaCoverage {

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Index table.
	 *
	 * @var IndexTable
	 */
	private IndexTable $index;

	/**
	 * Published content with its images, read once per instance.
	 *
	 * @var list<array{id:int,type:string,edition:string,group:string,role:string,images:list<int>}>|null
	 */
	private ?array $posts = null;

	/**
	 * The posts marked as left untranslated, by post ID, read once per
	 * instance: the Overview counts every language with one instance.
	 *
	 * @var array<int,list<string>>|null
	 */
	private ?array $marks = null;

	/**
	 * Create the counter.
	 *
	 * @param EditionRegistry|null   $registry Editions.
	 * @param TranslatableTypes|null $types    Translatable types.
	 * @param IndexTable|null        $index    Index table.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?TranslatableTypes $types = null, ?IndexTable $index = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->types    = $types ?? new TranslatableTypes();
		$this->index    = $index ?? new IndexTable();
	}

	/**
	 * The images counted in an edition and those that miss a text there.
	 *
	 * @param string $edition Edition ID, not the main one.
	 * @return array{images:list<int>,missing:list<int>}
	 */
	public function of( string $edition ): array {
		$images = $this->images( $edition );

		if ( array() === $images ) {
			return array(
				'images'  => array(),
				'missing' => array(),
			);
		}

		_prime_post_caches( $images, false, true );

		$missing = array();

		foreach ( $images as $id ) {
			$attachment = get_post( $id );

			if ( $attachment instanceof WP_Post && array() !== MediaParts::to_fill( $attachment, $edition ) ) {
				$missing[] = $id;
			}
		}

		return array(
			'images'  => $images,
			'missing' => $missing,
		);
	}

	/**
	 * The images the published content shows in an edition, by the run's
	 * rule, each once.
	 *
	 * @param string $edition Edition ID.
	 * @return list<int>
	 */
	public function images( string $edition ): array {
		$posts   = $this->posts();
		$members = array();

		foreach ( $posts as $post ) {
			if ( '' !== $post['group'] ) {
				$members[ $post['group'] ][ $post['edition'] ] = $post;
			}
		}

		$marks  = $this->marks ??= LeftUntranslated::marks( ObjectRef::POST );
		$kept   = LeftUntranslated::kept_types( $this->types->settings() )[ ObjectRef::POST ];
		$images = array();

		foreach ( $posts as $post ) {
			// Sources are originals and unlinked posts of other editions; a translation is reached through its original.
			if ( $post['edition'] === $edition || ( '' !== $post['group'] && GroupMeta::ROLE_ORIGINAL !== $post['role'] ) ) {
				continue;
			}

			$member = '' === $post['group'] ? null : ( $members[ $post['group'] ][ $edition ] ?? null );

			if ( null === $member && ( GroupMeta::ROLE_MARKET_ONLY === $post['role'] || in_array( $edition, $marks[ $post['id'] ] ?? array(), true ) || in_array( $post['type'], $kept, true ) ) ) {
				continue;
			}

			$shown = null === $member ? $post['images'] : array_values( array_intersect( $post['images'], $member['images'] ) );

			foreach ( $shown as $id ) {
				$images[ $id ] = true;
			}
		}//end foreach

		return array_keys( $images );
	}

	/**
	 * Published posts that count as content, with their edition, group,
	 * role and cached images.
	 *
	 * @return list<array{id:int,type:string,edition:string,group:string,role:string,images:list<int>}>
	 */
	private function posts(): array {
		if ( null !== $this->posts ) {
			return $this->posts;
		}

		global $wpdb;

		$types = array_values( array_filter( $this->types->post_types(), array( TranslatableTypes::class, 'counts_as_content' ) ) );

		if ( array() === $types || ! $wpdb instanceof wpdb ) {
			$this->posts = array();

			return $this->posts;
		}

		$sql = $wpdb->prepare(
			"SELECT p.ID AS id, p.post_type AS type, COALESCE(i.edition, %s) AS edition, COALESCE(i.group_id, '') AS group_id, COALESCE(i.role, '') AS role, m.meta_value AS images FROM %i AS p LEFT JOIN %i AS i ON i.object_type = 'post' AND i.object_id = p.ID INNER JOIN %i AS m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_status = 'publish' AND p.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY p.ID',
			array_merge( array( $this->registry->main()->id, $wpdb->posts, $this->index->name(), $wpdb->postmeta, MediaReferences::META ), $types )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared just above; reads the cached lists in one query.
		$rows        = $wpdb->get_results( (string) $sql, ARRAY_A );
		$this->posts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$images = MediaReferences::from_meta( maybe_unserialize( (string) $row['images'] ) );

			$this->posts[] = array(
				'id'      => (int) $row['id'],
				'type'    => (string) $row['type'],
				'edition' => (string) $row['edition'],
				'group'   => (string) $row['group_id'],
				'role'    => (string) $row['role'],
				'images'  => $images ?? array(),
			);
		}

		return $this->posts;
	}
}
