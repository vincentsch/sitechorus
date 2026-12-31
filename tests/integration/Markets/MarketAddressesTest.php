<?php
/**
 * One market address shows one page: what happens to a page whose address
 * in a market another page has, and where an address leads once another
 * version took its page's place.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\AddressResolver;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\MarketsTestCase;

final class MarketAddressesTest extends MarketsTestCase {

	/**
	 * The German contact page.
	 *
	 * @var int
	 */
	private int $german;

	/**
	 * A page written for German (Austria) with the same slug, which is no
	 * version of the German one.
	 *
	 * @var int
	 */
	private int $austrian;

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		wp_sitemaps_get_server()->register_rewrites();
		register_nav_menus( array( 'primary' => 'Primary' ) );

		$this->german   = $this->page( 'de', 'Kontakt', 'kontakt' );
		$this->austrian = $this->page( 'de-at', 'Kontakt Wien', 'kontakt', array( 'post_content' => '<!-- wp:paragraph --><p>Unser <a href="http://example.org/de/kontakt/">Büro in Berlin</a>.</p><!-- /wp:paragraph -->' ) );
		$this->assertSame( 'kontakt', get_post_field( 'post_name', $this->austrian ), 'Slugs are unique within a language only.' );
		MarketPages::forget();
	}

	public function tear_down(): void {
		unregister_nav_menu( 'primary' );
		remove_theme_mod( 'nav_menu_locations' );

		parent::tear_down();
	}

	/**
	 * A published page.
	 *
	 * @param string              $edition Language.
	 * @param string              $title   Title.
	 * @param string              $slug    Slug.
	 * @param array<string,mixed> $args    More fields.
	 * @return int
	 */
	private function page( string $edition, string $title, string $slug, array $args = array() ): int {
		return $this->post_in(
			$edition,
			$args + array(
				'post_type'  => 'page',
				'post_title' => $title,
				'post_name'  => $slug,
			)
		);
	}

	/**
	 * The hreflang links a page prints, language => address.
	 *
	 * @param string $url Address.
	 * @return array<string,string>
	 */
	private function hreflang( string $url ): array {
		$this->visit( $url );
		do_action( 'wp' );

		ob_start();
		HeadTags::alternates();
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', (string) ob_get_clean(), $found, PREG_SET_ORDER );

		return array_column( array_map( static fn ( array $link ): array => array( $link[1], html_entity_decode( $link[2] ) ), $found ), 1, 0 );
	}

	/**
	 * The pages a language's sitemap lists.
	 *
	 * @param string $prefix Address prefix of the language.
	 * @return list<string>
	 */
	private function sitemap( string $prefix ): array {
		$this->visit( "http://example.org/{$prefix}/wp-sitemap-posts-page-1.xml" );

		return array_values( array_map( static fn ( array $entry ): string => (string) $entry['loc'], wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, 'page' ) ) );
	}

	/**
	 * The addresses of the links in some HTML.
	 *
	 * @param string $html HTML.
	 * @return list<string>
	 */
	private static function hrefs( string $html ): array {
		preg_match_all( '#<a\s[^>]*href="([^"]*)"#', $html, $found );

		return array_map( static fn ( string $href ): string => html_entity_decode( $href, ENT_QUOTES ), $found[1] );
	}

	/**
	 * Where the German page stands in German (Austria).
	 *
	 * @param Actor|null $actor Who reads; the system by default.
	 * @return array{status:mixed,left_untranslated_by:mixed,url:mixed}
	 */
	private function standing( ?Actor $actor = null ): array {
		MarketPages::forget();
		Counterparts::forget();

		$entry = (array) ( (array) ( new ContentCatalog() )->get( $actor ?? Actor::system(), ObjectRef::post( $this->german ) )['translations'] )['de-at'];

		return array_intersect_key( $entry, array_flip( array( 'status', 'left_untranslated_by', 'market_reason', 'taken_by', 'url' ) ) );
	}

	/**
	 * The pages the content list names for a status in German (Austria).
	 *
	 * @param string $status Status.
	 * @return list<int>
	 */
	private function listed( string $status ): array {
		$items = ( new ContentCatalog() )->list(
			Actor::system(),
			array(
				'kind'    => 'post',
				'edition' => 'de-at',
				'status'  => $status,
			),
			50
		)['items'];

		return array_map( static fn ( array $item ): int => (int) $item['id'], $items );
	}

	/**
	 * The German (Austria) row of pages and posts.
	 *
	 * @return array<string,mixed>
	 */
	private function counts(): array {
		foreach ( ( new Coverage() )->rows( Actor::system() ) as $row ) {
			if ( 'de-at' === $row['edition'] && 'post' === $row['kind'] ) {
				return $row;
			}
		}

		return array();
	}

	public function test_visitors_and_search_engines_find_one_page_at_one_address(): void {
		$this->assertNull( $this->request( 'http://example.org/at/kontakt/' ) );
		$this->assertSame( $this->austrian, get_queried_object_id(), 'The page written for the market is served.' );

		$this->assertSame( array(), $this->hreflang( 'http://example.org/de/kontakt/' ), 'The German page never names an address that shows another page.' );
		$this->assertSame( array(), $this->hreflang( 'http://example.org/at/kontakt/' ) );
		$this->assertSame( array( 'http://example.org/at/', 'http://example.org/at/kontakt/' ), $this->sitemap( 'at' ), 'The home, and the address once.' );
		$this->assertContains( 'http://example.org/de/kontakt/', $this->sitemap( 'de' ) );
	}

	public function test_links_to_the_page_lead_to_its_own_address(): void {
		( new LinkIndex() )->run_to_end();
		$menu = wp_create_nav_menu( 'Main' );
		$this->assertIsInt( $menu );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-object-id' => $this->german,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

		$this->visit( 'http://example.org/at/kontakt/' );
		$this->assertSame( array( 'http://example.org/de/kontakt/' ), self::hrefs( (string) apply_filters( 'the_content', get_post( $this->austrian )->post_content ) ), 'In content.' );
		$this->assertSame(
			array( 'http://example.org/de/kontakt/' ),
			self::hrefs(
				(string) wp_nav_menu(
					array(
						'theme_location' => 'primary',
						'echo'           => false,
						'fallback_cb'    => false,
					)
				)
			),
			'In a menu.'
		);
		$this->assertSame(
			array( 'http://example.org/de/kontakt/' ),
			self::hrefs( do_blocks( '<!-- wp:navigation-link {"label":"Kontakt","type":"page","id":' . $this->german . ',"url":"http://example.org/de/kontakt/","kind":"post-type"} /-->' ) ),
			'In a navigation block.'
		);
		$this->assertSame( 'http://example.org/de/kontakt/', get_permalink( $this->german ) );
	}

	public function test_lists_counts_and_the_page_itself_say_it_is_not_in_the_market(): void {
		$this->assertSame(
			array(
				'status'               => 'left_untranslated',
				'left_untranslated_by' => 'market',
				'market_reason'        => 'address',
				'taken_by'             => array(
					'kind'     => 'post',
					'id'       => $this->austrian,
					'edition'  => 'de-at',
					'title'    => 'Kontakt Wien',
					'editable' => true,
					'view'     => 'http://example.org/at/kontakt/',
				),
				'url'                  => null,
			),
			$this->standing()
		);
		$this->assertSame( 'market', LeftUntranslated::by( ObjectRef::post( $this->german ), 'page', 'de-at' ) );
		$this->assertSame( array( $this->german ), $this->listed( 'left_untranslated' ) );
		$this->assertSame( array(), $this->listed( 'market_page' ) );
		$this->assertSame( array(), $this->listed( 'missing' ) );

		$counts = $this->counts();
		$this->assertSame( array( 1, 1, 0, 0 ), array( $counts['total'], $counts['left_untranslated'], $counts['market_pages'], $counts['missing'] ) );

		// Once the page in the way moves, the address is free.
		wp_update_post(
			array(
				'ID'        => $this->austrian,
				'post_name' => 'kontakt-wien',
			)
		);
		$this->assertSame(
			array(
				'status'               => 'market_page',
				'left_untranslated_by' => null,
				'market_reason'        => null,
				'taken_by'             => null,
				'url'                  => 'http://example.org/at/kontakt/',
			),
			$this->standing()
		);
		$this->assertSame( array( $this->german ), $this->listed( 'market_page' ) );
		$this->assertSame( array(), $this->listed( 'left_untranslated' ) );

		$counts = $this->counts();
		$this->assertSame( array( 1, 0, 1, 0 ), array( $counts['total'], $counts['left_untranslated'], $counts['market_pages'], $counts['missing'] ) );
	}

	public function test_the_page_in_the_way_is_opened_where_the_reader_may_open_it(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( $author, $editor ) as $user ) {
			get_user_by( 'id', $user )->add_cap( 'sitechorus_translate' );
		}
		wp_update_post(
			array(
				'ID'          => $this->german,
				'post_author' => $author,
			)
		);

		// The author of the German page may read the Austrian one but not edit it: its page, not its editor, which would refuse them.
		$taken = $this->standing( Actor::user( $author ) )['taken_by'];
		$this->assertIsArray( $taken );
		$this->assertSame( array( $this->austrian, false, 'http://example.org/at/kontakt/' ), array( $taken['id'], $taken['editable'], $taken['view'] ) );

		$taken = $this->standing( Actor::user( $editor ) )['taken_by'];
		$this->assertIsArray( $taken );
		$this->assertTrue( $taken['editable'] );

		// The lists name it as before, without a check per row.
		$items = ( new ContentCatalog() )->list(
			Actor::user( $author ),
			array(
				'kind'    => 'post',
				'edition' => 'de-at',
				'status'  => 'left_untranslated',
			),
			50
		)['items'];
		$this->assertSame( array( $this->german ), array_map( static fn ( array $item ): int => (int) $item['id'], $items ) );
		$listed = (array) $items[0]['translations'];
		$this->assertSame( array( 'kind', 'id', 'edition', 'title' ), array_keys( (array) $listed['de-at']['taken_by'] ) );
	}

	public function test_showing_it_is_refused_with_the_page_in_the_way_and_what_to_do(): void {
		$rule = new MarketPages();

		foreach ( array( true, false ) as $dry_run ) {
			try {
				$rule->set_shown( Actor::system(), ObjectRef::post( $this->german ), 'de-at', true, $dry_run );
				$this->fail( 'Showing it would put two pages at one address.' );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_slug_taken', $error->error_code );
				$this->assertSame( ErrorKind::Refused, $error->kind );
				$this->assertSame( '/at/kontakt/ is already the address of "Kontakt Wien" in German (Austria), so "Kontakt" cannot be shown there. Link the two as versions of each other, or change the address of one of them.', $error->getMessage() );
				$this->assertSame(
					array(
						array(
							'object'         => ObjectRef::post( $this->german )->to_array(),
							'slug'           => 'kontakt',
							'edition'        => 'de-at',
							'conflicts_with' => ObjectRef::post( $this->austrian )->to_array(),
						),
					),
					$error->details['conflicts']
				);
			}
		}

		// Leaving it out works as for any page, and it can be shown once the address is free.
		$this->assertTrue( $rule->set_shown( Actor::system(), ObjectRef::post( $this->german ), 'de-at', false )['changed'] );
		wp_update_post(
			array(
				'ID'          => $this->austrian,
				'post_status' => 'draft',
			)
		);
		$shown = $rule->set_shown( Actor::system(), ObjectRef::post( $this->german ), 'de-at', true );
		$this->assertSame( array( 'market_page', array( '/at/kontakt/ is a market page now.' ) ), array( $shown['status'], $shown['summary'] ) );

		// Linked, the Austrian page is the version of the German one.
		wp_publish_post( $this->austrian );
		$this->link( 'post', $this->german, $this->austrian );
		$this->assertSame( 'unknown_baseline', $this->standing()['status'] );
		$this->assertSame(
			array(
				'de'    => 'http://example.org/de/kontakt/',
				'de-AT' => 'http://example.org/at/kontakt/',
			),
			$this->hreflang( 'http://example.org/de/kontakt/' )
		);
	}

	public function test_a_post_of_the_market_keeps_its_address_when_a_page_has_its_slug(): void {
		$page = $this->page( 'de', 'Aktionen', 'aktionen' );
		$this->assertNull( $this->request( 'http://example.org/at/aktionen/' ) );
		$this->assertSame( $page, get_queried_object_id(), 'A market page.' );

		$post = $this->page( 'de-at', 'Aktionen in Wien', 'aktionen', array( 'post_type' => 'post' ) );
		$this->assertNull( $this->request( 'http://example.org/at/aktionen/' ) );
		$this->assertSame( $post, get_queried_object_id(), 'What is written for the market comes first.' );
		$this->assertTrue( is_single() );
		$this->assertNotContains( 'http://example.org/at/aktionen/', $this->sitemap( 'at' ), 'Not among its pages.' );

		try {
			( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $page ), 'de-at', true );
			$this->fail( 'Showing it would put a page and a post at one address.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_slug_taken', $error->error_code );
			$this->assertSame( '/at/aktionen/ is already the address of "Aktionen in Wien" in German (Austria), so "Aktionen" cannot be shown there. Change the address of one of them.', $error->getMessage(), 'A page and a post cannot be linked.' );
		}

		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'aktionen-wien',
			)
		);
		$this->assertNull( $this->request( 'http://example.org/at/aktionen/' ) );
		$this->assertSame( $page, get_queried_object_id(), 'A market page again.' );
	}

	public function test_the_date_or_author_in_an_address_tells_two_posts_with_one_slug_apart(): void {
		$this->choose_types( array( 'post' ) );
		$posts = array();

		foreach ( array(
			'de'    => array( 'anna', '2025-01-05 10:00:00' ),
			'de-at' => array( 'bernd', '2026-01-05 10:00:00' ),
		) as $edition => list( $author, $date ) ) {
			$posts[] = $this->page(
				$edition,
				'Neues',
				'neues',
				array(
					'post_type'   => 'post',
					'post_date'   => $date,
					'post_author' => self::factory()->user->create( array( 'user_nicename' => $author ) ),
				)
			);
		}

		list( $german, $austrian ) = $posts;

		foreach ( array(
			'/%year%/%postname%/'   => array( '2025', '2026' ),
			'/%author%/%postname%/' => array( 'anna', 'bernd' ),
		) as $structure => list( $of_german, $of_austrian ) ) {
			$this->use_permalinks( $structure );

			$this->assertNull( $this->request( "http://example.org/at/{$of_german}/neues/" ) );
			$this->assertSame( $german, get_queried_object_id(), 'A market page.' );
			$this->assertSame( "post:{$german}@de", AddressResolver::resolve( "http://example.org/at/{$of_german}/neues/" ) );
			$this->assertSame( "http://example.org/de/{$of_german}/neues/", sitechorus_url( "http://example.org/at/{$of_german}/neues/", 'de' ) );

			$this->assertNull( $this->request( "http://example.org/at/{$of_austrian}/neues/" ) );
			$this->assertSame( $austrian, get_queried_object_id() );
			$this->assertSame( "post:{$austrian}@de-at", AddressResolver::resolve( "http://example.org/at/{$of_austrian}/neues/" ) );
		}
	}

	public function test_a_market_address_leads_to_the_version_that_took_its_pages_place(): void {
		$guide = $this->page( 'de', 'Kredit trotz Schufa', 'kredit-trotz-schufa' );
		$this->assertNull( $this->request( 'http://example.org/at/kredit-trotz-schufa/' ), 'A market page.' );

		$version = $this->page( 'de-at', 'Kredit trotz KSV', 'kredit-trotz-ksv', array( 'post_status' => 'draft' ) );
		$this->link( 'post', $guide, $version );
		$this->assertNull( $this->request( 'http://example.org/at/kredit-trotz-schufa/' ), 'A draft changes nothing for visitors.' );

		wp_publish_post( $version );
		$redirect = $this->request( 'http://example.org/at/kredit-trotz-schufa/' );
		$this->assertSame( array( 301, 'http://example.org/at/kredit-trotz-ksv/' ), array( $redirect['status'] ?? null, $redirect['location'] ?? null ), 'Never out of the market.' );
		$this->assertNull( $this->request( 'http://example.org/at/kredit-trotz-ksv/' ) );
		$this->assertNull( $this->request( 'http://example.org/de/kredit-trotz-schufa/' ), 'German keeps its page.' );

		// Posts are no market pages here: their address under /at/ never showed them and leads to their own.
		$article = $this->post_in(
			'de',
			array(
				'post_title' => 'Artikel',
				'post_name'  => 'artikel',
			)
		);
		$this->link(
			'post',
			$article,
			$this->post_in(
				'de-at',
				array(
					'post_title' => 'Beitrag',
					'post_name'  => 'beitrag',
				)
			)
		);
		$this->assertSame( 'http://example.org/de/artikel/', $this->request( 'http://example.org/at/artikel/' )['location'] ?? null );
	}

	public function test_a_market_that_shows_another_markets_version_leads_there_too(): void {
		$this->add_edition(
			'de-ch',
			'German (Switzerland)',
			true,
			array(
				'language'         => 'de-CH',
				'locale'           => 'de_CH',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'ch',
				),
				'fallback_edition' => 'de-at',
				'market'           => array( 'country' => 'CH' ),
				'content_policy'   => 'market_pages',
			)
		);
		$this->use_permalinks( '/%postname%/' );

		// Both languages have a page at this path; the nearest one is shown.
		$this->assertNull( $this->request( 'http://example.org/ch/kontakt/' ) );
		$this->assertSame( $this->austrian, get_queried_object_id() );
		$this->assertSame( array( 'http://example.org/ch/', 'http://example.org/ch/kontakt/' ), $this->sitemap( 'ch' ) );

		$guide = $this->page( 'de', 'Ratgeber', 'ratgeber' );
		$this->assertNull( $this->request( 'http://example.org/ch/ratgeber/' ) );
		$this->assertSame( $guide, get_queried_object_id() );

		$this->link( 'post', $guide, $this->page( 'de-at', 'Ratgeber für Österreich', 'ratgeber-oesterreich' ) );
		$this->assertSame( 'http://example.org/ch/ratgeber-oesterreich/', $this->request( 'http://example.org/ch/ratgeber/' )['location'] ?? null, 'Switzerland shows the Austrian version now.' );
		$this->assertNull( $this->request( 'http://example.org/ch/ratgeber-oesterreich/' ) );
		$this->assertSame( 'de-ch', sitechorus_edition() );
	}

	public function test_an_address_never_leads_to_itself(): void {
		$this->link( 'post', $this->german, $this->austrian );
		$this->assertNull( $this->request( 'http://example.org/at/kontakt/' ) );
		$this->assertSame( $this->austrian, get_queried_object_id() );

		// A plugin makes WordPress show the German page there, whose version has the same address.
		add_filter( 'request', fn (): array => array( 'page_id' => $this->german ), PHP_INT_MAX );
		$this->assertSame( 'http://example.org/de/kontakt/', $this->request( 'http://example.org/at/kontakt/' )['location'] ?? null );
	}

	public function test_a_type_that_is_looked_up_like_pages_is_found_in_the_right_language(): void {
		$this->use_permalinks( '/%year%/%monthnum%/%postname%/' );
		register_post_type(
			'docs',
			array(
				'public'       => true,
				'hierarchical' => true,
				'query_var'    => false,
				'rewrite'      => array(
					'slug'       => 'docs',
					'with_front' => false,
				),
			)
		);
		flush_rewrite_rules( false );
		$this->choose_types( array( 'page', 'docs' ) );

		$address = 'http://example.org/at/docs/anleitung/';
		$german  = $this->page( 'de', 'Anleitung', 'anleitung', array( 'post_type' => 'docs' ) );
		$this->assertNull( $this->request( $address ) );
		$this->assertSame( $german, get_queried_object_id(), 'A market page.' );

		$austrian = $this->page( 'de-at', 'Anleitung für Österreich', 'anleitung', array( 'post_type' => 'docs' ) );
		$this->assertNull( $this->request( $address ) );
		$this->assertSame( $austrian, get_queried_object_id(), 'The one written for the market.' );
		$this->assertSame( "post:{$austrian}@de-at", AddressResolver::resolve( $address ) );
		$this->assertNull( $this->request( 'http://example.org/de/docs/anleitung/' ) );
		$this->assertSame( $german, get_queried_object_id() );
		$this->assertSame( "post:{$german}@de", AddressResolver::resolve( 'http://example.org/de/docs/anleitung/' ) );

		$this->link( 'post', $german, $austrian );
		$this->assertNull( $this->request( $address ) );
		$this->assertSame( $austrian, get_queried_object_id(), 'Also as its version.' );
	}

	public function test_a_page_published_moved_or_withdrawn_in_the_same_request_counts_at_once(): void {
		$market = ( new EditionRegistry() )->get( 'de-at' );
		$rule   = new MarketPages();
		$guide  = $this->page( 'de', 'Ratgeber', 'ratgeber' );
		$shown  = static fn (): bool => $rule->is_shown( get_post( $guide ), $market );

		$this->assertTrue( $shown() );

		// A page of the market's own at the same address.
		$other = $this->page( 'de-at', 'Ratgeber Wien', 'ratgeber', array( 'post_status' => 'draft' ) );
		$this->assertTrue( $shown(), 'A draft is in nobody\'s way.' );
		wp_publish_post( $other );
		$this->assertFalse( $shown() );
		wp_update_post(
			array(
				'ID'        => $other,
				'post_name' => 'ratgeber-wien',
			)
		);
		$this->assertTrue( $shown() );
		wp_update_post(
			array(
				'ID'        => $other,
				'post_name' => 'ratgeber',
			)
		);
		$this->assertFalse( $shown() );
		wp_trash_post( $other );
		$this->assertTrue( $shown() );
		$other = $this->page( 'de-at', 'Ratgeber Graz', 'ratgeber' );
		$this->assertFalse( $shown() );
		wp_delete_post( $other, true );
		$this->assertTrue( $shown(), 'Also when it is deleted without the trash.' );

		// A version of its own.
		$version = $this->page( 'de-at', 'Ratgeber AT', 'ratgeber-at', array( 'post_status' => 'draft' ) );
		$this->link( 'post', $guide, $version );
		$this->assertTrue( $shown() );
		wp_publish_post( $version );
		$this->assertFalse( $shown() );
		wp_update_post(
			array(
				'ID'          => $version,
				'post_status' => 'private',
			)
		);
		$this->assertTrue( $shown() );
	}

	public function test_a_page_given_another_language_or_version_in_the_same_request_counts_at_once(): void {
		$market = ( new EditionRegistry() )->get( 'de-at' );
		$rule   = new MarketPages();
		$guide  = $this->page( 'de', 'Ratgeber', 'ratgeber' );
		$shown  = static fn (): bool => $rule->is_shown( get_post( $guide ), $market );

		// A published page with its slug moves to the market, and back.
		$other = ObjectRef::post( $this->page( 'en', 'Advice', 'ratgeber' ) );
		$this->assertTrue( $shown() );
		( new EditionAssignments() )->assign( Actor::system(), $other, 'de-at' );
		$this->assertFalse( $shown() );
		( new EditionAssignments() )->assign( Actor::system(), $other, 'en' );
		$this->assertTrue( $shown() );

		// A published page of the market becomes its version, and stops being it.
		$version = $this->page( 'de-at', 'Ratgeber AT', 'ratgeber-at' );
		$this->assertTrue( $shown() );
		$this->link( 'post', $guide, $version );
		$this->assertFalse( $shown() );
		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $version ) );
		$this->assertTrue( $shown() );
	}
}
