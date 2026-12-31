<?php
/**
 * Term archives of a market language for visitors: what they list, their
 * addresses and redirects, links, menus, navigation blocks, the switcher
 * and a hidden market language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_Query;
use WP_Term;

final class MarketTermsVisitorsTest extends MarketsTestCase {

	/**
	 * Term and page IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		$this->add_page_taxonomies();
		register_nav_menus( array( 'primary' => 'Primary' ) );

		// Grinders: English and German, nothing in German (Austria).
		$this->ids['grinders'] = $this->named_term( 'en', 'grinders' );
		$this->ids['muehlen']  = $this->named_term( 'de', 'muehlen' );
		$this->link( ObjectRef::TERM, $this->ids['grinders'], $this->ids['muehlen'] );

		// Filters: German and German (Austria).
		$this->ids['filter']       = $this->named_term( 'de', 'filter' );
		$this->ids['kaffeefilter'] = $this->named_term( 'de-at', 'kaffeefilter' );
		$this->link( ObjectRef::TERM, $this->ids['filter'], $this->ids['kaffeefilter'] );

		// Cups: German only, with nothing in it but a post.
		$this->ids['tassen'] = $this->named_term( 'de', 'tassen' );

		$this->ids['handmuehle'] = $this->titled( 'de', 'Handmühle', array( 'muehlen' ), 1 );
		$this->ids['elektro']    = $this->titled( 'de', 'Elektromühle', array( 'muehlen' ), 2 );
		$this->ids['papier']     = $this->titled( 'de', 'Filterpapier', array( 'filter' ), 3 );
		$this->ids['metall']     = $this->titled( 'de', 'Metallfilter', array( 'filter', 'muehlen' ), 4 );
		$this->ids['metall_at']  = $this->titled( 'de-at', 'Metallfilter (AT)', array( 'kaffeefilter' ), 5 );
		$this->link( ObjectRef::POST, $this->ids['metall'], $this->ids['metall_at'] );
		$this->ids['wiener'] = $this->titled( 'de-at', 'Wiener Filter', array( 'kaffeefilter' ), 6 );

		// Left out of German (Austria).
		$this->ids['ausverkauf'] = $this->titled( 'de', 'Ausverkauf', array( 'filter', 'muehlen', 'tassen' ), 7 );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['ausverkauf'] ), 'de-at', false );

		MarketPages::forget();
		MarketTerms::forget();
	}

	public function tear_down(): void {
		unregister_nav_menu( 'primary' );
		remove_theme_mod( 'nav_menu_locations' );
		sitechorus_restore_edition();

		parent::tear_down();
	}

	/**
	 * A dated page in topics.
	 *
	 * @param string       $edition Language.
	 * @param string       $title   Title.
	 * @param list<string> $topics  Names of the topics in `$ids`.
	 * @param int          $day     Day of January 2026.
	 * @return int
	 */
	private function titled( string $edition, string $title, array $topics, int $day ): int {
		return $this->page_with(
			$edition,
			'topic',
			array_map( fn ( string $topic ): int => $this->ids[ $topic ], $topics ),
			array(
				'post_title' => $title,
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

	/**
	 * The switcher's targets on the current page, as kind and address by language.
	 *
	 * @return array<string,array{string,string|null}>
	 */
	private function switcher(): array {
		Targets::forget();
		$targets = array();

		foreach ( Targets::current( new Options() ) as $target ) {
			$targets[ $target->edition->id ] = array( $target->kind, $target->url );
		}

		return $targets;
	}

	public function test_the_archive_of_another_languages_term_is_served_at_its_market_address(): void {
		$this->assertNull( $this->request( 'http://example.org/at/topic/muehlen/' ), 'Served, not sent to the German address.' );
		$this->assertTrue( is_tax( 'topic' ) );
		$this->assertSame( $this->ids['muehlen'], get_queried_object_id() );
		$this->assertSame( 'de-at', CurrentRequest::edition()->id );
		$this->assertSame( 'at-21', sitechorus_market_value( 'partner_tag' ) );

		// Two market pages; the third German page has an Austrian version that is not in this topic, the fourth is left out.
		$this->assertSame( array( 'Elektromühle', 'Handmühle' ), $this->main_query_titles() );

		// Nothing in it is shown yet: the address leads home for now, as the day a post in it is shown there, it answers itself.
		$this->assertSame(
			array(
				'location' => 'http://example.org/de/topic/tassen/',
				'status'   => 302,
			),
			$this->request( 'http://example.org/at/topic/tassen/' )
		);

		// Once a term of the market's own has that address, it answers there.
		$this->named_term( 'de-at', 'tassen' );
		MarketTerms::forget();
		Counterparts::forget();
		$this->assertNull( $this->request( 'http://example.org/at/topic/tassen/' ), 'The Austrian topic answers.' );
		$this->assertSame( 'de-at', ( new ObjectEditions() )->of_term( get_queried_object() ) );

		// A taxonomy that is not chosen: for good, too.
		$this->choose_taxonomies( array( 'label' ) );
		$this->assertSame(
			array(
				'location' => 'http://example.org/de/topic/muehlen/',
				'status'   => 301,
			),
			$this->request( 'http://example.org/at/topic/muehlen/' )
		);

		// German is as it was.
		$this->assertNull( $this->request( 'http://example.org/de/topic/muehlen/' ) );
		$this->assertSame( array( 'Ausverkauf', 'Elektromühle', 'Handmühle', 'Metallfilter' ), $this->main_query_titles() );
	}

	public function test_a_market_archive_names_its_feed_only_with_posts_of_the_markets_own(): void {
		$feed_links = static function (): string {
			ob_start();
			feed_links_extra();

			return (string) ob_get_clean();
		};

		// Only market pages: its feed, which lists the market's own posts only, would be empty.
		$this->assertNull( $this->request( 'http://example.org/at/topic/muehlen/' ) );
		$this->assertSame( '', $feed_links(), 'No feed link, and no empty address either.' );

		// German is as it was.
		$this->assertNull( $this->request( 'http://example.org/de/topic/muehlen/' ) );
		$this->assertStringContainsString( 'href="http://example.org/de/topic/muehlen/feed/"', $feed_links() );

		// The market's own archive names its feed.
		$this->assertNull( $this->request( 'http://example.org/at/topic/kaffeefilter/' ) );
		$this->assertStringContainsString( 'href="http://example.org/at/topic/kaffeefilter/feed/"', $feed_links() );

		// With a post of the market's own, the market archive names its feed too.
		$this->titled( 'de-at', 'Wiener Mühle', array( 'muehlen' ), 8 );
		MarketPages::forget();
		MarketTerms::forget();
		$this->assertNull( $this->request( 'http://example.org/at/topic/muehlen/' ) );
		$this->assertSame( $this->ids['muehlen'], get_queried_object_id() );
		$this->assertStringContainsString( 'href="http://example.org/at/topic/muehlen/feed/"', $feed_links() );
	}

	public function test_the_markets_own_archives_list_its_market_pages_once_per_group(): void {
		$this->assertNull( $this->request( 'http://example.org/at/topic/kaffeefilter/' ) );
		$this->assertSame( $this->ids['kaffeefilter'], get_queried_object_id(), 'The page is about the Austrian topic.' );
		$this->assertSame( array( 'Filterpapier', 'Metallfilter (AT)', 'Wiener Filter' ), $this->main_query_titles() );

		// Stored relationships stay as they are.
		$this->assertSame( array( $this->ids['filter'] ), wp_get_object_terms( $this->ids['papier'], 'topic', array( 'fields' => 'ids' ) ) );

		// In pages, like every archive.
		update_option( 'posts_per_page', 2 );
		$this->assertNull( $this->request( 'http://example.org/at/topic/kaffeefilter/' ) );
		$this->assertSame( array( 'Metallfilter (AT)', 'Wiener Filter' ), $this->main_query_titles() );
		$this->assertSame( 2, (int) $GLOBALS['wp_query']->max_num_pages );
		$this->assertNull( $this->request( 'http://example.org/at/topic/kaffeefilter/page/2/' ) );
		$this->assertSame( array( 'Filterpapier' ), $this->main_query_titles() );

		// Also of a taxonomy that is not chosen: only whether German archives get an address depends on the choice.
		$this->choose_taxonomies( array() );
		$this->visit( 'http://example.org/at/topic/kaffeefilter/page/2/' );
		$this->assertSame( array( 'Filterpapier' ), $this->main_query_titles() );

		// Without market pages it lists its own posts, as before.
		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );
		$this->visit( 'http://example.org/at/topic/kaffeefilter/' );
		$this->assertSame( array( 'Metallfilter (AT)', 'Wiener Filter' ), $this->main_query_titles() );
	}

	public function test_child_terms_are_listed_with_their_parents(): void {
		$this->ids['reise'] = $this->named_term( 'de', 'reise', 'topic', array( 'parent' => $this->ids['muehlen'] ) );
		$this->titled( 'de', 'Reisemühle', array( 'reise' ), 8 );

		$this->assertNull( $this->request( 'http://example.org/at/topic/muehlen/' ) );
		$this->assertSame( array( 'Elektromühle', 'Handmühle', 'Reisemühle' ), $this->main_query_titles() );
		$this->assertNull( $this->request( 'http://example.org/at/topic/muehlen/reise/' ) );
		$this->assertSame( array( 'Reisemühle' ), $this->main_query_titles() );
		$this->assertSame( 'http://example.org/at/topic/muehlen/reise/', get_term_link( $this->ids['reise'] ) );

		// Below an Austrian version, the German child counts for it too.
		$this->ids['vietnam'] = $this->named_term( 'de', 'vietnam', 'topic', array( 'parent' => $this->ids['filter'] ) );
		$this->titled( 'de', 'Phin', array( 'vietnam' ), 9 );
		$this->visit( 'http://example.org/at/topic/kaffeefilter/' );
		$this->assertSame( array( 'Filterpapier', 'Metallfilter (AT)', 'Phin', 'Wiener Filter' ), $this->main_query_titles() );
	}

	public function test_feeds_list_only_the_markets_own_posts(): void {
		$this->visit( 'http://example.org/at/topic/kaffeefilter/feed/' );
		$this->assertSame( array( 'Metallfilter (AT)', 'Wiener Filter' ), $this->main_query_titles() );
		$this->visit( 'http://example.org/at/topic/muehlen/feed/' );
		$this->assertSame( array(), $this->main_query_titles() );
	}

	public function test_other_languages_and_policies_list_what_they_did(): void {
		$this->add_edition(
			'nl',
			'Dutch',
			true,
			array(
				'locale'           => 'nl_NL',
				'fallback_edition' => 'de',
				'content_policy'   => 'fallback',
			)
		);
		$molens = $this->named_term( 'nl', 'molens' );
		$this->link( ObjectRef::TERM, $this->ids['grinders'], $this->ids['muehlen'], $molens );

		$this->visit( 'http://example.org/nl/topic/molens/' );
		$this->assertSame( array( 'Ausverkauf', 'Elektromühle', 'Handmühle', 'Metallfilter' ), $this->main_query_titles() );
		$this->visit( 'http://example.org/topic/grinders/' );
		$this->assertSame( array(), $this->main_query_titles(), 'English lists only its own.' );
	}

	public function test_links_to_the_archive_follow_the_language_served(): void {
		$urls    = EditionUrls::current();
		$austria = $urls->edition( 'de-at' );
		$mills   = get_term( $this->ids['muehlen'] );

		$this->assertSame( 'http://example.org/de/topic/muehlen/', get_term_link( $mills ) );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', $urls->term_in( $mills, $austria ), 'The explicit helper never depends on the page served.' );

		$this->visit( 'http://example.org/at/' );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', get_term_link( $mills ) );
		$this->assertSame( 'http://example.org/de/topic/tassen/', get_term_link( $this->ids['tassen'] ), 'Nothing in it is shown.' );
		$this->assertSame( 'http://example.org/topic/grinders/', get_term_link( $this->ids['grinders'] ), 'Another base language.' );
		$this->assertSame( 'http://example.org/at/topic/kaffeefilter/', get_term_link( $this->ids['kaffeefilter'] ) );
		$this->assertSame( 'http://example.org/de/topic/filter/', get_term_link( $this->ids['filter'] ), 'Austria has its own.' );
		$this->assertSame( 'http://example.org/de/topic/muehlen/', $urls->own_term_address( $mills ) );
		$this->assertSame( 'http://example.org/topic/muehlen/', $urls->term_in( $mills, $urls->edition( 'en' ) ) );

		// From any address to the version of a language.
		$this->assertSame( 'http://example.org/at/topic/muehlen/', sitechorus_url( 'http://example.org/topic/grinders/', 'de-at' ) );
		$this->assertSame( 'http://example.org/topic/grinders/', sitechorus_url( 'http://example.org/at/topic/muehlen/', 'en' ) );
		$this->assertSame( 'http://example.org/de/topic/muehlen/?sort=1', sitechorus_url( 'http://example.org/at/topic/muehlen/?sort=1', 'de' ) );
		$this->assertSame( 'http://example.org/de/topic/tassen/', sitechorus_url( 'http://example.org/de/topic/tassen/', 'de-at' ), 'Not shown there: unchanged.' );

		$this->visit( 'http://example.org/' );
		$this->assertTrue( sitechorus_switch_edition( 'de-at' ) );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', get_term_link( $mills ), 'Also when code switches to it.' );
		$this->assertTrue( sitechorus_restore_edition() );
		$this->assertSame( 'http://example.org/de/topic/muehlen/', get_term_link( $mills ) );
	}

	public function test_lists_of_terms_keep_to_the_markets_own_unless_code_names_the_languages(): void {
		$this->visit( 'http://example.org/at/' );

		$listed = static fn ( array $args ): array => array_column(
			array_map(
				static fn ( WP_Term $term ): array => array( $term->slug, get_term_link( $term ) ),
				get_terms( $args + array( 'taxonomy' => 'topic' ) )
			),
			1,
			0
		);

		$this->assertSame( array( 'kaffeefilter' => 'http://example.org/at/topic/kaffeefilter/' ), $listed( array() ) );
		$this->assertStringNotContainsString( 'muehlen', wp_list_categories( 'taxonomy=topic&echo=0' ) );

		$both = $listed( array( 'edition' => array( 'de-at', 'de' ) ) );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', $both['muehlen'] ?? null );
		$this->assertArrayHasKey( 'kaffeefilter', $both );
		$this->assertArrayNotHasKey( 'grinders', $both );
	}

	public function test_addresses_work_with_translated_bases_and_plain_permalinks(): void {
		( new SettingsService() )->update( Actor::system(), array( 'bases' => array( 'de-at' => array( 'taxonomies' => array( 'topic' => 'thema' ) ) ) ) );
		$urls = EditionUrls::current();

		$this->assertSame( 'http://example.org/at/thema/muehlen/', $urls->term_in( get_term( $this->ids['muehlen'] ), $urls->edition( 'de-at' ) ) );
		$this->assertNull( $this->request( 'http://example.org/at/thema/muehlen/' ) );
		$this->assertSame( array( 'Elektromühle', 'Handmühle' ), $this->main_query_titles() );
		$this->assertSame( 'http://example.org/at/thema/muehlen/', $this->request( 'http://example.org/at/topic/muehlen/' )['location'] ?? null );
		$this->assertSame( 'http://example.org/de/topic/tassen/', $this->request( 'http://example.org/at/thema/tassen/' )['location'] ?? null );

		$this->use_permalinks( '' );
		$this->add_page_taxonomies();
		$urls = EditionUrls::current();
		$this->assertSame( 'http://example.org/?topic=muehlen&edition=de-at', $urls->term_in( get_term( $this->ids['muehlen'] ), $urls->edition( 'de-at' ) ) );
		$this->assertNull( $this->request( 'http://example.org/?topic=muehlen&edition=de-at' ) );
		$this->assertSame( array( 'Elektromühle', 'Handmühle' ), $this->main_query_titles() );
		$this->assertSame( 'http://example.org/?topic=tassen&edition=de', $this->request( 'http://example.org/?topic=tassen&edition=de-at' )['location'] ?? null );
	}

	public function test_a_slug_several_languages_share_leads_to_the_archive_the_market_shows(): void {
		$english = $this->named_term( 'en', 'becher' );
		$german  = $this->named_term( 'de', 'becher' );
		$this->page_with( 'en', 'topic', array( $english ), array( 'post_title' => 'Mug' ) );
		$page = $this->page_with( 'de', 'topic', array( $german ), array( 'post_title' => 'Becher' ) );

		$this->assertNull( $this->request( 'http://example.org/at/topic/becher/' ), 'Served, not sent to the English topic.' );
		$this->assertSame( $german, get_queried_object_id() );

		// Nothing in it any more: the German address, not the English one.
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $page ), 'de-at', false );
		$this->assertSame( 'http://example.org/de/topic/becher/', $this->request( 'http://example.org/at/topic/becher/' )['location'] ?? null );

		// The market's own topic with that slug has the address, and the German one keeps its own.
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $page ), 'de-at', true );
		$own = $this->named_term( 'de-at', 'becher' );
		$this->assertNull( $this->request( 'http://example.org/at/topic/becher/' ) );
		$this->assertSame( $own, get_queried_object_id() );
		$this->assertSame( array(), $this->main_query_titles(), 'Nobody linked the two.' );
		$this->assertSame( 'http://example.org/de/topic/becher/', get_term_link( $german ) );
		$this->assertSame( $own, (int) get_term_by( 'slug', 'becher', 'topic' )->term_id );
	}

	public function test_where_addresses_carry_parents_the_whole_path_names_the_term(): void {
		$german   = $this->named_term( 'de', 'reise', 'topic', array( 'parent' => $this->ids['muehlen'] ) );
		$austrian = $this->named_term( 'de-at', 'reise', 'topic', array( 'parent' => $this->ids['kaffeefilter'] ) );
		$this->page_with( 'de', 'topic', array( $german ), array( 'post_title' => 'Reisemühle' ) );
		$this->page_with( 'de-at', 'topic', array( $austrian ), array( 'post_title' => 'Reisefilter' ) );

		$this->assertNull( $this->request( 'http://example.org/at/topic/muehlen/reise/' ) );
		$this->assertSame( $german, get_queried_object_id() );
		$this->assertSame( array( 'Reisemühle' ), $this->main_query_titles() );
		$this->assertNull( $this->request( 'http://example.org/at/topic/kaffeefilter/reise/' ) );
		$this->assertSame( $austrian, get_queried_object_id() );
		$this->assertSame( array( 'Reisefilter' ), $this->main_query_titles() );

		// Links in content are resolved the same way.
		$this->assertSame( 'http://example.org/de/topic/muehlen/reise/', sitechorus_url( 'http://example.org/at/topic/muehlen/reise/', 'de' ) );
		$this->assertSame( 'http://example.org/at/topic/kaffeefilter/reise/', sitechorus_url( 'http://example.org/at/topic/kaffeefilter/reise/', 'de' ), 'The Austrian one has no German version.' );
	}

	public function test_the_old_address_leads_to_the_version_that_took_over(): void {
		$own = $this->named_term( 'de-at', 'kaffeemuehlen' );
		$this->link( ObjectRef::TERM, $this->ids['grinders'], $this->ids['muehlen'], $own );

		$this->assertSame(
			array(
				'location' => 'http://example.org/at/topic/kaffeemuehlen/',
				'status'   => 301,
			),
			$this->request( 'http://example.org/at/topic/muehlen/' )
		);
		$this->assertNull( $this->request( 'http://example.org/at/topic/kaffeemuehlen/' ) );
		$this->assertSame( array( 'Elektromühle', 'Handmühle' ), $this->main_query_titles(), 'It lists the same pages.' );
		$this->assertSame( 'http://example.org/topic/grinders/', $this->request( 'http://example.org/at/topic/grinders/' )['location'] ?? null, 'The market never showed the English one.' );

		// At the same slug, the version simply has the address.
		wp_update_term( $own, 'topic', array( 'slug' => 'muehlen' ) );
		$this->assertNull( $this->request( 'http://example.org/at/topic/muehlen/' ) );
		$this->assertSame( $own, get_queried_object_id() );

		// A market that shows Austria's archives leads there too.
		wp_update_term( $own, 'topic', array( 'slug' => 'kaffeemuehlen' ) );
		$this->add_switzerland();
		$this->assertSame( 'http://example.org/ch/topic/kaffeemuehlen/', $this->request( 'http://example.org/ch/topic/muehlen/' )['location'] ?? null );
		$this->assertNull( $this->request( 'http://example.org/ch/topic/kaffeemuehlen/' ) );
	}

	public function test_menus_and_navigation_blocks_link_archives_where_the_market_shows_them(): void {
		$menu  = wp_create_nav_menu( 'Main' );
		$items = array( 'grinders', 'filter', 'tassen' );
		$this->assertIsInt( $menu );

		foreach ( $items as $topic ) {
			wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-object-id' => $this->ids[ $topic ],
					'menu-item-object'    => 'topic',
					'menu-item-type'      => 'taxonomy',
					'menu-item-status'    => 'publish',
				)
			);
		}

		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );
		$expected = array( 'http://example.org/at/topic/muehlen/', 'http://example.org/at/topic/kaffeefilter/', 'http://example.org/de/topic/tassen/' );
		$print    = static fn (): string => (string) wp_nav_menu(
			array(
				'theme_location' => 'primary',
				'echo'           => false,
				'fallback_cb'    => false,
			)
		);

		$this->visit( 'http://example.org/at/' );
		$this->assertSame( $expected, self::hrefs( $print() ) );

		$blocks = implode( '', array_map( fn ( string $topic ): string => '<!-- wp:navigation-link {"label":"' . $topic . '","type":"topic","id":' . $this->ids[ $topic ] . ',"url":"http://example.org/","kind":"taxonomy"} /-->', $items ) );
		$this->visit( 'http://example.org/at/' );
		$this->assertSame( $expected, self::hrefs( do_blocks( '<!-- wp:navigation -->' . $blocks . '<!-- /wp:navigation -->' ) ) );

		// A version of the menu made for the market keeps its items.
		$report = ( new MenuVersionService() )->translate( Actor::system(), $menu, 'de-at' );
		$this->assertSame( 3, $report['items']['copied'] );
		$this->visit( 'http://example.org/at/' );
		$this->assertSame( $expected, self::hrefs( $print() ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array( 'http://example.org/de/topic/muehlen/', 'http://example.org/de/topic/filter/', 'http://example.org/de/topic/tassen/' ), self::hrefs( $print() ) );
	}

	/**
	 * A menu with an item for each of some topics, shown at the theme's
	 * place for it.
	 *
	 * @param list<int> $topics Term IDs.
	 * @return callable(): string Prints it.
	 */
	private function menu_of( array $topics ): callable {
		$menu = wp_create_nav_menu( 'Topics' );
		$this->assertIsInt( $menu );

		foreach ( $topics as $topic ) {
			wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-object-id' => $topic,
					'menu-item-object'    => 'topic',
					'menu-item-type'      => 'taxonomy',
					'menu-item-status'    => 'publish',
				)
			);
		}

		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

		return static fn (): string => (string) wp_nav_menu(
			array(
				'theme_location' => 'primary',
				'echo'           => false,
				'fallback_cb'    => false,
			)
		);
	}

	/**
	 * A navigation block with a link for each of some topics.
	 *
	 * @param list<int> $topics Term IDs.
	 * @return callable(): string Prints it.
	 */
	private static function navigation_of( array $topics ): callable {
		$links = implode( '', array_map( static fn ( int $topic ): string => '<!-- wp:navigation-link {"label":"Topic","type":"topic","id":' . $topic . ',"url":"http://example.org/","kind":"taxonomy"} /-->', $topics ) );

		return static fn (): string => do_blocks( '<!-- wp:navigation -->' . $links . '<!-- /wp:navigation -->' );
	}

	/**
	 * What a page prints, and the queries on SiteChorus's index table this
	 * takes with an empty object cache.
	 *
	 * @param string   $url    Address of the page.
	 * @param callable $prints Prints it.
	 * @return array{list<string>,list<string>} The addresses it links, and the queries.
	 */
	private function printed( string $url, callable $prints ): array {
		$index   = ( new IndexTable() )->name();
		$queries = array();
		$capture = static function ( $query ) use ( &$queries, $index ) {
			if ( str_contains( (string) $query, $index ) ) {
				$queries[] = (string) $query;
			}

			return $query;
		};

		$this->visit( $url );
		wp_cache_flush();
		Counterparts::forget();
		MarketPages::forget();
		MarketTerms::forget();
		add_filter( 'query', $capture );

		try {
			$links = self::hrefs( $prints() );
		} finally {
			remove_filter( 'query', $capture );
		}

		return array( $links, $queries );
	}

	public function test_menus_and_navigation_blocks_know_the_archives_they_link_from_one_query(): void {
		// A German topic at whose address German (Austria) has another one, and an Austrian topic of its own without an original.
		$jugs = $this->named_term( 'de', 'kannen' );
		$this->titled( 'de', 'Glaskanne', array( 'grinders' ), 8 );
		$this->ids['kannen'] = $jugs;
		$this->titled( 'de', 'Teekanne', array( 'kannen' ), 9 );
		$this->named_term( 'de-at', 'kannen' );
		$vienna = $this->named_term( 'de-at', 'wien' );

		$topics   = array( $this->ids['grinders'], $this->ids['muehlen'], $this->ids['filter'], $this->ids['tassen'], $jugs, $vienna );
		$expected = array(
			'http://example.org/at/topic/muehlen/',
			'http://example.org/at/topic/muehlen/',
			'http://example.org/at/topic/kaffeefilter/',
			'http://example.org/de/topic/tassen/',
			'http://example.org/de/topic/kannen/',
			'http://example.org/at/topic/wien/',
		);

		foreach ( array( $this->menu_of( $topics ), self::navigation_of( $topics ) ) as $print ) {
			list( $links, $queries ) = $this->printed( 'http://example.org/at/', $print );
			$this->assertSame( $expected, $links );
			$this->assertCount( 1, $queries, implode( "\n\n", $queries ) );

			// A language that shows no archives of others does not look into its terms.
			list( $links, $queries ) = $this->printed( 'http://example.org/de/', $print );
			$this->assertSame( 'http://example.org/de/topic/muehlen/', $links[0] );
			$this->assertCount( 1, $queries, implode( "\n\n", $queries ) );
			$this->assertStringNotContainsString( 'sitechorus_tr', $queries[0] );
		}
	}

	public function test_menus_and_navigation_blocks_count_child_terms_too(): void {
		$above = $this->named_term( 'de', 'zubehoer' );
		$empty = $this->named_term( 'de', 'geschirr' );

		foreach ( array(
			$this->ids['muehlen'] => $above,
			$this->ids['tassen']  => $empty,
		) as $child => $parent ) {
			wp_update_term( $child, 'topic', array( 'parent' => $parent ) );
		}

		$topics = array( $above, $empty, $this->ids['muehlen'] );

		foreach ( array( $this->menu_of( $topics ), self::navigation_of( $topics ) ) as $print ) {
			list( $links, $queries ) = $this->printed( 'http://example.org/at/', $print );
			$this->assertSame( array( 'http://example.org/at/topic/zubehoer/', 'http://example.org/de/topic/geschirr/', 'http://example.org/at/topic/zubehoer/muehlen/' ), $links );
			$this->assertLessThanOrEqual( 2, count( $queries ), 'One more for all topics with child terms: ' . implode( "\n\n", $queries ) );
		}
	}

	public function test_visitors_and_people_who_see_hidden_languages_do_not_share_a_remembered_menu(): void {
		// Switzerland shows Austria's pages before Germany's, and Austria is hidden. Only the Austrian version of this topic holds a page.
		$this->add_switzerland();
		$this->ids['becher']  = $this->named_term( 'de', 'becher' );
		$this->ids['haeferl'] = $this->named_term( 'de-at', 'haeferl' );
		$this->link( ObjectRef::TERM, $this->ids['becher'], $this->ids['haeferl'] );
		$this->titled( 'de-at', 'Espressohäferl', array( 'haeferl' ), 10 );
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$topics = array( $this->ids['becher'], $this->ids['muehlen'] );
		$views  = array(
			''              => array( 'http://example.org/de/topic/becher/', 'http://example.org/ch/topic/muehlen/' ),
			'administrator' => array( 'http://example.org/ch/topic/haeferl/', 'http://example.org/ch/topic/muehlen/' ),
		);

		foreach ( array( $this->menu_of( $topics ), self::navigation_of( $topics ) ) as $print ) {
			// The second time everything is remembered.
			foreach ( array( 1, 2 ) as $time ) {
				foreach ( $views as $role => $expected ) {
					$this->as_role(
						$role,
						function () use ( $print, $expected, $role, $time ): void {
							$this->visit( 'http://example.org/ch/', false );
							$this->assertSame( $expected, self::hrefs( $print() ), "Visit {$time} as '{$role}'." );
						}
					);
				}
			}
		}
	}

	public function test_a_remembered_menu_follows_a_page_that_is_left_out(): void {
		$print = $this->menu_of( array( $this->ids['muehlen'] ) );
		$links = function () use ( $print ): array {
			$this->visit( 'http://example.org/at/', false );

			return self::hrefs( $print() );
		};

		$this->assertSame( array( 'http://example.org/at/topic/muehlen/' ), $links() );

		foreach ( array( 'handmuehle', 'elektro' ) as $page ) {
			( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids[ $page ] ), 'de-at', false );
		}

		$this->assertSame( array( 'http://example.org/de/topic/muehlen/' ), $links(), 'Nothing in it is shown any more.' );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids['elektro'] ), 'de-at', true );
		$this->assertSame( array( 'http://example.org/at/topic/muehlen/' ), $links() );
	}

	public function test_the_switcher_leads_to_and_from_the_archive(): void {
		$this->visit( 'http://example.org/at/topic/muehlen/' );
		$targets = $this->switcher();
		$this->assertSame( array( 'current', 'http://example.org/at/topic/muehlen/' ), $targets['de-at'] );
		$this->assertSame( array( 'version', 'http://example.org/de/topic/muehlen/' ), $targets['de'] );

		$this->visit( 'http://example.org/de/topic/muehlen/' );
		$this->assertSame( array( 'version', 'http://example.org/at/topic/muehlen/' ), $this->switcher()['de-at'] );
		$this->visit( 'http://example.org/de/topic/filter/' );
		$this->assertSame( array( 'version', 'http://example.org/at/topic/kaffeefilter/' ), $this->switcher()['de-at'] );
		$this->visit( 'http://example.org/de/topic/tassen/' );
		$this->assertSame( array( 'home', 'http://example.org/at/' ), $this->switcher()['de-at'], 'Not shown there.' );

		// Its own version lists nothing but market pages, and is offered all the same.
		$this->titled( 'de', 'Espressotasse', array( 'tassen' ), 9 );
		$haeferl = $this->named_term( 'de-at', 'haeferl' );
		$this->link( ObjectRef::TERM, $this->ids['tassen'], $haeferl );
		$this->visit( 'http://example.org/de/topic/tassen/' );
		$this->assertSame( array( 'version', 'http://example.org/at/topic/haeferl/' ), $this->switcher()['de-at'] );
	}

	public function test_a_term_of_the_main_language_no_index_row_names_yet_is_shown_too(): void {
		global $wpdb;

		// The main language is German here, and Austria shows it.
		$this->change_edition( 'en', array( 'language' => 'de-LI' ) );
		$this->change_edition( 'de-at', array( 'fallback_edition' => null ) );
		$term = $this->named_term( 'en', 'becher' );
		$this->page_with( 'en', 'topic', array( $term ), array( 'post_title' => 'Becher' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A term the background assignment has not reached.
		$wpdb->delete(
			( new IndexTable() )->name(),
			array(
				'object_type' => 'term',
				'object_id'   => $term,
			)
		);
		IndexTable::changed();

		$this->assertNull( $this->request( 'http://example.org/at/topic/becher/' ) );
		$this->assertSame( array( 'Becher' ), $this->main_query_titles() );
		$this->assertSame( array( 'version', 'http://example.org/topic/becher/' ), $this->switcher()['en'] );
		$this->visit( 'http://example.org/topic/becher/' );
		$this->assertSame( array( 'version', 'http://example.org/at/topic/becher/' ), $this->switcher()['de-at'] );
	}

	public function test_a_hidden_market_hides_its_archives(): void {
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$this->as_role(
			'',
			function (): void {
				foreach ( array( 'muehlen', 'kaffeefilter', 'tassen' ) as $slug ) {
					$this->visit( "http://example.org/at/topic/{$slug}/" );
					$this->assertTrue( is_404(), $slug );
				}
			}
		);

		$this->as_role(
			'administrator',
			function (): void {
				$this->assertNull( $this->request( 'http://example.org/at/topic/muehlen/' ), 'People who may see it check it there.' );
				$this->assertSame( array( 'Elektromühle', 'Handmühle' ), $this->main_query_titles() );
			}
		);
	}

	public function test_linking_the_topics_of_a_listing_costs_no_query_per_topic(): void {
		global $wpdb;

		$topics = array();

		foreach ( range( 1, 9 ) as $number ) {
			$topics[] = $this->named_term( 'de', 'thema-' . $number );
		}

		foreach ( range( 1, 9 ) as $number ) {
			$this->page_with( 'de', 'topic', array( $topics[ $number - 1 ], $topics[ $number % 9 ] ), array( 'post_title' => 'Seite ' . $number ) );
		}

		$link = static function ( int $pages ) use ( $wpdb ): int {
			wp_cache_flush();
			Counterparts::forget();
			$query  = new WP_Query(
				array(
					'post_type'      => 'page',
					'posts_per_page' => $pages,
				)
			);
			$before = $wpdb->num_queries;

			foreach ( $query->posts as $post ) {
				get_the_term_list( $post->ID, 'topic' );
			}

			return $wpdb->num_queries - $before;
		};

		$this->visit( 'http://example.org/at/' );
		$few  = $link( 2 );
		$many = $link( 9 );
		$this->assertSame( $few, $many, 'As many queries for nine pages as for two.' );
		$this->assertStringContainsString(
			'http://example.org/at/topic/thema-1/',
			(string) get_the_term_list(
				get_posts(
					array(
						'post_type' => 'page',
						'title'     => 'Seite 1',
						'edition'   => 'de',
					)
				)[0]->ID,
				'topic'
			)
		);
	}
}
