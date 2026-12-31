<?php
/**
 * Which posts and terms an SEO check looks at.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Storage\IndexTable;

/**
 * The queries of the SEO check (`SeoCheckSteps`): how many objects each
 * piece of work has, and the next batch of them in ID order, after the
 * last one of the batch before. Only published posts of translated types
 * with pages of their own, and terms of translated taxonomies with
 * archives. Read in the background or on the command line, never on a
 * visitor's page.
 */
final class SeoCheckObjects {

	/**
	 * Posts, terms or images looked at together.
	 */
	public const BATCH = 200;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Posts or terms in a batch.
	 *
	 * @var int
	 */
	private int $batch;

	/**
	 * Create the reader.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param int                  $batch    Posts or terms in a batch, for tests.
	 */
	public function __construct( ?EditionRegistry $registry = null, int $batch = self::BATCH ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->batch    = $batch;
	}

	/**
	 * Published pages and posts of every language. Posts without an index
	 * row count as the main language's, as in the reports.
	 *
	 * @return array<string,int> By edition ID.
	 */
	public function pages_by_edition(): array {
		global $wpdb;

		$types = self::post_types();

		if ( array() === $types || ! IndexTable::is_ready() ) {
			return array();
		}

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A background check; $in holds one placeholder per post type.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE(ei.edition, %s) AS edition, COUNT(*) AS pages
				FROM %i AS p
				LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
				WHERE p.post_status = 'publish' AND p.post_type IN ({$in})
				GROUP BY COALESCE(ei.edition, %s)",
				...array_merge( array( $this->registry->main()->id, $wpdb->posts, ( new IndexTable() )->name() ), $types, array( $this->registry->main()->id ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$pages = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$pages[ (string) $row['edition'] ] = (int) $row['pages'];
		}

		return $pages;
	}

	/**
	 * Published posts of translated types with a value in a meta key.
	 *
	 * @param string $key Meta key.
	 * @return int
	 */
	public function count_posts_with( string $key ): int {
		global $wpdb;

		$types = self::post_types();

		if ( array() === $types ) {
			return 0;
		}

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A background check; $in holds one placeholder per post type.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM %i AS p INNER JOIN %i AS m ON m.post_id = p.ID
				WHERE m.meta_key = %s AND m.meta_value NOT IN ('', '0') AND p.post_status = 'publish' AND p.post_type IN ({$in})",
				...array_merge( array( $wpdb->posts, $wpdb->postmeta, $key ), $types )
			)
		);
		// phpcs:enable
	}

	/**
	 * The next published posts of translated types with a value in a meta
	 * key, in ID order.
	 *
	 * @param string $key   Meta key.
	 * @param int    $after The last post of the previous batch.
	 * @return list<int>
	 */
	public function posts_with( string $key, int $after ): array {
		global $wpdb;

		$types = self::post_types();

		if ( array() === $types ) {
			return array();
		}

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A background check; $in holds one placeholder per post type.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM %i AS p INNER JOIN %i AS m ON m.post_id = p.ID
				WHERE m.meta_key = %s AND m.meta_value NOT IN ('', '0') AND p.ID > %d AND p.post_status = 'publish' AND p.post_type IN ({$in})
				ORDER BY p.ID LIMIT %d",
				...array_merge( array( $wpdb->posts, $wpdb->postmeta, $key, $after ), $types, array( $this->batch ) )
			)
		);
		// phpcs:enable

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * How many terms are looked at for language links
	 * (`terms_with_versions()`).
	 *
	 * @return int
	 */
	public function count_terms_with_versions(): int {
		return $this->query_terms( 0, true )[0] ?? 0;
	}

	/**
	 * The next terms looked at for language links, in ID order: the terms of
	 * a live language that have versions, and the terms of the taxonomies
	 * market term archives show (`MarketTerms::taxonomies()`) in the
	 * languages live markets show pages from, grouped or not. A German
	 * category without any version is shown at `/at/…` and named in
	 * language links, so what the SEO plugin says about it matters there.
	 *
	 * @param int $after The last term of the previous batch.
	 * @return list<int>
	 */
	public function terms_with_versions( int $after ): array {
		return $this->query_terms( $after, false );
	}

	/**
	 * Runs the query behind `terms_with_versions()`, or its count, which
	 * comes back as the only value. A term without an index row counts as
	 * the main language's, as market term archives count it.
	 *
	 * @param int  $after Terms after this one only.
	 * @param bool $count Whether to count the terms instead of listing the next batch.
	 * @return list<int>
	 */
	private function query_terms( int $after, bool $count ): array {
		global $wpdb;

		$taxonomies = self::taxonomies();
		$live       = $this->live();

		if ( array() === $taxonomies || array() === $live || ! IndexTable::is_ready() ) {
			return array();
		}

		$index         = ( new IndexTable() )->name();
		$in_editions   = implode( ', ', array_fill( 0, count( $live ), '%s' ) );
		$in_taxonomies = implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) );
		$terms         = "SELECT object_id FROM %i WHERE object_type = 'term' AND group_id <> '' AND edition IN ({$in_editions}) AND subtype IN ({$in_taxonomies}) AND object_id > %d";
		$values        = array_merge( array( $index ), $live, $taxonomies, array( $after ) );
		$shown         = array_values( array_intersect( MarketTerms::taxonomies(), $taxonomies ) );
		$from          = $this->market_sources();

		if ( array() !== $shown && array() !== $from ) {
			$in_shown = implode( ', ', array_fill( 0, count( $shown ), '%s' ) );
			$in_from  = implode( ', ', array_fill( 0, count( $from ), '%s' ) );
			$terms   .= " UNION SELECT tt.term_id FROM %i AS tt LEFT JOIN %i AS ei ON ei.object_type = 'term' AND ei.object_id = tt.term_id
				WHERE tt.taxonomy IN ({$in_shown}) AND COALESCE(ei.edition, %s) IN ({$in_from}) AND tt.term_id > %d";
			$values   = array_merge( $values, array( $wpdb->term_taxonomy, $index ), $shown, array( $this->registry->main()->id ), $from, array( $after ) );
		}

		// One prepared query per branch, so Plugin Check can see that the SQL holds only what this method makes.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- A background check; the query holds one placeholder per value.
		if ( $count ) {
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT COUNT(*) FROM ({$terms}) AS terms", ...$values ) );
		} else {
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM ({$terms}) AS terms ORDER BY object_id LIMIT %d", ...array_merge( $values, array( $this->batch ) ) ) );
		}
		// phpcs:enable

		return array_values( array_map( 'intval', $found ) );
	}

	/**
	 * The languages live markets show pages from, as visitors see them.
	 *
	 * @return list<string>
	 */
	private function market_sources(): array {
		$document = $this->registry->document();
		$from     = array();

		foreach ( MarketPages::markets( $document ) as $market ) {
			if ( $market->is_live() ) {
				$from = array_merge( $from, MarketPages::stand_ins( $market, $document, true ) );
			}
		}

		return array_values( array_unique( $from ) );
	}

	/**
	 * How many published translations and adapted versions a language has
	 * whose texts the check compares (`translations()`).
	 *
	 * @param string $kind    `post` or `term`.
	 * @param string $edition The translations' language.
	 * @return int
	 */
	public function count_translations( string $kind, string $edition ): int {
		$rows = $this->query_translations( $kind, $edition, 0, true );

		return isset( $rows[0]['id'] ) ? (int) $rows[0]['id'] : 0;
	}

	/**
	 * The next published translations and adapted versions of a language,
	 * in ID order, each with the page whose texts it is compared with: the
	 * group's original for a translation, and for an adapted version the
	 * page it was adapted from and tracks (its `source_id`), which may be a
	 * translation itself. An adapted version whose page is no longer in its
	 * group is left out.
	 *
	 * @param string $kind    `post` or `term`.
	 * @param string $edition The translations' language.
	 * @param int    $after   The last translation of the previous batch.
	 * @return list<array{id:int,source:int,edition:string,adapted:bool}> `edition` is the source's.
	 */
	public function translations( string $kind, string $edition, int $after ): array {
		$found = array();

		foreach ( $this->query_translations( $kind, $edition, $after, false ) as $row ) {
			$found[] = array(
				'id'      => (int) $row['id'],
				'source'  => (int) $row['source'],
				'edition' => (string) $row['edition'],
				'adapted' => GroupMeta::ROLE_ADAPTATION === $row['role'],
			);
		}

		return $found;
	}

	/**
	 * Runs the query behind `translations()`, or its count, which comes back
	 * as the `id` of the only row. Nothing is compared without translated
	 * types of the kind.
	 *
	 * @param string $kind    `post` or `term`.
	 * @param string $edition The translations' language.
	 * @param int    $after   Translations after this one only.
	 * @param bool   $count   Whether to count the translations instead of listing the next batch.
	 * @return list<array<string,mixed>>
	 */
	private function query_translations( string $kind, string $edition, int $after, bool $count ): array {
		global $wpdb;

		$types = ObjectRef::POST === $kind ? self::post_types() : self::taxonomies();

		if ( array() === $types || ! IndexTable::is_ready() ) {
			return array();
		}

		$index  = ( new IndexTable() )->name();
		$in     = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$tables = "FROM %i AS t
			LEFT JOIN %i AS s ON t.object_type = 'post' AND t.role = %s AND s.post_id = t.object_id AND s.meta_key = %s
			INNER JOIN %i AS o ON o.object_type = t.object_type AND o.group_id = t.group_id
				AND (CASE WHEN t.role = %s THEN o.object_id = CAST(s.meta_value AS UNSIGNED) ELSE o.role = %s END)
			LEFT JOIN %i AS p ON t.object_type = 'post' AND p.ID = t.object_id
			WHERE t.object_type = %s AND t.edition = %s AND t.group_id <> '' AND t.role <> %s AND t.subtype IN ({$in})
			AND (t.object_type = 'term' OR p.post_status = 'publish') AND t.object_id > %d";
		$values = array_merge(
			array( $index, $wpdb->postmeta, GroupMeta::ROLE_ADAPTATION, GroupMeta::SOURCE_ID, $index, GroupMeta::ROLE_ADAPTATION, GroupMeta::ROLE_ORIGINAL, $wpdb->posts, $kind, $edition, GroupMeta::ROLE_ORIGINAL ),
			$types,
			array( $after )
		);

		// One prepared query per branch, so Plugin Check can see that the SQL holds only what this method makes.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- A background check; the query holds one placeholder per value.
		if ( $count ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(DISTINCT t.object_id) AS id {$tables}", ...$values ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.object_id AS id, MIN(o.object_id) AS source, MIN(o.edition) AS edition, MIN(t.role) AS role {$tables}
					GROUP BY t.object_id ORDER BY t.object_id LIMIT %d",
					...array_merge( $values, array( $this->batch ) )
				),
				ARRAY_A
			);
		}
		// phpcs:enable

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * The translated post types with pages of their own.
	 *
	 * @return list<string>
	 */
	private static function post_types(): array {
		return array_values( array_filter( ( new TranslatableTypes() )->post_types(), 'is_post_type_viewable' ) );
	}

	/**
	 * The translated taxonomies with archives.
	 *
	 * @return list<string>
	 */
	private static function taxonomies(): array {
		return array_values( array_filter( ( new TranslatableTypes() )->taxonomies(), 'is_taxonomy_viewable' ) );
	}

	/**
	 * The live languages.
	 *
	 * @return list<string>
	 */
	private function live(): array {
		return array_values( array_map( static fn ( Edition $edition ): string => $edition->id, $this->registry->live() ) );
	}
}
