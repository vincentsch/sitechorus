<?php
/**
 * The database reads of the export.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Export;

use Generator;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Support\ServiceError;

/**
 * Reads posts, terms, menus and images for the export with direct queries
 * of only the columns it writes, at most `BATCH` objects per query, so the
 * number of queries grows with the number of batches and not with the number
 * of posts. WordPress's caches are not filled: that would load whole rows,
 * with the content and every meta value, and keep them for the rest of the
 * request. Between batches it keeps only the slugs and parents it read,
 * which the paths need.
 *
 * Everything comes from what is stored with the objects (their meta and
 * their edition's term), never from the `sitechorus_index` table, so an
 * export is right while the index is being rebuilt.
 *
 * A query the database does not answer ends the export
 * (`sitechorus_export_failed`): a copy that misses a part without saying so
 * would be worse than none.
 *
 * A post in the trash is read with the slug it had before (WordPress keeps
 * it in `_wp_desired_post_slug` and adds `__trashed` to the stored one), so
 * its path, and the paths below it, are the ones it gets back when it is
 * restored. A term that two taxonomies share (possible on sites that never
 * split them, from before WordPress 4.2) is read once, with its oldest
 * taxonomy.
 *
 * @phpstan-type ObjectRow array{id:int,type:string,guid:string|null,path:string|null,status:string|null,edition:string|null,group:string|null,role:string|null,source_id:int|null,origin:string|null,left_untranslated:list<string>,not_in_market:list<string>,equivalents:array<string,int>}
 * @phpstan-type Found array{id:int,type:string,guid:string|null,path:string|null,status:string|null}
 * @phpstan-type Row array<string,string|null>
 */
final class ExportReader {

	/**
	 * Most objects per query.
	 */
	public const BATCH = 500;

	/**
	 * The meta keys the export reads from posts and terms.
	 */
	public const META_KEYS = array( GroupMeta::GROUP, GroupMeta::ROLE, GroupMeta::SOURCE_ID, GroupMeta::ORIGIN, GroupMeta::LEFT_UNTRANSLATED, GroupMeta::NOT_IN_MARKET, GroupMeta::EQUIVALENTS );

	/**
	 * Where WordPress keeps the slug of a post in the trash.
	 */
	private const DESIRED_SLUG = '_wp_desired_post_slug';

	/**
	 * The column of a post's slug before it went to the trash, for a query
	 * of the posts `p` that takes the postmeta table and `DESIRED_SLUG`
	 * first.
	 */
	private const DESIRED_SLUG_COLUMN = '( SELECT d.meta_value FROM %i AS d WHERE d.post_id = p.ID AND d.meta_key = %s ORDER BY d.meta_id LIMIT 1 ) AS desired_slug';

	/**
	 * The join of a term `t` with one of its taxonomies `tt`, the oldest,
	 * for a query that takes the term taxonomy table for it.
	 */
	private const ONE_TAXONOMY = 'tt.term_taxonomy_id = ( SELECT MIN( o.term_taxonomy_id ) FROM %i AS o WHERE o.term_id = t.term_id )';

	/**
	 * The kind whose slugs and parents are kept: `post` or `term`.
	 *
	 * @var string
	 */
	private string $kind = '';

	/**
	 * Slugs read so far for the kind being read, by object ID.
	 *
	 * @var array<int,string>
	 */
	private array $slugs = array();

	/**
	 * Parent IDs read so far for the kind being read, by object ID, 0 for none.
	 *
	 * @var array<int,int>
	 */
	private array $parents = array();

	/**
	 * Every post or term that is in a translation group, left untranslated
	 * on purpose or has equivalents, and every post that is left out of a
	 * market language or kept only in its own language, in ID order.
	 *
	 * @param string $kind `post` or `term`.
	 * @return Generator<int,ObjectRow>
	 * @throws ServiceError When the database does not answer.
	 */
	public function objects( string $kind ): Generator {
		$post  = ObjectRef::POST === $kind;
		$after = 0;
		$this->keep( $kind );

		do {
			$rows = $post ? self::posts_after( $after ) : self::terms_after( $after );

			if ( array() === $rows ) {
				return;
			}

			$found = count( $rows );
			$ids   = array_map( static fn ( array $row ): int => (int) $row['id'], $rows );
			$after = max( $ids );
			$meta  = self::meta_of( $post, $ids );
			// A term's edition belongs to its term taxonomy ID.
			$editions = self::editions_of( $post, $post ? $ids : array_map( static fn ( array $row ): int => (int) $row['term_taxonomy_id'], $rows ) );
			$this->read_parents( $post, $rows );

			foreach ( $rows as $row ) {
				$id     = (int) $row['id'];
				$stored = $meta[ $id ] ?? array();
				$source = self::first( $stored, GroupMeta::SOURCE_ID );

				yield array(
					'id'                => $id,
					'type'              => (string) $row['type'],
					'guid'              => $post ? (string) $row['guid'] : null,
					'path'              => $this->path( $id ),
					'status'            => $post ? (string) $row['status'] : null,
					'edition'           => $editions[ $post ? $id : (int) $row['term_taxonomy_id'] ] ?? null,
					'group'             => self::first( $stored, GroupMeta::GROUP ),
					'role'              => self::first( $stored, GroupMeta::ROLE ),
					'source_id'         => null !== $source && ctype_digit( $source ) ? (int) $source : null,
					'origin'            => self::first( $stored, GroupMeta::ORIGIN ),
					'left_untranslated' => self::edition_ids( $stored[ GroupMeta::LEFT_UNTRANSLATED ] ?? array() ),
					// Only posts are left out of a market.
					'not_in_market'     => $post ? self::edition_ids( $stored[ GroupMeta::NOT_IN_MARKET ] ?? array() ) : array(),
					'equivalents'       => self::equivalents( self::first( $stored, GroupMeta::EQUIVALENTS ) ),
				);
			}//end foreach
		} while ( self::BATCH === $found );
	}

	/**
	 * Posts or terms by ID with what finds them on another site, for the
	 * targets of equivalents. Call it after `objects()` of the same kind,
	 * whose slugs and parents it reuses. Objects that no longer exist are
	 * left out.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int[]  $ids  Object IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<int,Found> By ID.
	 * @throws ServiceError When the database does not answer.
	 */
	public function objects_by_id( string $kind, array $ids ): array {
		global $wpdb;

		$post  = ObjectRef::POST === $kind;
		$found = array();

		if ( $kind !== $this->kind ) {
			$this->keep( $kind );
		}

		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::BATCH ) as $batch ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One batch of the export; the constants are fixed SQL with their own placeholders.
			$rows = self::rows(
				$post
					? $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID AS id, p.post_type AS type, p.post_status AS status, p.post_name AS slug, p.post_parent AS parent, p.guid, ' . self::DESIRED_SLUG_COLUMN . ' FROM %i AS p WHERE p.ID IN (' . implode( ', ', array_fill( 0, count( $batch ), '%d' ) ) . ') ORDER BY p.ID', array_merge( array( $wpdb->postmeta, self::DESIRED_SLUG, $wpdb->posts ), $batch ) ), ARRAY_A )
					: $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id AS id, tt.taxonomy AS type, t.slug, tt.parent FROM %i AS t INNER JOIN %i AS tt ON ' . self::ONE_TAXONOMY . ' WHERE t.term_id IN (' . implode( ', ', array_fill( 0, count( $batch ), '%d' ) ) . ') ORDER BY t.term_id', array_merge( array( $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_taxonomy ), $batch ) ), ARRAY_A )
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

			$this->read_parents( $post, $rows );

			foreach ( $rows as $row ) {
				$id           = (int) $row['id'];
				$found[ $id ] = array(
					'id'     => $id,
					'type'   => (string) $row['type'],
					'guid'   => $post ? (string) $row['guid'] : null,
					'path'   => $this->path( $id ),
					'status' => $post ? (string) $row['status'] : null,
				);
			}
		}//end foreach

		return $found;
	}

	/**
	 * Every main menu with versions that still exist, in ID order.
	 *
	 * @return list<array{id:int,slug:string,name:string,versions:array<string,array{id:int,slug:string,name:string}>}>
	 * @throws ServiceError When the database does not answer.
	 */
	public function menus(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of the menus SiteChorus links, by its own meta key.
		$rows  = self::rows( $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id AS id, t.slug, t.name, m.meta_value AS versions FROM %i AS m INNER JOIN %i AS t ON t.term_id = m.term_id INNER JOIN %i AS tt ON tt.term_id = t.term_id AND tt.taxonomy = %s WHERE m.meta_key = %s ORDER BY t.term_id, m.meta_id', $wpdb->termmeta, $wpdb->terms, $wpdb->term_taxonomy, MenuVersions::TAXONOMY, MenuVersions::VERSIONS_META ), ARRAY_A ) );
		$menus = array();
		$ids   = array();

		foreach ( $rows as $row ) {
			$versions = self::ids_by_edition( (string) $row['versions'] );

			if ( array() !== $versions && ! isset( $menus[ (int) $row['id'] ] ) ) {
				$menus[ (int) $row['id'] ] = array(
					'slug'     => (string) $row['slug'],
					'name'     => (string) $row['name'],
					'versions' => $versions,
				);
				array_push( $ids, ...array_values( $versions ) );
			}
		}

		$names = self::menu_names( $ids );
		$found = array();

		foreach ( $menus as $id => $menu ) {
			$versions = array();

			foreach ( $menu['versions'] as $edition => $version ) {
				if ( isset( $names[ $version ] ) ) {
					$versions[ $edition ] = array( 'id' => $version ) + $names[ $version ];
				}
			}

			if ( array() !== $versions ) {
				$found[] = array(
					'id'       => $id,
					'slug'     => $menu['slug'],
					'name'     => $menu['name'],
					'versions' => $versions,
				);
			}
		}

		return $found;
	}

	/**
	 * The texts of every image that has some in another language, by image ID.
	 *
	 * @return array<int,array<string,array<string,string>>> Texts by image ID, edition ID and field.
	 * @throws ServiceError When the database does not answer.
	 */
	public function image_texts(): array {
		global $wpdb;

		$texts = array();
		$after = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batch of SiteChorus's own meta key, which is indexed.
			$rows  = self::rows( $wpdb->get_results( $wpdb->prepare( 'SELECT post_id AS id, meta_value AS texts FROM %i WHERE meta_key = %s AND post_id > %d ORDER BY post_id, meta_id LIMIT %d', $wpdb->postmeta, MediaTexts::META, $after, self::BATCH ), ARRAY_A ) );
			$found = count( $rows );

			foreach ( $rows as $row ) {
				$after  = (int) $row['id'];
				$stored = MediaTexts::from_meta( maybe_unserialize( (string) $row['texts'] ) );

				if ( ! $stored->is_empty() ) {
					$texts[ $after ] ??= $stored->to_meta();
				}
			}
		} while ( self::BATCH === $found );

		return $texts;
	}

	/**
	 * What names attachments on another site: their GUID and their file.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<int,array{guid:string,file:string|null}> By ID, the ones that exist.
	 * @throws ServiceError When the database does not answer.
	 */
	public function attachments( array $ids ): array {
		global $wpdb;

		$found = array();

		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::BATCH ) as $batch ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batch of the export.
			$rows = self::rows(
				$wpdb->get_results(
					$wpdb->prepare(
						"SELECT p.ID AS id, p.guid, m.meta_value AS file FROM %i AS p LEFT JOIN %i AS m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file' WHERE p.ID IN (" . implode( ', ', array_fill( 0, count( $batch ), '%d' ) ) . ')',
						array_merge( array( $wpdb->posts, $wpdb->postmeta ), $batch )
					),
					ARRAY_A
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( $rows as $row ) {
				$found[ (int) $row['id'] ] ??= array(
					'guid' => (string) $row['guid'],
					'file' => null === $row['file'] || '' === $row['file'] ? null : $row['file'],
				);
			}
		}//end foreach

		return $found;
	}

	/**
	 * Stop after a query the database did not answer: a failure on the
	 * server, not a refusal.
	 *
	 * @throws ServiceError When the last query failed.
	 */
	public static function require_answer(): void {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			$failure = ServiceError::failed( 'sitechorus_export_failed', __( 'The export was not made, because the database did not answer in full. Nothing was changed.', 'sitechorus' ) );
			throw $failure;
		}
	}

	/**
	 * One batch of posts SiteChorus stores something about for the export:
	 * those with a group, a mark or equivalents, and those kept only in
	 * their own language, which have that role and no group.
	 *
	 * @param int $after Post ID to continue after.
	 * @return list<Row>
	 * @throws ServiceError When the database does not answer.
	 */
	private static function posts_after( int $after ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One batch of the export, only the columns it writes; the constant is fixed SQL with its own placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.ID AS id, p.post_type AS type, p.post_status AS status, p.post_name AS slug, p.post_parent AS parent, p.guid, ' . self::DESIRED_SLUG_COLUMN . ' FROM %i AS p WHERE p.ID > %d AND EXISTS ( SELECT 1 FROM %i AS m WHERE m.post_id = p.ID AND ( m.meta_key IN (%s, %s, %s, %s) OR ( m.meta_key = %s AND m.meta_value = %s ) ) ) ORDER BY p.ID LIMIT %d',
				$wpdb->postmeta,
				self::DESIRED_SLUG,
				$wpdb->posts,
				$after,
				$wpdb->postmeta,
				GroupMeta::GROUP,
				GroupMeta::LEFT_UNTRANSLATED,
				GroupMeta::NOT_IN_MARKET,
				GroupMeta::EQUIVALENTS,
				GroupMeta::ROLE,
				GroupMeta::ROLE_MARKET_ONLY,
				self::BATCH
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return self::rows( $rows );
	}

	/**
	 * One batch of terms SiteChorus stores something about for the export,
	 * one row per term.
	 *
	 * @param int $after Term ID to continue after.
	 * @return list<Row>
	 * @throws ServiceError When the database does not answer.
	 */
	private static function terms_after( int $after ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One batch of the export, only the columns it writes; the constant is fixed SQL with its own placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.term_id AS id, tt.term_taxonomy_id, tt.taxonomy AS type, t.slug, tt.parent FROM %i AS t INNER JOIN %i AS tt ON ' . self::ONE_TAXONOMY . ' WHERE t.term_id > %d AND EXISTS ( SELECT 1 FROM %i AS m WHERE m.term_id = t.term_id AND m.meta_key IN (%s, %s, %s) ) ORDER BY t.term_id LIMIT %d',
				$wpdb->terms,
				$wpdb->term_taxonomy,
				$wpdb->term_taxonomy,
				$after,
				$wpdb->termmeta,
				GroupMeta::GROUP,
				GroupMeta::LEFT_UNTRANSLATED,
				GroupMeta::EQUIVALENTS,
				self::BATCH
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return self::rows( $rows );
	}

	/**
	 * The group, provenance, left-untranslated, left-out-of-a-market and
	 * equivalents meta of a batch, oldest value first.
	 *
	 * @param bool  $post Posts, else terms.
	 * @param int[] $ids  Object IDs.
	 * @phpstan-param non-empty-list<int> $ids
	 * @return array<int,array<string,list<string>>> Values by object ID and key.
	 * @throws ServiceError When the database does not answer.
	 */
	private static function meta_of( bool $post, array $ids ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batch of the export.
		$rows = self::rows(
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT %i AS id, meta_key, meta_value FROM %i WHERE %i IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (%s, %s, %s, %s, %s, %s, %s) ORDER BY meta_id',
					array_merge( array( $post ? 'post_id' : 'term_id', $post ? $wpdb->postmeta : $wpdb->termmeta, $post ? 'post_id' : 'term_id' ), $ids, self::META_KEYS )
				),
				ARRAY_A
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$meta = array();

		foreach ( $rows as $row ) {
			$meta[ (int) $row['id'] ][ (string) $row['meta_key'] ][] = (string) $row['meta_value'];
		}

		return $meta;
	}

	/**
	 * The stored edition of a batch of posts or terms. Like
	 * `EditionTerms::edition_of()`, the first ID counts should an object
	 * ever have two.
	 *
	 * @param bool  $post Posts, else terms.
	 * @param int[] $ids  Post IDs, or the terms' term taxonomy IDs.
	 * @phpstan-param non-empty-list<int> $ids
	 * @return array<int,string> Edition IDs by the given ID, only for objects that have one.
	 * @throws ServiceError When the database does not answer.
	 */
	private static function editions_of( bool $post, array $ids ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batch of the export.
		$rows = self::rows(
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT tr.object_id AS id, t.slug AS edition FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND tr.object_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $post ? EditionTerms::POST_TAXONOMY : EditionTerms::TERM_TAXONOMY ), $ids )
				),
				ARRAY_A
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$editions = array();

		foreach ( $rows as $row ) {
			$id      = (int) $row['id'];
			$edition = (string) $row['edition'];

			if ( ! isset( $editions[ $id ] ) || strcmp( $edition, $editions[ $id ] ) < 0 ) {
				$editions[ $id ] = $edition;
			}
		}

		return $editions;
	}

	/**
	 * Remember the slugs and parents of a batch and read the parents outside
	 * it, one query per level: usually one, and none when an earlier batch
	 * already had them.
	 *
	 * @param bool  $post Posts, else terms.
	 * @param array $rows The batch, with `id`, `slug` and `parent`.
	 * @phpstan-param list<Row> $rows
	 * @throws ServiceError When the database does not answer.
	 */
	private function read_parents( bool $post, array $rows ): void {
		global $wpdb;

		while ( true ) {
			$missing = array();

			foreach ( $rows as $row ) {
				$this->slugs[ (int) $row['id'] ]   = self::slug( $row );
				$this->parents[ (int) $row['id'] ] = (int) $row['parent'];
			}

			foreach ( $rows as $row ) {
				$parent = (int) $row['parent'];

				if ( $parent > 0 && ! isset( $this->slugs[ $parent ] ) ) {
					$missing[ $parent ] = $parent;
				}
			}

			if ( array() === $missing ) {
				return;
			}

			// A parent that is gone has no slug, so paths start below it.
			foreach ( $missing as $parent ) {
				$this->slugs[ $parent ]   = '';
				$this->parents[ $parent ] = 0;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The parents of one batch; the constants are fixed SQL with their own placeholders.
			$rows = self::rows(
				$post
					? $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID AS id, p.post_status AS status, p.post_name AS slug, p.post_parent AS parent, ' . self::DESIRED_SLUG_COLUMN . ' FROM %i AS p WHERE p.ID IN (' . implode( ', ', array_fill( 0, count( $missing ), '%d' ) ) . ')', array_merge( array( $wpdb->postmeta, self::DESIRED_SLUG, $wpdb->posts ), $missing ) ), ARRAY_A )
					: $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id AS id, t.slug, tt.parent FROM %i AS t INNER JOIN %i AS tt ON ' . self::ONE_TAXONOMY . ' WHERE t.term_id IN (' . implode( ', ', array_fill( 0, count( $missing ), '%d' ) ) . ')', array_merge( array( $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_taxonomy ), $missing ) ), ARRAY_A )
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		}//end while
	}

	/**
	 * Keep the slugs and parents of one kind from now on.
	 *
	 * @param string $kind `post` or `term`.
	 */
	private function keep( string $kind ): void {
		$this->kind    = $kind;
		$this->slugs   = array();
		$this->parents = array();
	}

	/**
	 * A post's or term's slug; for a post in the trash, the slug it had
	 * before, which it gets back when it is restored.
	 *
	 * @param array $row Row with `slug`, and for posts `status` and `desired_slug`.
	 * @phpstan-param Row $row
	 * @return string
	 */
	private static function slug( array $row ): string {
		return 'trash' === ( $row['status'] ?? null ) && null !== ( $row['desired_slug'] ?? null ) ? (string) $row['desired_slug'] : (string) $row['slug'];
	}

	/**
	 * An object's path: its parents' slugs, then its own, as stored (for a
	 * post in the trash, as it was before). Null for a draft that has no
	 * slug yet.
	 *
	 * @param int $id Object ID.
	 * @return string|null
	 */
	private function path( int $id ): ?string {
		$path = $this->slugs[ $id ] ?? '';

		if ( '' === $path ) {
			return null;
		}

		$seen   = array( $id => true );
		$parent = $this->parents[ $id ] ?? 0;

		while ( $parent > 0 && ! isset( $seen[ $parent ] ) ) {
			$slug            = $this->slugs[ $parent ] ?? '';
			$path            = '' === $slug ? $path : $slug . '/' . $path;
			$seen[ $parent ] = true;
			$parent          = $this->parents[ $parent ] ?? 0;
		}

		return $path;
	}

	/**
	 * Slugs and names of menus.
	 *
	 * @param int[] $ids Menu term IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<int,array{slug:string,name:string}> By ID, the ones that exist.
	 * @throws ServiceError When the database does not answer.
	 */
	private static function menu_names( array $ids ): array {
		global $wpdb;

		$names = array();

		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::BATCH ) as $batch ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The names of the versions read above.
			foreach ( self::rows( $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id AS id, t.slug, t.name FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.term_id IN (' . implode( ', ', array_fill( 0, count( $batch ), '%d' ) ) . ')', array_merge( array( $wpdb->terms, $wpdb->term_taxonomy, MenuVersions::TAXONOMY ), $batch ) ), ARRAY_A ) ) as $row ) {
				$names[ (int) $row['id'] ] = array(
					'slug' => (string) $row['slug'],
					'name' => (string) $row['name'],
				);
			}
		}

		return $names;
	}

	/**
	 * Equivalents as stored, by edition ID.
	 *
	 * @param string|null $stored Stored meta value.
	 * @return array<string,int>
	 */
	private static function equivalents( ?string $stored ): array {
		return null === $stored ? array() : self::ids_by_edition( $stored );
	}

	/**
	 * A stored map from edition IDs to object IDs; anything else in it is
	 * left out.
	 *
	 * @param string $stored Stored meta value.
	 * @return array<string,int>
	 */
	private static function ids_by_edition( string $stored ): array {
		$value = maybe_unserialize( $stored );
		$ids   = array();

		foreach ( is_array( $value ) ? $value : array() as $edition => $id ) {
			if ( is_string( $edition ) && '' !== $edition && is_numeric( $id ) && (int) $id > 0 ) {
				$ids[ $edition ] = (int) $id;
			}
		}

		return $ids;
	}

	/**
	 * The language IDs of a meta key with one row per language.
	 *
	 * @param string[] $values Stored values.
	 * @phpstan-param list<string> $values
	 * @return list<string>
	 */
	private static function edition_ids( array $values ): array {
		return array_values( array_filter( $values, static fn ( string $edition ): bool => '' !== $edition ) );
	}

	/**
	 * The value of a meta key that has one value, null for none.
	 *
	 * @param array<string,list<string>> $meta Values by key.
	 * @param string                     $key  Key.
	 * @return string|null
	 */
	private static function first( array $meta, string $key ): ?string {
		$value = $meta[ $key ][0] ?? '';

		return '' === $value ? null : $value;
	}

	/**
	 * The rows of a query the database answered.
	 *
	 * @param mixed $rows What wpdb returned.
	 * @return list<Row>
	 * @throws ServiceError When the query failed.
	 */
	private static function rows( mixed $rows ): array {
		self::require_answer();

		return is_array( $rows ) ? array_values( $rows ) : array();
	}
}
