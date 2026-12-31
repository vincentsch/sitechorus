<?php
/**
 * A page kept only in its own language has its address there and in no
 * other market: German (Switzerland), which shows the pages of German
 * (Austria) and then the German ones, shows an unrelated German page where
 * a page kept only in German (Austria) has the same path.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Markets\SamePath;
use SiteChorus\Routing\AddressResolver;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\MarketsTestCase;

final class OnlyInOneLanguageAddressesTest extends MarketsTestCase {

	/**
	 * The posts at the address, each as its language and its status (`only`
	 * is published and kept only in its language, `only-draft` a draft kept
	 * there), and the language whose post German (Switzerland) shows there,
	 * or null and the one its address leads to.
	 */
	private const CASES = array(
		'a Swiss one'                   => array( 'de:publish de-at:publish de-ch:publish', 'de-ch', null ),
		'a Swiss one kept only there'   => array( 'de:publish de-at:only de-ch:only', 'de-ch', null ),
		'an Austrian and a German one'  => array( 'de:publish de-at:publish', 'de-at', null ),
		'Austria-only and German'       => array( 'de:publish de-at:only', 'de', null ),
		'the same and a Swiss draft'    => array( 'de:publish de-at:only de-ch:draft', 'de', null ),
		'Austria-only and nothing else' => array( 'de-at:only', null, 'de-at' ),
		'Austria-only and English'      => array( 'en:publish de-at:only', null, 'de-at' ),
		'Austria-only and Germany-only' => array( 'de:only de-at:only', null, 'de-at' ),
		'an Austrian draft and German'  => array( 'de:publish de-at:draft', 'de', null ),
		'an Austria-only draft, German' => array( 'de:publish de-at:only-draft', 'de', null ),
	);

	public function set_up(): void {
		parent::set_up();

		$this->add_switzerland();
		register_post_type(
			'product',
			array(
				'public'  => true,
				'rewrite' => array(
					'slug'       => 'product',
					'with_front' => false,
				),
			)
		);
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
		$this->choose_types( array( 'page', 'post', 'product', 'docs' ) );
		$this->use_permalinks( '/%postname%/' );
		wp_sitemaps_get_server()->register_rewrites();
		register_nav_menus( array( 'primary' => 'Primary' ) );
	}

	public function tear_down(): void {
		unregister_nav_menu( 'primary' );
		remove_theme_mod( 'nav_menu_locations' );
		unregister_post_type( 'docs' );
		unregister_post_type( 'product' );

		parent::tear_down();
	}

	/**
	 * A post at an address other languages have as well.
	 *
	 * @param string              $edition Language.
	 * @param string              $slug    Slug.
	 * @param array<string,mixed> $args    More fields; a page by default.
	 * @return int
	 */
	private function named( string $edition, string $slug, array $args = array() ): int {
		$id = $this->post_in(
			$edition,
			$args + array(
				'post_type'  => 'page',
				'post_title' => ucfirst( $slug ) . ' ' . $edition,
				'post_name'  => $slug,
				'post_date'  => '2026-01-05 10:00:00',
			)
		);

		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => $slug,
			)
		);
		$this->assertSame( $slug, get_post_field( 'post_name', $id ), 'Slugs are unique within a language only.' );

		return $id;
	}

	/**
	 * Keep a post only in its own language, or end that.
	 *
	 * @param int  $post_id Post.
	 * @param bool $only    Whether it is kept only there.
	 */
	private function keep( int $post_id, bool $only = true ): void {
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $post_id ), $only ? GroupMeta::ROLE_MARKET_ONLY : null );
	}

	/**
	 * What a visitor gets at an address: the post served, or the address it
	 * leads to.
	 *
	 * @param string $url Address.
	 * @return int|string
	 */
	private function visitor_gets( string $url ): int|string {
		return $this->request( $url )['location'] ?? get_queried_object_id();
	}

	/**
	 * The status of an original in a language, in the content list, by why
	 * it is not there and which post is in its way.
	 *
	 * @param int    $post_id Original.
	 * @param string $edition Language.
	 * @return array{string,string|null,int|null}
	 */
	private function standing( int $post_id, string $edition ): array {
		$entry = (array) ( (array) ( new ContentCatalog() )->get( Actor::system(), ObjectRef::post( $post_id ) )['translations'] )[ $edition ];

		return array( (string) $entry['status'], $entry['market_reason'] ?? $entry['left_untranslated_by'] ?? null, $entry['taken_by']['id'] ?? null );
	}

	/**
	 * The posts the content list names for a status in a language.
	 *
	 * @param string $edition Language.
	 * @param string $status  Status.
	 * @return list<int>
	 */
	private function listed( string $edition, string $status ): array {
		$items = ( new ContentCatalog() )->list(
			Actor::system(),
			array(
				'kind'    => 'post',
				'edition' => $edition,
				'status'  => $status,
			),
			50
		)['items'];

		return array_map( static fn ( array $item ): int => (int) $item['id'], $items );
	}

	/**
	 * How many pages and posts a language shows as market pages, leaves out
	 * and misses, as the Overview counts them.
	 *
	 * @param string $edition Language.
	 * @return array{int,int,int}
	 */
	private function counted( string $edition ): array {
		$rows = array_column( array_filter( ( new Coverage() )->rows( Actor::system() ), static fn ( array $row ): bool => 'post' === $row['kind'] ), null, 'edition' );

		return array( $rows[ $edition ]['market_pages'], $rows[ $edition ]['left_untranslated'], $rows[ $edition ]['missing'] );
	}

	/**
	 * The canonical address of a page and its language links.
	 *
	 * @param string $url Address.
	 * @return array{string,array<string,string>}
	 */
	private function head( string $url ): array {
		$this->visit( $url );
		do_action( 'wp' );

		ob_start();
		rel_canonical();
		HeadTags::alternates();
		$head = (string) ob_get_clean();

		preg_match( "#<link rel=[\"']canonical[\"'] href=[\"']([^\"']+)[\"']#", $head, $canonical );
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $head, $found );

		return array( html_entity_decode( $canonical[1] ?? '' ), array_combine( $found[1], $found[2] ) );
	}

	/**
	 * Where the language switcher leads from a page, by language.
	 *
	 * @param string $url Address.
	 * @return array<string,array{string,string|null}>
	 */
	private function switcher( string $url ): array {
		Targets::forget();
		$this->visit( $url );
		$targets = array();

		foreach ( Targets::current( new Options() ) as $target ) {
			$targets[ $target->edition->id ] = array( $target->kind, $target->url );
		}

		return $targets;
	}

	/**
	 * The addresses a language's sitemap lists for a type.
	 *
	 * @param string $prefix Address prefix of the language.
	 * @param string $type   Post type.
	 * @return list<string>
	 */
	private function sitemap( string $prefix, string $type = 'page' ): array {
		$this->visit( "http://example.org/{$prefix}/wp-sitemap-posts-{$type}-1.xml" );
		$urls = array_map( static fn ( array $entry ): string => (string) $entry['loc'], wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, $type ) );

		return array_values( array_diff( $urls, array( "http://example.org/{$prefix}/" ) ) );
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
	 * Kinds of addresses two languages can share: post type, permalinks, the
	 * address between the language's prefix and the slug, and whether the
	 * posts are below parents with the same slug.
	 *
	 * @return array<string,array{string,string,string,bool}>
	 */
	public static function addresses(): array {
		return array(
			'pages'                             => array( 'page', '/%year%/%postname%/', '', false ),
			'pages below pages'                 => array( 'page', '/%postname%/', 'hilfe/', true ),
			'posts at the paths of pages'       => array( 'post', '/%postname%/', '', false ),
			'posts with their year'             => array( 'post', '/%year%/%postname%/', '2026/', false ),
			'products'                          => array( 'product', '/%postname%/', 'product/', false ),
			'a type that is looked up as pages' => array( 'docs', '/%year%/%postname%/', 'docs/hilfe/', true ),
		);
	}

	/**
	 * @dataProvider addresses
	 *
	 * @param string $type       Post type.
	 * @param string $permalinks Permalinks.
	 * @param string $base       What comes before the slug.
	 * @param bool   $nested     Whether the posts have parents.
	 */
	public function test_switzerland_shows_at_each_address( string $type, string $permalinks, string $base, bool $nested ): void {
		$this->use_permalinks( $permalinks );
		$parents = array_fill_keys( array( 'en', 'de', 'de-at', 'de-ch' ), 0 );
		$found   = array();

		foreach ( $nested ? array_keys( $parents ) : array() as $edition ) {
			$parents[ $edition ] = $this->named( $edition, 'hilfe', array( 'post_type' => $type ) );
		}

		foreach ( array_keys( self::CASES ) as $number => $case ) {
			foreach ( explode( ' ', self::CASES[ $case ][0] ) as $post ) {
				list( $edition, $status ) = explode( ':', $post );

				$id = $this->named(
					$edition,
					"kontakt-{$number}",
					array(
						'post_type'   => $type,
						'post_status' => str_contains( $status, 'draft' ) ? 'draft' : 'publish',
						'post_parent' => $parents[ $edition ],
					)
				);

				if ( str_starts_with( $status, 'only' ) ) {
					$this->keep( $id );
				}

				$found[ $case ][ $edition ] = $id;
			}
		}

		$pages    = new MarketPages();
		$market   = ( new EditionRegistry() )->get( 'de-ch' );
		$listed   = $this->listed( 'de-ch', 'market_page' );
		$sitemap  = $this->sitemap( 'ch', $type );
		$expected = array();

		foreach ( array_keys( self::CASES ) as $number => $case ) {
			list( $posts, $shown, $leads_to ) = self::CASES[ $case ];

			$ids     = $found[ $case ];
			$path    = "{$base}kontakt-{$number}/";
			$address = 'http://example.org/ch/' . $path;

			$this->assertSame( null === $shown ? "http://example.org/at/{$path}" : $ids[ $shown ], $this->visitor_gets( $address ), $case );
			$this->assertSame( "post:{$ids[ $shown ?? $leads_to ]}@" . ( $shown ?? $leads_to ), AddressResolver::resolve( $address ), "{$case}, as code that asks for the address reads it." );
			$this->assertSame( null === $shown ? 0 : 1, count( array_keys( $sitemap, $address, true ) ), "{$case}, in the sitemap once or not at all." );

			foreach ( array_diff_key( $ids, array( 'de-ch' => 0 ) ) as $edition => $id ) {
				$is_shown = $edition === $shown;
				$expected = $is_shown ? array( ...$expected, $id ) : $expected;

				$this->assertSame( $is_shown, $pages->is_shown( get_post( $id ), $market ), "{$case}, the {$edition} post by the rule." );
				$this->assertSame( $is_shown, 'market_page' === $this->standing( $id, 'de-ch' )[0], "{$case}, the status of the {$edition} post." );
			}

			// Nothing changes where the page is kept.
			if ( str_contains( $posts . ' ', 'de-at:only ' ) ) {
				$this->assertSame( $ids['de-at'], $this->visitor_gets( "http://example.org/at/{$path}" ), "{$case}, in German (Austria)." );
				$this->assertSame( "post:{$ids['de-at']}@de-at", AddressResolver::resolve( "http://example.org/at/{$path}" ) );
			}
		}//end foreach

		sort( $listed );
		sort( $expected );
		$this->assertSame( $expected, $listed, 'In the content list.' );
		$this->assertSame( count( $expected ), $this->counted( 'de-ch' )[0], 'On the Overview.' );
	}

	public function test_lists_counts_and_the_refusal_say_what_visitors_get(): void {
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );

		$this->assertSame( array( 'left_untranslated', 'address', $austrian ), $this->standing( $german, 'de-ch' ) );
		$this->assertSame( array( 1, 1, 0 ), $this->counted( 'de-ch' ) );

		$this->keep( $austrian );

		// German (Austria) keeps its page, and names it.
		$this->assertSame( array( 'left_untranslated', 'address', $austrian ), $this->standing( $german, 'de-at' ) );
		$this->assertSame( array( $german ), $this->listed( 'de-at', 'left_untranslated' ) );
		$this->assertSame( array( 0, 1, 0 ), $this->counted( 'de-at' ) );

		// German (Switzerland) shows the German one.
		$this->assertSame( array( 'market_page', null, null ), $this->standing( $german, 'de-ch' ) );
		$this->assertSame( array( 'left_untranslated', 'market_only', null ), $this->standing( $austrian, 'de-ch' ) );
		$this->assertNull( LeftUntranslated::by( ObjectRef::post( $german ), 'page', 'de-ch' ) );
		$this->assertSame( array( $german ), $this->listed( 'de-ch', 'market_page' ) );
		$this->assertSame( array( $austrian ), $this->listed( 'de-ch', 'left_untranslated' ) );
		$this->assertSame( array( 1, 1, 0 ), $this->counted( 'de-ch' ) );

		$pages = new MarketPages();

		try {
			$pages->set_shown( Actor::system(), ObjectRef::post( $german ), 'de-at', true );
			$this->fail( 'Showing it would put two pages at one address of German (Austria).' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_slug_taken', $error->error_code );
			$this->assertSame( ObjectRef::post( $austrian )->to_array(), $error->details['conflicts'][0]['conflicts_with'] );
		}

		$left_out = $pages->set_shown( Actor::system(), ObjectRef::post( $german ), 'de-ch', false );
		$this->assertSame( array( '/ch/kontakt/ now leads to /de/kontakt/.' ), $left_out['summary'] );
		$this->assertSame( 'http://example.org/de/kontakt/', $this->visitor_gets( 'http://example.org/ch/kontakt/' ) );
		$shown = $pages->set_shown( Actor::system(), ObjectRef::post( $german ), 'de-ch', true );
		$this->assertSame( array( 'market_page', array( '/ch/kontakt/ is a market page now.' ) ), array( $shown['status'], $shown['summary'] ) );
		$this->assertSame( $german, $this->visitor_gets( 'http://example.org/ch/kontakt/' ) );
	}

	public function test_the_page_in_the_way_is_the_one_visitors_get(): void {
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$swiss    = $this->named( 'de-ch', 'kontakt' );
		$this->keep( $austrian );
		$this->keep( $swiss );

		$this->assertSame( array( 'left_untranslated', 'address', $swiss ), $this->standing( $german, 'de-ch' ) );

		// Asked for both markets at once, as a list does.
		$registry = new EditionRegistry();
		$pairs    = array_map( static fn ( string $market ): array => array( ObjectRef::post( $german ), $registry->get( $market ) ), array( 'de-at', 'de-ch' ) );
		$reasons  = MarketReasons::of( Actor::system(), array_combine( array( 'de-at', 'de-ch' ), $pairs ), $registry->document() );
		$this->assertSame( array( $austrian, $swiss ), array( $reasons['de-at']['taken_by']['id'] ?? null, $reasons['de-ch']['taken_by']['id'] ?? null ) );

		// Where a post has the address too, the post is in the way, not the page kept in Austria.
		wp_trash_post( $swiss );
		$post = $this->named( 'de-at', 'kontakt', array( 'post_type' => 'post' ) );
		$this->assertSame( $post, $this->visitor_gets( 'http://example.org/ch/kontakt/' ) );
		$this->assertSame( array( 'left_untranslated', 'address', $post ), $this->standing( $german, 'de-ch' ) );
		$this->assertSame( array( $german ), array_values( array_diff( $this->listed( 'de-ch', 'left_untranslated' ), array( $austrian ) ) ) );

		try {
			( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $german ), 'de-ch', true );
			$this->fail( 'Showing it would put a page and a post at one address.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( ObjectRef::post( $post )->to_array(), $error->details['conflicts'][0]['conflicts_with'] );
		}

		// Kept there as well, it is in nobody's way.
		$this->keep( $post );
		$this->assertSame( $german, $this->visitor_gets( 'http://example.org/ch/kontakt/' ) );
		$this->assertSame( 'market_page', $this->standing( $german, 'de-ch' )[0] );
	}

	public function test_a_page_with_versions_is_shown_as_the_nearest_of_them(): void {
		$german  = $this->named( 'de', 'kontakt' );
		$english = $this->named( 'en', 'contact' );
		$this->link( 'post', $english, $german );
		$this->keep( $this->named( 'de-at', 'kontakt' ) );

		$this->assertSame( $german, $this->visitor_gets( 'http://example.org/ch/kontakt/' ) );
		$this->assertSame( 'market_page', $this->standing( $english, 'de-ch' )[0] );
		$this->assertContains( $english, $this->listed( 'de-ch', 'market_page' ) );
		$this->assertSame( array( 1, 1, 0 ), $this->counted( 'de-ch' ) );

		// Its Swiss version at another address takes its place: the old address leads there.
		$swiss = $this->named( 'de-ch', 'kontakt-schweiz' );
		$this->link( 'post', $english, $swiss );
		$this->assertSame( 'http://example.org/ch/kontakt-schweiz/', $this->visitor_gets( 'http://example.org/ch/kontakt/' ) );
	}

	public function test_a_hidden_language_between_them_is_read_as_before(): void {
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$this->keep( $austrian );
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		foreach ( array( '', 'editor' ) as $role ) {
			$this->assertSame( $german, $this->as_role( $role, fn (): int|string => $this->visitor_gets( 'http://example.org/ch/kontakt/' ) ), $role );
		}

		$this->keep( $austrian, false );
		$this->assertSame( $german, $this->visitor_gets( 'http://example.org/ch/kontakt/' ) );
		$this->assertSame( $austrian, $this->as_role( 'editor', fn (): int|string => $this->visitor_gets( 'http://example.org/ch/kontakt/' ) ) );
	}

	public function test_links_search_engines_and_the_sitemap_follow_a_change_of_role_at_once(): void {
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$swiss    = $this->named( 'de-ch', 'anfahrt', array( 'post_content' => '<!-- wp:paragraph --><p><a href="http://example.org/de/kontakt/">Kontakt</a> <a href="http://example.org/ch/kontakt/">Kontakt</a></p><!-- /wp:paragraph -->' ) );
		$menu     = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-object-id' => $german,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );
		( new LinkIndex() )->run_to_end();

		$own    = 'http://example.org/de/kontakt/';
		$market = 'http://example.org/ch/kontakt/';
		$links  = function () use ( $german, $swiss ): array {
			$this->assertSame( $swiss, $this->visitor_gets( 'http://example.org/ch/anfahrt/' ) );
			$options = array(
				'theme_location' => 'primary',
				'echo'           => false,
				'fallback_cb'    => false,
			);

			return array(
				'content'    => self::hrefs( (string) apply_filters( 'the_content', get_post( $swiss )->post_content ) )[0],
				'menu'       => self::hrefs( (string) wp_nav_menu( $options ) )[0],
				'navigation' => self::hrefs( do_blocks( '<!-- wp:navigation {"overlayMenu":"never"} --><!-- wp:navigation-link {"label":"Kontakt","type":"page","id":' . $german . ',"url":"http://example.org/de/kontakt/","kind":"post-type"} /--><!-- /wp:navigation -->' ) )[0],
				'permalink'  => get_permalink( $german ),
				'code'       => sitechorus_url( 'http://example.org/de/kontakt/', 'de-ch' ),
			);
		};

		foreach ( array( false, true, false, true ) as $only ) {
			$this->keep( $austrian, $only );
			$this->assertSame( array_fill_keys( array( 'content', 'menu', 'navigation', 'permalink', 'code' ), $only ? $market : $own ), $links(), $only ? 'Kept only in Austria.' : 'An ordinary page.' );

			$german_set   = array(
				'de'    => $own,
				'de-CH' => $market,
			);
			$austrian_set = array(
				'de-AT' => 'http://example.org/at/kontakt/',
				'de-CH' => $market,
			);
			$this->assertSame( array( $market, $only ? $german_set : $austrian_set ), $this->head( $market ) );
			$this->assertSame( array( $own, $only ? $german_set : array() ), $this->head( $own ) );
			$this->assertSame( array( 'http://example.org/at/kontakt/', $only ? array() : $austrian_set ), $this->head( 'http://example.org/at/kontakt/' ) );
			$this->assertSame( array( Target::CURRENT, $market ), $this->switcher( $market )['de-ch'] );
			$this->assertSame( $only ? array( Target::VERSION, $market ) : Target::HOME, $only ? $this->switcher( $own )['de-ch'] : $this->switcher( $own )['de-ch'][0] );
			$this->assertSame( array( 'http://example.org/ch/anfahrt/', $market ), $this->sorted( $this->sitemap( 'ch' ) ) );
			$this->assertSame( array( 'http://example.org/at/kontakt/' ), $this->sitemap( 'at' ) );
		}
	}

	/**
	 * A list in order.
	 *
	 * @param list<string> $addresses Addresses.
	 * @return list<string>
	 */
	private function sorted( array $addresses ): array {
		sort( $addresses );

		return $addresses;
	}

	public function test_what_links_lead_to_is_read_again_when_a_page_is_kept_in_one_language_or_no_longer(): void {
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$form     = $this->named( 'de', 'kontaktformular' );
		$linking  = $this->named( 'de-ch', 'anfahrt', array( 'post_content' => '<p><a href="/ch/kontakt">1</a> <a href="http://example.org/at/kontakt/?a=b#c">2</a> <a href="http://example.org/de/kontakt/">3</a> <a href="http://example.org/de/kontaktformular/">4</a></p>' ) );
		$other    = $this->named( 'de-ch', 'formular', array( 'post_content' => '<p><a href="http://example.org/de/kontaktformular/">4</a></p>' ) );
		$index    = new LinkIndex();
		$entries  = static fn ( int $id ): array => LinkIndex::read( $id )['links'] ?? array();
		$expected = static fn ( string $in_switzerland ): array => array(
			'http://example.org/at/kontakt/'         => "post:{$austrian}@de-at",
			'http://example.org/ch/kontakt'          => $in_switzerland,
			'http://example.org/de/kontakt/'         => "post:{$german}@de",
			'http://example.org/de/kontaktformular/' => "post:{$form}@de",
		);

		$index->run_to_end();
		$this->assertSame( $expected( "post:{$austrian}@de-at" ), $entries( $linking ) );

		// Until the background work is done, its addresses in market languages wait: links to them stay as written, and lead where they lead.
		$this->keep( $austrian );
		$waiting = array_fill_keys( array( 'http://example.org/at/kontakt/', 'http://example.org/ch/kontakt' ), null );
		$this->assertSame( array_replace( $expected( '' ), $waiting ), $entries( $linking ), 'No other address.' );
		$this->assertSame( array( 'http://example.org/de/kontaktformular/' => "post:{$form}@de" ), $entries( $other ) );
		$this->assertSame( 2, $index->remaining(), 'The links of both pages are looked through.' );
		$this->assertTrue( LinkIndex::is_building() );
		$index->run_to_end();
		$this->assertSame( $expected( "post:{$german}@de" ), $entries( $linking ) );

		// A dry run and a change that is none have nothing read again.
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $austrian ), null, true );
		$this->keep( $austrian );
		$this->assertSame( 0, $index->remaining() );

		$ends = array(
			'on its own' => fn () => $this->keep( $austrian, false ),
			'by a link'  => fn () => $this->link( 'post', $austrian, $this->named( 'en', 'contact' ) ),
			'by a copy'  => static fn () => ( new PostCopier() )->copy( Actor::system(), $austrian, 'en' ),
		);

		foreach ( $ends as $how => $end ) {
			$this->keep( $austrian );
			$index->run_to_end();
			$this->assertSame( $expected( "post:{$german}@de" ), $entries( $linking ), $how );
			$end();
			$index->run_to_end();
			$this->assertSame( $expected( "post:{$austrian}@de-at" ), $entries( $linking ), "It ends {$how}." );

			if ( 'on its own' !== $how ) {
				( new \SiteChorus\Content\TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $austrian ) );
			}
		}
	}

	/**
	 * The post a page's only link leads to, null while that is read again.
	 *
	 * @param int $linking The page with the link.
	 * @return int|null
	 */
	private static function linked( int $linking ): ?int {
		$entries = array_values( LinkIndex::read( $linking )['links'] ?? array() );

		return LinkIndex::parse( $entries[0] ?? null )['ref']->id ?? null;
	}

	public function test_a_role_changed_while_a_page_is_offline_counts_once_it_is_published_again(): void {
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$linking  = $this->named( 'en', 'directions', array( 'post_content' => '<p><a href="/ch/kontakt/">1</a></p>' ) );
		$status   = static fn ( string $status ): int => wp_update_post(
			array(
				'ID'          => $austrian,
				'post_status' => $status,
			)
		);

		( new LinkIndex() )->run_to_end();
		$this->assertSame( $austrian, self::linked( $linking ) );

		foreach ( array( true, false ) as $only ) {
			$status( 'draft' );
			$this->keep( $austrian, $only );
			$status( 'publish' );
			$this->assertNull( self::linked( $linking ) );
			( new LinkIndex() )->run_to_end();
			$this->assertSame( $only ? $german : $austrian, self::linked( $linking ) );
			$this->assertSame( $only ? $german : $austrian, $this->visitor_gets( 'http://example.org/ch/kontakt/' ) );
		}
	}

	public function test_links_lead_to_what_an_address_shows_when_posts_come_and_go(): void {
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$swiss    = $this->named( 'de-ch', 'kontakt', array( 'post_status' => 'draft' ) );
		$moving   = $this->named( 'de-ch', 'lage' );
		$linking  = $this->named( 'en', 'directions', array( 'post_content' => '<p><a href="/ch/kontakt/">1</a></p>' ) );
		$set      = static fn ( int $id, array $fields ): int => wp_update_post( array( 'ID' => $id ) + $fields );
		$draft    = array( 'post_status' => 'draft' );
		$publish  = array( 'post_status' => 'publish' );

		( new LinkIndex() )->run_to_end();
		$this->assertSame( $austrian, self::linked( $linking ) );

		foreach ( array(
			'The Austrian page goes offline.'   => array( static fn () => $set( $austrian, $draft ), $german ),
			'It comes back.'                    => array( static fn () => $set( $austrian, $publish ), $austrian ),
			'It goes into the trash.'           => array( static fn () => wp_trash_post( $austrian ), $german ),
			'It is restored and published.'     => array(
				static function () use ( $set, $austrian, $publish ): void {
					wp_untrash_post( $austrian );
					$set( $austrian, $publish );
				},
				$austrian,
			),
			'A scheduled Swiss page comes out.' => array( static fn () => wp_publish_post( $swiss ), $swiss ),
			'It is deleted for good.'           => array( static fn () => wp_delete_post( $swiss, true ), $austrian ),
			'A Swiss page moves there.'         => array( static fn () => $set( $moving, array( 'post_name' => 'kontakt' ) ), $moving ),
		) as $what => list( $change, $shown ) ) {
			$change();
			$this->assertSame( $shown, $this->visitor_gets( 'http://example.org/ch/kontakt/' ), $what );
			$this->assertNull( self::linked( $linking ), $what );
			( new LinkIndex() )->run_to_end();
			$this->assertSame( $shown, self::linked( $linking ), $what );
		}
	}

	public function test_a_page_that_takes_the_place_of_one_gone_before_is_what_links_lead_to(): void {
		$linking = $this->named( 'en', 'directions', array( 'post_content' => '<p><a href="/ch/versand/">1</a></p>' ) );
		$first   = $this->named( 'de-at', 'versand' );
		$slugs   = static fn (): array => (array) get_option( LinkIndex::AGAIN_OPTION )['slugs'];
		( new LinkIndex() )->run_to_end();
		$this->assertSame( $first, self::linked( $linking ) );

		// Nothing else has the slug, so there is nothing to read again.
		wp_trash_post( $first );
		$this->named( 'de', 'zahlung' );
		$this->assertSame( array(), $slugs() );

		$second = $this->named( 'de', 'versand' );
		$this->assertSame( array( 'versand' ), $slugs() );
		( new LinkIndex() )->run_to_end();
		$this->assertSame( $second, self::linked( $linking ) );
	}

	public function test_a_link_to_a_slug_with_other_letters_is_read_again_however_it_is_written(): void {
		$german   = $this->named( 'de', sanitize_title( 'контакт' ) );
		$austrian = $this->named( 'de-at', sanitize_title( 'контакт' ) );
		$linking  = $this->named( 'de-ch', 'anfahrt', array( 'post_content' => '<p><a href="/ch/контакт/">1</a> <a href="/ch/%D0%BA%D0%BE%D0%BD%D1%82%D0%B0%D0%BA%D1%82/">2</a> <a href="/ch/' . sanitize_title( 'контакт' ) . '/">3</a></p>' ) );
		$entries  = static fn (): array => array_values( array_unique( LinkIndex::read( $linking )['links'] ?? array() ) );

		( new LinkIndex() )->run_to_end();
		$this->assertSame( array( "post:{$austrian}@de-at" ), $entries() );
		$this->keep( $austrian );
		( new LinkIndex() )->run_to_end();
		$this->assertSame( array( "post:{$german}@de" ), $entries() );
	}

	public function test_a_change_of_role_while_links_are_read_again_is_not_lost(): void {
		$german   = array( $this->named( 'de', 'kontakt' ), $this->named( 'de', 'versand' ) );
		$austrian = array( $this->named( 'de-at', 'kontakt' ), $this->named( 'de-at', 'versand' ) );
		$linking  = $this->named( 'de-ch', 'anfahrt', array( 'post_content' => '<p><a href="/ch/kontakt/">1</a> <a href="/ch/versand/">2</a></p>' ) );
		$entries  = static fn (): array => array_values( LinkIndex::read( $linking )['links'] ?? array() );
		$index    = new LinkIndex();
		$index->run_to_end();
		$this->assertSame( array( "post:{$austrian[0]}@de-at", "post:{$austrian[1]}@de-at" ), $entries() );

		// The batch has just read this page again for the first change.
		$second = function ( mixed $meta_id, mixed $post_id, mixed $key ) use ( &$second, $austrian, $linking ): void {
			if ( LinkIndex::META === $key && $linking === (int) $post_id ) {
				remove_action( 'updated_post_meta', $second );
				$this->keep( $austrian[1] );
			}
		};
		add_action( 'updated_post_meta', $second, 10, 3 );
		$this->keep( $austrian[0] );
		$index->run_batch();
		$this->assertFalse( has_action( 'updated_post_meta', $second ) );
		$this->assertSame( array( null, null ), $entries(), 'Both wait.' );
		$this->assertTrue( LinkIndex::is_building() );

		$index->run_to_end();
		$this->assertSame( array( "post:{$german[0]}@de", "post:{$german[1]}@de" ), $entries() );
		$this->assertFalse( LinkIndex::is_building() );
	}

	public function test_a_page_in_the_trash_does_not_keep_what_its_links_led_to(): void {
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$linking  = $this->named( 'de-ch', 'anfahrt', array( 'post_content' => '<p><a href="/ch/kontakt/">1</a></p>' ) );
		$entries  = static fn (): array => array_values( LinkIndex::read( $linking )['links'] ?? array() );

		( new LinkIndex() )->run_to_end();
		wp_trash_post( $linking );
		$this->keep( $austrian );
		( new LinkIndex() )->run_to_end();
		$this->assertSame( array( null ), $entries() );

		wp_untrash_post( $linking );
		( new LinkIndex() )->run_to_end();
		$this->assertSame( array( "post:{$german}@de" ), $entries() );
	}

	public function test_an_updated_site_forgets_where_addresses_led_before(): void {
		global $wp_object_cache;

		$market   = 'http://example.org/ch/kontakt/';
		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$this->link( 'post', $this->named( 'en', 'contact' ), $german );
		$linking = $this->named( 'en', 'directions', array( 'post_content' => '<p><a href="/ch/kontakt/">1</a> <a href="/de/kontakt/">2</a></p>' ) );
		$this->keep( $austrian );
		( new LinkIndex() )->run_to_end();

		$links  = function () use ( $linking ): array {
			$this->assertSame( $linking, $this->visitor_gets( 'http://example.org/directions/' ) );

			return self::hrefs( (string) apply_filters( 'the_content', get_post( $linking )->post_content ) );
		};
		$stored = array(
			$market                          => "post:{$german}@de",
			'http://example.org/de/kontakt/' => "post:{$german}@de",
		);
		$this->assertSame( $stored, LinkIndex::read( $linking )['links'] );
		$this->assertSame( array( 'http://example.org/contact/', 'http://example.org/contact/' ), $links() );

		// An object cache that outlives the update holds what the page kept in Austria answered, under the names used then.
		$this->visit( $market );
		$this->assertSame( "post:{$german}@de", AddressResolver::resolve( $market ) );
		$renamed = 0;

		foreach ( array(
			'sitechorus_paths'      => array( 'path:2:', 'path:' ),
			IndexTable::CACHE_GROUP => array( 'address:2:', 'address:' ),
		) as $group => list( $now, $then ) ) {
			foreach ( $wp_object_cache->cache[ $group ] ?? array() as $key => $value ) {
				$name = (string) strstr( (string) $key, $now );

				if ( '' !== $name ) {
					wp_cache_delete( $name, $group );
					wp_cache_set(
						$then . substr( $name, strlen( $now ) ),
						is_array( $value ) ? array(
							'id'   => $austrian,
							'type' => 'page',
						) : "post:{$austrian}@de-at",
						$group
					);
					++$renamed;
				}
			}
		}

		$this->assertGreaterThan( 1, $renamed, 'Both caches held an answer.' );
		AddressResolver::forget();
		$this->assertSame( "post:{$german}@de", AddressResolver::resolve( $market ) );
		$this->visit( $market, false );
		$this->assertSame( $german, get_queried_object_id() );

		// What was stored then, the first time and after the site went back for a while.
		foreach ( array( 'The first update.', 'The second one.' ) as $update ) {
			$index                     = get_post_meta( $linking, LinkIndex::META, true );
			$index['links'][ $market ] = "post:{$austrian}@de-at";
			update_post_meta( $linking, LinkIndex::META, $index );
			update_option( LinkIndex::STATE_OPTION, 'done', false );

			if ( 'The first update.' === $update ) {
				delete_option( LinkIndex::AGAIN_OPTION );
				$this->assertSame( array( $market => null ) + $stored, LinkIndex::read( $linking )['links'], 'Nothing is known about addresses in market languages yet, everything about the others.' );
				$this->assertSame( array( '/ch/kontakt/', 'http://example.org/contact/' ), $links() );
			}

			as_unschedule_all_actions( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP );
			$this->assertNotFalse( has_action( ScheduledEvents::RUN_UPKEEP, array( LinkIndex::class, 'upkeep' ) ) );
			LinkIndex::upkeep();
			$this->assertNotFalse( as_next_scheduled_action( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP ), $update );
			$this->assertSame( array( $market => null ) + $stored, LinkIndex::read( $linking )['links'], $update );

			( new LinkIndex() )->run_to_end();
			$this->assertSame( $stored, get_post_meta( $linking, LinkIndex::META, true )['links'], $update );
			$this->assertSame( $stored, LinkIndex::read( $linking )['links'], $update );

			// Once is enough.
			as_unschedule_all_actions( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP );
			LinkIndex::upkeep();
			$this->assertFalse( as_next_scheduled_action( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP ), $update );
		}
	}

	public function test_an_address_a_swiss_post_had_before_leads_to_it_until_another_post_is_shown_there(): void {
		$post  = array( 'post_type' => 'post' );
		$swiss = $this->named( 'de-ch', 'angebot', $post );
		wp_update_post(
			array(
				'ID'        => $swiss,
				'post_name' => 'angebot-schweiz',
			)
		);
		$austrian = $this->named( 'de-at', 'angebot', $post );
		$this->keep( $austrian );
		$address = 'http://example.org/ch/angebot/';

		// The Swiss post, not the one kept only in Austria.
		$this->assertSame( 'http://example.org/ch/angebot-schweiz/', $this->visitor_gets( $address ) );
		$this->assertSame( "post:{$swiss}@de-ch", ( new LinkIndex() )->resolve( $address ) );
		$this->assertSame( $austrian, $this->visitor_gets( 'http://example.org/at/angebot/' ) );

		// A market page is shown at its address, whoever had it before.
		$german = $this->named( 'de', 'angebot', $post );
		$this->assertSame( $german, $this->visitor_gets( $address ) );
		$this->assertSame( "post:{$german}@de", ( new LinkIndex() )->resolve( $address ) );

		// Left out of Switzerland, its address leads to the Swiss post again.
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $german ), 'de-ch', false );
		$this->assertSame( 'http://example.org/ch/angebot-schweiz/', $this->visitor_gets( $address ) );
	}

	public function test_one_and_many_lookups_name_the_same_languages(): void {
		$ids  = array(
			$this->named( 'de', 'kontakt' ),
			$this->named( 'de', 'versand' ),
			$this->named( 'de', 'anfahrt' ),
			$this->named( 'de', 'zahlung' ),
		);
		$only = $this->named( 'de-at', 'kontakt' );
		$this->keep( $only );
		$this->named( 'de-at', 'versand' );
		// The page is kept there, the post at the same address is not.
		$this->keep( $this->named( 'de-at', 'anfahrt' ) );
		$this->named( 'de-at', 'anfahrt', array( 'post_type' => 'post' ) );

		$read  = static function ( array $members ): array {
			$languages = $members[0]['same_path'];
			sort( $languages );

			return $languages;
		};
		$refs  = array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), $ids );
		$short = array_map( static fn ( ObjectRef $ref ): array => $read( ( new Counterparts() )->members( $ref ) ), $refs );
		$many  = array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), range( 900000, 900100 ) );

		wp_cache_flush();
		Counterparts::forget();
		$long = ( new Counterparts() )->of( array_merge( $refs, $many ) );
		$this->assertSame( $short, array_map( static fn ( ObjectRef $ref ): array => $read( $long[ $ref->key() ] ), $refs ) );

		$counts = SamePath::by_post();
		$this->assertSame( $short, array_map( static fn ( int $id ): array => $read( array( array( 'same_path' => array_values( array_unique( $counts[ $id ] ?? array() ) ) ) ) ), $ids ) );
		$this->assertCount( 4, array_unique( array_map( 'serialize', $short ) ), 'Four different answers.' );
	}
}
