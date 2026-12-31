<?php
/**
 * One run of the IndexNow send.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use Generator;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Query\FallbackSelection;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * What the action `sitechorus_indexnow_send` does, in the background only:
 *
 * - Nothing before the clock allows it (`IndexNow::may_send_at()`); the
 *   run then schedules itself for that time.
 * - At most one request per host, and a request carries either one launch
 *   or changed pages: a waiting launch goes first, and that host's changed
 *   pages follow in a later run.
 * - A launch becomes its home address (when indexable), then its terms of
 *   translated taxonomies, then its published pages and posts, by ID,
 *   loaded a page at a time and checked with `Indexability`. A market
 *   language's launch goes on with its market pages and its market term
 *   archives, at their market addresses: what its sitemaps list besides
 *   its own content. A live market language that starts showing pages of
 *   another language waits at `market_post:0` and sends only those two
 *   steps. A launch larger than one request keeps the last object sent
 *   and continues after it.
 *   Launches wait while an import from Polylang runs: it makes its
 *   languages live before it moves their pages in.
 * - Changed pages become their addresses: their own with
 *   `get_permalink()` (in the page's language), and the market address in
 *   every live market language that shows them as a market page when the
 *   run sends them. Pages no longer published, not indexable, in a
 *   language that is no longer live, or whose own address is on another
 *   host than the site's live languages leave the queue unsent; a market
 *   address on such a host is left out.
 * - No request follows a redirect.
 *
 * Answers: 200 and 202 are accepted; 400, 403 and 422 refused; 429 stops
 * the run and keeps everything unsent queued until `Retry-After` (or an
 * hour); anything else, or no answer, is unclear. Refused and unclear
 * addresses are not sent again. Each request writes one Activity line,
 * except a 429 and a refusal with the same reason as the last one of its
 * host.
 *
 * @phpstan-import-type Last from IndexNowState
 * @phpstan-import-type State from IndexNowState
 * @phpstan-type Request array{host:string,kind:string,edition:string|null,urls:list<string>,posts:list<int>,last:string|null,done:bool,market:bool}
 * @phpstan-type Answer array{result:string,status:int|null,retry_after:int|null}
 */
final class IndexNowRun {

	/**
	 * Posts or terms loaded at a time.
	 */
	private const PAGE = 500;

	/**
	 * IDs read at a time, as many as a full request takes: finding 500 of a
	 * market language's pages can cost the database as much as finding all.
	 */
	private const IDS = IndexNow::LIMIT;

	/**
	 * Addresses an Activity line keeps in its details.
	 */
	private const LISTED = 100;

	/**
	 * What a launch goes through after its home, in this order, as the
	 * position it keeps names it: the language's own terms and posts, then
	 * the posts and the term archives a market language shows from others.
	 */
	private const STEPS       = array( ObjectRef::TERM, ObjectRef::POST, self::MARKET_POST, self::MARKET_TERM );
	private const MARKET_POST = 'market_post';
	private const MARKET_TERM = 'market_term';

	/**
	 * The longest wait a `Retry-After` may ask for, in seconds.
	 */
	private const LONGEST_WAIT = 86400;

	/**
	 * Queue.
	 *
	 * @var IndexNowQueue
	 */
	private IndexNowQueue $queue;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $log;

	/**
	 * Addresses one request carries at most.
	 *
	 * @var int
	 */
	private int $limit;

	/**
	 * Whether an address may be indexed.
	 *
	 * @var Indexability
	 */
	private Indexability $indexability;

	/**
	 * Post types whose pages are sent, as keys; read once per run.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $post_types = null;

	/**
	 * Create a run.
	 *
	 * @param IndexNowQueue|null $queue        Queue.
	 * @param ActivityLog|null   $log          Activity log.
	 * @param int                $limit        Addresses one request carries at most.
	 * @param Indexability|null  $indexability Whether an address may be indexed.
	 */
	public function __construct( ?IndexNowQueue $queue = null, ?ActivityLog $log = null, int $limit = IndexNow::LIMIT, ?Indexability $indexability = null ) {
		$this->queue        = $queue ?? new IndexNowQueue();
		$this->log          = $log ?? new ActivityLog();
		$this->limit        = max( 1, $limit );
		$this->indexability = $indexability ?? new Indexability();
	}

	/**
	 * Send what waits, as far as the clock allows.
	 */
	public function run(): void {
		if ( ! ( new SettingsStore() )->get()->indexnow ) {
			return;
		}

		// Nothing waiting may go out while the site asks search engines not to index it.
		if ( Indexability::discouraged() ) {
			$this->queue->clear();
			return;
		}

		// IndexNow cannot fetch the key file and would refuse everything. What waits goes out once addresses are readable again.
		if ( ! IndexNow::can_serve_key_file() ) {
			return;
		}

		$queued = $this->queue->all();

		if ( array() === $queued['posts'] && array() === $queued['launches'] ) {
			return;
		}

		$may = IndexNow::may_send_at( IndexNowState::get() );

		if ( time() < $may ) {
			IndexNow::schedule_at( $may );
			return;
		}

		$key      = IndexNowState::ensure_key();
		$document = ( new EditionRegistry() )->document();
		// An import from Polylang makes its languages live before it moves their pages in, so their launches wait until it is done.
		$launches = null === ( new ImportService() )->running() ? $this->launch_requests( $queued['launches'], $document ) : array();
		$busy     = array_fill_keys( array_column( $launches, 'host' ), true );

		$this->send_all( array_merge( $launches, $this->change_requests( $queued['posts'], $document, $busy ) ), $key );

		if ( $this->queue->has_work() ) {
			IndexNow::schedule_at( max( time() + IndexNow::DELAY, IndexNow::may_send_at( IndexNowState::get() ) ) );
		}
	}

	/**
	 * One request for the first waiting launch of each host. A launch of a
	 * language that is no longer live, or with nothing left to send, ends.
	 *
	 * @param array<string,string|null> $launches Launches and the last object each sent.
	 * @param EditionsDocument          $document Editions.
	 * @return list<Request>
	 */
	private function launch_requests( array $launches, EditionsDocument $document ): array {
		$requests = array();
		$busy     = array();

		foreach ( $launches as $id => $last ) {
			$id      = (string) $id;
			$edition = $document->find( $id );

			if ( null === $edition || ! $edition->is_live() ) {
				$this->queue->advance_launch( $id, null );
				continue;
			}

			$host = self::home_host( $edition );

			if ( isset( $busy[ $host ] ) ) {
				continue;
			}

			$chunk = $this->launch_chunk( $edition, $last, $host );

			if ( array() === $chunk['urls'] ) {
				$this->queue->advance_launch( $id, null );
				continue;
			}

			$busy[ $host ] = true;
			$requests[]    = array(
				'host'    => $host,
				'kind'    => 'launch',
				'edition' => $id,
				'urls'    => $chunk['urls'],
				'posts'   => array(),
				'last'    => $chunk['last'],
				'done'    => $chunk['done'],
				// Market steps queued on their own, or a launch that got to them: only what the language shows from others.
				'market'  => null !== $last && 1 === preg_match( '/^market_(post|term):/', $last ),
			);
		}//end foreach

		return $requests;
	}

	/**
	 * The host a language's pages are sent for: its home's. An address on
	 * another host is not the site's to announce.
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	private static function home_host( Edition $edition ): string {
		return IndexNow::host_of( EditionUrls::current()->home( $edition ) );
	}

	/**
	 * The next addresses of a launch, after the last object it sent: its
	 * home, then its terms, then its pages and posts, then its market pages
	 * and market term archives, until one request is full.
	 *
	 * @param Edition     $edition The language that went live.
	 * @param string|null $last    The last object sent: `home`, or a step and its ID (`term:<id>`, `post:<id>`, `market_post:<id>`, `market_term:<id>`); null for none.
	 * @param string      $host    The language's host.
	 * @return array{urls:list<string>,last:string|null,done:bool}
	 */
	private function launch_chunk( Edition $edition, ?string $last, string $host ): array {
		$home = EditionUrls::current()->home( $edition );
		// The home goes out first, never again as the address of its front page.
		$seen = array( $home => true );
		$urls = array();

		if ( null === $last ) {
			$last = 'home';
			$url  = $this->home_address( $edition );

			if ( null !== $url && IndexNow::host_of( $url ) === $host ) {
				$urls[]       = $url;
				$seen[ $url ] = true;
			}

			if ( count( $urls ) >= $this->limit ) {
				return array(
					'urls' => $urls,
					'last' => $last,
					'done' => false,
				);
			}
		}

		[ $kind, $after ] = self::position( $last );

		foreach ( self::steps_from( $kind, $edition ) as $step ) {
			foreach ( $this->launch_objects( $step, $edition, $step === $kind ? $after : 0 ) as [ $id, $url ] ) {
				$last = $step . ':' . $id;

				if ( null === $url || isset( $seen[ $url ] ) || IndexNow::host_of( $url ) !== $host ) {
					continue;
				}

				$urls[]       = $url;
				$seen[ $url ] = true;

				if ( count( $urls ) >= $this->limit ) {
					return array(
						'urls' => $urls,
						'last' => $last,
						'done' => false,
					);
				}
			}
		}//end foreach

		return array(
			'urls' => $urls,
			'last' => $last,
			'done' => true,
		);
	}

	/**
	 * Where a launch continues: the step and the ID it sent last.
	 *
	 * @param string $last `home`, or a step and its ID.
	 * @return array{0:string,1:int}
	 */
	private static function position( string $last ): array {
		if ( 1 === preg_match( '/^(' . implode( '|', self::STEPS ) . '):([0-9]+)$/', $last, $match ) ) {
			return array( $match[1], (int) $match[2] );
		}

		return array( ObjectRef::TERM, 0 );
	}

	/**
	 * A step of a language's launch and those after it. A language that
	 * shows no market pages ends with its own posts.
	 *
	 * @param string  $step    Step.
	 * @param Edition $edition The language that went live.
	 * @return list<string>
	 */
	private static function steps_from( string $step, Edition $edition ): array {
		$steps = array_slice( self::STEPS, (int) array_search( $step, self::STEPS, true ) );

		return MarketPages::uses_market_pages( $edition, EditionUrls::current()->document() ) ? $steps : array_values( array_diff( $steps, array( self::MARKET_POST, self::MARKET_TERM ) ) );
	}

	/**
	 * The language's home address, when it may be indexed.
	 *
	 * @param Edition $edition Edition.
	 * @return string|null
	 */
	private function home_address( Edition $edition ): ?string {
		foreach ( ( new Alternates( $this->indexability ) )->for_home( $edition ) as $alternate ) {
			if ( $alternate->edition->id === $edition->id ) {
				return $alternate->indexable() ? $alternate->url : null;
			}
		}

		return null;
	}

	/**
	 * The objects of a launch's step after an ID, in ID order, each with its
	 * address, or null when it may not be indexed. Loads one page of objects
	 * at a time and lets go of them before the next.
	 *
	 * @param string  $step    Step.
	 * @param Edition $edition Edition.
	 * @param int     $after   The last ID already sent.
	 * @return Generator<int,array{0:int,1:string|null}>
	 */
	private function launch_objects( string $step, Edition $edition, int $after ): Generator {
		$terms    = in_array( $step, array( ObjectRef::TERM, self::MARKET_TERM ), true );
		$market   = in_array( $step, array( self::MARKET_POST, self::MARKET_TERM ), true );
		$subtypes = $terms
			? array_values( array_filter( $market ? MarketTerms::taxonomies() : ( new TranslatableTypes() )->taxonomies(), 'is_taxonomy_viewable' ) )
			: array_keys( $market ? array_intersect_key( $this->post_types(), array_flip( MarketPages::types() ) ) : $this->post_types() );

		if ( array() === $subtypes ) {
			return;
		}

		$loaded = false;

		do {
			$found = $market ? self::market_ids( $step, $edition, $subtypes, $after ) : $this->launch_ids( $step, $edition->id, $subtypes, $after );

			foreach ( array_chunk( $found, self::PAGE ) as $ids ) {
				if ( $loaded ) {
					self::let_go();
				}

				$loaded = true;

				if ( $terms ) {
					_prime_term_caches( $ids, true );
				} else {
					_prime_post_caches( $ids, true, true );
				}

				// The archive of a market language's own term may list nothing but market pages.
				if ( ObjectRef::TERM === $step && MarketPages::uses_market_pages( $edition, EditionUrls::current()->document() ) ) {
					( new MarketTerms() )->prime( array_values( array_filter( array_map( 'get_term', $ids ), static fn ( mixed $term ): bool => $term instanceof WP_Term ) ), $edition, true );
				}

				foreach ( $ids as $id ) {
					yield array( $id, $terms ? $this->term_address( $id, $edition, $market ) : $this->post_address( $id, $edition ) );
					$after = $id;
				}
			}//end foreach

			$more = count( $found ) === self::IDS;
		} while ( $more );
	}

	/**
	 * A language's term or published post IDs after an ID, as many as one
	 * request takes.
	 *
	 * @param string   $type     `term` or `post`.
	 * @param string   $edition  Edition ID.
	 * @param string[] $subtypes Taxonomies or post types.
	 * @phpstan-param list<string> $subtypes
	 * @param int      $after    The last ID already read.
	 * @return list<int>
	 */
	private function launch_ids( string $type, string $edition, array $subtypes, int $after ): array {
		global $wpdb;

		$in    = implode( ', ', array_fill( 0, count( $subtypes ), '%s' ) );
		$index = ( new IndexTable() )->name();

		if ( ObjectRef::TERM === $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads SiteChorus's own index; one placeholder per taxonomy.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM %i WHERE edition = %s AND object_type = %s AND object_id > %d AND subtype IN ({$in}) ORDER BY object_id LIMIT %d", $index, $edition, ObjectRef::TERM, $after, ...array_merge( $subtypes, array( self::IDS ) ) ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads SiteChorus's own index with the posts table; one placeholder per post type.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT i.object_id FROM %i AS i INNER JOIN %i AS p ON p.ID = i.object_id WHERE i.edition = %s AND i.object_type = %s AND i.object_id > %d AND p.post_status = 'publish' AND p.post_type IN ({$in}) ORDER BY i.object_id LIMIT %d", $index, $wpdb->posts, $edition, ObjectRef::POST, $after, ...array_merge( $subtypes, array( self::IDS ) ) ) );
		}

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * The IDs of what a market language shows from other languages after an
	 * ID, as many as one request takes: the posts or the term archives its
	 * sitemaps list besides its own.
	 *
	 * @param string   $step     `market_post` or `market_term`.
	 * @param Edition  $market   Market language.
	 * @param string[] $subtypes Post types or taxonomies.
	 * @phpstan-param list<string> $subtypes
	 * @param int      $after    The last ID already read.
	 * @return list<int>
	 */
	private static function market_ids( string $step, Edition $market, array $subtypes, int $after ): array {
		global $wpdb;

		$document = EditionUrls::current()->document();
		$index    = ( new IndexTable() )->name();
		$in       = implode( ', ', array_fill( 0, count( $subtypes ), '%s' ) );

		// The conditions are built from escaped IDs, names and types. The casts let Plugin Check's scan see that; it cannot follow the builders.
		if ( self::MARKET_TERM === $step ) {
			$listed = (string) MarketTerms::sitemap_condition( $market, $document, 't', 'tt', 'i', $subtypes, false );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One placeholder per taxonomy; the condition of MarketTerms holds no placeholders.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id LEFT JOIN %i AS i ON (i.object_type = %s AND i.object_id = t.term_id) WHERE t.term_id > %d AND tt.taxonomy IN ({$in}) AND {$listed} ORDER BY t.term_id LIMIT %d", $wpdb->terms, $wpdb->term_taxonomy, $index, ObjectRef::TERM, $after, ...array_merge( $subtypes, array( self::IDS ) ) ) );
		} else {
			$shown = (string) FallbackSelection::for_edition( $market, $document, true )?->condition( 'i', esc_sql( $index ), $wpdb->posts, $document, 'p' );

			if ( '' === $shown ) {
				return array();
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One placeholder per post type; the condition is escaped where FallbackSelection builds it.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i AS p LEFT JOIN %i AS i ON (i.object_type = %s AND i.object_id = p.ID) WHERE p.ID > %d AND p.post_status = 'publish' AND (i.edition IS NULL OR i.edition <> %s) AND p.post_type IN ({$in}) AND {$shown} ORDER BY p.ID LIMIT %d", $wpdb->posts, $index, ObjectRef::POST, $after, $market->id, ...array_merge( $subtypes, array( self::IDS ) ) ) );
		}//end if

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * A launch term's address, when its archive may be indexed.
	 *
	 * @param int     $id      Term ID.
	 * @param Edition $edition Edition.
	 * @param bool    $market  Whether the language shows the archive from another one; it lists something there then.
	 * @return string|null
	 */
	private function term_address( int $id, Edition $edition, bool $market = false ): ?string {
		$term = get_term( $id );

		if ( ! $term instanceof WP_Term || ! $this->indexability->of_term( $term, $edition, $market ? 1 : null )->indexable ) {
			return null;
		}

		$url = EditionUrls::current()->term_in( $term, $edition );

		return '' !== $url ? $url : null;
	}

	/**
	 * A post's address in a language that just went live, or in a market
	 * language that shows it as a market page, when it may be indexed.
	 *
	 * @param int     $id      Post ID.
	 * @param Edition $edition Edition.
	 * @return string|null
	 */
	private function post_address( int $id, Edition $edition ): ?string {
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || ! $this->indexability->of_post( $post, $edition )->indexable ) {
			return null;
		}

		$url = EditionUrls::current()->post_in( $post, $edition );

		return '' !== $url ? $url : null;
	}

	/**
	 * One request per host for the changed pages, without the hosts whose
	 * launch goes out in this run. Takes what it sends, and what may no
	 * longer be sent, out of the queue; the rest stays for the next run.
	 *
	 * @param int[]              $posts    Queued post IDs, oldest first.
	 * @phpstan-param list<int> $posts
	 * @param EditionsDocument   $document Editions.
	 * @param array<string,bool> $busy     Hosts with a launch in this run.
	 * @return list<Request>
	 */
	private function change_requests( array $posts, EditionsDocument $document, array $busy ): array {
		$editions = new ObjectEditions();
		$requests = array();
		$seen     = array();
		$taken    = array();
		$hosts    = array();

		foreach ( $document->all() as $edition ) {
			if ( $edition->is_live() ) {
				$hosts[ self::home_host( $edition ) ] = true;
			}
		}

		foreach ( array_chunk( $posts, self::PAGE ) as $page => $chunk ) {
			if ( $page > 0 ) {
				self::let_go();
			}

			_prime_post_caches( $chunk, true, true );

			foreach ( $this->changed_addresses( $chunk, $document, $editions, $hosts ) as $post_id => $by_host ) {
				// A host's changed pages wait for its launch; beyond one full request they wait for the next run. A page waits with all its addresses, so none goes out twice.
				foreach ( $by_host as $host => $addresses ) {
					$listed = count( $requests[ $host ]['urls'] ?? array() );

					if ( isset( $busy[ $host ] ) || ( $listed > 0 && $listed + count( array_diff_key( $addresses, $seen[ $host ] ?? array() ) ) > $this->limit ) ) {
						continue 2;
					}
				}

				foreach ( $by_host as $host => $addresses ) {
					$requests[ $host ] ??= array(
						'host'    => (string) $host,
						'kind'    => 'changes',
						'edition' => null,
						'urls'    => array(),
						'posts'   => array(),
						'last'    => null,
						'done'    => true,
						'market'  => false,
					);

					$new                          = array_diff_key( $addresses, $seen[ $host ] ?? array() );
					$seen[ $host ]                = ( $seen[ $host ] ?? array() ) + $new;
					$requests[ $host ]['urls']    = array_merge( $requests[ $host ]['urls'], array_keys( $new ) );
					$requests[ $host ]['posts'][] = $post_id;
				}

				$taken[] = $post_id;
			}//end foreach
		}//end foreach

		$this->queue->take( $taken );

		return array_values( $requests );
	}

	/**
	 * The addresses of changed pages, as keys by their hosts: each page's
	 * own, and its market address in every live market language that shows it
	 * as a market page now, for visitors. None for a page that may no longer
	 * be sent, or whose own address is not on one of the site's hosts: a
	 * filter or another plugin may move an address to a host that is not the
	 * site's. A market address on such a host is left out. What the market
	 * languages show is read for all pages at once.
	 *
	 * @param int[]            $post_ids Post IDs.
	 * @phpstan-param list<int> $post_ids
	 * @param EditionsDocument $document Editions.
	 * @param ObjectEditions   $editions Editions of objects.
	 * @param array            $hosts    The home hosts of the live languages, as keys.
	 * @phpstan-param array<string,true> $hosts
	 * @return array<int,array<string,array<string,true>>> By post ID.
	 */
	private function changed_addresses( array $post_ids, EditionsDocument $document, ObjectEditions $editions, array $hosts ): array {
		$pages   = new MarketPages();
		$markets = array_filter( MarketPages::markets( $document ), static fn ( Edition $market ): bool => $market->is_live() );
		$found   = array();

		if ( array() !== $markets ) {
			$pages->prime( array_values( array_filter( array_map( 'get_post', $post_ids ), static fn ( mixed $post ): bool => $post instanceof WP_Post ) ) );
		}

		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			$own  = $this->changed_address( $post_id, $document, $editions );
			$host = null === $own ? '' : IndexNow::host_of( $own );

			if ( null === $own || ! isset( $hosts[ $host ] ) || ! $post instanceof WP_Post ) {
				$found[ $post_id ] = array();
				continue;
			}

			$found[ $post_id ] = array( $host => array( $own => true ) );

			if ( array() === $markets ) {
				continue;
			}

			foreach ( $markets as $market ) {
				$url = $pages->is_shown( $post, $market, true ) ? $this->post_address( $post_id, $market ) : null;

				if ( null !== $url && isset( $hosts[ IndexNow::host_of( $url ) ] ) ) {
					$found[ $post_id ][ IndexNow::host_of( $url ) ][ $url ] = true;
				}
			}
		}//end foreach

		return $found;
	}

	/**
	 * A changed page's own address, in the main language for a page of a type
	 * that is not translated, or null when it may no longer be sent: it is
	 * gone, not published, not indexable, or its language is no longer live.
	 *
	 * @param int              $post_id  Post ID.
	 * @param EditionsDocument $document Editions.
	 * @param ObjectEditions   $editions Editions of objects.
	 * @return string|null
	 */
	private function changed_address( int $post_id, EditionsDocument $document, ObjectEditions $editions ): ?string {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! IndexNow::sendable_type( $post->post_type ) ) {
			return null;
		}

		$shared  = SharedContent::is_post_type( $post->post_type );
		$id      = $shared ? $document->main()->id : $editions->of_post( $post );
		$edition = null === $id ? null : $document->find( $id );

		if ( null === $edition || ! $edition->is_live() || ! $this->indexability->of_post( $post, $edition )->indexable ) {
			return null;
		}

		$url = get_permalink( $post );

		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}

		return $shared ? SharedContent::address( $url ) : $url;
	}

	/**
	 * The translated post types whose pages are sent.
	 *
	 * @return array<string,int>
	 */
	private function post_types(): array {
		$this->post_types ??= array_flip( array_values( array_filter( ( new TranslatableTypes() )->post_types(), array( IndexNow::class, 'sendable_type' ) ) ) );

		return $this->post_types;
	}

	/**
	 * Send the requests in order and record what came back. A 429 stops
	 * the run: that request and every later one stay queued.
	 *
	 * @param array  $requests Requests.
	 * @phpstan-param list<Request> $requests
	 * @param string $key      Key.
	 */
	private function send_all( array $requests, string $key ): void {
		$state   = IndexNowState::get();
		$results = array();
		$waiting = null;

		foreach ( $requests as $position => $request ) {
			$answer = $this->send( $request, $key );

			if ( 'waiting' === $answer['result'] ) {
				$until               = time() + ( $answer['retry_after'] ?? HOUR_IN_SECONDS );
				$state['wait_until'] = IndexNowState::iso( $until );
				$waiting             = self::last(
					$request,
					$answer,
					/* translators: %s: Time, such as "10:40". */
					sprintf( __( 'IndexNow asked SiteChorus to wait. It sends the addresses again after %s.', 'sitechorus' ), (string) wp_date( (string) get_option( 'time_format' ), $until ) )
				);

				$this->queue->put_back( array_merge( array(), ...array_column( array_slice( $requests, $position ), 'posts' ) ) );
				break;
			}

			if ( 'launch' === $request['kind'] ) {
				$this->queue->advance_launch( (string) $request['edition'], $request['done'] ? null : $request['last'] );
			}

			$sentence  = $this->sentence( $request, $answer, $key );
			$results[] = self::last( $request, $answer, $sentence );
			$state     = $this->record( $state, $request, $answer, $sentence );
		}//end foreach

		if ( array() === $requests ) {
			return;
		}

		$stored               = IndexNowState::get();
		$stored['sent_at']    = IndexNowState::iso( time() );
		$stored['wait_until'] = null === $waiting ? null : $state['wait_until'];
		$stored['refused']    = $state['refused'];
		$stored['last']       = self::shown( $results, $waiting );

		IndexNowState::save( $stored );
	}

	/**
	 * Send one request.
	 *
	 * @param array  $request Request.
	 * @phpstan-param Request $request
	 * @param string $key     Key.
	 * @return Answer
	 */
	private function send( array $request, string $key ): array {
		$response = wp_remote_post(
			IndexNow::ENDPOINT,
			array(
				'timeout'     => 15,
				// The key and the addresses go to IndexNow only, never to wherever an answer points.
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'        => (string) wp_json_encode(
					array(
						'host'        => $request['host'],
						'key'         => $key,
						'keyLocation' => IndexNow::key_url( $key, $request['host'] ),
						'urlList'     => $request['urls'],
					),
					JSON_UNESCAPED_SLASHES
				),
				'data_format' => 'body',
			)
		);

		if ( $response instanceof WP_Error ) {
			return self::answer( 'unclear', null );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		return match ( true ) {
			200 === $status, 202 === $status                  => self::answer( 'accepted', $status ),
			in_array( $status, array( 400, 403, 422 ), true ) => self::answer( 'refused', $status ),
			429 === $status                                   => self::answer( 'waiting', $status, self::retry_after( wp_remote_retrieve_header( $response, 'retry-after' ) ) ),
			default                                           => self::answer( 'unclear', null ),
		};
	}

	/**
	 * An answer.
	 *
	 * @param string   $result      `accepted`, `refused`, `waiting` or `unclear`.
	 * @param int|null $status      HTTP status; null for an unclear outcome.
	 * @param int|null $retry_after Seconds IndexNow asked to wait.
	 * @return Answer
	 */
	private static function answer( string $result, ?int $status, ?int $retry_after = null ): array {
		return array(
			'result'      => $result,
			'status'      => $status,
			'retry_after' => $retry_after,
		);
	}

	/**
	 * The seconds a `Retry-After` header asks to wait (a number of seconds
	 * or a date), at most a day; null without a usable header.
	 *
	 * @param mixed $header Header value.
	 * @return int|null
	 */
	private static function retry_after( mixed $header ): ?int {
		$header = is_array( $header ) ? reset( $header ) : $header;
		$header = is_string( $header ) ? trim( $header ) : '';

		if ( '' === $header ) {
			return null;
		}

		if ( ctype_digit( $header ) ) {
			$seconds = (int) $header;
		} else {
			$time = strtotime( $header );

			if ( false === $time ) {
				return null;
			}

			$seconds = $time - time();
		}

		return max( 0, min( self::LONGEST_WAIT, $seconds ) );
	}

	/**
	 * The sentence of a request's result.
	 *
	 * @param array  $request Request.
	 * @phpstan-param Request $request
	 * @param array  $answer  Answer.
	 * @phpstan-param Answer $answer
	 * @param string $key     Key.
	 * @return string
	 */
	private function sentence( array $request, array $answer, string $key ): string {
		$count = count( $request['urls'] );

		if ( 'accepted' === $answer['result'] ) {
			if ( 'launch' === $request['kind'] && $request['market'] ) {
				/* translators: 1: Number of pages, 2: Language name, such as "German (Austria)". */
				return sprintf( _n( 'Told search engines about %1$d market page of %2$s.', 'Told search engines about %1$d market pages of %2$s.', $count, 'sitechorus' ), $count, $this->language( $request ) );
			}

			if ( 'launch' === $request['kind'] ) {
				/* translators: 1: Number of pages, 2: Language name, such as "English". */
				return sprintf( _n( 'Told search engines about %1$d page of %2$s, which went live.', 'Told search engines about %1$d pages of %2$s, which went live.', $count, 'sitechorus' ), $count, $this->language( $request ) );
			}

			/* translators: %d: Number of pages. */
			return sprintf( _n( 'Told search engines about %d new or changed page.', 'Told search engines about %d new or changed pages.', $count, 'sitechorus' ), $count );
		}

		return match ( $answer['status'] ) {
			IndexNow::KEY_NOT_READ => IndexNow::key_not_read_sentence( IndexNow::key_url( $key, $request['host'] ) ),
			/* translators: %s: Host, such as "www.example.com". */
			422                    => sprintf( __( 'IndexNow says that these addresses do not belong to %s, or that the key does not match the key file. SiteChorus does not send these addresses again.', 'sitechorus' ), $request['host'] ),
			400                    => __( 'IndexNow could not read the request. SiteChorus does not send these addresses again.', 'sitechorus' ),
			default                => __( 'IndexNow did not answer, so SiteChorus cannot tell whether search engines got the addresses. It does not send them again; search engines find the pages on their next visit.', 'sitechorus' ),
		};
	}

	/**
	 * The name of a launch's language.
	 *
	 * @param array $request Request.
	 * @phpstan-param Request $request
	 * @return string
	 */
	private function language( array $request ): string {
		$edition = ( new EditionRegistry() )->find( (string) $request['edition'] );

		return null === $edition ? (string) $request['edition'] : $edition->name;
	}

	/**
	 * Write a request's Activity line and remember a refusal per host. A
	 * refusal with the same reason as the host's last one writes no line;
	 * an accepted request clears its host's refusal.
	 *
	 * @param array  $state    State.
	 * @phpstan-param State $state
	 * @param array  $request  Request.
	 * @phpstan-param Request $request
	 * @param array  $answer   Answer.
	 * @phpstan-param Answer $answer
	 * @param string $sentence The result's sentence.
	 * @return State
	 */
	private function record( array $state, array $request, array $answer, string $sentence ): array {
		$host    = $request['host'];
		$count   = count( $request['urls'] );
		$details = array(
			'host'      => $host,
			'kind'      => $request['kind'],
			'edition'   => $request['edition'],
			'count'     => $count,
			'status'    => $answer['status'],
			'addresses' => array_slice( $request['urls'], 0, self::LISTED ),
		);

		if ( 'accepted' === $answer['result'] ) {
			unset( $state['refused'][ $host ] );

			if ( 'launch' === $request['kind'] && $request['market'] ) {
				/* translators: 1: Number of pages, 2: Language name, such as "German (Austria)". */
				$message = sprintf( _n( 'Told search engines about %1$d market page of %2$s (IndexNow).', 'Told search engines about %1$d market pages of %2$s (IndexNow).', $count, 'sitechorus' ), $count, $this->language( $request ) );
			} elseif ( 'launch' === $request['kind'] ) {
				/* translators: 1: Number of pages, 2: Language name, such as "English". */
				$message = sprintf( _n( 'Told search engines about %1$d page of %2$s, which went live (IndexNow).', 'Told search engines about %1$d pages of %2$s, which went live (IndexNow).', $count, 'sitechorus' ), $count, $this->language( $request ) );
			} else {
				/* translators: %d: Number of pages. */
				$message = sprintf( _n( 'Told search engines about %d new or changed page (IndexNow).', 'Told search engines about %d new or changed pages (IndexNow).', $count, 'sitechorus' ), $count );
			}

			$this->log->record( Actor::system(), 'search_engines_notified', $message, null, (string) $request['edition'], '', $details );

			return $state;
		}

		$reason = 'refused' === $answer['result'] ? (string) $answer['status'] : 'unclear';

		if ( ( $state['refused'][ $host ] ?? null ) !== $reason ) {
			$message = 'refused' === $answer['result']
				/* translators: %d: Number of addresses. */
				? sprintf( _n( 'IndexNow refused %d address.', 'IndexNow refused %d addresses.', $count, 'sitechorus' ), $count ) . ' ' . $sentence
				/* translators: %d: Number of addresses. */
				: sprintf( _n( 'IndexNow did not answer about %d address. SiteChorus does not send it again.', 'IndexNow did not answer about %d addresses. SiteChorus does not send them again.', $count, 'sitechorus' ), $count );

			$this->log->record( Actor::system(), 'search_engines_refused', $message, null, (string) $request['edition'], '', $details );
		}

		$state['refused'][ $host ] = $reason;

		return $state;
	}

	/**
	 * A request's result as `last` stores it. The address of the key file
	 * stays out of it: `IndexNow::view()` adds it for people who may have it.
	 *
	 * @param array  $request  Request.
	 * @phpstan-param Request $request
	 * @param array  $answer   Answer.
	 * @phpstan-param Answer $answer
	 * @param string $sentence Sentence.
	 * @return Last
	 */
	private static function last( array $request, array $answer, string $sentence ): array {
		return array(
			'at'        => IndexNowState::iso( time() ),
			'kind'      => $request['kind'],
			'edition'   => $request['edition'],
			'host'      => $request['host'],
			'addresses' => count( $request['urls'] ),
			'result'    => $answer['result'],
			'status'    => $answer['status'],
			'sentence'  => IndexNow::KEY_NOT_READ === $answer['status'] ? IndexNow::key_not_read_sentence( null ) : $sentence,
		);
	}

	/**
	 * The run's one `last`: a refusal or an unclear outcome before a wait,
	 * a wait before a success, so a problem never hides behind a success.
	 *
	 * @param array      $results Results of the requests that got an answer.
	 * @phpstan-param list<Last> $results
	 * @param array|null $waiting The request IndexNow asked to wait for.
	 * @phpstan-param Last|null $waiting
	 * @return Last|null
	 */
	private static function shown( array $results, ?array $waiting ): ?array {
		foreach ( $results as $result ) {
			if ( 'accepted' !== $result['result'] ) {
				return $result;
			}
		}

		return $waiting ?? $results[0] ?? null;
	}

	/**
	 * Let go of the objects read so far, so a large launch or queue keeps
	 * memory flat.
	 */
	private static function let_go(): void {
		Counterparts::forget();
		MarketPages::forget();
		MarketTerms::forget();

		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
