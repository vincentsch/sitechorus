<?php
/**
 * A language's translation of the fixed start of the permalink structure.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\AddressResolver;
use SiteChorus\Routing\BaseLinks;
use SiteChorus\Routing\Bases;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\RequestsTestCase;

/**
 * English, the main language, at the root under `/thema/%postname%/`;
 * German at /de/ translates the front `thema` to `artikel`. Posts, date
 * and author archives, and the categories and post types whose rewrite
 * uses the front follow it; pages, search and the home's feeds never carry
 * it, and the main language's addresses stay as they are.
 */
final class PermalinkFrontTest extends RequestsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->add_german();
		$this->add_hidden_french();
		$this->with_structure( '/thema/%postname%/' );
		wp_sitemaps_get_server()->register_rewrites();

		$this->ids['gardener'] = self::factory()->user->create(
			array(
				'user_nicename' => 'gardener',
				'role'          => 'author',
			)
		);
		$this->ids['garden']   = $this->term_in(
			'en',
			'category',
			array(
				'name' => 'Garden',
				'slug' => 'garden',
			)
		);
		$this->ids['garten']   = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Garten',
				'slug' => 'garten',
			)
		);
		$this->link( 'term', $this->ids['garden'], $this->ids['garten'] );

		$this->ids['tomatoes'] = $this->post_in(
			'en',
			array(
				'post_title'    => 'Tomatoes',
				'post_name'     => 'tomatoes',
				'post_date'     => '2026-01-02 10:00:00',
				'post_author'   => $this->ids['gardener'],
				'post_category' => array( $this->ids['garden'] ),
			)
		);
		$this->ids['tomaten']  = $this->post_in(
			'de',
			array(
				'post_title'    => 'Tomaten',
				'post_name'     => 'tomaten',
				'post_date'     => '2026-01-02 10:00:00',
				'post_author'   => $this->ids['gardener'],
				'post_category' => array( $this->ids['garten'] ),
			)
		);
		$this->link( 'post', $this->ids['tomatoes'], $this->ids['tomaten'] );

		$this->ids['ueber_uns'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Über uns',
				'post_name'  => 'ueber-uns',
			)
		);
		$this->ids['spaten']    = $this->post_in(
			'de',
			array(
				'post_type'  => 'product',
				'post_title' => 'Spaten',
				'post_name'  => 'spaten',
			)
		);
		$this->ids['eintopf']   = $this->post_in(
			'de',
			array(
				'post_type'  => 'recipe',
				'post_title' => 'Eintopf',
				'post_name'  => 'eintopf',
			)
		);

		$this->set_german_bases( array( 'front' => 'artikel' ) );
	}

	public function tear_down(): void {
		unregister_post_type( 'product' );
		unregister_post_type( 'recipe' );
		delete_option( 'category_base' );
		Bases::forget();
		AddressResolver::forget();

		parent::tear_down();
	}

	/**
	 * Switch the permalink structure, with the taxonomies and the post types
	 * registered under it: a product type whose rewrite uses the front and
	 * a recipe type whose rewrite does not.
	 *
	 * @param string $structure Structure, empty for plain permalinks.
	 */
	private function with_structure( string $structure ): void {
		$this->use_permalinks( $structure );
		unregister_post_type( 'product' );
		unregister_post_type( 'recipe' );
		register_post_type(
			'product',
			array(
				'public'      => true,
				'has_archive' => 'products',
				'rewrite'     => array( 'slug' => 'product' ),
			)
		);
		register_post_type(
			'recipe',
			array(
				'public'      => true,
				'has_archive' => 'recipes',
				'rewrite'     => array(
					'slug'       => 'recipe',
					'with_front' => false,
				),
			)
		);
		flush_rewrite_rules( false );
		Bases::forget();
	}

	/**
	 * A language.
	 *
	 * @param string $id Edition ID.
	 * @return Edition
	 */
	private function edition( string $id ): Edition {
		$edition = ( new EditionRegistry() )->find( $id );
		$this->assertInstanceOf( Edition::class, $edition );

		return $edition;
	}

	/**
	 * Replace German's bases.
	 *
	 * @param array<string,mixed> $bases Bases.
	 * @return array<string,mixed>
	 */
	private function set_german_bases( array $bases ): array {
		return ( new SettingsService() )->update( Actor::system(), array( 'bases' => array( 'de' => $bases ) ) );
	}

	/**
	 * The fields of every problem a change of German's bases was refused with.
	 *
	 * @param array<string,mixed> $bases Bases.
	 * @return list<string>
	 */
	private function refused_fields( array $bases ): array {
		try {
			$this->set_german_bases( $bases );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_setting', $error->error_code );

			return array_column( $error->details['errors'], 'field' );
		}

		$this->fail( 'The bases were accepted: ' . (string) wp_json_encode( $bases ) );
	}

	/**
	 * The redirect a request answers, or null when it is served.
	 *
	 * @param string $url Address.
	 * @return array{location:string,status:int}|null
	 */
	private function answer( string $url ): ?array {
		return $this->request( $url );
	}

	/**
	 * The search engine head of a page: its canonical and its hreflang links.
	 *
	 * @param string $url Address.
	 * @return array{canonical:string,hreflang:array<string,string>,head:string}
	 */
	private function head( string $url ): array {
		$this->visit( $url );
		do_action( 'wp' );

		ob_start();
		rel_canonical();
		HeadTags::alternates();
		$head = (string) ob_get_clean();

		preg_match( '#<link rel="canonical" href="([^"]+)"#', $head, $canonical );
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $head, $found, PREG_SET_ORDER );

		$hreflang = array();

		foreach ( $found as $match ) {
			$hreflang[ $match[1] ] = html_entity_decode( $match[2] );
		}

		return array(
			'canonical' => html_entity_decode( $canonical[1] ?? '' ),
			'hreflang'  => $hreflang,
			'head'      => $head,
		);
	}

	public function test_addresses_in_the_language_start_with_its_front(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( 'http://example.org/de/artikel/tomaten/', get_permalink( $this->ids['tomaten'] ) );
		$this->assertSame( 'http://example.org/de/artikel/tomaten/feed/', get_post_comments_feed_link( $this->ids['tomaten'] ) );
		$this->assertSame( 'http://example.org/de/artikel/category/garten/', get_term_link( $this->ids['garten'] ), 'A category without a translated base follows the front.' );
		$this->assertSame( 'http://example.org/de/artikel/product/spaten/', get_permalink( $this->ids['spaten'] ) );
		$this->assertSame( 'http://example.org/de/artikel/products/', get_post_type_archive_link( 'product' ) );
		$this->assertSame( 'http://example.org/de/recipe/eintopf/', get_permalink( $this->ids['eintopf'] ), 'A type whose rewrite leaves the front out keeps its address.' );
		$this->assertSame( 'http://example.org/de/recipes/', get_post_type_archive_link( 'recipe' ) );
		$this->assertSame( 'http://example.org/de/artikel/author/gardener/', get_author_posts_url( $this->ids['gardener'] ), 'The author archive follows without a translated author base.' );
		$this->assertSame( 'http://example.org/de/artikel/2026/', get_year_link( 2026 ) );
		$this->assertSame( 'http://example.org/de/artikel/2026/01/', get_month_link( 2026, 1 ) );
		$this->assertSame( 'http://example.org/de/artikel/2026/01/02/', get_day_link( 2026, 1, 2 ) );

		$this->assertSame( 'http://example.org/de/ueber-uns/', get_permalink( $this->ids['ueber_uns'] ), 'Pages never carry the front.' );
		$this->assertSame( 'http://example.org/de/search/rosen/', get_search_link( 'rosen' ) );
		$this->assertSame( 'http://example.org/de/feed/', get_feed_link() );

		$this->set_german_bases(
			array(
				'front'      => 'artikel',
				'taxonomies' => array( 'category' => 'kategorie' ),
				'author'     => 'autor',
			)
		);
		$this->assertSame( 'http://example.org/de/artikel/kategorie/garten/', get_term_link( $this->ids['garten'] ), 'A translated base follows the front.' );
		$this->assertSame( 'http://example.org/de/artikel/autor/gardener/', get_author_posts_url( $this->ids['gardener'] ) );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'http://example.org/thema/tomatoes/', get_permalink( $this->ids['tomatoes'] ), 'The main language keeps its addresses.' );
		$this->assertSame( 'http://example.org/thema/category/garden/', get_term_link( $this->ids['garden'] ) );
		$this->assertSame( 'http://example.org/thema/author/gardener/', get_author_posts_url( $this->ids['gardener'] ) );
		$this->assertSame( 'http://example.org/thema/2026/01/', get_month_link( 2026, 1 ) );
		$this->assertSame( 'http://example.org/de/artikel/tomaten/', get_permalink( $this->ids['tomaten'] ), 'Posts link to their own language everywhere.' );
	}

	public function test_a_category_base_of_wordpress_without_the_front_keeps_its_address(): void {
		update_option( 'category_base', 'rubrik' );
		$this->with_structure( '/thema/%postname%/' );

		$this->assertSame( 'http://example.org/de/rubrik/garten/', get_term_link( $this->ids['garten'] ) );
		$this->assertSame( 'http://example.org/rubrik/garden/', get_term_link( $this->ids['garden'] ) );
		$this->assertNull( $this->answer( 'http://example.org/de/rubrik/garten/' ) );
		$this->assertSame( $this->ids['garten'], get_queried_object_id() );
	}

	public function test_requests_resolve_and_old_fronts_answer_one_redirect(): void {
		foreach ( array(
			'http://example.org/de/artikel/tomaten/' => $this->ids['tomaten'],
			'http://example.org/de/artikel/category/garten/' => $this->ids['garten'],
			'http://example.org/de/artikel/product/spaten/' => $this->ids['spaten'],
			'http://example.org/de/artikel/author/gardener/' => $this->ids['gardener'],
			'http://example.org/de/recipe/eintopf/'  => $this->ids['eintopf'],
			'http://example.org/de/ueber-uns/'       => $this->ids['ueber_uns'],
		) as $url => $id ) {
			$this->assertNull( $this->answer( $url ), $url );
			$this->assertSame( $id, get_queried_object_id(), $url );
		}

		$this->assertNull( $this->answer( 'http://example.org/de/artikel/2026/01/' ) );
		$this->assertTrue( is_month() );
		$this->assertSame( array( 'Tomaten' ), $this->main_query_titles(), 'The archive lists German posts.' );
		$this->assertNull( $this->answer( 'http://example.org/de/artikel/products/' ) );
		$this->assertTrue( is_post_type_archive( 'product' ) );
		$this->assertNull( $this->answer( 'http://example.org/de/artikel/tomaten/feed/' ) );
		$this->assertTrue( is_feed() );
		$this->assertNull( $this->answer( 'http://example.org/de/artikel/tomaten/' ) );
		$this->assertSame( 'artikel/tomaten', $GLOBALS['wp']->request, 'Themes see the address the visitor used.' );
		$this->assertSame( '/de/artikel/tomaten/', $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared, not used.

		foreach ( array(
			'http://example.org/de/thema/tomaten/'         => 'http://example.org/de/artikel/tomaten/',
			'http://example.org/de/thema/category/garten/' => 'http://example.org/de/artikel/category/garten/',
			'http://example.org/de/thema/author/gardener/' => 'http://example.org/de/artikel/author/gardener/',
			'http://example.org/de/thema/2026/01/'         => 'http://example.org/de/artikel/2026/01/',
			'http://example.org/de/thema/product/spaten/'  => 'http://example.org/de/artikel/product/spaten/',
			'http://example.org/de/thema/tomaten/?replytocom=1' => 'http://example.org/de/artikel/tomaten/?replytocom=1',
		) as $from => $to ) {
			$this->assertSame(
				array(
					'location' => $to,
					'status'   => 301,
				),
				$this->answer( $from ),
				$from
			);
			$this->assertNull( $this->answer( strtok( $to, '?' ) ), "{$to} answers without a second redirect." );
		}

		$report = $this->set_german_bases( array( 'front' => 'beitraege' ) );
		$this->assertSame( array( 'bases' ), $report['fields'] );
		$this->assertSame( array( 'artikel' ), ( new SettingsStore() )->get()->bases_previous['de']['front'] ?? null );

		foreach ( array( 'http://example.org/de/artikel/tomaten/', 'http://example.org/de/thema/tomaten/' ) as $from ) {
			$this->assertSame( 'http://example.org/de/beitraege/tomaten/', $this->answer( $from )['location'] ?? null, $from );
		}

		$this->assertNull( $this->answer( 'http://example.org/de/beitraege/tomaten/' ) );
		$this->assertSame( $this->ids['tomaten'], get_queried_object_id() );
	}

	public function test_a_front_that_is_the_first_part_of_the_main_front_redirects_the_old_addresses(): void {
		$this->with_structure( '/blog/artikel/%postname%/' );
		$this->set_german_bases( array( 'front' => 'blog' ) );

		$this->assertSame( 'http://example.org/de/blog/tomaten/', get_permalink( $this->ids['tomaten'] ) );
		$this->assertNull( $this->answer( 'http://example.org/de/blog/tomaten/' ) );
		$this->assertSame( $this->ids['tomaten'], get_queried_object_id() );
		$this->assertNull( $this->answer( 'http://example.org/de/blog/author/gardener/' ) );
		$this->assertSame( $this->ids['gardener'], get_queried_object_id() );

		foreach ( array(
			'http://example.org/de/blog/artikel/tomaten/' => 'http://example.org/de/blog/tomaten/',
			'http://example.org/de/blog/artikel/author/gardener/' => 'http://example.org/de/blog/author/gardener/',
		) as $from => $to ) {
			$this->assertSame(
				array(
					'location' => $to,
					'status'   => 301,
				),
				$this->answer( $from ),
				$from
			);
		}
	}

	public function test_the_main_language_keeps_its_addresses(): void {
		$this->assertNull( $this->answer( 'http://example.org/thema/tomatoes/' ) );
		$this->assertSame( $this->ids['tomatoes'], get_queried_object_id() );
		$this->assertNull( $this->answer( 'http://example.org/thema/author/gardener/' ) );
		$this->assertTrue( is_author() );

		$this->visit( 'http://example.org/artikel/tomatoes/' );
		$this->assertTrue( is_404(), 'The translated front means nothing in the main language.' );

		$this->assertSame( 'http://example.org/de/artikel/tomaten/', $this->answer( 'http://example.org/thema/tomaten/' )['location'] ?? null, 'A German post asked for at the main address goes to its own, in one step.' );
	}

	public function test_a_structure_without_a_trailing_slash_keeps_it(): void {
		$this->with_structure( '/thema/%postname%' );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'http://example.org/de/artikel/tomaten', get_permalink( $this->ids['tomaten'] ) );
		$this->assertSame( 'http://example.org/de/artikel/author/gardener', get_author_posts_url( $this->ids['gardener'] ) );
		$this->assertSame( 'http://example.org/thema/tomatoes', get_permalink( $this->ids['tomatoes'] ) );

		$this->assertNull( $this->answer( 'http://example.org/de/artikel/tomaten' ) );
		$this->assertSame( $this->ids['tomaten'], get_queried_object_id() );
		$this->assertSame(
			array(
				'location' => 'http://example.org/de/artikel/tomaten',
				'status'   => 301,
			),
			$this->answer( 'http://example.org/de/thema/tomaten' )
		);
		$this->assertSame( 'http://example.org/de/artikel/author/gardener', $this->answer( 'http://example.org/de/thema/author/gardener' )['location'] ?? null );
		$this->assertNull( $this->answer( 'http://example.org/de/artikel/author/gardener' ) );
		$this->assertTrue( is_author() );
	}

	public function test_hreflang_canonicals_and_sitemaps_give_the_new_addresses(): void {
		$english = $this->head( 'http://example.org/thema/tomatoes/' );
		$this->assertSame( 'http://example.org/thema/tomatoes/', $english['canonical'] );
		$this->assertSame( 'http://example.org/de/artikel/tomaten/', $english['hreflang']['de'] ?? null );

		$german = $this->head( 'http://example.org/de/artikel/tomaten/' );
		$this->assertSame( 'http://example.org/de/artikel/tomaten/', $german['canonical'] );
		$this->assertSame( 'http://example.org/de/artikel/tomaten/', $german['hreflang']['de'] ?? null );
		$this->assertSame( 'http://example.org/thema/tomatoes/', $german['hreflang']['en'] ?? null );
		$this->assertStringNotContainsString( '/de/thema/', $german['head'] );

		$category = $this->head( 'http://example.org/de/artikel/category/garten/' );
		$this->assertSame( 'http://example.org/thema/category/garden/', $category['hreflang']['en'] ?? null );
		$this->assertSame( 'http://example.org/de/artikel/category/garten/', $category['hreflang']['de'] ?? null );

		$this->assertSame( 'http://example.org/thema/2026/01/', BaseLinks::same_address_in( 'http://example.org/de/artikel/2026/01/', $this->edition( 'en' ) ), 'An archive in the other language, as the switcher finds it.' );
		$this->assertSame( 'http://example.org/de/artikel/2026/01/', BaseLinks::same_address_in( 'http://example.org/thema/2026/01/', $this->edition( 'de' ) ) );
		$this->assertSame( 'http://example.org/de/artikel/author/gardener/', BaseLinks::same_address_in( 'http://example.org/thema/author/gardener/', $this->edition( 'de' ) ) );

		$this->visit( 'http://example.org/de/wp-sitemap-posts-post-1.xml' );
		$german = array_column( wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, 'post' ), 'loc' );
		$this->assertSame( array( 'http://example.org/de/artikel/tomaten/' ), $german );

		$this->visit( 'http://example.org/wp-sitemap-posts-post-1.xml' );
		$this->assertSame( array( 'http://example.org/thema/tomatoes/' ), array_column( wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, 'post' ), 'loc' ) );
	}

	public function test_addresses_of_other_languages_and_the_link_index_find_the_new_address(): void {
		$this->visit( 'http://example.org/' );

		$this->assertSame( 'http://example.org/de/artikel/tomaten/', sitechorus_url( 'http://example.org/thema/tomatoes/', 'de' ), 'The main language\'s address gives the new German one.' );
		$this->assertSame( 'http://example.org/thema/tomatoes/', sitechorus_url( 'http://example.org/de/artikel/tomaten/', 'en' ) );
		$this->assertSame( 'http://example.org/de/beitraege/tomaten/', sitechorus_url( 'http://example.org/de/beitraege/tomaten/', 'en' ), 'An address nothing answers at stays as it is.' );

		$this->assertSame( LinkIndex::entry( ObjectRef::post( $this->ids['tomaten'] ), 'de' ), ( new LinkIndex() )->resolve( 'http://example.org/de/thema/tomaten/' ), 'The link index follows the one redirect of an old address.' );

		// The resolver asks again once the bases changed.
		$this->set_german_bases( array( 'front' => 'beitraege' ) );
		$this->assertSame( 'http://example.org/thema/tomatoes/', sitechorus_url( 'http://example.org/de/beitraege/tomaten/', 'en' ) );
		$this->assertSame( 'http://example.org/de/beitraege/tomaten/', sitechorus_url( 'http://example.org/thema/tomatoes/', 'de' ) );
	}

	public function test_a_base_never_takes_another_parts_address(): void {
		$this->assertSame( array( 'bases.de.front' ), $this->refused_fields( array( 'front' => 'feed' ) ), 'A word WordPress reserves.' );
		$this->assertSame( array( 'bases.de.front' ), $this->refused_fields( array( 'front' => 'fr/artikel' ) ), 'A language\'s prefix.' );
		$this->assertSame( array( 'bases.de.front' ), $this->refused_fields( array( 'front' => 'Artikel' ) ) );
		$this->assertSame( array( 'bases.de.front' ), $this->refused_fields( array( 'front' => 'search' ) ), 'The front cannot take the search word\'s address.' );
		$this->assertSame( array( 'bases.de.search' ), $this->refused_fields( array( 'search' => 'thema' ) ), 'The search word cannot take the front\'s address: it would catch every post.' );
		$this->assertSame(
			array( 'bases.de.front', 'bases.de.search' ),
			$this->refused_fields(
				array(
					'front'  => 'artikel',
					'search' => 'artikel',
				)
			),
			'Two parts at one address are both named, as two equal bases are.'
		);
		$this->assertSame(
			array( 'bases.de.search' ),
			$this->refused_fields(
				array(
					'front'  => 'artikel',
					'search' => 'thema',
				)
			),
			'The main front keeps redirecting, so nothing else may answer there.'
		);
		$this->assertSame( array( 'bases.de.post_types.recipe' ), $this->refused_fields( array( 'post_types' => array( 'recipe' => 'thema' ) ) ), 'A type whose rewrite leaves the front out.' );
		$this->assertSame( array( 'bases.de.author' ), $this->refused_fields( array( 'author' => 'category' ) ), 'Full paths are compared: thema/category is the categories\' address.' );

		$this->assertSame(
			array( 'bases.de.author' ),
			$this->refused_fields(
				array(
					'front'  => 'blog/artikel',
					'author' => 'category',
				)
			),
			'Categories without a base of their own move to the translated front too.'
		);

		$this->set_german_bases(
			array(
				'front'  => 'blog/artikel',
				'search' => 'category',
			)
		);
		$this->assertSame( 'blog/artikel', ( new SettingsStore() )->get()->bases['de']['front'] ?? null, 'Several segments are one front.' );
		$this->assertSame( 'category', ( new SettingsStore() )->get()->bases['de']['search'] ?? null, 'The same word at another address is no conflict.' );
		$this->assertSame( 'http://example.org/de/blog/artikel/tomaten/', get_permalink( $this->ids['tomaten'] ) );
		$this->assertSame( 'http://example.org/de/blog/artikel/category/garten/', get_term_link( $this->ids['garten'] ) );
		$this->assertNull( $this->answer( 'http://example.org/de/category/rosen/' ) );
		$this->assertTrue( is_search() );
		$this->assertNull( $this->answer( 'http://example.org/de/blog/artikel/category/garten/' ) );
		$this->assertSame( $this->ids['garten'], get_queried_object_id() );

		$this->set_german_bases( array( 'front' => 'thema' ) );
		$this->assertArrayNotHasKey( 'de', ( new SettingsStore() )->get()->bases, 'The main front means no translation.' );
		$this->assertSame( array( 'blog/artikel', 'artikel' ), ( new SettingsStore() )->get()->bases_previous['de']['front'] ?? null );

		update_option( 'category_base', 'rubrik' );
		$this->with_structure( '/thema/%postname%/' );
		$this->assertSame( array( 'bases.de.taxonomies.category' ), $this->refused_fields( array( 'taxonomies' => array( 'category' => 'thema' ) ) ), 'A category base WordPress leaves the front out of.' );
	}

	public function test_without_fixed_words_the_front_is_kept_and_does_nothing(): void {
		$this->with_structure( '/%postname%/' );

		$this->assertSame( 'http://example.org/de/tomaten/', get_permalink( $this->ids['tomaten'] ) );
		$this->assertNull( $this->answer( 'http://example.org/de/tomaten/' ) );
		$this->assertSame( $this->ids['tomaten'], get_queried_object_id() );
		$this->assertSame( 'artikel', ( new SettingsStore() )->get()->bases['de']['front'] ?? null );

		$settings = ( new SettingsService() )->get( Actor::system() );
		$this->assertSame( array(), $settings['bases_main']->front );

		$this->with_structure( '' );
		$this->assertSame( 'http://example.org/?p=' . $this->ids['tomaten'] . '&edition=de', get_permalink( $this->ids['tomaten'] ) );
		$this->assertNull( $this->answer( 'http://example.org/?p=' . $this->ids['tomaten'] . '&edition=de' ) );
		$this->assertSame( $this->ids['tomaten'], get_queried_object_id() );
	}

	public function test_the_editors_sample_permalink_keeps_its_placeholder(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$this->assertSame( array( 'http://example.org/de/artikel/%postname%/', 'tomaten' ), get_sample_permalink( $this->ids['tomaten'] ) );
		$this->assertSame( array( 'http://example.org/thema/%postname%/', 'tomatoes' ), get_sample_permalink( $this->ids['tomatoes'] ) );
		$this->assertSame( array( 'http://example.org/de/%pagename%/', 'ueber-uns' ), get_sample_permalink( $this->ids['ueber_uns'] ) );
	}
}
