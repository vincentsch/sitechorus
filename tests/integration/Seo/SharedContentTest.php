<?php
/**
 * What search engines learn about content that is not translated.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Content\ObjectEditions;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Seo\IndexNowQueue;
use SiteChorus\Seo\IndexNowRun;
use SiteChorus\Seo\PageReport;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\FakeIndexNow;
use SiteChorus\Tests\Support\MarketsTestCase;
use SiteChorus\Tests\Support\WooCommerceProducts;

/**
 * English at the root, German at /de/ and German (Austria) at /at/. The
 * products of WooCommerce and their categories are not translated, so every
 * language serves the same ones. Search engines find them once, at their
 * English addresses, and visitors stay on them when they change the language.
 */
final class SharedContentTest extends MarketsTestCase {

	use WooCommerceProducts;

	private int $mug;

	private int $tools;

	public function set_up(): void {
		parent::set_up();

		self::register_woocommerce_products();
		$this->use_permalinks( '/%postname%/' );
		// The test suite gives every test a new WordPress environment without the sitemaps' query variables.
		wp_sitemaps_get_server()->register_rewrites();
		update_option( 'posts_per_page', 1 );

		$this->tools = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Tools',
				'slug'     => 'tools',
			)
		);
		$this->mug   = $this->product( 'Mug', 'One<!--nextpage-->Two' );
		$this->product( 'Shears' );
	}

	public function tear_down(): void {
		if ( post_type_exists( 'event' ) ) {
			unregister_post_type( 'event' );
		}

		if ( taxonomy_exists( 'season' ) ) {
			unregister_taxonomy( 'season' );
		}

		self::unregister_woocommerce_products();

		parent::tear_down();
	}

	/**
	 * A published product in the category "Tools".
	 *
	 * @param string $title   Title; its address is made from it.
	 * @param string $content Description.
	 * @return int
	 */
	private function product( string $title, string $content = '' ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'    => 'product',
				'post_title'   => $title,
				'post_name'    => sanitize_title( $title ),
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
		wp_set_object_terms( $id, array( $this->tools ), 'product_cat' );

		return $id;
	}

	/**
	 * The canonical addresses, the languages of the hreflang links and
	 * whether robots are told `noindex`, from the head of a page served.
	 *
	 * @param string $url Address.
	 * @return array{list<string>,list<string>,bool}
	 */
	private function head( string $url ): array {
		$this->assertNull( $this->request( $url ), $url . ' is served.' );
		$this->assertFalse( is_404(), $url . ' is served.' );
		do_action( 'wp' );

		ob_start();
		wp_robots();
		rel_canonical();
		HeadTags::alternates();
		$head = (string) ob_get_clean();

		preg_match_all( "#<link rel=[\"']canonical[\"'] href=[\"']([^\"']+)[\"']#", $head, $canonical );
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)"#', $head, $hreflang );

		return array( array_map( 'html_entity_decode', $canonical[1] ), $hreflang[1], str_contains( $head, 'noindex' ) );
	}

	/**
	 * Check that a page names one canonical address, no other language and
	 * no `noindex`.
	 *
	 * @param string $canonical Canonical address.
	 * @param string $url       Address of the page, the canonical one when empty.
	 */
	private function assert_listed_at( string $canonical, string $url = '' ): void {
		$url = '' === $url ? $canonical : $url;

		$this->assertSame( array( array( $canonical ), array(), false ), $this->head( $url ), $url );
	}

	/**
	 * Where the switcher's entries lead, in the order of the languages.
	 *
	 * @param string $url     Address of the page.
	 * @param string $missing The switcher's `missing` option.
	 * @return list<string|null>
	 */
	private function switcher( string $url, string $missing = 'home' ): array {
		$this->visit( $url );
		$this->assertFalse( is_404(), $url . ' is served.' );

		return array_map( static fn ( Target $target ): ?string => $target->url, Targets::current( new Options( missing: $missing ) ) );
	}

	/**
	 * The report of an address.
	 *
	 * @param string $url Address.
	 * @return array<string,mixed>
	 */
	private static function report( string $url ): array {
		return ( new PageReport() )->for_url( Actor::command_line(), $url );
	}

	/**
	 * The addresses a child sitemap lists.
	 *
	 * @param string $home     Address of the language's home.
	 * @param string $provider `posts`, `taxonomies` or `users`.
	 * @param string $subtype  Post type or taxonomy.
	 * @return list<string>
	 */
	private function sitemap( string $home, string $provider, string $subtype = '' ): array {
		$this->visit( $home . 'wp-sitemap.xml' );

		$list  = wp_sitemaps_get_server()->registry->get_provider( $provider )->get_url_list( 1, $subtype );
		$found = array_map( static fn ( array $entry ): string => (string) $entry['loc'], $list );
		sort( $found );

		return $found;
	}

	/**
	 * The child sitemaps the index of a language names.
	 *
	 * @param string $home Address of the language's home.
	 * @return list<string>
	 */
	private function sitemap_index( string $home ): array {
		$this->visit( $home . 'wp-sitemap.xml' );

		return array_map( static fn ( array $entry ): string => (string) $entry['loc'], wp_sitemaps_get_server()->index->get_sitemap_list() );
	}

	/**
	 * Choose what is translated.
	 *
	 * @param array<string,mixed> $settings Settings.
	 */
	private static function translate_only( array $settings ): void {
		( new SettingsService() )->update( Actor::system(), $settings );
	}

	public function test_a_post_every_language_shows_is_listed_at_its_main_address(): void {
		foreach ( array( '', 'de/', 'at/' ) as $prefix ) {
			$this->assert_listed_at( 'http://example.org/product/mug/', 'http://example.org/' . $prefix . 'product/mug/' );
			$this->assertSame( $this->mug, get_queried_object_id() );
			// Its parts stay apart.
			$this->assert_listed_at( 'http://example.org/product/mug/2/', 'http://example.org/' . $prefix . 'product/mug/2/' );
		}

		// The visitor's links stay in the visitor's language.
		$this->visit( 'http://example.org/de/product/mug/' );
		$this->assertSame( 'http://example.org/de/product/mug/', get_permalink( $this->mug ) );
	}

	public function test_a_later_page_of_comments_keeps_its_number(): void {
		update_option( 'page_comments', '1' );
		update_option( 'comments_per_page', '1' );
		update_option( 'default_comments_page', 'oldest' );
		self::factory()->comment->create_post_comments( $this->mug, 2 );

		$this->assert_listed_at( 'http://example.org/product/mug/comment-page-2/#comments', 'http://example.org/de/product/mug/comment-page-2/' );
	}

	public function test_archives_of_such_posts_are_listed_at_their_main_addresses(): void {
		foreach ( array( '', 'de/', 'at/' ) as $prefix ) {
			$this->assert_listed_at( 'http://example.org/shop/', 'http://example.org/' . $prefix . 'shop/' );
			$this->assert_listed_at( 'http://example.org/shop/page/2/', 'http://example.org/' . $prefix . 'shop/page/2/' );
			$this->assert_listed_at( 'http://example.org/product-cat/tools/', 'http://example.org/' . $prefix . 'product-cat/tools/' );
			$this->assert_listed_at( 'http://example.org/product-cat/tools/page/2/', 'http://example.org/' . $prefix . 'product-cat/tools/page/2/' );
		}

		// The switcher still finds the archive in the other languages.
		$this->visit( 'http://example.org/de/shop/' );
		$this->assertSame(
			array( 'http://example.org/shop/', 'http://example.org/de/shop/', 'http://example.org/at/shop/' ),
			array_map( static fn ( $version ): string => $version->url, Alternates::current()->versions() )
		);
	}

	public function test_the_switcher_stays_on_content_every_language_shows(): void {
		foreach ( array( 'product/mug/', 'product/mug/2/', 'shop/', 'product-cat/tools/' ) as $path ) {
			$this->assertSame( array( 'http://example.org/' . $path, 'http://example.org/de/' . $path, 'http://example.org/at/' . $path ), $this->switcher( 'http://example.org/' . $path ), $path );
			$this->assertSame( array( 'http://example.org/' . $path, 'http://example.org/de/' . $path, 'http://example.org/at/' . $path ), $this->switcher( 'http://example.org/de/' . $path ), 'de/' . $path );
		}

		// Whoever leaves out or greys out what is not translated keeps that.
		$this->assertSame( array( 'http://example.org/product/mug/', null, null ), $this->switcher( 'http://example.org/product/mug/', 'disabled' ) );
		$this->assertSame( array( 'http://example.org/product/mug/' ), $this->switcher( 'http://example.org/product/mug/', 'hide' ) );

		// A post without a translation has no page in the other languages.
		$this->post_in( 'en', array( 'post_name' => 'news' ) );
		$this->assertSame( array( 'http://example.org/news/', 'http://example.org/de/', 'http://example.org/at/' ), $this->switcher( 'http://example.org/news/' ) );
	}

	public function test_a_translated_word_for_pages_becomes_the_main_one(): void {
		self::translate_only( array( 'bases' => array( 'de' => array( 'page' => 'seite' ) ) ) );

		$this->assert_listed_at( 'http://example.org/shop/page/2/', 'http://example.org/de/shop/seite/2/' );
	}

	public function test_plain_permalinks_lose_the_language(): void {
		$this->use_permalinks( '' );

		$this->assert_listed_at( 'http://example.org/?product=mug', 'http://example.org/?product=mug&lang=de' );
	}

	public function test_a_language_on_a_domain_of_its_own_names_the_main_domain(): void {
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'beispiel.example',
			)
		);

		$this->assert_listed_at( 'http://example.org/product/mug/', 'http://beispiel.example/product/mug/' );
		$this->assert_listed_at( 'http://example.org/shop/page/2/', 'http://beispiel.example/shop/page/2/' );
		$this->assertSame( array(), $this->sitemap( 'http://beispiel.example/', 'posts', 'product' ) );
		$this->assertCount( 2, $this->sitemap( 'http://example.org/', 'posts', 'product' ) );
	}

	public function test_a_main_language_with_a_prefix_is_named_with_it(): void {
		$this->set_address(
			'en',
			array(
				'mode'   => 'prefix',
				'prefix' => 'en',
			)
		);

		$this->assert_listed_at( 'http://example.org/en/product/mug/', 'http://example.org/de/product/mug/' );
		$this->assert_listed_at( 'http://example.org/en/product/mug/' );
	}

	public function test_only_the_main_language_lists_them_in_its_sitemaps(): void {
		$this->assertSame( array( 'http://example.org/product/mug/', 'http://example.org/product/shears/' ), $this->sitemap( 'http://example.org/', 'posts', 'product' ) );
		$this->assertSame( array( 'http://example.org/product-cat/tools/' ), $this->sitemap( 'http://example.org/', 'taxonomies', 'product_cat' ) );
		$this->assertContains( 'http://example.org/wp-sitemap-posts-product-1.xml', $this->sitemap_index( 'http://example.org/' ) );

		foreach ( array( 'de', 'at' ) as $prefix ) {
			$this->assertSame( array(), $this->sitemap( 'http://example.org/' . $prefix . '/', 'posts', 'product' ) );
			$this->assertSame( array(), $this->sitemap( 'http://example.org/' . $prefix . '/', 'taxonomies', 'product_cat' ) );
			$this->assertStringNotContainsString( 'product', implode( ' ', $this->sitemap_index( 'http://example.org/' . $prefix . '/' ) ) );
		}
	}

	public function test_products_chosen_for_market_pages_keep_their_market_addresses(): void {
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language'         => 'en-GB',
				'locale'           => 'en_GB',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'uk',
				),
				'fallback_edition' => 'en',
				'market'           => array(
					'country'  => 'GB',
					'currency' => 'GBP',
				),
				'content_policy'   => 'market_pages',
			)
		);
		$this->choose_types( array( 'page', 'product' ) );

		$this->assertSame( array( array( 'http://example.org/uk/product/shears/' ), array( 'en', 'en-GB', 'x-default' ), false ), $this->head( 'http://example.org/uk/product/shears/' ) );
		$this->assertSame( array( 'http://example.org/uk/product/mug/', 'http://example.org/uk/product/shears/' ), $this->sitemap( 'http://example.org/uk/', 'posts', 'product' ) );
		// Their categories list them there. In German they list nothing, so they are kept out of search engines and sitemaps.
		$this->assert_listed_at( 'http://example.org/uk/product-cat/tools/' );
		$this->assertSame( array( 'http://example.org/uk/product-cat/tools/' ), $this->sitemap( 'http://example.org/uk/', 'taxonomies', 'product_cat' ) );
		$this->assertSame( 'no_own_content', self::report( 'http://example.org/de/product-cat/tools/' )['reason'] );
		$this->assertSame( array(), $this->sitemap( 'http://example.org/de/', 'taxonomies', 'product_cat' ) );
		$this->assertSame( array( 'http://example.org/product-cat/tools/' ), $this->sitemap( 'http://example.org/', 'taxonomies', 'product_cat' ) );
	}

	public function test_a_taxonomy_translated_posts_use_keeps_an_address_for_each_language(): void {
		register_taxonomy( 'season', array( 'post', 'product' ), array( 'public' => true ) );
		$this->use_permalinks( '/%postname%/' );
		self::translate_only( array( 'translatable_taxonomies' => array( 'category', 'post_tag' ) ) );
		$spring = self::factory()->term->create(
			array(
				'taxonomy' => 'season',
				'name'     => 'Spring',
				'slug'     => 'spring',
			)
		);

		foreach ( array( 'en', 'de' ) as $edition ) {
			wp_set_object_terms( $this->post_in( $edition, array( 'post_title' => 'Spring in ' . $edition ) ), array( $spring ), 'season' );
		}

		$this->assert_listed_at( 'http://example.org/season/spring/' );
		$this->assert_listed_at( 'http://example.org/de/season/spring/' );
		$this->assertSame( array( 'http://example.org/de/season/spring/' ), $this->sitemap( 'http://example.org/de/', 'taxonomies', 'season' ) );
	}

	public function test_any_type_left_out_of_translation_counts(): void {
		register_post_type(
			'event',
			array(
				'public'      => true,
				'has_archive' => 'events',
			)
		);
		$this->use_permalinks( '/%postname%/' );
		self::translate_only( array( 'translatable_post_types' => array( 'page' ) ) );
		$author = self::factory()->user->create( array( 'user_nicename' => 'baker' ) );
		self::factory()->post->create(
			array(
				'post_type'   => 'event',
				'post_title'  => 'Fair',
				'post_name'   => 'fair',
				'post_status' => 'publish',
			)
		);
		self::factory()->post->create(
			array(
				'post_title'  => 'Bread',
				'post_name'   => 'bread',
				'post_date'   => '2026-01-05 10:00:00',
				'post_author' => $author,
			)
		);

		foreach ( array( 'event/fair/', 'events/', 'bread/', 'author/baker/', '2026/01/' ) as $path ) {
			$this->assert_listed_at( 'http://example.org/' . $path );
			$this->assert_listed_at( 'http://example.org/' . $path, 'http://example.org/de/' . $path );
		}

		$this->assertSame( array( 'http://example.org/author/baker/' ), $this->sitemap( 'http://example.org/', 'users' ) );
		$this->assertSame( array(), $this->sitemap( 'http://example.org/de/', 'users' ) );
		// The home stays each language's own.
		$this->assertSame( array( 'http://example.org/de/' ), $this->head( 'http://example.org/de/' )[0] );
	}

	public function test_the_home_stays_in_the_sitemap_when_pages_are_not_translated(): void {
		self::translate_only( array( 'translatable_post_types' => array( 'post' ) ) );
		self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About',
				'post_name'  => 'about',
			)
		);
		$this->post_in( 'de', array( 'post_title' => 'Brot' ) );

		$this->assertSame( array( 'http://example.org/', 'http://example.org/about/' ), $this->sitemap( 'http://example.org/', 'posts', 'page' ) );
		$this->assertSame( array( 'http://example.org/de/' ), $this->sitemap( 'http://example.org/de/', 'posts', 'page' ) );
	}

	public function test_an_image_page_keeps_an_address_for_each_language(): void {
		update_option( 'wp_attachment_pages_enabled', 1 );
		self::factory()->attachment->create_object(
			array(
				'file'           => 'mug.jpg',
				'post_title'     => 'Picture of a mug',
				'post_name'      => 'picture',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			)
		);

		$this->assertSame( array( 'http://example.org/de/picture/' ), $this->head( 'http://example.org/de/picture/' )[0] );
	}

	public function test_a_language_from_when_the_type_was_translated_does_not_count(): void {
		self::translate_only( array( 'translatable_post_types' => array( 'post', 'page', 'product' ) ) );
		$german = $this->post_in(
			'de',
			array(
				'post_type'  => 'product',
				'post_title' => 'Becher',
				'post_name'  => 'becher',
			)
		);
		$this->link( 'post', $this->mug, $german );
		$this->assertSame( array( array( 'http://example.org/de/product/becher/' ), array( 'en', 'de', 'x-default' ), false ), $this->head( 'http://example.org/de/product/becher/' ) );

		self::translate_only( array( 'translatable_post_types' => null ) );
		$this->assertNull( ( new ObjectEditions() )->of_post( get_post( $german ) ) );
		$this->assert_listed_at( 'http://example.org/product/becher/', 'http://example.org/de/product/becher/' );
		$this->assert_listed_at( 'http://example.org/product/becher/' );
		$this->assertContains( 'http://example.org/product/becher/', $this->sitemap( 'http://example.org/', 'posts', 'product' ) );
	}

	public function test_a_product_with_a_password_names_its_main_address_too(): void {
		wp_update_post(
			array(
				'ID'            => $this->mug,
				'post_password' => 'garlic',
			)
		);

		$this->assertSame( array( 'http://example.org/product/mug/' ), $this->head( 'http://example.org/de/product/mug/' )[0] );
		$this->assertSame( 'password_protected', self::report( 'http://example.org/de/product/mug/' )['reason'] );
	}

	public function test_the_page_report_says_where_the_page_is_listed(): void {
		$expected = array(
			'url'             => 'http://example.org/de/shop/page/2/',
			'edition'         => 'de',
			'request'         => 'post_type_archive',
			'page'            => 2,
			'indexable'       => false,
			'reason'          => 'shared_content',
			'hreflang'        => false,
			'hreflang_reason' => 'paginated',
			'canonical'       => 'http://example.org/shop/page/2/',
			'alternates'      => array(),
			'x_default'       => null,
		);
		$this->assertSame( $expected, self::report( 'http://example.org/de/shop/page/2/' ) );

		$german = self::report( 'http://example.org/de/product/mug/' );
		$this->assertSame( array( false, 'shared_content', 'not_indexable', 'http://example.org/product/mug/' ), array( $german['indexable'], $german['reason'], $german['hreflang_reason'], $german['canonical'] ) );

		$english = self::report( 'http://example.org/product/mug/' );
		$this->assertSame( array( true, null, 'no_counterparts', 'http://example.org/product/mug/' ), array( $english['indexable'], $english['reason'], $english['hreflang_reason'], $english['canonical'] ) );
	}

	public function test_a_product_page_asks_for_no_query_more(): void {
		$count = function ( string $url ): int {
			$this->visit( $url );
			do_action( 'wp' );
			$before = get_num_queries();
			ob_start();
			wp_robots();
			rel_canonical();
			HeadTags::alternates();
			ob_end_clean();

			return get_num_queries() - $before;
		};

		foreach ( array( 'product/mug/', 'shop/', 'product-cat/tools/' ) as $path ) {
			$this->assertSame( 0, $count( 'http://example.org/de/' . $path ), $path );
			$this->assertSame( 0, $count( 'http://example.org/' . $path ), $path );
		}
	}

	public function test_a_changed_product_is_told_to_search_engines_once_at_its_main_address(): void {
		$fake = new FakeIndexNow();
		$fake->install();

		try {
			( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => true ) ) );
			// Saved by someone who works in German.
			CurrentRequest::detect( 'example.org', '/de/' );
			wp_update_post(
				array(
					'ID'         => $this->mug,
					'post_title' => 'Large mug',
				)
			);
			$this->assertSame( array( $this->mug ), ( new IndexNowQueue() )->all()['posts'] );

			( new IndexNowRun( null, null, IndexNow::LIMIT ) )->run();
			$this->assertSame( array( array( 'http://example.org/product/mug/' ) ), array_map( static fn ( array $request ): array => $request['body']['urlList'], $fake->requests ) );
		} finally {
			$fake->uninstall();
		}
	}

	public function test_the_check_names_what_is_not_translated_as_a_note(): void {
		$check = new SeoCheck();
		$this->assertSame( SeoCheck::DONE, $check->run( Actor::command_line() ) );

		$read  = $check->read( Actor::command_line() );
		$found = array_values( array_filter( $read['findings'], static fn ( array $finding ): bool => 'shared_content' === $finding['code'] ) );

		$this->assertCount( 1, $found, (string) wp_json_encode( $read['findings'] ) );
		$this->assertSame(
			array( 'notice', null, 'settings', 'Products are not translated, so every language shows the same pages. Search engines list them once, at their English addresses.', 0 ),
			array( $found[0]['severity'], $found[0]['edition'], $found[0]['source'], $found[0]['message'], $found[0]['count'] )
		);
		$this->assertSame( 'https://www.sitechorus.com/docs/seo-check/#shared_content', $found[0]['next_step']['docs'] );

		// Nothing to say once they are translated.
		self::translate_only( array( 'translatable_post_types' => array( 'post', 'page', 'product' ) ) );
		$check->run( Actor::command_line() );
		$this->assertNotContains( 'shared_content', array_column( $check->read( Actor::command_line() )['findings'], 'code' ) );
	}
}
