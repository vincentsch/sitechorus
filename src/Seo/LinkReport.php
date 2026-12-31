<?php
/**
 * Where the links in a language's pages lead.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentLinks;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * `GET /seo/links` and `wp sitechorus seo links`: counts, from the link
 * index, the links to this site in a language's published pages and posts
 * (content, excerpts and translated custom fields; one per address and
 * post):
 *
 * - `own_language`: links to pages of this language;
 * - `mapped`: links to another language's page that has a published
 *   version in this language, which visitors get instead;
 * - `other_language`: links to another language's page without a
 *   published version here, which stay as they are;
 * - `other_addresses`: links to addresses that show no post, page or term
 *   archive (the home when it lists posts, other archives, files);
 * - `not_checked`: links whose address the background index has not
 *   resolved yet, or that answered 404 when it was last tried.
 *
 * What visitors get is what the report says: both read the same index and
 * apply the same rule (`Content\ContentLinks`).
 *
 * `index` says whether that index is complete. While it is still being
 * built, the sentence says so first, and never that pages hold no links:
 * `left` is the number of posts it still has to read, or null while the
 * existing posts have not even been listed for it.
 *
 * The SEO check asks for more: the pages that hold the links without a
 * version here (`with_pages()`), and the pages of a live language that
 * link into a hidden one (`into_hidden()`).
 *
 * @phpstan-type IndexState array{state:string,left:int|null}
 * @phpstan-type LinkCounts array{edition:string,links:int,own_language:int,mapped:int,other_language:int,other_addresses:int,not_checked:int,index:IndexState,sentence:string}
 * @phpstan-type Counts array{links:int,own_language:int,mapped:int,other_language:int,other_addresses:int,not_checked:int}
 * @phpstan-type Pages array{count:int,first:list<int>}
 */
final class LinkReport {

	/**
	 * The index the report reads is complete.
	 */
	public const DONE = 'done';

	/**
	 * The index the report reads is still being built.
	 */
	public const BUILDING = 'building';

	/**
	 * Entries whose versions are looked up together.
	 */
	private const CHUNK = 200;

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
	 * The counts of a language's links.
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $edition_id Edition ID.
	 * @return LinkCounts
	 * @throws ServiceError When the actor may not read content, or the language does not exist.
	 */
	public function for_edition( Actor $actor, string $edition_id ): array {
		return $this->with_pages( $actor, $edition_id, 0 )['report'];
	}

	/**
	 * The counts of a language's links, with the pages that hold the links
	 * to pages without a version in this language: how many there are, and
	 * the first ones in ID order. The SEO check asks batch by batch: every
	 * link and every page counts in the one batch that reads its page, so
	 * the counts of the batches add up to those of the whole language.
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $edition_id Edition ID.
	 * @param int    $first      Pages to name; 0 leaves the pages out.
	 * @param int    $after      The last page of the batch before, 0 for the first.
	 * @param int    $limit      Pages read at most.
	 * @return array{report:LinkCounts,pages:Pages,looked_at:list<int>} `looked_at` are the pages read.
	 * @throws ServiceError When the actor may not read content, or the language does not exist.
	 */
	public function with_pages( Actor $actor, string $edition_id, int $first, int $after = 0, int $limit = PHP_INT_MAX ): array {
		$this->policy->require_read_content( $actor );

		$edition = $this->registry->get( $edition_id );
		$index   = self::index_state();
		$rows    = $this->rows( $edition, $after, $limit );
		$counts  = array(
			'links'           => 0,
			'own_language'    => 0,
			'mapped'          => 0,
			'other_language'  => 0,
			'other_addresses' => 0,
			'not_checked'     => 0,
		);
		$foreign = array();
		$numbers = array();
		$holders = array();

		foreach ( $rows as $row ) {
			$links = LinkIndex::valid( $row['links'] );

			if ( null === $links ) {
				// Not indexed yet (or indexed on another site): every address waits.
				$post  = get_post( $row['id'] );
				$found = $post instanceof WP_Post ? count( ( new LinkIndex() )->addresses( $post )['links'] ) : 0;

				$counts['links']       += $found;
				$counts['not_checked'] += $found;
				continue;
			}

			foreach ( $links['links'] as $entry ) {
				++$counts['links'];
				$parsed = LinkIndex::parse( $entry );

				if ( null === $entry || LinkIndex::NOT_FOUND === $entry ) {
					++$counts['not_checked'];
				} elseif ( null === $parsed ) {
					++$counts['other_addresses'];
				} elseif ( $parsed['edition'] === $edition->id ) {
					++$counts['own_language'];
				} else {
					$foreign[ $entry ] = ( $foreign[ $entry ] ?? 0 ) + 1;

					if ( $first > 0 ) {
						// The posts that hold each counted link, as numbers of their entries.
						$numbers[ $entry ]     ??= count( $numbers );
						$holders[ $row['id'] ][] = $numbers[ $entry ];
					}
				}
			}
		}//end foreach

		$sources = array(
			'mapped'         => array(),
			'other_language' => array(),
		);
		$without = array();

		foreach ( array_chunk( array_keys( $foreign ), self::CHUNK ) as $chunk ) {
			$versions = ContentLinks::versions( $chunk, $edition->id );

			foreach ( $chunk as $entry ) {
				$count  = $foreign[ $entry ];
				$group  = isset( $versions[ $entry ] ) ? 'mapped' : 'other_language';
				$source = LinkIndex::parse( $entry )['edition'] ?? '';

				$counts[ $group ]            += $count;
				$sources[ $group ][ $source ] = true;

				if ( 'other_language' === $group && isset( $numbers[ $entry ] ) ) {
					$without[ $numbers[ $entry ] ] = true;
				}
			}
		}

		$pages = array();

		foreach ( $holders as $post_id => $held ) {
			foreach ( $held as $number ) {
				if ( isset( $without[ $number ] ) ) {
					$pages[] = $post_id;
					break;
				}
			}
		}

		return array(
			'report'    => array( 'edition' => $edition->id ) + $counts + array(
				'index'    => $index,
				'sentence' => self::sentence( $edition, $counts, array_map( 'array_keys', $sources ), $index ),
			),
			'pages'     => array(
				'count' => count( $pages ),
				'first' => array_slice( $pages, 0, max( 0, $first ) ),
			),
			'looked_at' => array_column( $rows, 'id' ),
		);
	}

	/**
	 * The published pages of a language whose links lead into hidden
	 * languages, by hidden language: how many there are, and the first ones
	 * in ID order. A link leads into a hidden language when its address is
	 * one of that language's (its prefix, domain or argument), such as a
	 * hidden market's `/at/kaffee/` that shows a German post, or when it
	 * shows a page of that language. A link whose target has a published
	 * version in the page's own language leads visitors there, so it does
	 * not count. Batch by batch, as `with_pages()`.
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $edition_id Edition ID of the pages.
	 * @param int    $first      Pages to name.
	 * @param int    $after      The last page of the batch before, 0 for the first.
	 * @param int    $limit      Pages read at most.
	 * @return array{found:array<string,Pages>,looked_at:list<int>} `found` by the hidden edition's ID; `looked_at` are the pages read.
	 * @throws ServiceError When the actor may not read content, or the language does not exist.
	 */
	public function into_hidden( Actor $actor, string $edition_id, int $first, int $after, int $limit ): array {
		$this->policy->require_read_content( $actor );

		$edition = $this->registry->get( $edition_id );
		$hidden  = array();

		foreach ( $this->registry->all() as $other ) {
			if ( ! $other->is_live() && $other->id !== $edition->id ) {
				$hidden[ $other->id ] = true;
			}
		}

		$rows    = array() === $hidden ? array() : $this->rows( $edition, $after, $limit );
		$holders = array();
		$targets = array();
		$named   = array();

		foreach ( $rows as $row ) {
			foreach ( LinkIndex::valid( $row['links'] )['links'] ?? array() as $address => $entry ) {
				$language = self::hidden_language_of( $address, $entry, $hidden );

				if ( null === $language ) {
					continue;
				}

				$targets[ $address ]               = $language;
				$holders[ $row['id'] ][ $address ] = true;

				if ( null !== $entry && null !== LinkIndex::parse( $entry ) ) {
					$named[ $address ] = $entry;
				}
			}
		}

		foreach ( array_chunk( array_values( array_unique( $named ) ), self::CHUNK ) as $chunk ) {
			$versions = ContentLinks::versions( $chunk, $edition->id );
			$targets  = array_diff_key( $targets, array_filter( $named, static fn ( string $entry ): bool => isset( $versions[ $entry ] ) ) );
		}

		$found = array();

		foreach ( $holders as $post_id => $entries ) {
			foreach ( array_unique( array_intersect_key( $targets, $entries ) ) as $language ) {
				$found[ $language ] ??= array(
					'count' => 0,
					'first' => array(),
				);
				++$found[ $language ]['count'];

				if ( count( $found[ $language ]['first'] ) < $first ) {
					$found[ $language ]['first'][] = $post_id;
				}
			}
		}

		return array(
			'found'     => $found,
			'looked_at' => array_column( $rows, 'id' ),
		);
	}

	/**
	 * The hidden language a link leads into, or null: the language of its
	 * address when that one is hidden, else the language of the page it
	 * shows. An address that answered 404 is a broken link whatever its
	 * language, and one not read yet shows nothing known.
	 *
	 * @param string             $address The link's address, as the index keeps it.
	 * @param string|null        $entry   What it shows.
	 * @param array<string,true> $hidden  Hidden languages by ID.
	 * @return string|null
	 */
	private static function hidden_language_of( string $address, ?string $entry, array $hidden ): ?string {
		if ( null === $entry || LinkIndex::NOT_FOUND === $entry ) {
			return null;
		}

		$urls  = EditionUrls::current();
		$shown = $urls->split_at_home( $address )['edition'] ?? $urls->named_in_argument( $address );

		if ( null !== $shown && isset( $hidden[ $shown->id ] ) ) {
			return $shown->id;
		}

		$parsed = LinkIndex::parse( $entry );

		return null !== $parsed && isset( $hidden[ $parsed['edition'] ] ) ? $parsed['edition'] : null;
	}

	/**
	 * Whether the link index is complete, and how many posts it still has
	 * to read: null while the posts that existed before are not even marked
	 * for it, so nothing can be counted.
	 *
	 * @return IndexState
	 */
	public static function index_state(): array {
		$index = new LinkIndex();

		if ( LinkIndex::waits_for_backfill() ) {
			return array(
				'state' => self::BUILDING,
				'left'  => null,
			);
		}

		$left = LinkIndex::is_building() ? $index->remaining() : 0;

		return array(
			'state' => $left > 0 ? self::BUILDING : self::DONE,
			'left'  => $left,
		);
	}

	/**
	 * The published posts of translated types in an edition that have an
	 * index or wait for one: only types whose posts are pages of their own,
	 * because links are mapped where such a page is served. Templates,
	 * template parts, synced patterns and navigation menus are left out:
	 * their links show inside other pages, which never map them.
	 *
	 * @param Edition $edition Edition.
	 * @param int     $after   Only posts after this one.
	 * @param int     $limit   Posts at most, in ID order.
	 * @return list<array{id:int,links:string|null}>
	 */
	private function rows( Edition $edition, int $after, int $limit ): array {
		global $wpdb;

		$types = array_values( array_filter( ( new TranslatableTypes() )->post_types(), 'is_post_type_viewable' ) );

		if ( array() === $types || ! IndexTable::is_ready() ) {
			return array();
		}

		$in      = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$is_main = $this->registry->document()->is_main( $edition->id ) ? 1 : 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A report asked for on purpose; $in holds one placeholder per post type.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS id, m.meta_value AS links
				FROM %i AS p
				LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
				LEFT JOIN %i AS m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.ID > %d AND p.post_status = 'publish' AND p.post_type IN ({$in})
				AND ( ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) )
				AND ( m.meta_id IS NOT NULL OR EXISTS ( SELECT 1 FROM %i AS w WHERE w.post_id = p.ID AND w.meta_key = %s ) )
				ORDER BY p.ID LIMIT %d",
				...array_merge(
					array( $wpdb->posts, ( new IndexTable() )->name(), $wpdb->postmeta, LinkIndex::META, $after ),
					$types,
					array( $edition->id, $is_main, $wpdb->postmeta, LinkIndex::PENDING_META, $limit )
				)
			),
			ARRAY_A
		);
		// phpcs:enable

		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[] = array(
				'id'    => (int) $row['id'],
				'links' => isset( $row['links'] ) ? (string) $row['links'] : null,
			);
		}

		return $found;
	}

	/**
	 * One sentence per count that is not 0, after one about the index while
	 * it is still being built.
	 *
	 * @param Edition $edition The report's edition.
	 * @param array   $counts  Counts.
	 * @phpstan-param Counts $counts
	 * @param array   $sources The editions links of each kind point into.
	 * @phpstan-param array{mapped:list<string>,other_language:list<string>} $sources
	 * @param array   $index   Whether the link index is complete.
	 * @phpstan-param IndexState $index
	 * @return string
	 */
	private static function sentence( Edition $edition, array $counts, array $sources, array $index ): string {
		$language  = Labels::language( $edition->id );
		$number    = static fn ( int $count ): string => number_format_i18n( $count );
		$from      = static fn ( array $editions ): string => 1 === count( $editions ) ? Labels::language( (string) $editions[0] ) : __( 'other languages', 'sitechorus' );
		$sentences = array();

		if ( self::BUILDING === $index['state'] ) {
			$sentences[] = null === $index['left']
				? __( 'SiteChorus has not read the links of your pages yet, so these counts are not complete.', 'sitechorus' )
				/* translators: %s: Number of pages and posts. */
				: sprintf( _n( 'SiteChorus is still reading the links of %s page, so these counts are not complete yet.', 'SiteChorus is still reading the links of %s pages, so these counts are not complete yet.', $index['left'], 'sitechorus' ), $number( $index['left'] ) );
		}

		if ( 0 === $counts['links'] ) {
			// While the index is being built, no link found says nothing about the pages.
			return array() === $sentences
				/* translators: %s: Language name, such as "English". */
				? sprintf( __( '%s pages and posts hold no links to pages of this site.', 'sitechorus' ), $language )
				: $sentences[0];
		}

		/* translators: 1: Language name, such as "English", 2: Number of links. */
		$sentences[] = sprintf( _n( '%1$s pages and posts hold %2$s link to a page of this site.', '%1$s pages and posts hold %2$s links to pages of this site.', $counts['links'], 'sitechorus' ), $language, $number( $counts['links'] ) );

		if ( $counts['own_language'] > 0 ) {
			/* translators: 1: Number of links, 2: Language name, such as "English". */
			$sentences[] = sprintf( _n( '%1$s leads to a page in %2$s.', '%1$s lead to pages in %2$s.', $counts['own_language'], 'sitechorus' ), $number( $counts['own_language'] ), $language );
		}

		if ( $counts['mapped'] > 0 ) {
			/* translators: 1: Number of links, 2: Language name, such as "German", or "other languages", 3: Language name of the pages, such as "English". */
			$sentences[] = sprintf( _n( '%1$s points to a page in %2$s that has a version in %3$s, and visitors get the version in %3$s.', '%1$s point to pages in %2$s that have a version in %3$s, and visitors get the versions in %3$s.', $counts['mapped'], 'sitechorus' ), $number( $counts['mapped'] ), $from( $sources['mapped'] ), $language );
		}

		if ( $counts['other_language'] > 0 ) {
			/* translators: 1: Number of links, 2: Language name, such as "German", or "other languages", 3: Language name of the pages, such as "English". */
			$sentences[] = sprintf( _n( '%1$s leads to a page in %2$s without a version in %3$s.', '%1$s lead to pages in %2$s without a version in %3$s.', $counts['other_language'], 'sitechorus' ), $number( $counts['other_language'] ), $from( $sources['other_language'] ), $language );
		}

		if ( $counts['other_addresses'] > 0 ) {
			/* translators: %s: Number of links. */
			$sentences[] = sprintf( _n( '%s leads to an address that shows no page, post or category, such as a file.', '%s lead to addresses that show no page, post or category, such as files and archives.', $counts['other_addresses'], 'sitechorus' ), $number( $counts['other_addresses'] ) );
		}

		if ( $counts['not_checked'] > 0 ) {
			/* translators: %s: Number of links. */
			$sentences[] = sprintf( _n( '%s is not checked yet, or led to no page when it was last checked.', '%s are not checked yet, or led to no page when they were last checked.', $counts['not_checked'], 'sitechorus' ), $number( $counts['not_checked'] ) );
		}

		return implode( ' ', $sentences );
	}
}
