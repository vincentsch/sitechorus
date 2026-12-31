<?php
/**
 * Market pages for visitors: their addresses and requests, listings, links
 * in content, menus, the switcher, comments, a hidden market language and
 * the template functions.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketHooks;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\FrontPages;
use SiteChorus\Security\Actor;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_Comment;
use WP_Query;

final class MarketVisitorsTest extends MarketsTestCase {

	/**
	 * Post IDs by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		$this->choose_types( array( 'post', 'page' ) );
		register_nav_menus( array( 'primary' => 'Primary' ) );

		$this->ids['garten'] = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Garten',
				'slug' => 'garten',
			)
		);

		// Translated into German: a market page in German (Austria).
		$this->ids['tomatoes'] = $this->dated( 'en', 'Tomatoes', 'tomatoes', 1 );
		$this->ids['tomaten']  = $this->dated(
			'de',
			'Tomaten',
			'tomaten',
			2,
			array(
				'post_content'  => '<!-- wp:paragraph --><p>Siehe <a href="http://example.org/de/roggenbrot/">Roggenbrot</a> und <a href="http://example.org/plums/">Plums</a>.</p><!-- /wp:paragraph --><!--nextpage--><!-- wp:paragraph --><p>Seite zwei.</p><!-- /wp:paragraph -->',
				'post_category' => array( $this->ids['garten'] ),
			)
		);
		$this->link( ObjectRef::POST, $this->ids['tomatoes'], $this->ids['tomaten'] );

		// Written in German only.
		$this->ids['roggenbrot'] = $this->dated( 'de', 'Roggenbrot', 'roggenbrot', 3 );

		// English only: nothing in German stands in.
		$this->ids['plums'] = $this->dated( 'en', 'Plums', 'plums', 4 );

		// German (Austria)'s own post, linking a German page.
		$this->ids['marillen'] = $this->dated(
			'de-at',
			'Marillen',
			'marillen',
			5,
			array( 'post_content' => '<!-- wp:paragraph --><p>Wie <a href="http://example.org/de/tomaten/">Tomaten</a>.</p><!-- /wp:paragraph -->' )
		);

		// Left out of German (Austria).
		$this->ids['roses'] = $this->dated( 'en', 'Roses', 'roses', 6 );
		$this->ids['rosen'] = $this->dated( 'de', 'Rosen', 'rosen', 7 );
		$this->link( ObjectRef::POST, $this->ids['roses'], $this->ids['rosen'] );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['roses'] ), 'de-at', false );

		// A German draft stands in for nothing.
		$this->ids['pears']  = $this->dated( 'en', 'Pears', 'pears', 8 );
		$this->ids['birnen'] = $this->dated( 'de', 'Birnen', 'birnen', 9, array( 'post_status' => 'draft' ) );
		$this->link( ObjectRef::POST, $this->ids['pears'], $this->ids['birnen'] );

		( new LinkIndex() )->run_to_end();
		MarketPages::forget();
	}

	public function tear_down(): void {
		unregister_nav_menu( 'primary' );
		remove_theme_mod( 'nav_menu_locations' );
		remove_all_filters( 'sitechorus_switcher_target' );
		sitechorus_restore_edition();

		parent::tear_down();
	}

	/**
	 * A dated post.
	 *
	 * @param string              $edition Language.
	 * @param string              $title   Title.
	 * @param string              $slug    Slug.
	 * @param int                 $day     Day of January 2026.
	 * @param array<string,mixed> $args    More fields.
	 * @return int
	 */
	private function dated( string $edition, string $title, string $slug, int $day, array $args = array() ): int {
		return $this->post_in(
			$edition,
			$args + array(
				'post_title' => $title,
				'post_name'  => $slug,
				'post_date'  => sprintf( '2026-01-%02d 10:00:00', $day ),
			)
		);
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

	public function test_a_market_page_has_its_own_address_in_the_market_language_only(): void {
		$urls   = EditionUrls::current();
		$market = $urls->edition( 'de-at' );

		$this->assertSame( 'http://example.org/at/tomaten/', $urls->post_in( get_post( $this->ids['tomaten'] ), $market ), 'The explicit helper never depends on the page served.' );
		$this->assertSame( 'http://example.org/de/tomaten/', get_permalink( $this->ids['tomaten'] ), 'Elsewhere the post keeps its own address.' );

		$this->visit( 'http://example.org/at/' );
		$this->assertSame( 'http://example.org/at/tomaten/', get_permalink( $this->ids['tomaten'] ), 'Served in German (Austria), the market address.' );
		$this->assertSame( 'http://example.org/at/roggenbrot/', get_permalink( $this->ids['roggenbrot'] ) );
		$this->assertSame( 'http://example.org/de/rosen/', get_permalink( $this->ids['rosen'] ), 'Left out: its own address.' );
		$this->assertSame( 'http://example.org/plums/', get_permalink( $this->ids['plums'] ) );
		$this->assertSame( 'http://example.org/at/tomaten/', sitechorus_url( 'http://example.org/tomatoes/', 'de-at' ) );
		$this->assertSame( 'http://example.org/tomatoes/', sitechorus_url( 'http://example.org/at/tomaten/', 'en' ), 'A market address shows the German post.' );
		$this->assertSame( 'http://example.org/de/tomaten/?ref=1#sorten', sitechorus_url( 'http://example.org/at/tomaten/?ref=1#sorten', 'de' ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'http://example.org/de/tomaten/', get_permalink( $this->ids['tomaten'] ) );
	}

	public function test_market_addresses_are_mapped_where_an_argument_names_the_language(): void {
		$this->use_permalinks( '/index.php/%postname%/' );
		$this->visit( 'http://example.org/' );

		$german = 'http://example.org/index.php/tomaten/?edition=de';
		$market = 'http://example.org/index.php/tomaten/?edition=de-at';
		$this->assertSame( $german, get_permalink( $this->ids['tomaten'] ) );

		$this->assertSame( $market, sitechorus_url( $german, 'de-at' ) );
		$this->assertSame( $german, sitechorus_url( $market, 'de' ) );
		$this->assertSame( 'http://example.org/index.php/tomatoes/', sitechorus_url( $market, 'en' ) );
		$this->assertSame( 'http://example.org/index.php/tomaten/?edition=de-at&ref=1#sorten', sitechorus_url( 'http://example.org/index.php/tomaten/?lang=de&ref=1#sorten', 'de-at' ) );
		$this->assertSame( 'http://example.org/index.php/rosen/?edition=de', sitechorus_url( 'http://example.org/index.php/rosen/?edition=de', 'de-at' ), 'Left out of German (Austria).' );
	}

	public function test_a_market_page_is_served_at_its_address_and_others_keep_their_redirect(): void {
		$this->assertNull( $this->request( 'http://example.org/at/tomaten/' ), 'Served, not redirected.' );
		$this->assertTrue( is_singular() );
		$this->assertSame( $this->ids['tomaten'], get_queried_object_id() );
		$this->assertSame( 'de-at', CurrentRequest::edition()->id );
		$this->assertSame( 'de-at', sitechorus_edition() );
		$this->assertSame( 'at-21', sitechorus_market_value( 'partner_tag' ) );
		$this->assertSame( 'AT', sitechorus_market()['country'] ?? null );
		$this->assertFalse( FrontPages::is_fallback_stand_in( get_post( $this->ids['tomaten'] ), 'de-at' ), 'A market page is no fallback stand-in.' );

		$this->assertNull( $this->request( 'http://example.org/at/tomaten/2/' ), 'Its second page too.' );
		$this->assertSame( 2, (int) get_query_var( 'page' ) );

		$this->assertSame( 'http://example.org/de/rosen/', $this->request( 'http://example.org/at/rosen/' )['location'] ?? null, 'Left out: a 301 to its own address.' );
		$this->assertSame( 'http://example.org/plums/', $this->request( 'http://example.org/at/plums/' )['location'] ?? null );
		$draft = $this->request( 'http://example.org/at/birnen/' );
		$this->assertTrue( null !== $draft || is_404(), 'A draft is never a market page.' );
		$this->assertNotSame( $this->ids['birnen'], get_queried_object_id() );
	}

	public function test_a_slug_several_languages_share_leads_to_the_version_the_market_shows(): void {
		$types = array(
			'basmati' => 'post',
			'team'    => 'page',
		);

		foreach ( $types as $slug => $type ) {
			foreach ( array( 'en', 'de' ) as $edition ) {
				$this->ids[ $edition . ':' . $slug ] = EditionContext::creating_in(
					$edition,
					fn (): int => self::factory()->post->create(
						array(
							'post_type'   => $type,
							'post_name'   => $slug,
							'post_title'  => ucfirst( $slug ),
							'post_status' => 'publish',
						)
					)
				);
			}

			$this->assertSame( $slug, get_post_field( 'post_name', $this->ids[ 'de:' . $slug ] ), 'Both languages use the same slug.' );
			$this->link( ObjectRef::POST, $this->ids[ 'en:' . $slug ], $this->ids[ 'de:' . $slug ] );
		}

		MarketPages::forget();

		foreach ( array_keys( $types ) as $slug ) {
			$this->assertNull( $this->request( "http://example.org/at/{$slug}/" ), 'Served, not sent to the English version.' );
			$this->assertSame( $this->ids[ 'de:' . $slug ], get_queried_object_id() );
			$this->assertSame( 'de-at', CurrentRequest::edition()->id );

			// Left out, the address leads to the German version, not the English one.
			( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids[ 'en:' . $slug ] ), 'de-at', false );
			$this->assertSame( "http://example.org/de/{$slug}/", $this->request( "http://example.org/at/{$slug}/" )['location'] ?? null );
		}
	}

	public function test_listings_show_the_languages_own_posts_and_its_market_pages(): void {
		$this->assertNull( $this->request( 'http://example.org/at/' ) );
		$this->assertSame( array( 'Marillen', 'Roggenbrot', 'Tomaten' ), $this->main_query_titles() );

		// Their addresses cost no query per post.
		global $wpdb;
		$before = $wpdb->num_queries;
		$links  = array_map( static fn ( $post ): string => (string) get_permalink( $post ), $GLOBALS['wp_query']->posts );
		$this->assertSame( $before, $wpdb->num_queries, 'The rule reads primed groups and marks.' );
		$this->assertContains( 'http://example.org/at/tomaten/', $links );

		// Feeds stay strict.
		$this->visit( 'http://example.org/at/feed/' );
		$this->assertSame( array( 'Marillen' ), $this->main_query_titles() );

		// German knows nothing of markets.
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array( 'Roggenbrot', 'Rosen', 'Tomaten' ), $this->main_query_titles() );
	}

	public function test_links_in_content_lead_to_market_addresses_in_the_market_language(): void {
		$this->visit( 'http://example.org/at/tomaten/' );
		$this->assertSame(
			array( 'http://example.org/at/roggenbrot/', 'http://example.org/plums/' ),
			self::hrefs( (string) apply_filters( 'the_content', get_post( $this->ids['tomaten'] )->post_content ) ),
			'A market page links the market pages of its language; other links stay as written.'
		);

		$this->visit( 'http://example.org/at/marillen/' );
		$this->assertSame( array( 'http://example.org/at/tomaten/' ), self::hrefs( (string) apply_filters( 'the_content', get_post( $this->ids['marillen'] )->post_content ) ) );

		$this->visit( 'http://example.org/de/tomaten/' );
		$this->assertSame( array( 'http://example.org/de/roggenbrot/', 'http://example.org/plums/' ), self::hrefs( (string) apply_filters( 'the_content', get_post( $this->ids['tomaten'] )->post_content ) ), 'In German, nothing changes.' );
	}

	public function test_menus_link_the_nearest_version_of_the_language_and_leave_out_the_rest(): void {
		$menu = wp_create_nav_menu( 'Main' );
		$this->assertIsInt( $menu );

		foreach ( array( 'tomatoes', 'plums', 'roses' ) as $slug ) {
			wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-object-id' => $this->ids[ $slug ],
					'menu-item-object'    => 'post',
					'menu-item-type'      => 'post_type',
					'menu-item-status'    => 'publish',
				)
			);
		}

		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-object-id' => $this->ids['garten'],
				'menu-item-object'    => 'category',
				'menu-item-type'      => 'taxonomy',
				'menu-item-status'    => 'publish',
			)
		);
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

		$this->visit( 'http://example.org/at/' );
		$html = (string) wp_nav_menu(
			array(
				'theme_location' => 'primary',
				'echo'           => false,
				'fallback_cb'    => false,
			)
		);

		$this->assertSame(
			array( 'http://example.org/at/tomaten/', 'http://example.org/de/rosen/', 'http://example.org/de/category/garten/' ),
			self::hrefs( $html ),
			'Tomaten as a market page, Rosen and Garten at their German addresses; Plums has nothing in German and is left out.'
		);
	}

	public function test_a_new_menu_version_keeps_the_items_the_market_language_shows(): void {
		$menu = wp_create_nav_menu( 'Main' );
		$this->assertIsInt( $menu );

		foreach ( array( 'tomatoes', 'plums', 'roses', 'pears' ) as $slug ) {
			wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-object-id' => $this->ids[ $slug ],
					'menu-item-object'    => 'post',
					'menu-item-type'      => 'post_type',
					'menu-item-status'    => 'publish',
				)
			);
		}

		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

		$report = ( new MenuVersionService() )->translate( Actor::system(), $menu, 'de-at' );

		$this->assertSame( 3, $report['items']['copied'] );
		$this->assertSame( array( 'Plums' ), array_column( $report['items']['left_off'], 'title' ), 'Only Plums has nothing in German.' );
		$this->assertSame(
			array( $this->ids['tomaten'], $this->ids['rosen'], $this->ids['birnen'] ),
			array_map( static fn ( $item ): int => (int) $item->object_id, wp_get_nav_menu_items( (int) $report['menu']['id'] ) ),
			'The version links the German posts, the draft too, so it shows once published.'
		);

		$this->visit( 'http://example.org/at/' );
		$html = (string) wp_nav_menu(
			array(
				'theme_location' => 'primary',
				'echo'           => false,
				'fallback_cb'    => false,
			)
		);

		$this->assertSame( array( 'http://example.org/at/tomaten/', 'http://example.org/de/rosen/' ), self::hrefs( $html ) );
	}

	public function test_the_switcher_leads_to_and_from_market_pages(): void {
		$this->visit( 'http://example.org/at/tomaten/' );
		$targets = array();
		foreach ( Targets::current( new Options() ) as $target ) {
			$targets[ $target->edition->id ] = array( $target->kind, $target->url );
		}

		$this->assertSame( array( Target::CURRENT, 'http://example.org/at/tomaten/' ), $targets['de-at'] );
		$this->assertSame( array( Target::VERSION, 'http://example.org/de/tomaten/' ), $targets['de'] );
		$this->assertSame( array( Target::VERSION, 'http://example.org/tomatoes/' ), $targets['en'] );

		Targets::forget();
		$this->visit( 'http://example.org/tomatoes/' );
		$targets = array();
		foreach ( Targets::current( new Options() ) as $target ) {
			$targets[ $target->edition->id ] = array( $target->kind, $target->url );
		}
		$this->assertSame( array( Target::VERSION, 'http://example.org/at/tomaten/' ), $targets['de-at'], 'From another language, the market page.' );
	}

	public function test_the_switcher_asks_the_filter_before_its_missing_option_and_takes_only_site_addresses(): void {
		$this->visit( 'http://example.org/plums/' );
		Targets::forget();
		$this->assertSame( Target::HOME, $this->target( 'de-at' )->kind );

		add_filter( 'sitechorus_switcher_target', static fn ( $url, $page, string $target, string $current ): ?string => 'de-at' === $target && 'en' === $current && $page instanceof \WP_Post ? 'https://elsewhere.example/at/' : $url, 10, 4 );
		Targets::forget();
		$this->assertSame( Target::HOME, $this->target( 'de-at' )->kind, 'Another site is ignored.' );

		remove_all_filters( 'sitechorus_switcher_target' );
		add_filter( 'sitechorus_switcher_target', static fn ( $url, $page, string $target ): ?string => 'de-at' === $target ? 'http://example.org/at/marillen/' : $url, 10, 3 );
		Targets::forget();
		$this->assertSame( 'http://example.org/at/marillen/', $this->target( 'de-at' )->url );
	}

	/**
	 * The current page's switcher target of a language.
	 *
	 * @param string $edition Language ID.
	 * @return Target
	 */
	private function target( string $edition ): Target {
		foreach ( Targets::current( new Options() ) as $target ) {
			if ( $edition === $target->edition->id ) {
				return $target;
			}
		}

		$this->fail( 'No target for ' . $edition );
	}

	public function test_a_comment_posted_on_a_market_page_returns_there(): void {
		$comment = self::factory()->comment->create_and_get( array( 'comment_post_ID' => $this->ids['tomaten'] ) );
		$this->assertInstanceOf( WP_Comment::class, $comment );

		$_POST[ MarketHooks::COMMENT_FIELD ] = 'de-at';
		$this->assertSame( 'http://example.org/at/tomaten/#comment-' . $comment->comment_ID, MarketHooks::comment_return( 'http://example.org/de/tomaten/#comment-' . $comment->comment_ID, $comment ) );

		$_POST[ MarketHooks::COMMENT_FIELD ] = 'de';
		$this->assertSame( 'http://example.org/de/tomaten/#comment-1', MarketHooks::comment_return( 'http://example.org/de/tomaten/#comment-1', $comment ), 'Only a language that shows the post as a market page.' );
		unset( $_POST[ MarketHooks::COMMENT_FIELD ] );

		$this->visit( 'http://example.org/at/tomaten/' );
		ob_start();
		MarketHooks::comment_field();
		$this->assertStringContainsString( 'name="' . MarketHooks::COMMENT_FIELD . '" value="de-at"', (string) ob_get_clean() );
	}

	public function test_a_hidden_market_language_hides_its_market_pages(): void {
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$this->as_role(
			'',
			function (): void {
				$this->visit( 'http://example.org/at/tomaten/' );
				$this->assertTrue( is_404(), 'Visitors get a 404.' );
			}
		);
	}

	public function test_code_can_switch_to_a_market_language_and_back(): void {
		$this->visit( 'http://example.org/' );

		$this->assertTrue( sitechorus_switch_edition( 'de-at' ) );
		$this->assertSame( 'de-at', sitechorus_edition() );
		$this->assertSame( 'http://example.org/at/tomaten/', get_permalink( $this->ids['tomaten'] ) );
		$this->assertSame( 'at-21', sitechorus_market_value( 'partner_tag' ) );
		$listed = wp_list_pluck( ( new WP_Query( array( 'posts_per_page' => -1 ) ) )->posts, 'ID' );
		$this->assertContains( $this->ids['marillen'], $listed, 'On a page a list follows the switch: its own posts…' );
		$this->assertContains( $this->ids['tomaten'], $listed, '…and its market pages.' );
		$this->assertNotContains( $this->ids['rosen'], $listed, 'Left out of German (Austria).' );
		$this->assertNotContains( $this->ids['tomatoes'], $listed );
		$this->assertTrue( sitechorus_restore_edition() );

		$this->assertSame( 'en', sitechorus_edition() );
		$this->assertSame( 'http://example.org/de/tomaten/', get_permalink( $this->ids['tomaten'] ) );
		$this->assertFalse( sitechorus_switch_edition( 'xx' ), 'An unknown language.' );
		$this->assertNull( ( new EditionRegistry() )->document()->find( 'xx' ) );
	}

	public function test_the_static_front_page_is_shown_in_place_as_a_market_page(): void {
		$home       = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_title' => 'Home',
				'post_name'  => 'home',
			)
		);
		$startseite = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Startseite',
				'post_name'  => 'startseite',
			)
		);
		$this->link( ObjectRef::POST, $home, $startseite );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );
		MarketPages::forget();

		$this->assertNull( $this->request( 'http://example.org/at/' ) );
		$this->assertSame( $startseite, get_queried_object_id(), 'The German home page, in place.' );
		$this->assertFalse( FrontPages::is_fallback_stand_in( get_post( $startseite ), 'de-at' ), 'Indexable, without the fallback notice.' );
	}
}
