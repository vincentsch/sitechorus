<?php
/**
 * Lists of a market language on a site with many pages and terms: what the
 * database reads grows with them, not with the pairs of them.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\VisibleTargets;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Menus\MenuLookup;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\IndexNowRun;
use SiteChorus\Seo\Integrations\SitemapRenderer;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\FakeIndexNow;
use SiteChorus\Tests\Support\MarketsTestCase;

final class LargeSiteListsTest extends MarketsTestCase {

	/**
	 * Cities with a German page each. Below each is a contact page, with
	 * the same slug everywhere.
	 */
	private const CITIES = 300;

	/**
	 * Cities whose page is left out of German (Austria): the last ones. The
	 * market pages then fill three parts of a list, each long enough for
	 * the other pages to be gathered once (`SamePath::LONG_LIST`).
	 */
	private const LEFT_OUT = 50;

	/**
	 * Cities, from the eleventh, for which some tests add a page in German
	 * (Austria) that is kept only there.
	 */
	private const ONLY_IN_AUSTRIA = 200;

	/**
	 * Added to the number of a city for the ID of its page, and of the page
	 * below it.
	 */
	private const CITY    = 500000;
	private const CONTACT = 600000;

	/**
	 * Cities in an area, the topic above those of its cities.
	 */
	private const IN_AREA = 10;

	/**
	 * Areas German (Austria) has topics for as well, with those of their
	 * cities: the first ones under the same slugs, without being linked, and
	 * the next ones as versions of the German topics.
	 */
	private const SAME_ADDRESS = 10;
	private const LINKED       = 5;

	/**
	 * Added to the number of an area or a city for the ID of its topic; more
	 * for the topic in German (Austria), and for where a term's posts are
	 * kept. The label all pages have.
	 */
	private const AREA     = 800000;
	private const TOPIC    = 810000;
	private const AUSTRIAN = 50000;
	private const KEPT     = 1000000;
	private const LABEL    = 890000;

	/**
	 * Most rows a list may read, 60 for each page and term, and most the
	 * lookups of one archive may, one for each. A visit lists posts too and
	 * may read five.
	 */
	private const PAGES        = 2 * self::CITIES + 2;
	private const TERMS        = self::CITIES + self::CITIES / self::IN_AREA + ( self::SAME_ADDRESS + self::LINKED ) * ( 1 + self::IN_AREA ) + 1;
	private const MOST         = 60 * ( self::PAGES + self::TERMS );
	private const MOST_FOR_ONE = self::PAGES + self::TERMS;

	public function set_up(): void {
		parent::set_up();

		for ( $city = 1; $city <= self::CITIES; $city++ ) {
			$pages[] = array( self::CITY + $city, "stadt-{$city}", 0, 'de' );
			$pages[] = array( self::CONTACT + $city, 'kontakt', self::CITY + $city, 'de' );
		}

		// German (Austria) has pages of its own at two of the addresses.
		$pages[] = array( 700001, 'stadt-7', 0, 'de-at' );
		$pages[] = array( 700002, 'kontakt', 700001, 'de-at' );

		$this->insert( $pages, range( self::CITY + self::CITIES - self::LEFT_OUT + 1, self::CITY + self::CITIES ) );
	}

	/**
	 * Write published pages straight into the tables.
	 *
	 * @param list<array{int,string,int,string}> $pages    ID, slug, parent page and language of each.
	 * @param list<int>                          $left_out IDs of those left out of German (Austria).
	 * @param string                             $role     Role of the pages.
	 */
	private function insert( array $pages, array $left_out, string $role = '' ): void {
		global $wpdb;

		$date  = '2026-01-05 10:00:00';
		$posts = array();
		$terms = array();
		$index = array();
		$meta  = array();

		foreach ( $pages as list( $id, $slug, $parent, $edition ) ) {
			$term    = get_term_by( 'slug', $edition, EditionTerms::POST_TAXONOMY )->term_taxonomy_id;
			$posts[] = "({$id}, '{$date}', '{$date}', '{$date}', '{$date}', 'Text', 'Seite {$id}', '', '', '', '', 'publish', '{$slug}', {$parent}, 'page')";
			$terms[] = "({$id}, {$term})";
			$index[] = "('post', {$id}, '{$edition}', 'page', '', '{$role}')";
			$meta[]  = "({$id}, '" . ( '' === $role ? '_edit_last' : GroupMeta::ROLE ) . "', '" . ( '' === $role ? '1' : $role ) . "')";
		}

		foreach ( $left_out as $id ) {
			$meta[] = "({$id}, '" . MarketPages::MARK . "', 'de-at')";
		}

		$this->write(
			array(
				$wpdb->posts                 => array( 'ID, post_date, post_date_gmt, post_modified, post_modified_gmt, post_content, post_title, post_excerpt, to_ping, pinged, post_content_filtered, post_status, post_name, post_parent, post_type', $posts ),
				$wpdb->term_relationships    => array( 'object_id, term_taxonomy_id', $terms ),
				( new IndexTable() )->name() => array( 'object_type, object_id, edition, subtype, group_id, role', $index ),
				$wpdb->postmeta              => array( 'post_id, meta_key, meta_value', $meta ),
			)
		);
	}

	/**
	 * Write rows straight into the tables: saving hundreds of pages or terms
	 * one by one takes minutes. Then let the database count its rows, as it
	 * does by itself on a site in use, so it knows which index to read.
	 *
	 * @param array<string,array{string,list<string>}> $tables Columns and rows by table.
	 */
	private function write( array $tables ): void {
		global $wpdb;

		foreach ( $tables as $table => list( $columns, $rows ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Fixed test data.
			$wpdb->query( "INSERT INTO `{$table}` ({$columns}) VALUES " . implode( ', ', $rows ) );
			$wpdb->query( "ANALYZE TABLE `{$table}`" );
			// phpcs:enable
		}

		wp_cache_flush();
		IndexTable::changed();
	}

	/**
	 * Put every page in terms whose archives German (Austria) shows: in the
	 * label `alles`, and in the topic of its city, which is below the one of
	 * its area. The topic of a city left out holds the city's page alone.
	 *
	 * German (Austria) has topics of its own for the first areas and their
	 * cities (`SAME_ADDRESS`, `LINKED`). Its page `stadt-7` is in the one of
	 * that city, and the others hold nothing of its own.
	 */
	private function put_pages_in_terms(): void {
		global $wpdb;

		$this->add_page_taxonomies();

		$terms = array( array( self::LABEL, 'alles', 'label', 0, 'de', '', 2 * self::CITIES ) );
		$posts = array( '(700001, ' . ( self::KEPT + self::AUSTRIAN + self::TOPIC + 7 ) . ')' );

		for ( $area = 1; $area <= self::CITIES / self::IN_AREA; $area++ ) {
			$group   = $area > self::SAME_ADDRESS && $area <= self::SAME_ADDRESS + self::LINKED ? "area-{$area}" : '';
			$terms[] = array( self::AREA + $area, "bereich-{$area}", 'topic', 0, 'de', $group, 0 );

			if ( $area <= self::SAME_ADDRESS + self::LINKED ) {
				$terms[] = array( self::AUSTRIAN + self::AREA + $area, "bereich-{$area}", 'topic', 0, 'de-at', $group, 0 );
			}
		}

		for ( $city = 1; $city <= self::CITIES; $city++ ) {
			$area    = (int) ceil( $city / self::IN_AREA );
			$group   = $area > self::SAME_ADDRESS && $area <= self::SAME_ADDRESS + self::LINKED ? "city-{$city}" : '';
			$pages   = $city > self::CITIES - self::LEFT_OUT ? array( self::CITY ) : array( self::CITY, self::CONTACT );
			$terms[] = array( self::TOPIC + $city, "stadt-{$city}", 'topic', self::AREA + $area, 'de', $group, count( $pages ) );

			if ( $area <= self::SAME_ADDRESS + self::LINKED ) {
				$terms[] = array( self::AUSTRIAN + self::TOPIC + $city, "stadt-{$city}", 'topic', self::AUSTRIAN + self::AREA + $area, 'de-at', $group, 7 === $city ? 1 : 0 );
			}

			foreach ( $pages as $page ) {
				$posts[] = '(' . ( $page + $city ) . ', ' . ( self::KEPT + self::TOPIC + $city ) . ')';
			}

			foreach ( array( self::CITY, self::CONTACT ) as $page ) {
				$posts[] = '(' . ( $page + $city ) . ', ' . ( self::KEPT + self::LABEL ) . ')';
			}
		}//end for

		$this->assertCount( self::TERMS, $terms );

		$names = array();
		$kinds = array();
		$index = array();
		$own   = array();

		foreach ( $terms as list( $id, $slug, $taxonomy, $parent, $edition, $group, $count ) ) {
			$language = get_term_by( 'slug', $edition, EditionTerms::TERM_TAXONOMY )->term_taxonomy_id;
			$role     = '' === $group ? '' : ( 'de' === $edition ? GroupMeta::ROLE_ORIGINAL : GroupMeta::ROLE_TRANSLATION );
			$names[]  = "({$id}, '{$slug} {$edition}', '{$slug}')";
			$kinds[]  = '(' . ( self::KEPT + $id ) . ", {$id}, '{$taxonomy}', '', {$parent}, {$count})";
			$posts[]  = '(' . ( self::KEPT + $id ) . ", {$language})";
			$index[]  = "('term', {$id}, '{$edition}', '{$taxonomy}', '{$group}', '{$role}')";

			if ( $count > 0 ) {
				$own[] = "({$id}, '" . OwnCounts::META . "', '{$count}')";
			}
		}

		$this->write(
			array(
				$wpdb->terms                 => array( 'term_id, name, slug', $names ),
				$wpdb->term_taxonomy         => array( 'term_taxonomy_id, term_id, taxonomy, description, parent, count', $kinds ),
				$wpdb->term_relationships    => array( 'object_id, term_taxonomy_id', $posts ),
				( new IndexTable() )->name() => array( 'object_type, object_id, edition, subtype, group_id, role', $index ),
				$wpdb->termmeta              => array( 'term_id, meta_key, meta_value', $own ),
			)
		);
		clean_taxonomy_cache( 'topic' );
	}

	/**
	 * Do some work and check how many rows the database reads for it.
	 *
	 * A list may read 60 for each page and term of the site and needs about
	 * half of that. To compare every page with every other one that has its
	 * slug, with every mark or with every page without a version takes
	 * hundreds for each, and so does looking through the pages of every term
	 * again for each archive. One page or archive may read five: those that
	 * share its slug, as WordPress does to find it, and a database can choose
	 * to read a small table from end to end.
	 *
	 * @param callable $work Work.
	 * @param string   $what What it does.
	 * @param int      $most Most rows.
	 * @return mixed What the work returned.
	 */
	private function reads_few_rows( callable $work, string $what, int $most = 60 * 2 * self::CITIES ): mixed {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counters of the connection.
		$read = static fn (): int => (int) array_sum( $wpdb->get_col( "SHOW SESSION STATUS LIKE 'Handler_read%'", 1 ) );

		wp_cache_flush();
		MarketPages::forget();
		MarketTerms::forget();
		Counterparts::forget();

		$before = $read();
		$answer = $work();
		$rows   = $read() - $before;

		$this->assertLessThan( $most, $rows, $what );

		return $answer;
	}

	/**
	 * How many objects the content list has for a status, in German
	 * (Austria) unless the filters name another language.
	 *
	 * @param string               $status  Status.
	 * @param array<string,string> $filters More filters; the posts by default.
	 * @return int
	 */
	private function listed( string $status, array $filters = array( 'kind' => 'post' ) ): int {
		$filters += array(
			'edition' => 'de-at',
			'status'  => $status,
		);
		$after    = null;
		$listed   = 0;

		do {
			$page    = ( new ContentCatalog() )->list( Actor::system(), $filters, 200, $after );
			$after   = $page['next'];
			$listed += count( $page['items'] );
		} while ( null !== $after );

		return $listed;
	}

	public function test_the_sitemap_lists_every_address_once(): void {
		wp_sitemaps_get_server()->register_rewrites();
		$this->visit( 'http://example.org/at/wp-sitemap-posts-page-1.xml' );

		$pages   = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
		$entries = array_column( $this->reads_few_rows( static fn (): array => $pages->get_url_list( 1, 'page' ), 'A part of the sitemap.' ), 'loc' );

		// The home page, the market's own two, and the German ones without the two at their addresses and those left out.
		$this->assertCount( 1 + 2 + 2 * self::CITIES - 2 - self::LEFT_OUT, $entries );
		$this->assertSame( $entries, array_values( array_unique( $entries ) ) );
		$this->assertContains( 'http://example.org/at/stadt-7/kontakt/', $entries );
		$this->assertContains( 'http://example.org/at/stadt-8/kontakt/', $entries );
		$this->assertContains( 'http://example.org/at/stadt-300/kontakt/', $entries );
		$this->assertNotContains( 'http://example.org/at/stadt-300/', $entries, 'Left out.' );
	}

	public function test_the_content_list_finds_the_pages_of_a_status(): void {
		$not_shown = 2 + self::LEFT_OUT;

		$this->assertSame( 2 * self::CITIES - $not_shown, $this->reads_few_rows( fn (): int => $this->listed( 'market_page' ), 'Market pages.' ) );
		$this->assertSame( $not_shown, $this->reads_few_rows( fn (): int => $this->listed( 'left_untranslated' ), 'Pages that are not in the market.' ) );
		$this->assertSame( 0, $this->reads_few_rows( fn (): int => $this->listed( 'missing' ), 'Missing pages.' ) );
	}

	public function test_the_overview_counts_the_pages_of_a_status(): void {
		$rows = $this->reads_few_rows( static fn (): array => ( new Coverage() )->rows( Actor::system() ), 'The numbers of every language.' );
		$rows = array_column( array_filter( $rows, static fn ( array $row ): bool => 'post' === $row['kind'] ), null, 'edition' );

		$this->assertSame( 2 * self::CITIES - 2 - self::LEFT_OUT, $rows['de-at']['market_pages'] );
		$this->assertSame( 2 + self::LEFT_OUT, $rows['de-at']['left_untranslated'] );
	}

	public function test_a_page_shares_its_address_only_with_the_page_at_its_path(): void {
		$market    = EditionUrls::current()->edition( 'de-at' );
		$same_path = static fn ( int $id ): array => ( new Counterparts() )->members( ObjectRef::post( $id ) )[0]['same_path'];

		$this->assertSame( 'http://example.org/at/stadt-8/kontakt/', $this->reads_few_rows( static fn (): ?string => ( new MarketPages() )->market_address( get_post( self::CONTACT + 8 ), $market ), 'The address of one page.', 5 * 2 * self::CITIES ) );
		$this->assertSame( array( 'de-at' ), $this->reads_few_rows( static fn (): array => $same_path( self::CONTACT + 7 ), 'The languages of one page.', 5 * 2 * self::CITIES ) );
		$this->assertSame( array(), $same_path( self::CONTACT + 8 ) );
	}

	/**
	 * German (Switzerland), which shows the pages of German (Austria) and
	 * then the German ones, on a site where most of the Austrian pages at
	 * the German ones' addresses are kept only there: the pages of many
	 * cities, and the contact page below the first of them.
	 */
	private function add_switzerland_and_pages_kept_in_austria(): void {
		$this->add_switzerland();

		for ( $city = 11; $city <= 10 + self::ONLY_IN_AUSTRIA; $city++ ) {
			$pages[] = array( 710000 + $city, "stadt-{$city}", 0, 'de-at' );
		}

		$pages[] = array( 720011, 'kontakt', 710011, 'de-at' );

		$this->insert( $pages, array(), GroupMeta::ROLE_MARKET_ONLY );
	}

	public function test_a_market_shows_pages_past_those_kept_in_a_language_on_the_way(): void {
		$this->add_switzerland_and_pages_kept_in_austria();
		wp_sitemaps_get_server()->register_rewrites();
		$this->visit( 'http://example.org/ch/wp-sitemap-posts-page-1.xml' );

		$kept    = self::ONLY_IN_AUSTRIA + 1;
		$most    = 60 * ( 2 * self::CITIES + 2 + $kept );
		$pages   = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
		$queries = get_num_queries();
		$entries = array_column( $this->reads_few_rows( static fn (): array => $pages->get_url_list( 1, 'page' ), 'A part of the sitemap.', $most ), 'loc' );
		$this->assertLessThan( 20, get_num_queries() - $queries, 'None for each page.' );

		// The home page, the two ordinary Austrian ones, and every German one but the two at their addresses.
		$this->assertCount( 1 + 2 + 2 * self::CITIES - 2, $entries );
		$this->assertSame( $entries, array_values( array_unique( $entries ) ) );
		$this->assertContains( 'http://example.org/ch/stadt-7/kontakt/', $entries );
		$this->assertContains( 'http://example.org/ch/stadt-11/kontakt/', $entries );

		$in = static fn ( string $edition ): array => array(
			'kind'    => 'post',
			'edition' => $edition,
		);

		foreach ( array(
			'de-ch' => array( 2 * self::CITIES, 2 + $kept ),
			'de-at' => array( 2 * self::CITIES - 2 - self::LEFT_OUT - $kept, 2 + self::LEFT_OUT + $kept ),
		) as $edition => list( $shown, $not_shown ) ) {
			$this->assertSame( $shown, $this->reads_few_rows( fn (): int => $this->listed( 'market_page', $in( $edition ) ), "Market pages of {$edition}.", $most ) );
			$this->assertSame( $not_shown, $this->reads_few_rows( fn (): int => $this->listed( 'left_untranslated', $in( $edition ) ), "Pages that are not in {$edition}.", $most ) );
			$this->assertSame( 0, $this->reads_few_rows( fn (): int => $this->listed( 'missing', $in( $edition ) ), "Missing pages of {$edition}.", $most ) );

			$rows = $this->reads_few_rows( static fn (): array => ( new Coverage() )->rows( Actor::system() ), 'The numbers of every language.', $most );
			$rows = array_column( array_filter( $rows, static fn ( array $row ): bool => 'post' === $row['kind'] ), null, 'edition' );
			$this->assertSame( array( $shown, $not_shown ), array( $rows[ $edition ]['market_pages'], $rows[ $edition ]['left_untranslated'] ) );
		}
	}

	public function test_one_page_past_a_kept_one_costs_what_any_page_does(): void {
		$this->add_switzerland_and_pages_kept_in_austria();

		$queries = function ( string $address, int $page ): int {
			wp_cache_flush();
			MarketPages::forget();
			Counterparts::forget();
			$before = get_num_queries();
			$this->visit( $address );
			$this->assertSame( $page, get_queried_object_id(), $address );

			return get_num_queries() - $before;
		};

		$queries( 'http://example.org/ch/stadt-250/', self::CITY + 250 );
		$any = $queries( 'http://example.org/ch/stadt-250/', self::CITY + 250 );
		$this->assertSame( $any, $queries( 'http://example.org/ch/stadt-11/', self::CITY + 11 ) );
		$this->assertSame( $any, $queries( 'http://example.org/ch/stadt-7/', 700001 ) );

		// A list names the languages as single lookups do.
		$ids  = array_merge( range( self::CITY + 1, self::CITY + self::CITIES ), range( self::CONTACT + 1, self::CONTACT + self::CITIES ) );
		$refs = array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), $ids );
		$list = $this->reads_few_rows( static fn (): array => ( new Counterparts() )->of( $refs ), 'The languages of every page.', 60 * ( 2 * self::CITIES + self::ONLY_IN_AUSTRIA ) );
		$one  = fn ( int $id ): array => $this->reads_few_rows( static fn (): array => ( new Counterparts() )->members( ObjectRef::post( $id ) ), 'The languages of one page.', 5 * ( 2 * self::CITIES + self::ONLY_IN_AUSTRIA ) )[0]['same_path'];

		foreach ( array( self::CITY, self::CONTACT ) as $kind ) {
			foreach ( array( 7, 8, 11 ) as $city ) {
				$this->assertSame( $one( $kind + $city ), $list[ ObjectRef::post( $kind + $city )->key() ][0]['same_path'], "Page {$kind} of city {$city}." );
			}
		}
	}

	/**
	 * Let contact pages link to a page in German (Switzerland), read before.
	 *
	 * @param int    $first Number of the first city.
	 * @param int    $last  Number of the last one.
	 * @param string $slug  Slug of the page.
	 * @param int    $shown The page in German (Austria) the address showed.
	 */
	private function link_contact_pages( int $first, int $last, string $slug, int $shown ): void {
		global $wpdb;

		$address = "http://example.org/ch/{$slug}/";
		$index   = array(
			'version' => LinkIndex::VERSION,
			'home'    => 'http://example.org',
			'links'   => array( $address => LinkIndex::entry( ObjectRef::post( $shown ), 'de-at' ) ),
			'meta'    => array(),
		);
		$rows    = array();

		for ( $city = $first; $city <= $last; $city++ ) {
			$rows[] = '(' . ( self::CONTACT + $city ) . ", '" . LinkIndex::META . "', '" . esc_sql( serialize( $index ) ) . "')"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- As WordPress stores it.
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed test data.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET post_content = %s WHERE ID BETWEEN %d AND %d', $wpdb->posts, "<p><a href=\"{$address}\">Stadt</a></p>", self::CONTACT + $first, self::CONTACT + $last ) );
		$this->write( array( $wpdb->postmeta => array( 'post_id, meta_key, meta_value', $rows ) ) );
	}

	/**
	 * What contact pages' links to a market language show, by how many
	 * pages say so: as pages are served, or as stored.
	 *
	 * @param bool $stored Whether as stored.
	 * @return array<string,int>
	 */
	private function shown_by_links( bool $stored = false ): array {
		$entries = array();

		for ( $city = 1; $city <= self::CITIES; $city++ ) {
			$index   = $stored ? get_post_meta( self::CONTACT + $city, LinkIndex::META, true ) : LinkIndex::read( self::CONTACT + $city );
			$entries = array_merge( $entries, array_values( $index['links'] ?? array() ) );
		}

		return array_count_values( array_map( static fn ( ?string $entry ): string => $entry ?? 'waits', $entries ) );
	}

	/**
	 * What makes German (Switzerland) show the German page where it showed
	 * the Austrian one, and what takes that back.
	 *
	 * @return array<string,array{callable():mixed,callable():mixed}>
	 */
	public static function changes(): array {
		$role   = static fn ( ?string $role ): callable => static fn (): array => ( new PostRoles() )->set( Actor::system(), ObjectRef::post( 700001 ), $role );
		$status = static fn ( string $status ): callable => static fn (): int => wp_update_post(
			array(
				'ID'          => 700001,
				'post_status' => $status,
			)
		);

		return array(
			'it is kept only in Austria' => array( $role( GroupMeta::ROLE_MARKET_ONLY ), $role( null ) ),
			'it goes offline'            => array( $status( 'draft' ), $status( 'publish' ) ),
		);
	}

	/**
	 * @dataProvider changes
	 *
	 * @param callable $change What happens to the Austrian page.
	 * @param callable $undo   What takes it back.
	 */
	public function test_a_change_costs_the_same_however_many_pages_link_to_the_address( callable $change, callable $undo ): void {
		global $wpdb;

		$this->add_switzerland();
		// The first save of a page and the first query of a kind cost more, whoever links to it.
		$change();
		$undo();
		( new LinkIndex() )->run_to_end();

		$austrian = LinkIndex::entry( ObjectRef::post( 700001 ), 'de-at' );
		$german   = LinkIndex::entry( ObjectRef::post( self::CITY + 7 ), 'de' );
		$costs    = array();

		foreach ( array(
			3            => array( 1, 3 ),
			self::CITIES => array( 4, self::CITIES ),
		) as $linking => list( $first, $last ) ) {
			$this->link_contact_pages( $first, $last, 'stadt-7', 700001 );
			$this->assertSame( array( $austrian => $linking ), $this->shown_by_links() );
			as_unschedule_all_actions( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP );
			wp_cache_flush();
			MarketPages::forget();
			Counterparts::forget();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counters of the connection.
			$read    = static fn (): int => (int) array_sum( $wpdb->get_col( "SHOW SESSION STATUS LIKE 'Handler_read%'", 1 ) );
			$rows    = $read();
			$queries = get_num_queries();
			$change();
			$costs[ $linking ] = array(
				'queries' => get_num_queries() - $queries,
				'rows'    => $read() - $rows,
			);

			$this->assertSame( array( $austrian => $linking ), $this->shown_by_links( true ), 'The request wrote to none of the pages.' );
			$this->assertSame( array( 'waits' => $linking ), $this->shown_by_links(), 'And none of their links leads by what was read before.' );
			$this->assertNotFalse( as_next_scheduled_action( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP ) );

			if ( 3 === $linking ) {
				( new LinkIndex() )->run_to_end();
				$this->assertSame( array( $german => 3 ), $this->shown_by_links() );
				$undo();
				( new LinkIndex() )->run_to_end();
			}
		}//end foreach

		$this->assertSame( $costs[3]['queries'], $costs[ self::CITIES ]['queries'] );
		$this->assertLessThan( $costs[3]['rows'] + 100, $costs[ self::CITIES ]['rows'], 'A row for each page would be 300 more.' );

		// The background work takes them a few at a time, and no link leads by it before it is through.
		$index = new LinkIndex();
		$this->assertSame( LinkIndex::BATCH_SIZE, $index->run_batch() );
		$this->assertSame(
			array(
				$german   => LinkIndex::BATCH_SIZE,
				$austrian => self::CITIES - LinkIndex::BATCH_SIZE,
			),
			$this->shown_by_links( true )
		);
		$this->assertSame( array( 'waits' => self::CITIES ), $this->shown_by_links() );
		$this->assertSame( self::CITIES - LinkIndex::BATCH_SIZE, $index->remaining() );
		$this->assertSame( self::CITIES - LinkIndex::BATCH_SIZE, $index->run_to_end() );
		$this->assertSame( array( $german => self::CITIES ), $this->shown_by_links() );
		$this->assertFalse( LinkIndex::is_building() );
	}

	public function test_an_update_reads_the_links_to_many_pages_kept_in_one_language_again(): void {
		$this->add_switzerland_and_pages_kept_in_austria();
		$this->link_contact_pages( 11, 70, 'stadt-11', 710011 );
		$austrian = LinkIndex::entry( ObjectRef::post( 710011 ), 'de-at' );

		// As the version before left it. More pages are kept in Austria than the option names one by one.
		update_option( LinkIndex::STATE_OPTION, 'done', false );
		delete_option( LinkIndex::AGAIN_OPTION );
		LinkIndex::upkeep();

		$index = new LinkIndex();
		$this->assertSame( LinkIndex::BATCH_SIZE, $index->run_batch() );
		$this->assertNull( get_option( LinkIndex::AGAIN_OPTION )['slugs'] );
		$this->assertSame( array( 'waits' => 60 ), $this->shown_by_links() );
		$this->assertSame( 60 - LinkIndex::BATCH_SIZE, $this->shown_by_links( true )[ $austrian ] );
		$index->run_to_end();
		$this->assertSame( array( LinkIndex::entry( ObjectRef::post( self::CITY + 11 ), 'de' ) => 60 ), $this->shown_by_links() );
	}

	/**
	 * Topics German (Austria) shows from German: those of the areas and
	 * cities it has none for, without the cities left out and the areas
	 * that hold nothing else.
	 *
	 * @return int
	 */
	private static function shown_topics(): int {
		$cities = self::CITIES - self::LEFT_OUT - ( self::SAME_ADDRESS + self::LINKED ) * self::IN_AREA;

		return $cities + $cities / self::IN_AREA;
	}

	public function test_the_term_sitemap_lists_every_archive_that_lists_something(): void {
		$this->put_pages_in_terms();
		wp_sitemaps_get_server()->register_rewrites();
		$this->visit( 'http://example.org/at/wp-sitemap-taxonomies-topic-1.xml' );

		$terms   = wp_sitemaps_get_server()->registry->get_provider( 'taxonomies' );
		$queries = get_num_queries();
		$list    = $this->reads_few_rows( static fn (): array => $terms->get_url_list( 1, 'topic' ), 'A part of the sitemap.', self::MOST );
		$entries = array_column( $list, 'loc' );
		$xml     = $this->reads_few_rows( static fn (): string => (string) ( new SitemapRenderer() )->get_sitemap_xml( $list ), 'Its alternates.', self::MOST );
		$this->assertLessThan( 20, get_num_queries() - $queries, 'None for each term.' );

		// The linked topics list the German pages, and two of those at the German ones' addresses have the market's own page.
		$this->assertCount( self::LINKED * ( 1 + self::IN_AREA ) + 2 + self::shown_topics(), $entries );
		$this->assertSame( $entries, array_values( array_unique( $entries ) ) );
		// The linked and the shown ones have a German version.
		$this->assertSame( count( $entries ) - 2, substr_count( $xml, 'hreflang="de"' ) );

		foreach ( array(
			'bereich-1/'            => true,
			'bereich-1/stadt-7/'    => true,
			'bereich-1/stadt-8/'    => false,
			'bereich-2/'            => false,
			'bereich-11/stadt-101/' => true,
			'bereich-20/'           => true,
			'bereich-20/stadt-200/' => true,
			'bereich-30/'           => false,
			'bereich-30/stadt-300/' => false,
		) as $path => $listed ) {
			$this->assertSame( $listed, in_array( 'http://example.org/at/topic/' . $path, $entries, true ), $path );
		}

		$this->assertSame( 1, $this->reads_few_rows( static fn (): int => $terms->get_max_num_pages( 'topic' ), 'How many parts the sitemap has.', self::MOST ) );
		$this->assertSame( array( 'http://example.org/at/label/alles/' ), array_column( $this->reads_few_rows( static fn (): array => $terms->get_url_list( 1, 'label' ), 'The sitemap of a term with every page.', self::MOST ), 'loc' ) );
	}

	public function test_the_content_list_finds_the_terms_of_a_status(): void {
		$this->put_pages_in_terms();

		$topics    = array( 'taxonomy' => 'topic' );
		$not_shown = self::SAME_ADDRESS * ( 1 + self::IN_AREA ) + self::LEFT_OUT + self::LEFT_OUT / self::IN_AREA;

		$this->assertSame( self::shown_topics(), $this->reads_few_rows( fn (): int => $this->listed( 'market_page', $topics ), 'Market term archives.', self::MOST ) );
		$this->assertSame( $not_shown, $this->reads_few_rows( fn (): int => $this->listed( 'left_untranslated', $topics ), 'Terms that are not in the market.', self::MOST ) );
		$this->assertSame( 0, $this->reads_few_rows( fn (): int => $this->listed( 'missing', $topics ), 'Missing terms.', self::MOST ) );

		$rows = $this->reads_few_rows( static fn (): array => ( new Coverage() )->rows( Actor::system() ), 'The numbers of every language.', self::MOST );
		$rows = array_column( array_filter( $rows, static fn ( array $row ): bool => 'term' === $row['kind'] ), null, 'edition' );

		$this->assertSame( self::shown_topics() + 1, $rows['de-at']['market_pages'], 'With the label.' );
		$this->assertSame( $not_shown + 1, $rows['de-at']['left_untranslated'], 'With the default category, which is English.' );
	}

	public function test_one_archive_looks_up_only_what_it_shows(): void {
		$this->put_pages_in_terms();

		$market = EditionUrls::current()->edition( 'de-at' );

		foreach ( array(
			'An area with its cities.' => array( self::AREA + 20, 'http://example.org/at/topic/bereich-20/' ),
			'A term with every page.'  => array( self::LABEL, 'http://example.org/at/label/alles/' ),
		) as $what => list( $id, $address ) ) {
			$this->assertSame( $address, $this->reads_few_rows( static fn (): ?string => ( new MarketTerms() )->market_address( get_term( $id ), $market ), $what, self::MOST_FOR_ONE ) );
		}

		$this->reads_few_rows( fn () => $this->visit( 'http://example.org/at/topic/bereich-20/' ), 'A visit.', 5 * self::MOST_FOR_ONE );
		$this->assertSame( self::AREA + 20, get_queried_object_id() );
		$this->assertSame( 2 * self::IN_AREA, (int) $GLOBALS['wp_query']->found_posts );
	}

	public function test_links_to_many_archives_look_up_only_those(): void {
		$this->put_pages_in_terms();

		$market = EditionUrls::current()->edition( 'de-at' );
		$linked = array_merge( range( self::AREA + 1, self::AREA + self::CITIES / self::IN_AREA ), range( self::TOPIC + 201, self::TOPIC + 210 ), array( self::LABEL ) );
		$menu   = wp_create_nav_menu( 'Main' );

		foreach ( $linked as $id ) {
			wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-object-id' => $id,
					'menu-item-object'    => get_term( $id )->taxonomy,
					'menu-item-type'      => 'taxonomy',
					'menu-item-status'    => 'publish',
				)
			);
		}

		$refs  = array_map( static fn ( int $id ): ObjectRef => ObjectRef::term( $id ), $linked );
		$shown = static fn (): int => count( array_filter( $linked, static fn ( int $id ): bool => ( new MarketTerms() )->is_shown( get_term( $id ), $market, true ) ) );
		// The areas without the linked ones, those at whose addresses the market has topics and those with nothing but cities left out; ten cities and the label.
		$expected = self::CITIES / self::IN_AREA - self::LINKED - self::SAME_ADDRESS - self::LEFT_OUT / self::IN_AREA + 10 + 1;
		$lookups  = array(
			'The links of a navigation block.' => static fn () => ( new VisibleTargets() )->resolve( $refs, $market, EditionUrls::current()->document(), true ),
			'The links of a menu.'             => static fn () => ( new MenuLookup() )->facts( wp_get_nav_menu_object( $menu ), 'de-at' ),
		);

		$this->visit( 'http://example.org/at/' );

		foreach ( $lookups as $what => $lookup ) {
			$this->reads_few_rows( $lookup, $what, self::MOST );
		}

		$this->assertSame(
			$expected,
			$this->reads_few_rows(
				static function () use ( $lookups, $shown ): int {
					$lookups['The links of a navigation block.']();

					return $shown();
				},
				'The links of a navigation block with what their child terms hold.',
				self::MOST
			)
		);
	}

	public function test_the_launch_of_a_market_language_finds_what_it_shows(): void {
		$this->put_pages_in_terms();
		( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => true ) ) );
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		( new EditionService() )->launch( Actor::system(), 'de-at' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );

		$fake = new FakeIndexNow();
		$fake->install();

		$this->reads_few_rows( static fn () => ( new IndexNowRun() )->run(), 'The launch.', self::MOST );

		$fake->uninstall();
		$sent = $fake->url_lists()[0] ?? array();

		$this->assertSame( $sent, array_values( array_unique( $sent ) ) );
		// The market's own pages and topics, then what its sitemaps list besides them. The home has no posts to show yet.
		$this->assertCount( self::PAGES - 2 - self::LEFT_OUT + self::LINKED * ( 1 + self::IN_AREA ) + 2 + self::shown_topics() + 1, $sent );
	}
}
