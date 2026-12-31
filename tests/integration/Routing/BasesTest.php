<?php
/**
 * Translated address bases: requests, links and redirects.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Routing\Bases;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\RequestsTestCase;

final class BasesTest extends RequestsTestCase {

	private int $en_garden;
	private int $de_garten;
	private int $de_beete;
	private int $de_product;

	public function set_up(): void {
		parent::set_up();

		register_post_type(
			'product',
			array(
				'public'      => true,
				'has_archive' => 'products',
				'rewrite'     => array( 'slug' => 'product' ),
			)
		);
		$this->use_permalinks( '/%postname%/' );
		$this->add_german();
		$this->add_hidden_french();
		update_option( 'posts_per_page', 1 );

		$this->en_garden = (int) EditionContext::creating_in( 'en', static fn () => wp_insert_term( 'Garden', 'category', array( 'slug' => 'garden' ) ) )['term_id'];
		$this->de_garten = (int) EditionContext::creating_in( 'de', static fn () => wp_insert_term( 'Garten', 'category' ) )['term_id'];
		$this->de_beete  = (int) EditionContext::creating_in( 'de', static fn () => wp_insert_term( 'Beete', 'post_tag' ) )['term_id'];

		foreach ( array( 'Knoblauch pflanzen', 'Tomaten ziehen' ) as $title ) {
			$this->in_german(
				array(
					'post_title'    => $title,
					'post_category' => array( $this->de_garten ),
					'tags_input'    => array( 'beete' ),
				)
			);
		}

		$this->de_product = $this->in_german(
			array(
				'post_type' => 'product',
				'post_name' => 'gartenschere',
			)
		);
		$this->in_german(
			array(
				'post_type' => 'product',
				'post_name' => 'giesskanne',
			)
		);

		$this->set_german_bases(
			array(
				'taxonomies' => array(
					'category' => 'c',
					'post_tag' => 't',
				),
				'post_types' => array( 'product' => 'produkte' ),
				'author'     => 'autor',
				'search'     => 'suche',
				'page'       => 'seite',
			)
		);
	}

	public function tear_down(): void {
		unregister_post_type( 'product' );
		Bases::forget();

		parent::tear_down();
	}

	/**
	 * A published German post.
	 *
	 * @param array<string,mixed> $args Post fields.
	 * @return int
	 */
	private function in_german( array $args ): int {
		return EditionContext::creating_in( 'de', fn (): int => self::factory()->post->create( $args + array( 'post_status' => 'publish' ) ) );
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

	public function test_requests_under_translated_bases_reach_wordpress_rules(): void {
		$this->assertNull( $this->request( 'http://example.org/de/c/garten/' ) );
		$this->assertTrue( is_category() );
		$this->assertSame( $this->de_garten, get_queried_object_id() );
		$this->assertSame( 'c/garten', $GLOBALS['wp']->request, 'Themes see the address the visitor used.' );
		$this->assertSame( '/de/c/garten/', $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared, not used.

		$this->assertNull( $this->request( 'http://example.org/de/t/beete/' ) );
		$this->assertTrue( is_tag() );
		$this->assertSame( $this->de_beete, get_queried_object_id() );

		$this->assertNull( $this->request( 'http://example.org/de/produkte/' ) );
		$this->assertTrue( is_post_type_archive( 'product' ) );

		$this->assertNull( $this->request( 'http://example.org/de/produkte/gartenschere/' ) );
		$this->assertTrue( is_singular( 'product' ) );
		$this->assertSame( $this->de_product, get_queried_object_id() );

		$this->assertNull( $this->request( 'http://example.org/de/produkte/seite/2/' ), 'Archive pages need no canonical redirect.' );
		$this->assertTrue( is_post_type_archive( 'product' ) );
		$this->assertSame( 2, (int) get_query_var( 'paged' ) );

		$this->assertNull( $this->request( 'http://example.org/de/c/garten/seite/2/' ) );
		$this->assertSame( 2, (int) get_query_var( 'paged' ) );

		$this->assertNull( $this->request( 'http://example.org/de/c/garten/feed/' ) );
		$this->assertTrue( is_feed() );

		$this->assertNull( $this->request( 'http://example.org/de/suche/knoblauch/' ) );
		$this->assertTrue( is_search() );

		$this->assertNull( $this->request( 'http://example.org/de/seite/2/' ) );
		$this->assertSame( 2, (int) get_query_var( 'paged' ) );
	}

	public function test_a_page_named_like_a_translated_base_keeps_its_address(): void {
		$page = $this->in_german(
			array(
				'post_type' => 'page',
				'post_name' => 'autor',
			)
		);

		$this->assertSame( 'http://example.org/de/autor/', get_permalink( $page ) );
		$this->assertNull( $this->request( 'http://example.org/de/autor/' ) );
		$this->assertSame( $page, get_queried_object_id() );

		$this->assertNull( $this->request( 'http://example.org/de/autor/admin/' ), 'The author archive under the base still works.' );
		$this->assertTrue( is_author() );

		$this->assertNull( $this->request( 'http://example.org/de/produkte/' ), 'An archive base on its own stays the archive.' );
		$this->assertTrue( is_post_type_archive( 'product' ) );
	}

	public function test_links_use_the_editions_bases(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( 'http://example.org/de/c/garten/', get_term_link( $this->de_garten ) );
		$this->assertSame( 'http://example.org/de/t/beete/', get_term_link( $this->de_beete ) );
		$this->assertSame( 'http://example.org/de/c/garten/feed/', get_term_feed_link( $this->de_garten, 'category' ) );
		$this->assertSame( 'http://example.org/de/produkte/gartenschere/', get_permalink( $this->de_product ) );
		$this->assertSame( 'http://example.org/de/produkte/', get_post_type_archive_link( 'product' ) );
		$this->assertSame( 'http://example.org/de/produkte/feed/', get_post_type_archive_feed_link( 'product' ) );
		$this->assertSame( 'http://example.org/de/autor/admin/', get_author_posts_url( 1 ) );
		$this->assertSame( 'http://example.org/de/suche/brot/', get_search_link( 'brot' ) );
		$this->assertSame( 'http://example.org/de/seite/2/', get_pagenum_link( 2 ) );

		$this->assertSame( 'http://example.org/category/garden/', get_term_link( $this->en_garden ), 'The main edition keeps WordPress\'s bases.' );

		$this->visit( 'http://example.org/de/c/garten/seite/2/' );
		$this->assertSame( 'http://example.org/de/c/garten/seite/3/', get_pagenum_link( 3 ) );
		$this->assertSame( 'http://example.org/de/c/garten/', get_pagenum_link( 1 ) );

		$links = (string) paginate_links( array( 'total' => 3 ) );
		$this->assertStringContainsString( 'http://example.org/de/c/garten/seite/3/', $links );
		$this->assertStringNotContainsString( '/page/', $links );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'http://example.org/de/c/garten/', get_term_link( $this->de_garten ), 'Objects link to their own edition.' );
		$this->assertSame( 'http://example.org/products/', get_post_type_archive_link( 'product' ) );
		$this->assertSame( 'http://example.org/page/2/', get_pagenum_link( 2 ) );
	}

	public function test_the_main_bases_under_a_translating_edition_redirect(): void {
		foreach ( array(
			'http://example.org/de/category/garten/'      => 'http://example.org/de/c/garten/',
			'http://example.org/de/tag/beete/'            => 'http://example.org/de/t/beete/',
			'http://example.org/de/products/'             => 'http://example.org/de/produkte/',
			'http://example.org/de/product/gartenschere/' => 'http://example.org/de/produkte/gartenschere/',
			'http://example.org/de/c/garten/page/2/'      => 'http://example.org/de/c/garten/seite/2/',
			'http://example.org/de/category/garten/?orderby=title' => 'http://example.org/de/c/garten/?orderby=title',
		) as $from => $to ) {
			$this->assertSame(
				array(
					'location' => $to,
					'status'   => 301,
				),
				$this->request( $from ),
				$from
			);
		}
	}

	public function test_a_changed_base_redirects_its_old_addresses(): void {
		$report = $this->set_german_bases(
			array(
				'taxonomies' => array(
					'category' => 'kategorie',
					'post_tag' => 't',
				),
				'post_types' => array( 'product' => 'produkte' ),
				'page'       => 'seite',
			)
		);

		$this->assertSame( array( 'bases' ), $report['fields'] );
		$previous = ( new SettingsStore() )->get()->bases_previous['de'];
		$this->assertSame( array( 'c' ), $previous['taxonomies']['category'] );
		$this->assertSame( array( 'autor' ), $previous['author'] );

		$this->assertSame( 'http://example.org/de/kategorie/garten/', $this->request( 'http://example.org/de/c/garten/' )['location'] ?? null );
		$this->assertSame( 'http://example.org/de/kategorie/garten/seite/2/', $this->request( 'http://example.org/de/c/garten/seite/2/' )['location'] ?? null );
		$this->assertSame( 'http://example.org/de/author/admin/', $this->request( 'http://example.org/de/autor/admin/' )['location'] ?? null, 'A base back at the main word redirects there.' );
		$this->assertNull( $this->request( 'http://example.org/de/kategorie/garten/' ) );
		$this->assertSame( $this->de_garten, get_queried_object_id() );

		$this->set_german_bases(
			array(
				'taxonomies' => array(
					'category' => 'kategorie',
					'post_tag' => 'c',
				),
			)
		);
		$previous = ( new SettingsStore() )->get()->bases_previous['de']['taxonomies'];
		$this->assertArrayNotHasKey( 'category', $previous, 'An earlier base something now uses is dropped.' );
		$this->assertSame( array( 't' ), $previous['post_tag'] );
	}

	public function test_invalid_bases_are_refused_all_at_once(): void {
		$before = get_option( SettingsStore::OPTION );

		try {
			( new SettingsService() )->update(
				Actor::system(),
				array(
					'bases' => array(
						'en' => array( 'author' => 'writer' ),
						'xx' => array(),
						'de' => array(
							'taxonomies' => array(
								'category' => 'Kategorie',
								'post_tag' => 'c',
								'nav_menu' => 'menu',
							),
							'post_types' => array( 'product' => 'c' ),
							'search'     => 'fr',
							'page'       => 'feed',
							'colour'     => 'farbe',
						),
					),
				)
			);
			$this->fail( 'The bases were accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_setting', $error->error_code );
			$fields = array_column( $error->details['errors'], 'field' );
			sort( $fields );
			$this->assertSame(
				array( 'bases.de.colour', 'bases.de.page', 'bases.de.post_types.product', 'bases.de.search', 'bases.de.taxonomies.category', 'bases.de.taxonomies.nav_menu', 'bases.de.taxonomies.post_tag', 'bases.en', 'bases.xx' ),
				$fields
			);
		}

		try {
			$this->set_german_bases(
				array(
					'taxonomies' => array( 'post_tag' => 'c' ),
					'post_types' => array( 'product' => 'c' ),
				)
			);
			$this->fail( 'Two equal bases were accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( array( 'bases.de.taxonomies.post_tag', 'bases.de.post_types.product' ), array_column( $error->details['errors'], 'field' ) );
		}

		$this->assertSame( $before, get_option( SettingsStore::OPTION ), 'Nothing was saved.' );
	}

	public function test_domain_editions_use_their_bases_with_their_domain(): void {
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);

		$this->assertSame( 'http://example.de/c/garten/', get_term_link( $this->de_garten ) );
		$this->assertNull( $this->request( 'http://example.de/c/garten/' ) );
		$this->assertSame( $this->de_garten, get_queried_object_id() );
		$this->assertSame( 'http://example.de/c/garten/', $this->request( 'http://example.de/category/garten/' )['location'] ?? null );
	}

	public function test_plain_permalinks_ignore_bases(): void {
		$this->use_permalinks( '' );

		$settings = ( new SettingsService() )->get( Actor::system() );
		$this->assertFalse( $settings['bases_active'] );
		$this->assertSame( 'c', $settings['bases']->de->taxonomies->category );

		$this->assertSame( 'http://example.org/?cat=' . $this->de_garten . '&edition=de', get_term_link( $this->de_garten ) );
		$this->assertNull( $this->request( 'http://example.org/?cat=' . $this->de_garten . '&edition=de' ) );
		$this->assertSame( $this->de_garten, get_queried_object_id() );
	}
}
