<?php
/**
 * Search engine tags in the head of front-end pages.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;

final class HeadTagsTest extends SearchEngineTestCase {

	public function test_a_single_post_lists_its_versions(): void {
		$head = $this->head( 'http://example.org/tomatoes-2/' );

		$this->assertSame(
			array(
				'en'        => 'http://example.org/tomatoes-2/',
				'de'        => 'http://example.org/de/tomaten-2/',
				'x-default' => 'http://example.org/tomatoes-2/',
			),
			self::hreflang( $head )
		);
		$this->assertStringContainsString( '<meta http-equiv="content-language" content="en" />', $head );
		$this->assertSame( array( 'http://example.org/tomatoes-2/' ), self::canonicals( $head ) );
		$this->assertStringContainsString( '<meta property="og:locale" content="en_US" />', $head );
		$this->assertStringContainsString( '<meta property="og:locale:alternate" content="de_DE" />', $head );
		$this->assertStringNotContainsString( 'noindex', $head );
	}

	public function test_the_sets_are_reciprocal(): void {
		$english = self::hreflang( $this->head( 'http://example.org/tomatoes-2/' ) );
		$german  = self::hreflang( $this->head( 'http://example.org/de/tomaten-2/' ) );

		$this->assertSame( $english, $german );
		$this->assertStringContainsString( '<meta http-equiv="content-language" content="de" />', $this->head( 'http://example.org/de/tomaten-2/' ) );
	}

	public function test_hidden_editions_never_appear(): void {
		$this->assertArrayNotHasKey( 'fr', self::hreflang( $this->head( 'http://example.org/tomatoes-1/' ) ) );

		$this->as_role(
			'editor',
			function (): void {
				$head     = $this->head( 'http://example.org/tomatoes-1/' );
				$versions = self::page()->versions();

				$this->assertArrayNotHasKey( 'fr', self::hreflang( $head ) );
				$this->assertSame( array( 'en', 'de', 'fr' ), array_map( static fn ( $version ): string => $version->edition->id, $versions ) );
				$this->assertTrue( $versions[2]->hidden() );
				$this->assertSame( 'hidden_edition', $versions[2]->verdict->reason );

				// The hidden edition's own page, seen by someone who can translate.
				$head = $this->head( 'http://example.org/fr/tomates/' );

				$this->assertStringContainsString( 'noindex, follow', $head );
				$this->assertSame( array(), self::hreflang( $head ) );
				$this->assertSame( array(), self::canonicals( $head ) );
				$this->assertSame( 'not_indexable', self::page()->exclusion() );
			}
		);
	}

	public function test_child_pages_list_their_versions(): void {
		$this->assertSame(
			array(
				'en'        => 'http://example.org/about/team/',
				'de'        => 'http://example.org/de/ueber-uns/team/',
				'x-default' => 'http://example.org/about/team/',
			),
			self::hreflang( $this->head( 'http://example.org/de/ueber-uns/team/' ) )
		);
	}

	public function test_custom_post_types_list_their_versions(): void {
		$this->assertSame(
			array(
				'en'        => 'http://example.org/product/spade/',
				'de'        => 'http://example.org/de/product/spaten/',
				'x-default' => 'http://example.org/product/spade/',
			),
			self::hreflang( $this->head( 'http://example.org/product/spade/' ) )
		);
	}

	public function test_front_pages_point_to_each_home(): void {
		$head = $this->head( 'http://example.org/de/' );

		$this->assertSame(
			array(
				'en'        => 'http://example.org/',
				'de'        => 'http://example.org/de/',
				'x-default' => 'http://example.org/',
			),
			self::hreflang( $head )
		);
		$this->assertSame( array( 'http://example.org/de/' ), self::canonicals( $head ) );
		$this->assertSame( 'front_page', self::page()->type );
	}

	public function test_homes_listing_posts_point_to_each_home(): void {
		update_option( 'show_on_front', 'posts' );
		$head = $this->head( 'http://example.org/' );

		$this->assertSame(
			array(
				'en'        => 'http://example.org/',
				'de'        => 'http://example.org/de/',
				'x-default' => 'http://example.org/',
			),
			self::hreflang( $head )
		);
		$this->assertSame( array( 'http://example.org/' ), self::canonicals( $head ) );

		$head = $this->head( 'http://example.org/de/page/2/' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array( 'http://example.org/de/page/2/' ), self::canonicals( $head ) );
		$this->assertSame( 'paginated', self::page()->exclusion() );
	}

	public function test_posts_pages_take_part_on_their_first_page_only(): void {
		$head = $this->head( 'http://example.org/blog/' );

		$this->assertSame(
			array(
				'en'        => 'http://example.org/blog/',
				'de'        => 'http://example.org/de/tagebuch/',
				'x-default' => 'http://example.org/blog/',
			),
			self::hreflang( $head )
		);
		$this->assertSame( array( 'http://example.org/blog/' ), self::canonicals( $head ) );

		$head = $this->head( 'http://example.org/de/tagebuch/page/2/' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array( 'http://example.org/de/tagebuch/page/2/' ), self::canonicals( $head ) );
		$this->assertTrue( self::page()->verdict->indexable );
		$this->assertSame( 'paginated', self::page()->exclusion() );
		$this->assertStringNotContainsString( 'noindex', $head );
		$this->assertStringNotContainsString( 'og:locale', $head );
	}

	public function test_term_archives_list_their_member_terms(): void {
		$head = $this->head( 'http://example.org/category/garden/' );

		$this->assertSame(
			array(
				'en'        => 'http://example.org/category/garden/',
				'de'        => 'http://example.org/de/category/garten/',
				'x-default' => 'http://example.org/category/garden/',
			),
			self::hreflang( $head )
		);
		$this->assertSame( array( 'http://example.org/category/garden/' ), self::canonicals( $head ) );

		$head = $this->head( 'http://example.org/de/category/garten/page/2/' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array( 'http://example.org/de/category/garten/page/2/' ), self::canonicals( $head ) );
	}

	public function test_archives_without_own_content_are_noindex_and_left_out(): void {
		// The German category lists only an English original.
		$head = $this->head( 'http://example.org/de/category/vorraete/' );

		$this->assertStringContainsString( 'noindex, follow', $head );
		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array(), self::canonicals( $head ) );
		$this->assertSame( 'no_own_content', self::page()->verdict->reason );

		// Its English counterpart is indexable but has no indexable version to list.
		$head = $this->head( 'http://example.org/category/preserves/' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array( 'http://example.org/category/preserves/' ), self::canonicals( $head ) );
		$this->assertSame( 'no_counterparts', self::page()->exclusion() );
		$this->assertStringContainsString( '<meta property="og:locale" content="en_US" />', $head );
		$this->assertStringNotContainsString( 'og:locale:alternate', $head );
	}

	public function test_post_type_archives_list_each_editions_archive(): void {
		$head = $this->head( 'http://example.org/de/products/' );

		$this->assertSame(
			array(
				'en'        => 'http://example.org/products/',
				'de'        => 'http://example.org/de/products/',
				'x-default' => 'http://example.org/products/',
			),
			self::hreflang( $head )
		);
		$this->assertSame( array( 'http://example.org/de/products/' ), self::canonicals( $head ) );
	}

	public function test_author_pages_take_part_with_posts_of_their_own_and_date_and_search_pages_never(): void {
		$author = self::factory()->user->create( array( 'user_nicename' => 'gardener' ) );
		wp_update_post(
			array(
				'ID'          => $this->ids['post_de_1'],
				'post_author' => $author,
			)
		);
		wp_update_post(
			array(
				'ID'          => $this->ids['post_en_1'],
				'post_author' => $author,
			)
		);

		// The author has published posts of their own in both languages: both archives list each other.
		foreach ( array( 'http://example.org/de/author/gardener/', 'http://example.org/author/gardener/' ) as $url ) {
			$head = $this->head( $url );

			$this->assertSame(
				array(
					'en'        => 'http://example.org/author/gardener/',
					'de'        => 'http://example.org/de/author/gardener/',
					'x-default' => 'http://example.org/author/gardener/',
				),
				self::hreflang( $head ),
				$url
			);
			$this->assertSame( array( $url ), self::canonicals( $head ), $url );
			$this->assertSame( 'author', self::page()->type );
			$this->assertNull( self::page()->exclusion(), $url );
			$this->assertStringNotContainsString( 'noindex', $head, $url );
		}

		// Without posts of their own in English, the German archive has nothing to list.
		wp_update_post(
			array(
				'ID'          => $this->ids['post_en_1'],
				'post_author' => self::factory()->user->create(),
			)
		);
		$head = $this->head( 'http://example.org/de/author/gardener/' );
		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( 'no_counterparts', self::page()->exclusion() );

		$head = $this->head( 'http://example.org/2026/01/' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array( 'http://example.org/2026/01/' ), self::canonicals( $head ) );
		$this->assertSame( 'date', self::page()->type );
		$this->assertTrue( self::page()->verdict->indexable );
		$this->assertSame( 'request_type', self::page()->exclusion() );
		$this->assertStringNotContainsString( 'noindex', $head );

		// The switcher still gets the same page in the other edition.
		$this->head( 'http://example.org/de/2026/01/' );
		$this->assertSame( array( 'http://example.org/2026/01/', 'http://example.org/de/2026/01/' ), array_map( static fn ( $version ): string => $version->url, self::page()->versions() ) );

		$head = $this->head( 'http://example.org/de/?s=tomaten' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array(), self::canonicals( $head ) );
		$this->assertSame( 'search', self::page()->verdict->reason );
		$this->assertSame( 'request_type', self::page()->exclusion() );
		$this->assertStringContainsString( 'noindex', $head );
	}

	public function test_archives_get_no_canonical_from_sitechorus_while_one_language_is_live(): void {
		$author = self::factory()->user->create( array( 'user_nicename' => 'gardener' ) );
		wp_update_post(
			array(
				'ID'          => $this->ids['post_en_1'],
				'post_author' => $author,
			)
		);
		wp_set_post_tags( $this->ids['post_en_1'], array( 'compost' ) );
		( new EditionService() )->hide( Actor::system(), 'de' );

		foreach ( array( 'http://example.org/blog/', 'http://example.org/tag/compost/', 'http://example.org/author/gardener/', 'http://example.org/2026/01/' ) as $url ) {
			$head = $this->head( $url );

			$this->assertSame( array(), self::canonicals( $head ), $url );
			$this->assertTrue( self::page()->verdict->indexable, $url );
			$this->assertNotNull( self::page()->canonical(), 'The page still reports its canonical address: ' . $url );
			$this->assertStringContainsString( 'content-language', $head, $url );
		}

		// A single post keeps WordPress's canonical.
		$this->assertSame( array( 'http://example.org/tomatoes-2/' ), self::canonicals( $this->head( 'http://example.org/tomatoes-2/' ) ) );

		// With a second live language the archives carry the self canonical with the page number again.
		( new EditionService() )->launch( Actor::system(), 'de' );

		foreach ( array( 'http://example.org/blog/', 'http://example.org/tag/compost/', 'http://example.org/author/gardener/', 'http://example.org/2026/01/' ) as $url ) {
			$this->assertSame( array( $url ), self::canonicals( $this->head( $url ) ), $url );
		}

		$this->assertSame( array( 'http://example.org/de/tagebuch/page/2/' ), self::canonicals( $this->head( 'http://example.org/de/tagebuch/page/2/' ) ) );
	}

	public function test_404_pages_point_the_switcher_to_each_home(): void {
		$head = $this->head( 'http://example.org/de/no-such-page/' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array(), self::canonicals( $head ) );
		$this->assertSame( 'not_found', self::page()->type );
		$this->assertSame( array( 'http://example.org/', 'http://example.org/de/' ), array_map( static fn ( $version ): string => $version->url, self::page()->versions() ) );
	}

	public function test_split_posts_take_part_on_their_first_page_only(): void {
		wp_update_post(
			array(
				'ID'           => $this->ids['post_en_2'],
				'post_content' => 'One<!--nextpage-->Two',
			)
		);

		$head = $this->head( 'http://example.org/tomatoes-2/2/' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array( 'http://example.org/tomatoes-2/2/' ), self::canonicals( $head ) );
		$this->assertSame( 'paginated', self::page()->exclusion() );
		$this->assertSame( 'http://example.org/de/tomaten-2/', self::page()->versions()[1]->url );
	}

	public function test_stand_ins_are_noindex_without_canonical(): void {
		wp_delete_post( $this->ids['startseite'], true );

		$head = $this->head( 'http://example.org/de/' );

		$this->assertStringContainsString( 'noindex, follow', $head );
		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array(), self::canonicals( $head ) );
		$this->assertSame( 'stand_in', self::page()->verdict->reason );

		// The English home has no indexable version left in German.
		$head = $this->head( 'http://example.org/' );

		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertSame( array( 'http://example.org/' ), self::canonicals( $head ) );
		$this->assertSame( 'stand_in', self::page()->versions()[1]->verdict->reason );
	}

	public function test_a_page_with_a_password_names_no_versions_and_none_names_it(): void {
		$this->protect( 'post_de_2', 'garlic' );

		// Its own head: no versions, no `noindex`, and the canonical address WordPress gives it.
		$head = $this->head( 'http://example.org/de/tomaten-2/' );
		$this->assertSame( 'password_protected', self::page()->verdict->reason );
		$this->assertSame( 'not_indexable', self::page()->exclusion() );
		$this->assertSame( array(), self::hreflang( $head ) );
		$this->assertStringNotContainsString( 'noindex', $head );
		$this->assertStringNotContainsString( 'og:locale', $head );
		$this->assertSame( array( 'http://example.org/de/tomaten-2/' ), self::canonicals( $head ) );

		// Its English version does not name it; a visitor still gets its link in the language switcher.
		$this->assertSame( array(), self::hreflang( $this->head( 'http://example.org/tomatoes-2/' ) ) );
		$german = self::page()->versions()[1];
		$this->assertSame( array( 'de', 'password_protected', true ), array( $german->edition->id, $german->verdict->reason, $german->viewable ) );

		// Without the password, the links are back on both pages.
		$this->protect( 'post_de_2', '' );
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( self::hreflang( $this->head( 'http://example.org/tomatoes-2/' ) ) ) );
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( self::hreflang( $this->head( 'http://example.org/de/tomaten-2/' ) ) ) );
	}

	public function test_front_and_posts_pages_with_a_password_leave_both_sides_without_links(): void {
		$this->protect( 'startseite', 'garlic' );
		$this->protect( 'blog_de', 'garlic' );

		foreach ( array(
			'http://example.org/de/'          => 'http://example.org/',
			'http://example.org/de/tagebuch/' => 'http://example.org/blog/',
		) as $german => $english ) {
			$head = $this->head( $german );
			$this->assertSame( 'password_protected', self::page()->verdict->reason, $german );
			$this->assertSame( array(), self::hreflang( $head ), $german );
			$this->assertStringNotContainsString( 'noindex', $head, $german );
			$this->assertSame( array( $german ), self::canonicals( $head ), $german );
			$this->assertSame( array(), self::hreflang( $this->head( $english ) ), $english );
		}
	}

	public function test_a_stand_in_with_a_password_stays_noindex(): void {
		wp_delete_post( $this->ids['startseite'], true );
		$this->protect( 'home', 'garlic' );

		$head = $this->head( 'http://example.org/de/' );

		$this->assertSame( 'stand_in', self::page()->verdict->reason );
		$this->assertStringContainsString( 'noindex, follow', $head );
		$this->assertSame( array(), self::canonicals( $head ) );
	}

	public function test_x_default_follows_the_setting(): void {
		$settings = new SettingsService();

		$settings->update( Actor::system(), array( 'x_default' => 'de' ) );
		$this->assertSame( 'http://example.org/de/tomaten-2/', self::hreflang( $this->head( 'http://example.org/tomatoes-2/' ) )['x-default'] );

		$settings->update( Actor::system(), array( 'x_default' => 'none' ) );
		$this->assertSame( array( 'en', 'de' ), array_keys( self::hreflang( $this->head( 'http://example.org/tomatoes-2/' ) ) ) );

		$settings->update( Actor::system(), array( 'x_default' => null ) );
		$this->assertSame( 'http://example.org/tomatoes-2/', self::hreflang( $this->head( 'http://example.org/tomatoes-2/' ) )['x-default'] );
	}

	public function test_discouraging_search_engines_removes_every_hreflang(): void {
		update_option( 'blog_public', '0' );

		foreach ( array( 'http://example.org/tomatoes-2/', 'http://example.org/de/', 'http://example.org/category/garden/', 'http://example.org/products/' ) as $url ) {
			$head = $this->head( $url );

			$this->assertSame( array(), self::hreflang( $head ), $url );
			$this->assertSame( 'blog_not_public', self::page()->verdict->reason, $url );
			$this->assertStringNotContainsString( 'og:locale', $head, $url );
		}
	}

	public function test_seo_plugins_decide_through_the_adapter(): void {
		$adapter                 = new class() extends \SiteChorus\Tests\Support\FakeSeoPlugin {
		};
		$adapter->excluded_posts = array( $this->ids['post_de_2'] );
		$adapter->head_tags      = true;
		$filter                  = static fn () => $adapter;
		add_filter( 'sitechorus_indexability_adapter', $filter );

		try {
			$head = $this->head( 'http://example.org/tomatoes-2/' );
			$this->assertSame( array(), self::hreflang( $head ) );
			$this->assertSame( 'seo_plugin', self::page()->versions()[1]->verdict->reason );
			$this->assertStringNotContainsString( 'og:locale', $head );

			$head = $this->head( 'http://example.org/de/tomaten-2/' );
			$this->assertSame( 'seo_plugin', self::page()->verdict->reason );

			// The plugin prints the canonical address of archives itself.
			$this->assertSame( array(), self::canonicals( $this->head( 'http://example.org/category/garden/' ) ) );
		} finally {
			remove_filter( 'sitechorus_indexability_adapter', $filter );
		}
	}

	public function test_equivalents_are_answered_apart_from_hreflang(): void {
		update_post_meta( $this->ids['post_en_3'], '_sitechorus_equivalents', array( 'de' => $this->ids['post_de_1'] ) );

		$head = $this->head( 'http://example.org/tomatoes-3/' );

		$this->assertSame( 'http://example.org/de/tomaten-3/', self::hreflang( $head )['de'] );
		$this->assertSame( array( 'http://example.org/de/tomaten-1/' ), array_map( static fn ( $version ): string => $version->url, self::page()->equivalents() ) );
		$this->assertNotContains( 'http://example.org/de/tomaten-1/', self::hreflang( $head ) );
	}

	public function test_x_default_accepts_any_edition_or_none(): void {
		$settings = new SettingsService();

		foreach ( array( 'xx', 7, array( 'de' ) ) as $value ) {
			try {
				$settings->update( Actor::system(), array( 'x_default' => $value ) );
				$this->fail( 'x_default ' . wp_json_encode( $value ) . ' must be refused.' );
			} catch ( \SiteChorus\Support\ServiceError $error ) {
				$this->assertSame( 'sitechorus_invalid_setting', $error->details['errors'][0]['code'] ?? $error->error_code );
				$this->assertSame( 'x_default', $error->details['errors'][0]['field'] ?? null );
				$this->assertSame( 'Choose one of your languages for x-default, or "none" to leave it out.', $error->details['errors'][0]['message'] ?? null );
			}
		}

		$this->assertSame( array( 'x_default' ), $settings->update( Actor::system(), array( 'x_default' => 'de' ) )['fields'] );
		$this->assertSame( 'de', $settings->get( Actor::system() )['x_default'] );
		$this->assertSame( 'none', $settings->update( Actor::system(), array( 'x_default' => 'none' ) )['settings']['x_default'] );
		$this->assertNull( $settings->update( Actor::system(), array( 'x_default' => null ) )['settings']['x_default'] );
	}

	public function test_a_hidden_x_default_prints_nothing_until_its_launch(): void {
		$settings = new SettingsService();
		$changed  = $settings->update( Actor::system(), array( 'x_default' => 'fr' ) );

		$this->assertSame( 'fr', $changed['settings']['x_default'] );
		$this->assertSame( 'French is hidden. Pages get no x-default link until French goes live.', $changed['summary'][1] );

		// While French is hidden, a page with a French version has no x-default link.
		$links = self::hreflang( $this->head( 'http://example.org/tomatoes-1/' ) );
		$this->assertSame( array( 'en', 'de' ), array_keys( $links ) );

		( new EditionService() )->launch( Actor::system(), 'fr' );

		$links = self::hreflang( $this->head( 'http://example.org/tomatoes-1/' ) );
		$this->assertSame( 'http://example.org/fr/tomates/', $links['x-default'] );
		// A page without a French version still has none.
		$this->assertArrayNotHasKey( 'x-default', self::hreflang( $this->head( 'http://example.org/tomatoes-2/' ) ) );
	}
}
