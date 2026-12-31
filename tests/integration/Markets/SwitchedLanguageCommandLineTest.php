<?php
/**
 * Switching to a market language in a WP-CLI script: what follows the
 * switch there, and what does not.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_Locale_Switcher;
use WP_Query;

/**
 * German (Austria) is hidden, as every new language is, and no user is
 * logged in, as in `wp eval-file` and cron jobs.
 *
 * Runs in a process of its own: WP-CLI is a constant, and it would stay
 * defined for every later test.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class SwitchedLanguageCommandLineTest extends MarketsTestCase {

	/**
	 * Post IDs by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * The process reuses the site the suite installed. A fresh install in it
	 * would reset the database's IDs under the tests that run after this
	 * class, whose request memos still know the old ones.
	 */
	public static function set_up_before_class(): void {
		putenv( 'WP_TESTS_SKIP_INSTALL=1' );

		parent::set_up_before_class();
	}

	public static function tear_down_after_class(): void {
		putenv( 'WP_TESTS_SKIP_INSTALL' );

		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();

		$this->ids['tomatoes'] = $this->page_in( 'en', 'Tomatoes' );
		$this->ids['tomaten']  = $this->page_in( 'de', 'Tomaten' );
		$this->link( ObjectRef::POST, $this->ids['tomatoes'], $this->ids['tomaten'] );
		$this->ids['ratgeber']  = $this->page_in( 'de', 'Ratgeber', '<!-- wp:paragraph --><p>Siehe <a href="http://example.org/de/tomaten/">Tomaten</a>.</p><!-- /wp:paragraph -->' );
		$this->ids['impressum'] = $this->page_in( 'de', 'Impressum' );
		$this->ids['marillen']  = $this->page_in( 'de-at', 'Marillen' );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['impressum'] ), 'de-at', false );
		( new LinkIndex() )->run_to_end();
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		define( 'WP_CLI', true );
		CurrentRequest::detect( '', '/' );
		$this->assertTrue( RequestContext::is_cli() );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Create a published page.
	 *
	 * @param string $edition Language.
	 * @param string $title   Title; its slug is the title in lower case.
	 * @param string $content Content.
	 * @return int
	 */
	private function page_in( string $edition, string $title, string $content = '' ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_name'    => strtolower( $title ),
				'post_content' => $content,
			)
		);
	}

	/**
	 * The language SiteChorus answers for, with a market detail and links.
	 *
	 * @return array<string,mixed>
	 */
	private function answers(): array {
		$guide           = get_post( $this->ids['ratgeber'] );
		$GLOBALS['post'] = $guide; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As a script that renders a post sets it.
		preg_match( '/href="([^"]*)"/', (string) apply_filters( 'the_content', $guide->post_content ), $link );

		return array(
			'edition'         => sitechorus_edition(),
			'partner_tag'     => sitechorus_market_value( 'partner_tag' ),
			'page'            => get_permalink( $this->ids['tomaten'] ),
			'left_out'        => get_permalink( $this->ids['impressum'] ),
			'mapped'          => sitechorus_url( 'http://example.org/de/tomaten/' ),
			'link_in_content' => $link[1] ?? null,
			'polylang'        => pll_current_language(),
		);
	}

	/**
	 * The published pages a query finds.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return list<string> Titles in alphabetical order.
	 */
	private function pages( array $args = array() ): array {
		$query = new WP_Query(
			$args + array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		return wp_list_pluck( $query->posts, 'post_title' );
	}

	public function test_a_script_gets_the_details_and_addresses_of_a_hidden_market_and_then_its_own_again(): void {
		$before = array(
			'edition'         => 'en',
			'partner_tag'     => null,
			'page'            => 'http://example.org/de/tomaten/',
			'left_out'        => 'http://example.org/de/impressum/',
			'mapped'          => 'http://example.org/tomatoes/',
			'link_in_content' => 'http://example.org/de/tomaten/',
			'polylang'        => false,
		);
		$this->assertSame( $before, $this->answers() );

		$this->assertTrue( sitechorus_switch_edition( 'de-at' ) );
		$this->assertSame(
			array(
				'edition'         => 'de-at',
				'partner_tag'     => 'at-21',
				'page'            => 'http://example.org/at/tomaten/',
				'left_out'        => 'http://example.org/de/impressum/',
				'mapped'          => 'http://example.org/at/tomaten/',
				'link_in_content' => 'http://example.org/at/tomaten/',
				'polylang'        => 'de-at',
			),
			$this->answers()
		);

		// A post the script makes meanwhile is in the language.
		$post = self::factory()->post->create( array( 'post_title' => 'Angebote' ) );
		$this->assertSame( 'de-at', $this->edition_of( ObjectRef::post( $post ) ) );

		$this->assertTrue( sitechorus_restore_edition() );
		$this->assertSame( $before, $this->answers() );
		$this->assertFalse( sitechorus_switch_edition( 'xx' ), 'An unknown language.' );
		$this->assertSame( 'en', sitechorus_edition() );
	}

	public function test_a_script_can_name_a_hidden_market_without_switching(): void {
		$this->assertSame( 'at-21', sitechorus_market_value( 'partner_tag', null, 'de-at' ) );
		$this->assertSame( 'http://example.org/at/tomaten/', sitechorus_url( 'http://example.org/de/tomaten/', 'de-at' ) );
		$this->assertSame( 'en', sitechorus_edition() );
	}

	public function test_polylangs_switch_reaches_a_hidden_language_too(): void {
		$this->assertTrue( pll_switch_language( 'de-at' ) );

		$this->assertSame( 'de-at', pll_current_language() );
		$this->assertSame( 'de-at', sitechorus_edition() );
		$this->assertSame( 'http://example.org/at/tomaten/', get_permalink( $this->ids['tomaten'] ) );
	}

	public function test_queries_do_not_follow_the_switch_and_list_every_language_until_they_name_one(): void {
		$this->assertTrue( sitechorus_switch_edition( 'de-at' ) );

		$this->assertSame( array( 'Impressum', 'Marillen', 'Ratgeber', 'Tomaten', 'Tomatoes' ), $this->pages(), 'Every language, the hidden one included.' );
		$this->assertSame( array( 'Marillen' ), $this->pages( array( 'edition' => 'de-at' ) ), 'Only its own pages.' );
		$this->assertSame( array( 'Impressum', 'Ratgeber', 'Tomaten' ), $this->pages( array( 'edition' => 'de' ) ), 'The pages its market pages come from.' );
		$this->assertCount(
			3,
			get_posts(
				array(
					'post_type' => 'page',
					'edition'   => 'de',
				)
			),
			'get_posts() too, which skips query filters by default.'
		);
	}

	public function test_a_hidden_language_in_the_chain_fills_in_for_a_live_one(): void {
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
			)
		);

		$this->assertTrue( sitechorus_switch_edition( 'de-ch' ) );
		$this->assertSame( 'at-21', sitechorus_market_value( 'partner_tag' ), 'Visitors of German (Switzerland) would skip the hidden German (Austria).' );
	}

	public function test_the_locale_follows_the_switch_once_the_language_files_are_installed(): void {
		$this->assertTrue( sitechorus_switch_edition( 'de-at' ) );
		$this->assertSame( array( 'en_US', 'en_US' ), array( get_locale(), determine_locale() ), 'Without its files the site\'s locale stays.' );
		$this->assertTrue( sitechorus_restore_edition() );

		add_filter( 'get_available_languages', static fn (): array => array( 'de_AT' ) );
		$GLOBALS['wp_locale_switcher'] = new WP_Locale_Switcher(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads the installed languages once, when it makes the switcher.
		$GLOBALS['wp_locale_switcher']->init();

		$this->assertTrue( sitechorus_switch_edition( 'de-at' ) );
		$this->assertSame( array( 'de_AT', 'de_AT' ), array( get_locale(), determine_locale() ) );
		$this->assertTrue( sitechorus_restore_edition() );
		$this->assertSame( array( 'en_US', 'en_US' ), array( get_locale(), determine_locale() ) );
	}
}
