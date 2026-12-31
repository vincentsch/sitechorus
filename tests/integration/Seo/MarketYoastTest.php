<?php
/**
 * Market pages under Yoast SEO.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use ReflectionProperty;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\CatalogRoutes;
use SiteChorus\Tests\Support\MarketsTestCase;
use WPSEO_Post_Type_Sitemap_Provider;
use WPSEO_Sitemaps;
use WPSEO_Taxonomy_Meta;
use WPSEO_Taxonomy_Sitemap_Provider;
use Yoast\WP\SEO\Memoizers\Meta_Tags_Context_Memoizer;

/**
 * The canonical address, `og:url`, schema and breadcrumbs of a market page
 * and of a market term archive name their market address, also when the
 * original has a custom canonical address; Yoast stores no record with a
 * market address; the market language's sitemaps list its market pages and
 * market term archives with their alternates, also those of originals with a
 * custom canonical address. Pages the site serves from its own rules name
 * the address it gives and have sitemaps of their own.
 *
 * @group yoast
 */
final class MarketYoastTest extends MarketsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->ids['guide']     = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'guide',
				'post_title' => 'Guide',
			)
		);
		$this->ids['leitfaden'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'leitfaden',
				'post_title' => 'Leitfaden',
			)
		);
		$this->link( 'post', $this->ids['guide'], $this->ids['leitfaden'] );

		$this->ids['ratgeber'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'ratgeber',
				'post_title' => 'Ratgeber',
			)
		);
		$this->ids['imprint']  = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'imprint',
				'post_title' => 'Imprint',
			)
		);

		$this->ids['home']       = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'home',
				'post_title' => 'Home',
			)
		);
		$this->ids['startseite'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'startseite',
				'post_title' => 'Startseite',
			)
		);
		$this->link( 'post', $this->ids['home'], $this->ids['startseite'] );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['home'] );
	}

	/**
	 * What Yoast prints in the head of the page visited last, worked out
	 * afresh: it keeps its answers for the current page for the whole
	 * process.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private function yoast_head( string $url ): string {
		$this->visit( $url );
		do_action( 'wp' );
		YoastSEO()->classes->get( Meta_Tags_Context_Memoizer::class )->clear();

		ob_start();
		do_action( 'wpseo_head' );

		return (string) ob_get_clean();
	}

	/**
	 * The canonical address and `og:url` of a head.
	 *
	 * @param string $head Head markup.
	 * @return array{canonical:list<string>,og:list<string>}
	 */
	private static function addresses( string $head ): array {
		preg_match_all( '#<link rel="canonical" href="([^"]+)"#', $head, $canonical );
		preg_match_all( '#<meta property="og:url" content="([^"]+)"#', $head, $og );

		return array(
			'canonical' => array_values( $canonical[1] ),
			'og'        => array_values( $og[1] ),
		);
	}

	/**
	 * The schema pieces of a head by type.
	 *
	 * @param string $head Head markup.
	 * @return array<string,array<string,mixed>>
	 */
	private function schema( string $head ): array {
		$this->assertMatchesRegularExpression( '#<script type="application/ld\+json" class="yoast-schema-graph">#', $head );
		preg_match( '#<script type="application/ld\+json" class="yoast-schema-graph">(.*?)</script>#s', $head, $found );

		$pieces = array();

		foreach ( (array) ( json_decode( $found[1] ?? '', true )['@graph'] ?? array() ) as $piece ) {
			$type                     = (array) ( $piece['@type'] ?? array() );
			$pieces[ $type[0] ?? '' ] = $piece;
		}

		return $pieces;
	}

	public function test_a_market_page_names_its_market_address(): void {
		$head = $this->yoast_head( 'http://example.org/at/leitfaden/' );

		$this->assertSame( $this->ids['leitfaden'], get_queried_object_id() );
		$this->assertSame(
			array(
				'canonical' => array( 'http://example.org/at/leitfaden/' ),
				'og'        => array( 'http://example.org/at/leitfaden/' ),
			),
			self::addresses( $head )
		);
		$this->assertStringContainsString( '<meta property="og:locale" content="de_AT"', $head );

		$schema = $this->schema( $head );
		$this->assertSame( 'http://example.org/at/leitfaden/', $schema['WebPage']['url'] ?? null );
		$this->assertSame( 'de-AT', $schema['WebPage']['inLanguage'] ?? null );

		$crumbs = array_column( (array) ( $schema['BreadcrumbList']['itemListElement'] ?? array() ), 'item' );
		$this->assertSame( array( 'http://example.org/at/' ), $crumbs, 'The front page, shown there as a market page, at its market address; the page itself is the last crumb.' );

		$presentation = YoastSEO()->classes->get( Meta_Tags_Context_Memoizer::class )->for_current_page()->presentation;
		$this->assertSame(
			array( 'http://example.org/at/', 'http://example.org/at/leitfaden/' ),
			array_column( (array) $presentation->breadcrumbs, 'url' )
		);
	}

	public function test_a_custom_canonical_address_of_the_original_stays_on_its_own_page(): void {
		update_post_meta( $this->ids['leitfaden'], '_yoast_wpseo_canonical', 'http://example.org/de/ratgeber/' );
		wp_update_post( array( 'ID' => $this->ids['leitfaden'] ) );

		$this->assertSame(
			array(
				'canonical' => array( 'http://example.org/de/ratgeber/' ),
				'og'        => array( 'http://example.org/de/ratgeber/' ),
			),
			self::addresses( $this->yoast_head( 'http://example.org/de/leitfaden/' ) )
		);

		$head = $this->yoast_head( 'http://example.org/at/leitfaden/' );
		$this->assertSame(
			array(
				'canonical' => array( 'http://example.org/at/leitfaden/' ),
				'og'        => array( 'http://example.org/at/leitfaden/' ),
			),
			self::addresses( $head )
		);
		$this->assertSame( 'http://example.org/at/leitfaden/', $this->schema( $head )['WebPage']['url'] ?? null );
	}

	public function test_no_record_is_stored_with_a_market_address(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'yoast_indexable';

		// Outdated records are built again on the next visit, as after an update of the plugin.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET version = 0', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test outdates Yoast's records.
		wp_cache_flush();

		$head = $this->yoast_head( 'http://example.org/at/leitfaden/' );

		$this->assertSame( array( 'http://example.org/at/leitfaden/' ), self::addresses( $head )['canonical'], 'The page prints what was built.' );
		$this->assertSame( 'http://example.org/at/leitfaden/', YoastSEO()->classes->get( Meta_Tags_Context_Memoizer::class )->for_current_page()->indexable->permalink );
		$this->assertSame( array(), $this->stored_market_addresses( $table ) );

		// Without a record at all, the market language's visit stores none. Yoast then uses the ID the record does not have as an array key, which PHP 8.5 reports as deprecated.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE object_type = 'post' AND object_id = %d", $table, $this->ids['leitfaden'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test removes a record.
		wp_cache_flush();

		$level = error_reporting( error_reporting() & ~E_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Restored right after.
		$head  = $this->yoast_head( 'http://example.org/at/leitfaden/' );
		error_reporting( $level ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Restores the level.

		$this->assertSame( array( 'http://example.org/at/leitfaden/' ), self::addresses( $head )['canonical'] );
		$this->assertSame( array(), $this->stored_market_addresses( $table ) );
		$this->assertSame( 0, $this->stored_records( $table, $this->ids['leitfaden'] ) );

		// Its own language's visit stores it, with its own address.
		$this->yoast_head( 'http://example.org/de/leitfaden/' );
		$this->assertSame( 1, $this->stored_records( $table, $this->ids['leitfaden'] ) );
		$this->assertSame( array(), $this->stored_market_addresses( $table ) );
	}

	/**
	 * The addresses under /at/ Yoast stored in its records.
	 *
	 * @param string $table Its table.
	 * @param string $kind  `post` or `term`.
	 * @return list<string>
	 */
	private function stored_market_addresses( string $table, string $kind = 'post' ): array {
		global $wpdb;

		return array_values( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT permalink FROM %i WHERE object_type = %s AND permalink LIKE %s', $table, $kind, '%/at/%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test reads Yoast's table.
	}

	/**
	 * How many records Yoast stored of a post.
	 *
	 * @param string $table   Its table.
	 * @param int    $post_id Post.
	 * @return int
	 */
	private function stored_records( string $table, int $post_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE object_type = 'post' AND object_id = %d", $table, $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test reads Yoast's table.
	}

	/**
	 * The addresses of the pages Yoast's sitemap lists on the language
	 * visited last, from its query with SiteChorus's join and where parts
	 * (its provider keeps them for the rest of the request).
	 *
	 * @return list<string>
	 */
	private function sitemap_pages(): array {
		global $wpdb;

		$join  = (string) apply_filters( 'wpseo_posts_join', false, 'page' );
		$where = (string) apply_filters( 'wpseo_posts_where', false, 'page' );
		$count = (int) $wpdb->get_var( "SELECT COUNT({$wpdb->posts}.ID) FROM {$wpdb->posts} " . apply_filters( 'wpseo_typecount_join', '', 'page' ) . " WHERE {$wpdb->posts}.post_status = 'publish' AND {$wpdb->posts}.post_type = 'page' " . apply_filters( 'wpseo_typecount_where', '', 'page' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- The plugin's own query shape.
		// It prepares its query with the parts in it.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT {$wpdb->posts}.ID FROM {$wpdb->posts} {$join} WHERE {$wpdb->posts}.post_status = 'publish' AND {$wpdb->posts}.post_type = 'page' {$where} ORDER BY {$wpdb->posts}.post_modified ASC LIMIT %d OFFSET %d", 100, 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- The plugin's own query shape.

		$this->assertCount( $count, $ids, 'The count agrees with the list.' );

		$addresses = array_map( static fn ( $id ): string => (string) get_permalink( (int) $id ), $ids );
		sort( $addresses );

		return $addresses;
	}

	public function test_the_market_languages_sitemap_lists_its_market_pages_with_their_alternates(): void {
		$this->visit( 'http://example.org/at/' );

		$this->assertSame(
			array(
				'http://example.org/at/',
				'http://example.org/at/leitfaden/',
				'http://example.org/at/ratgeber/',
			),
			$this->sitemap_pages()
		);
		$this->assertFalse( apply_filters( 'wpseo_enable_xml_sitemap_transient_caching', true ) );

		apply_filters( 'wpseo_sitemap_entry', array( 'loc' => 'http://example.org/at/leitfaden/' ), 'post', get_post( $this->ids['leitfaden'] ) );
		$output = (string) apply_filters( 'wpseo_sitemap_url', "\t<url>\n\t\t<loc>http://example.org/at/leitfaden/</loc>\n\t</url>\n", array( 'loc' => 'http://example.org/at/leitfaden/' ) );

		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="en" href="http://example.org/guide/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/leitfaden/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de-AT" href="http://example.org/at/leitfaden/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="x-default" href="http://example.org/guide/" />', $output );

		// German keeps its page at its own address, with the market page among its alternates.
		$this->visit( 'http://example.org/de/' );
		$this->assertSame(
			array(
				'http://example.org/de/',
				'http://example.org/de/leitfaden/',
				'http://example.org/de/ratgeber/',
			),
			$this->sitemap_pages()
		);

		apply_filters( 'wpseo_sitemap_entry', array( 'loc' => 'http://example.org/de/ratgeber/' ), 'post', get_post( $this->ids['ratgeber'] ) );
		$output = (string) apply_filters( 'wpseo_sitemap_url', "\t<url>\n\t\t<loc>http://example.org/de/ratgeber/</loc>\n\t</url>\n", array( 'loc' => 'http://example.org/de/ratgeber/' ) );

		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/ratgeber/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de-AT" href="http://example.org/at/ratgeber/" />', $output );
		$this->assertStringNotContainsString( 'x-default', $output, 'English has no version.' );
	}

	public function test_a_market_term_archive_names_its_market_address(): void {
		$ids = $this->add_topics();

		$head = $this->yoast_head( 'http://example.org/at/topic/muehlen/' );

		$this->assertSame( $ids['muehlen'], get_queried_object_id() );
		$this->assertStringNotContainsString( 'noindex', $head );
		$this->assertSame(
			array(
				'canonical' => array( 'http://example.org/at/topic/muehlen/' ),
				'og'        => array( 'http://example.org/at/topic/muehlen/' ),
			),
			self::addresses( $head )
		);

		$schema = $this->schema( $head );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', $schema['CollectionPage']['url'] ?? null );
		$this->assertSame( 'de-AT', $schema['CollectionPage']['inLanguage'] ?? null );
		$this->assertSame(
			array( 'http://example.org/at/', 'http://example.org/at/topic/muehlen/' ),
			array_column( (array) YoastSEO()->classes->get( Meta_Tags_Context_Memoizer::class )->for_current_page()->presentation->breadcrumbs, 'url' )
		);

		// Its own term, whose archive lists only German pages.
		$head = $this->yoast_head( 'http://example.org/at/topic/kaffeefilter/' );
		$this->assertStringNotContainsString( 'noindex', $head );
		$this->assertSame( array( 'http://example.org/at/topic/kaffeefilter/' ), self::addresses( $head )['canonical'] );
	}

	public function test_a_custom_canonical_address_of_a_term_stays_on_its_own_archive(): void {
		$ids = $this->add_topics();
		WPSEO_Taxonomy_Meta::set_value( $ids['muehlen'], 'topic', 'canonical', 'http://example.org/de/ratgeber/' );
		wp_update_term( $ids['muehlen'], 'topic' );

		$this->assertSame(
			array(
				'canonical' => array( 'http://example.org/de/ratgeber/' ),
				'og'        => array( 'http://example.org/de/ratgeber/' ),
			),
			self::addresses( $this->yoast_head( 'http://example.org/de/topic/muehlen/' ) )
		);

		$head = $this->yoast_head( 'http://example.org/at/topic/muehlen/' );
		$this->assertSame(
			array(
				'canonical' => array( 'http://example.org/at/topic/muehlen/' ),
				'og'        => array( 'http://example.org/at/topic/muehlen/' ),
			),
			self::addresses( $head )
		);
		$this->assertSame( 'http://example.org/at/topic/muehlen/', $this->schema( $head )['CollectionPage']['url'] ?? null );
	}

	public function test_no_record_of_a_term_is_stored_with_a_market_address(): void {
		global $wpdb;

		$ids   = $this->add_topics();
		$table = $wpdb->prefix . 'yoast_indexable';

		// Outdated records are built again on the next visit, as after an update of the plugin.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET version = 0', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test outdates Yoast's records.
		wp_cache_flush();

		$this->assertSame( array( 'http://example.org/at/topic/muehlen/' ), self::addresses( $this->yoast_head( 'http://example.org/at/topic/muehlen/' ) )['canonical'] );
		$this->assertSame( $ids['muehlen'], get_queried_object_id() );
		$this->assertSame( array(), array_values( array_diff( $this->stored_market_addresses( $table, 'term' ), array( 'http://example.org/at/topic/kaffeefilter/' ) ) ), 'Only the language\'s own term.' );
	}

	/**
	 * The addresses Yoast's topics sitemap lists on a language.
	 *
	 * @param string $home The language's home.
	 * @return list<string>
	 */
	private function sitemap_topics( string $home ): array {
		$this->visit( $home );
		set_query_var( 'sitemap', 'topic' );

		return array_map( static fn ( array $link ): string => (string) $link['loc'], ( new WPSEO_Taxonomy_Sitemap_Provider() )->get_sitemap_links( 'topic', 100, 1 ) );
	}

	public function test_the_market_languages_sitemap_lists_its_term_archives_with_their_alternates(): void {
		$this->add_topics();

		$this->assertSame(
			array( 'http://example.org/at/topic/kaffeefilter/', 'http://example.org/at/topic/muehlen/' ),
			$this->sitemap_topics( 'http://example.org/at/' ),
			'By name; its own term, which lists only market pages, too.'
		);

		$output = (string) apply_filters( 'wpseo_sitemap_url', "\t<url>\n\t\t<loc>http://example.org/at/topic/muehlen/</loc>\n\t</url>\n", array( 'loc' => 'http://example.org/at/topic/muehlen/' ) );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="en" href="http://example.org/topic/grinders/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/topic/muehlen/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de-AT" href="http://example.org/at/topic/muehlen/" />', $output );

		// Its index counts them the same way.
		$index = array_column( ( new WPSEO_Taxonomy_Sitemap_Provider() )->get_index_links( 1 ), 'loc' );
		$this->assertContains( 'http://example.org/at/topic-sitemap.xml', $index );
		$this->assertContains( 'http://example.org/at/topic-sitemap2.xml', $index );
		$this->assertNotContains( 'http://example.org/at/topic-sitemap3.xml', $index );

		$this->assertSame( array( 'http://example.org/de/topic/filter/', 'http://example.org/de/topic/muehlen/' ), $this->sitemap_topics( 'http://example.org/de/' ) );
		$this->assertSame( array( 'http://example.org/topic/grinders/' ), $this->sitemap_topics( 'http://example.org/' ) );
	}

	public function test_a_custom_canonical_address_leaves_only_the_originals_own_entry_out_of_the_sitemaps(): void {
		$ids = $this->add_topics();
		update_post_meta( $this->ids['leitfaden'], '_yoast_wpseo_canonical', 'https://partner.example/leitfaden/' );
		WPSEO_Taxonomy_Meta::set_value( $ids['muehlen'], 'topic', 'canonical', 'http://example.org/de/ratgeber/' );

		$this->assertSame( array( 'http://example.org/at/topic/kaffeefilter/', 'http://example.org/at/topic/muehlen/' ), $this->sitemap_topics( 'http://example.org/at/' ) );
		$this->assertSame( array( 'http://example.org/de/topic/filter/' ), $this->sitemap_topics( 'http://example.org/de/' ), 'As Yoast decides.' );

		$provider = new class() extends WPSEO_Post_Type_Sitemap_Provider {
			/**
			 * The address Yoast lists a post at.
			 *
			 * @param int $post_id Post.
			 * @return string|null Null when it leaves the post out.
			 */
			public function listed( int $post_id ): ?string {
				// It keeps the home address of the first sitemap for the whole process.
				self::$parsed_home_url = null;
				$url                   = $this->get_url( get_post( $post_id ) );

				return is_array( $url ) ? (string) $url['loc'] : null;
			}
		};

		$this->visit( 'http://example.org/at/' );
		set_query_var( 'sitemap', 'page' );
		$this->assertSame( 'http://example.org/at/leitfaden/', $provider->listed( $this->ids['leitfaden'] ) );
		$this->assertSame( 'https://partner.example/leitfaden/', get_post_meta( $this->ids['leitfaden'], '_yoast_wpseo_canonical', true ), 'What is stored stays.' );

		$this->visit( 'http://example.org/de/' );
		set_query_var( 'sitemap', 'page' );
		$this->assertNull( $provider->listed( $this->ids['leitfaden'] ), 'As Yoast decides.' );
		$this->assertSame( 'http://example.org/de/ratgeber/', $provider->listed( $this->ids['ratgeber'] ) );
	}

	/**
	 * The sitemap Yoast builds for a type on the language visited last, with
	 * the providers it takes from its filter.
	 *
	 * @param string $type Sitemap type, `1` for the index.
	 * @param int    $page Page.
	 * @return string Empty when it answers with a 404.
	 */
	private static function built( string $type, int $page = 1 ): string {
		$sitemaps = new WPSEO_Sitemaps();
		$sitemaps->init_sitemaps_providers();
		( new ReflectionProperty( $sitemaps, 'current_page' ) )->setValue( $sitemaps, $page );
		$sitemaps->build_sitemap( $type );

		return (string) ( new ReflectionProperty( $sitemaps, 'sitemap' ) )->getValue( $sitemaps );
	}

	public function test_a_page_from_the_sites_own_rules_names_its_own_address(): void {
		( new CatalogRoutes() )->register( $this->ids['ratgeber'] );
		$this->choose_types( array( 'post' ) );

		// Yoast takes the first for the home, the second for the page that carries it.
		foreach ( array( 'http://example.org/at/preisvergleich/teekannen/', 'http://example.org/at/angebote/teekannen/' ) as $url ) {
			$head = $this->yoast_head( $url );

			$this->assertSame(
				array(
					'canonical' => array( $url ),
					'og'        => array( $url ),
				),
				self::addresses( $head ),
				$url
			);
			$this->assertSame( $url, $this->schema( $head )['WebPage']['@id'] ?? $this->schema( $head )['CollectionPage']['@id'] ?? null );
			$this->assertSame( $url, $this->schema( $head )['WebPage']['url'] ?? $this->schema( $head )['CollectionPage']['url'] ?? null );
			// A post the page lists keeps its own address.
			$this->assertSame( 'http://example.org/de/leitfaden/', YoastSEO()->meta->for_post( $this->ids['leitfaden'] )->canonical );
		}

		// A page the site keeps out of search engines has no canonical address.
		update_post_meta( $this->ids['ratgeber'], '_yoast_wpseo_meta-robots-noindex', '1' );
		$this->assertSame( array(), self::addresses( $this->yoast_head( 'http://example.org/at/angebote/teekannen/' ) )['canonical'] );
		$this->assertSame( array( 'http://example.org/de/ratgeber/' ), self::addresses( $this->yoast_head( 'http://example.org/de/ratgeber/' ) )['og'], 'The page itself keeps its address.' );

		// With a page as the front page and none for the posts, Yoast knows no address for the request.
		$this->choose_types( array( 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['ratgeber'] );
		$url = 'http://example.org/at/preisvergleich/teekannen/';
		// It has no record of the request either and uses the missing ID as an array key, which PHP 8.5 reports as deprecated.
		$level = error_reporting( error_reporting() & ~E_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Restored right after.
		$head  = $this->yoast_head( $url );
		error_reporting( $level ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Restores the level.
		$this->assertSame(
			array(
				'canonical' => array( $url ),
				'og'        => array( $url ),
			),
			self::addresses( $head )
		);
	}

	public function test_the_sites_own_routes_have_sitemaps_in_every_language(): void {
		$this->visit( 'http://example.org/at/' );
		$this->assertStringNotContainsString( 'routes-', self::built( '1' ), 'None without the filter.' );
		$this->assertSame( '', self::built( 'routes-catalog' ) );

		( new CatalogRoutes() )->register();
		$this->visit( 'http://example.org/at/' );

		$this->assertStringContainsString( '<loc>http://example.org/at/routes-catalog-sitemap.xml</loc>', self::built( '1' ) );
		$xml = self::built( 'routes-catalog' );
		$this->assertStringContainsString( 'xmlns:xhtml=', $xml );
		$this->assertStringContainsString( '<loc>http://example.org/at/preisvergleich/teekannen/</loc>', $xml );
		$this->assertStringContainsString( '<lastmod>2026-11-02T08:30:00+00:00</lastmod>', $xml );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/preisvergleich/teekannen/" />', $xml );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="x-default" href="http://example.org/preisvergleich/handmuehlen/" />', $xml );
		$this->assertSame( 2, substr_count( $xml, '<url>' ) );
		$this->assertSame( '', self::built( 'routes-catalog', 2 ), 'No such page.' );

		// In pages of Yoast's size.
		add_filter( 'wpseo_sitemap_entries_per_page', static fn (): int => 1 );
		$index = self::built( '1' );
		$this->assertStringContainsString( '/at/routes-catalog-sitemap.xml</loc>', $index );
		$this->assertStringContainsString( '/at/routes-catalog-sitemap2.xml</loc>', $index );
		$this->assertStringContainsString( '<loc>http://example.org/at/preisvergleich/teekannen/</loc>', self::built( 'routes-catalog', 2 ) );
	}

	public function test_with_one_live_language_the_sitemap_cache_is_off_while_the_site_has_its_own_routes(): void {
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		( new EditionService() )->hide( Actor::system(), 'de' );
		$this->assertTrue( apply_filters( 'wpseo_enable_xml_sitemap_transient_caching', true ), 'One live language and no routes: the cache may stay.' );

		// The plugin would keep a route's sitemap until a post or term of its type changes, which a route's pages are not.
		( new CatalogRoutes() )->declare_routes();
		$this->assertFalse( apply_filters( 'wpseo_enable_xml_sitemap_transient_caching', true ) );
	}
}
