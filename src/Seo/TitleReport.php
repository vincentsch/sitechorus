<?php
/**
 * Titles that more than one of a language's published pages use.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentObject;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * `GET /seo/titles`, `wp sitechorus seo titles` and the SEO check's finding
 * about shared titles, which the Overview shows too: the titles that more
 * than one of a language's own published pages and posts use, which search
 * engines may take for duplicates. A language's own pages are its originals
 * for the main language, and its translations and the posts written in it
 * for the others. Posts without an index row count as the main language's,
 * as in `ImageReport`. Site parts and post types without public pages are
 * left out, and so are empty titles.
 *
 * The database compares the titles, trimmed, as its collation does, so on
 * WordPress's usual collations titles that differ only in case are one
 * title. A page's `original` is its translation group's original, whose
 * title only people who may read it get. `originals_differ` is true when at
 * least two of a title's pages come from published originals whose titles
 * differ, so a translation lost a difference: the same for every reader,
 * and nothing about an original that is not published. No page is rendered.
 *
 * Grouping reads every published title of the language, so the result for
 * the first page stays in the object cache until a post or the index
 * changes; later pages are grouped again.
 *
 * @phpstan-type TitleOriginal array{id:int,title:string|null}
 * @phpstan-type SharedPage array{id:int,type:string,title:string,original:TitleOriginal|null}
 * @phpstan-type TitlePage array{id:int,type:string,title:string,url:string,original:TitleOriginal|null}
 * @phpstan-type TitleItem array{title:string,originals_differ:bool,pages:list<TitlePage>}
 * @phpstan-type TitlesPage array{edition:string,titles:int,pages:int,sentence:string,items:list<TitleItem>,next:string|null}
 * @phpstan-type SharedTitle array{title:string,pages:int,listed:bool,differ:bool,sources:list<string>}
 */
final class TitleReport {

	/**
	 * Joins a page's translation group's original (`oi`) and its post
	 * (`op`), when the page is not the original itself and the original is
	 * not in the trash. Placeholders: the index table, the posts table and
	 * the original role twice.
	 */
	private const ORIGINALS_JOIN = "LEFT JOIN ( %i AS oi INNER JOIN %i AS op ON op.ID = oi.object_id AND op.post_status <> 'trash' ) ON ei.group_id <> '' AND ei.role <> %s AND oi.object_type = 'post' AND oi.group_id = ei.group_id AND oi.role = %s";

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Create the service.
	 *
	 * @param Policy|null          $policy   Permission policy.
	 * @param EditionRegistry|null $registry Editions.
	 */
	public function __construct( ?Policy $policy = null, ?EditionRegistry $registry = null ) {
		$this->policy   = $policy ?? new Policy();
		$this->registry = $registry ?? new EditionRegistry();
	}

	/**
	 * One page of the report of a language: its shared titles in title
	 * order, each with its pages in ID order.
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $edition_id Edition ID.
	 * @param int    $limit      Titles per page, 1 to 200.
	 * @param string $after      The last title of the previous page as `next` gave it, '' for the first page.
	 * @return array<string,mixed>
	 * @phpstan-return TitlesPage
	 * @throws ServiceError When the actor may not read content, or the language does not exist for them.
	 */
	public function for_edition( Actor $actor, string $edition_id, int $limit = 50, string $after = '' ): array {
		$this->policy->require_read_content( $actor );

		$document = $this->registry->document();
		$edition  = $document->find( $edition_id );

		if ( null === $edition || ( ! $edition->is_live() && ! $document->is_main( $edition_id ) && ! $this->policy->can_see_hidden_editions( $actor ) ) ) {
			$refusal = ServiceError::not_found(
				'sitechorus_edition_not_found',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $edition_id ),
				array( 'edition' => $edition_id )
			);
			throw $refusal;
		}

		$shared  = $this->shared( $edition->id, $document->main_edition, $after );
		$listed  = array_values( array_filter( $shared, static fn ( array $title ): bool => $title['listed'] ) );
		$page    = array_slice( $listed, 0, max( 1, min( 200, $limit ) ) );
		$pages   = $this->pages( $actor, $edition->id, array_column( $page, 'title' ), $document->main_edition );
		$differ  = array_values( array_filter( $shared, static fn ( array $title ): bool => $title['differ'] ) );
		$sources = array_values( array_unique( array_merge( array(), ...array_column( $differ, 'sources' ) ) ) );
		$ids     = array();

		foreach ( $pages as $listed_pages ) {
			$ids = array_merge( $ids, array_column( $listed_pages, 'id' ) );
		}

		if ( array() !== $ids ) {
			// The addresses read the pages' terms and fields.
			_prime_post_caches( $ids, true, true );
		}

		$items = array();

		foreach ( $page as $index => $title ) {
			$listed_pages = $pages[ $index ] ?? array();
			$items[]      = array(
				'title'            => array() === $listed_pages ? self::plain( $title['title'] ) : $listed_pages[0]['title'],
				'originals_differ' => $title['differ'],
				'pages'            => array_map(
					static fn ( array $shared_page ): array => array(
						'id'       => $shared_page['id'],
						'type'     => $shared_page['type'],
						'title'    => $shared_page['title'],
						'url'      => (string) get_permalink( $shared_page['id'] ),
						'original' => $shared_page['original'],
					),
					$listed_pages
				),
			);
		}

		$count = array_sum( array_column( $shared, 'pages' ) );

		return array(
			'edition'  => $edition->id,
			'titles'   => count( $shared ),
			'pages'    => $count,
			'sentence' => self::sentence( $edition, $document->is_main( $edition->id ), MarketPages::uses_market_pages( $edition, $document ), count( $shared ), $count, count( $differ ), $sources ),
			'items'    => $items,
			'next'     => count( $listed ) > count( $page ) ? $page[ count( $page ) - 1 ]['title'] : null,
		);
	}

	/**
	 * The titles more than one page of an edition uses, as the database
	 * groups them, in title order, with the title as stored. The list for
	 * the first page is cached until a post or the index changes: it is what
	 * the SEO check and the first page of the report read. A later page,
	 * whose cursor the caller names, is not, so made-up cursors cannot fill
	 * the object cache.
	 *
	 * @param string $edition Edition ID.
	 * @param string $main    Main edition ID: posts without an index row are its.
	 * @param string $after   Titles up to this one are not `listed`; '' lists them all.
	 * @return list<array<string,mixed>>
	 * @phpstan-return list<SharedTitle>
	 */
	private function shared( string $edition, string $main, string $after ): array {
		global $wpdb;

		$types = self::types();

		if ( array() === $types || ! IndexTable::is_ready() ) {
			return array();
		}

		$key    = '' === $after ? 'titles:' . md5( (string) wp_json_encode( array( $edition, $main, $types ) ) ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' ) : null;
		$cached = null === $key ? false : wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return array_values( $cached );
		}

		$index    = ( new IndexTable() )->name();
		$join     = self::ORIGINALS_JOIN;
		$in_types = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Cached above and below; $in_types holds one placeholder per type, $join its own.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT MIN(TRIM(p.post_title)) AS sitechorus_title, COUNT(DISTINCT p.ID) AS sitechorus_pages, MIN(TRIM(p.post_title)) > %s AS sitechorus_listed,
				COUNT(DISTINCT IF(op.post_status = 'publish', TRIM(op.post_title), NULL)) AS sitechorus_originals,
				GROUP_CONCAT(DISTINCT IF(op.post_status = 'publish', oi.edition, NULL)) AS sitechorus_sources
				FROM %i AS p
				LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
				{$join}
				WHERE p.post_status = 'publish' AND p.post_type IN ({$in_types}) AND TRIM(p.post_title) <> ''
				AND COALESCE(ei.edition, %s) = %s
				GROUP BY TRIM(p.post_title)
				HAVING COUNT(DISTINCT p.ID) > 1
				ORDER BY sitechorus_title",
				...array_merge( array( $after, $wpdb->posts, $index, $index, $wpdb->posts, GroupMeta::ROLE_ORIGINAL, GroupMeta::ROLE_ORIGINAL ), $types, array( $main, $edition ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$shared = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$shared[] = array(
				'title'   => (string) $row['sitechorus_title'],
				'pages'   => (int) $row['sitechorus_pages'],
				'listed'  => 1 === (int) $row['sitechorus_listed'],
				'differ'  => (int) $row['sitechorus_originals'] > 1,
				'sources' => array_values( array_filter( explode( ',', (string) $row['sitechorus_sources'] ), static fn ( string $source ): bool => '' !== $source ) ),
			);
		}

		if ( null !== $key ) {
			wp_cache_set( $key, $shared, IndexTable::CACHE_GROUP );
		}

		return $shared;
	}

	/**
	 * The pages of some shared titles of an edition, in ID order, each under
	 * its title, with its original. Puts the posts in WordPress's cache.
	 *
	 * @param Actor    $actor   Who reads: the title of an original they may not read is null.
	 * @param string   $edition Edition ID.
	 * @param string[] $titles  Titles as `shared()` gives them.
	 * @phpstan-param list<string> $titles
	 * @param string   $main    Main edition ID.
	 * @return array<int,list<array<string,mixed>>> Pages by the title's position in the list.
	 * @phpstan-return array<int,list<SharedPage>>
	 */
	private function pages( Actor $actor, string $edition, array $titles, string $main ): array {
		global $wpdb;

		$types = self::types();

		if ( array() === $titles || array() === $types || ! IndexTable::is_ready() ) {
			return array();
		}

		$case_args = array();

		foreach ( $titles as $position => $title ) {
			array_push( $case_args, $title, $position );
		}

		$index     = ( new IndexTable() )->name();
		$shared    = implode( ' ', array_fill( 0, count( $titles ), 'WHEN %s THEN %d' ) );
		$join      = self::ORIGINALS_JOIN;
		$in_types  = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$in_titles = implode( ', ', array_fill( 0, count( $titles ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A report asked for on purpose; $shared, $join and the lists hold their own placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.*, CASE TRIM(p.post_title) {$shared} END AS sitechorus_shared,
				op.ID AS sitechorus_original_id, op.post_title AS sitechorus_original_title, op.post_type AS sitechorus_original_type, op.post_status AS sitechorus_original_status
				FROM %i AS p
				LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
				{$join}
				WHERE p.post_status = 'publish' AND p.post_type IN ({$in_types}) AND TRIM(p.post_title) IN ({$in_titles})
				AND COALESCE(ei.edition, %s) = %s
				ORDER BY p.ID, op.ID",
				...array_merge( $case_args, array( $wpdb->posts, $index, $index, $wpdb->posts, GroupMeta::ROLE_ORIGINAL, GroupMeta::ROLE_ORIGINAL ), $types, $titles, array( $main, $edition ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$rows      = is_array( $rows ) ? $rows : array();
		$columns   = array_flip( IndexTable::POST_COLUMNS );
		$posts     = array();
		$pages     = array();
		$originals = array();

		foreach ( $rows as $row ) {
			if ( null !== $row['sitechorus_original_id'] && 'publish' !== $row['sitechorus_original_status'] ) {
				$originals[] = (int) $row['sitechorus_original_id'];
			}
		}

		// Whether someone may read an original that is not published depends on its post.
		_prime_post_caches( $originals, false, false );

		foreach ( $rows as $row ) {
			$id = (int) $row['ID'];

			// The same page again for a group with two originals.
			if ( isset( $posts[ $id ] ) ) {
				continue;
			}

			$posts[ $id ] = new WP_Post( (object) array_intersect_key( $row, $columns ) );

			$pages[ (int) $row['sitechorus_shared'] ][] = array(
				'id'       => $id,
				'type'     => (string) $row['post_type'],
				'title'    => self::plain( (string) $row['post_title'] ),
				'original' => null === $row['sitechorus_original_id'] ? null : $this->original( $actor, new ContentObject( ObjectRef::post( (int) $row['sitechorus_original_id'] ), (string) $row['sitechorus_original_type'], (string) $row['sitechorus_original_title'], (string) $row['sitechorus_original_status'] ) ),
			);
		}//end foreach

		$posts = array_values( $posts );
		update_post_cache( $posts );

		return $pages;
	}

	/**
	 * A page's original, as someone may know it.
	 *
	 * @param Actor         $actor    Who reads.
	 * @param ContentObject $original Original.
	 * @return TitleOriginal
	 */
	private function original( Actor $actor, ContentObject $original ): array {
		return array(
			'id'    => $original->ref->id,
			'title' => $this->policy->can_read( $actor, $original ) ? self::plain( $original->title ) : null,
		);
	}

	/**
	 * The post types whose pages are counted: translatable, with public
	 * pages, and not site parts.
	 *
	 * @return list<string>
	 */
	private static function types(): array {
		return array_values( array_filter( ( new TranslatableTypes() )->post_types(), static fn ( string $type ): bool => TranslatableTypes::counts_as_content( $type ) && is_post_type_viewable( $type ) ) );
	}

	/**
	 * A title as plain text, without tags or HTML entities, as answers name
	 * posts (`Labels::plain_title()`).
	 *
	 * @param string $title Title as stored.
	 * @return string
	 */
	private static function plain( string $title ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * The report in one or two sentences. A language that shows market
	 * pages reads only its own pages here, as a market page is the post it
	 * is, so its sentence says "own pages".
	 *
	 * @param Edition  $edition The report's edition.
	 * @param bool     $is_main Whether it is the main edition, whose sentence leaves the originals out.
	 * @param bool     $market  Whether the edition shows market pages.
	 * @param int      $titles  Shared titles.
	 * @param int      $pages   Pages that use them.
	 * @param int      $differ  Shared titles whose pages come from originals with different titles.
	 * @param string[] $sources The editions of those originals.
	 * @phpstan-param list<string> $sources
	 * @return string
	 */
	private static function sentence( Edition $edition, bool $is_main, bool $market, int $titles, int $pages, int $differ, array $sources ): string {
		$language = $edition->name;
		$number   = static fn ( int $count ): string => number_format_i18n( $count );

		if ( 0 === $titles ) {
			return $market
				/* translators: %s: Language name, such as "German (Austria)". */
				? sprintf( __( 'No two of %s\'s own published pages share a title.', 'sitechorus' ), $language )
				/* translators: %s: Language name, such as "English". */
				: sprintf( __( 'No two published %s pages share a title.', 'sitechorus' ), $language );
		}

		/* translators: %s: Number of pages. */
		$used      = sprintf( _n( '%s page', '%s pages', $pages, 'sitechorus' ), $number( $pages ) );
		$sentences = array(
			$market
				/* translators: 1: Number of titles, 2: Language name, such as "German (Austria)", 3: Number of pages, such as "5 pages". */
				? sprintf( _n( '%1$s title is used by more than one of %2$s\'s own published pages (%3$s).', '%1$s titles are each used by more than one of %2$s\'s own published pages (%3$s).', $titles, 'sitechorus' ), $number( $titles ), $language, $used )
				/* translators: 1: Number of titles, 2: Language name, such as "English", 3: Number of pages, such as "5 pages". */
				: sprintf( _n( '%1$s title is used by more than one published %2$s page (%3$s).', '%1$s titles are each used by more than one published %2$s page (%3$s).', $titles, 'sitechorus' ), $number( $titles ), $language, $used ),
		);

		if ( $is_main || 0 === $differ ) {
			return $sentences[0];
		}

		$from = 1 === count( $sources ) ? Labels::language( $sources[0] ) : null;

		if ( 1 === $titles ) {
			$sentences[] = null === $from
				? __( 'Its pages come from originals with different titles.', 'sitechorus' )
				/* translators: %s: Language name of the originals, such as "German". */
				: sprintf( __( 'Its pages come from %s originals with different titles.', 'sitechorus' ), $from );
		} else {
			$sentences[] = null === $from
				/* translators: %s: Number of titles. */
				? sprintf( _n( 'For %s of them, the pages come from originals with different titles.', 'For %s of them, the pages come from originals with different titles.', $differ, 'sitechorus' ), $number( $differ ) )
				/* translators: 1: Number of titles, 2: Language name of the originals, such as "German". */
				: sprintf( _n( 'For %1$s of them, the pages come from %2$s originals with different titles.', 'For %1$s of them, the pages come from %2$s originals with different titles.', $differ, 'sitechorus' ), $number( $differ ), $from );
		}

		return implode( ' ', $sentences );
	}
}
