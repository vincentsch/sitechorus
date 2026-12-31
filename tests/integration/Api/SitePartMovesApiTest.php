<?php
/**
 * Site parts that move to another language get a free slug and never take
 * the place of the ones the language uses.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use ReflectionProperty;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_Block_Template;
use WP_Navigation_Block_Renderer;
use WP_Navigation_Fallback;
use WP_Post;

/**
 * An English site on Twenty Twenty-Five with German at `/de/`.
 */
final class SitePartMovesApiTest extends ApiTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		switch_theme( 'twentytwentyfive' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->add_edition( 'de', 'German' );
		$this->admin = $this->admin();
	}

	public function tear_down(): void {
		switch_theme( WP_DEFAULT_THEME );
		$this->set_permalink_structure( '' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );

		parent::tear_down();
	}

	public function test_removing_a_language_sets_its_versions_of_site_parts_aside(): void {
		$english = array(
			'navigation' => $this->site_part( 'en', 'wp_navigation', 'main-menu', '<!-- wp:navigation-link {"label":"Imprint","url":"https://example.org/imprint/"} /-->' ),
			'header'     => $this->site_part( 'en', 'wp_template_part', 'header', '<!-- wp:paragraph --><p>English header</p><!-- /wp:paragraph --><!-- wp:navigation {"overlayMenu":"never"} /-->' ),
			'single'     => $this->site_part( 'en', 'wp_template', 'single', '<!-- wp:template-part {"slug":"header","theme":"twentytwentyfive"} /-->' ),
			'pattern'    => $this->site_part( 'en', 'wp_block', 'call-to-action', '<!-- wp:paragraph --><p>Write to us</p><!-- /wp:paragraph -->' ),
		);
		$german  = array_map( fn ( int $id ): int => $this->copy( $id, 'de' ), $english );

		$this->assertSame( get_post_field( 'post_date', $english['navigation'] ), get_post_field( 'post_date', $german['navigation'] ), 'A translation has its original\'s date.' );
		wp_update_post(
			array(
				'ID'           => $german['navigation'],
				'post_content' => '<!-- wp:navigation-link {"label":"Impressum","url":"https://example.org/de/impressum/"} /-->',
			)
		);
		wp_update_post(
			array(
				'ID'           => $german['header'],
				'post_content' => '<!-- wp:paragraph --><p>Deutscher Kopf</p><!-- /wp:paragraph -->',
			)
		);

		// German has one more menu of the name, and the slug a moved one would get.
		$second = $this->site_part( 'de', 'wp_navigation', 'main-menu-2', '<!-- wp:navigation-link {"label":"Alt","url":"https://example.org/de/alt/"} /-->' );

		$shown = $this->shown_at( '/' );
		$this->assertStringContainsString( 'English header', $shown['header'] );
		$this->assertStringContainsString( 'Imprint', $shown['header'] );
		$this->assertStringContainsString( 'Deutscher Kopf', $this->shown_at( '/de/' )['header'] );

		$new_slugs = array(
			$german['navigation'] => 'main-menu-3',
			$german['header']     => 'de-header',
			$german['single']     => 'de-single',
			$german['pattern']    => 'call-to-action-2',
			$second               => null,
		);
		$this->assert_moves( $new_slugs, 'en' );

		$this->assertSame( $shown, $this->shown_at( '/' ), 'English shows what it showed before.' );

		foreach ( $english as $id ) {
			$this->assertSame( 'publish', get_post_status( $id ) );
		}
		foreach ( array( 'navigation', 'header', 'single', 'pattern' ) as $part ) {
			$this->assertSame( get_post_field( 'post_name', $english[ $part ] ), str_replace( array( 'de-', '-2', '-3' ), '', (string) get_post_field( 'post_name', $german[ $part ] ) ) );
			$this->assertSame( 'publish', get_post_status( $german[ $part ] ), 'The German one is kept.' );
		}
	}

	public function test_a_moved_part_never_takes_the_place_of_the_themes_own(): void {
		$parts = array(
			// Twenty Twenty-Five has files for these two.
			'header'      => $this->site_part( 'de', 'wp_template_part', 'header', '<!-- wp:paragraph --><p>Deutscher Kopf</p><!-- /wp:paragraph -->' ),
			'page'        => $this->site_part( 'de', 'wp_template', 'page', '<!-- wp:post-content /-->' ),
			// WordPress prefers these to the theme's `single` and `home`.
			'single-post' => $this->site_part( 'de', 'wp_template', 'single-post', '<!-- wp:post-content /-->' ),
			'front-page'  => $this->site_part( 'de', 'wp_template', 'front-page', '<!-- wp:post-content /-->' ),
			// Nothing English uses these names, so what refers to them still finds them.
			'landing'     => $this->site_part( 'de', 'wp_template', 'landing', '<!-- wp:post-content /-->' ),
			'newsletter'  => $this->site_part( 'de', 'wp_template_part', 'newsletter', '<!-- wp:paragraph --><p>Rundbrief</p><!-- /wp:paragraph -->' ),
		);

		$shown = $this->shown_at( '/' );
		$this->assertSame( array( 'theme', 'single' ), $shown['single'] );
		$this->assertSame( array( 'theme', 'home' ), $shown['front'] );

		$this->assert_moves(
			array(
				$parts['header']      => 'de-header',
				$parts['page']        => 'de-page',
				$parts['single-post'] => 'de-single-post',
				$parts['front-page']  => 'de-front-page',
				$parts['landing']     => null,
				$parts['newsletter']  => null,
			),
			'en'
		);

		$this->assertSame( $shown, $this->shown_at( '/' ), 'English shows what it showed before.' );
		$this->assertSame( $parts['landing'], get_block_template( 'twentytwentyfive//landing' )->wp_id ?? null, 'A template people chose for their pages is still found.' );
	}

	public function test_another_themes_parts_wait_for_that_theme(): void {
		$header = $this->site_part( 'de', 'wp_template_part', 'header', '<!-- wp:paragraph --><p>Deutscher Kopf</p><!-- /wp:paragraph -->' );
		wp_set_object_terms( $header, array( 'twentytwentyfour' ), 'wp_theme' );
		$banner = $this->site_part( 'de', 'wp_template_part', 'banner', '<!-- wp:paragraph --><p>Hinweis</p><!-- /wp:paragraph -->' );
		wp_set_object_terms( $banner, array( 'twentytwentyfour' ), 'wp_theme' );
		// Another theme's part with the same slug is no reason to rename it.
		$this->site_part( 'en', 'wp_template_part', 'banner', '<!-- wp:paragraph --><p>Notice</p><!-- /wp:paragraph -->' );

		$this->assert_moves(
			array(
				$header => 'de-header',
				$banner => null,
			),
			'en'
		);
	}

	public function test_moving_to_a_language_without_a_version_makes_the_part_its_version(): void {
		$menu   = $this->site_part( 'en', 'wp_navigation', 'main-menu', '<!-- wp:navigation-link {"label":"Imprint","url":"https://example.org/imprint/"} /-->' );
		$header = $this->site_part( 'en', 'wp_template_part', 'header', '<!-- wp:paragraph --><p>English header</p><!-- /wp:paragraph -->' );
		$footer = $this->site_part( 'en', 'wp_template_part', 'footer', '<!-- wp:paragraph --><p>English footer</p><!-- /wp:paragraph -->' );
		$german = array(
			'menu'   => $this->copy( $menu, 'de' ),
			'header' => $this->copy( $header, 'de' ),
			// Never linked to the English footer, which Austrian pages show.
			'footer' => $this->site_part( 'de', 'wp_template_part', 'footer', '<!-- wp:paragraph --><p>Deutscher Fuß</p><!-- /wp:paragraph -->' ),
		);
		$this->add_edition( 'at', 'Austrian', true, array( 'locale' => 'de_AT' ) );

		$this->assertSame( $menu, $this->shown_at( '/at/' )['navigation'] );

		$this->assert_moves(
			array(
				$german['menu']   => null,
				$german['header'] => null,
				$german['footer'] => 'de-footer',
			),
			'at'
		);

		$austrian = $this->shown_at( '/at/' );
		$this->assertSame( $german['menu'], $austrian['navigation'], 'As with pages, the German version is now the Austrian one.' );
		$this->assertSame( $german['header'], $austrian['header_id'] );
		$this->assertSame( $footer, $this->part_id( 'footer' ), 'The English footer stays the Austrian one.' );
		$this->assertSame( $menu, $this->shown_at( '/' )['navigation'] );
	}

	public function test_pages_still_refuse_and_site_parts_are_not_named(): void {
		$english = $this->site_part( 'en', 'page', 'team', 'Our team' );
		$german  = $this->site_part( 'de', 'page', 'team', 'Unser Team' );
		$this->site_part( 'en', 'wp_navigation', 'main-menu', '<!-- wp:page-list /-->' );
		$menu   = $this->site_part( 'de', 'wp_navigation', 'main-menu', '<!-- wp:page-list /-->' );
		$before = $this->snapshot();

		foreach ( array( array( 'dry_run' => 'true' ), array() ) as $query ) {
			$this->login_with_application_password( $this->admin );
			$error = $this->assert_error( $this->api( 'DELETE', '/editions/de', $query + array( 'reassign_to' => 'en' ) ), 409, 'sitechorus_slug_taken' );
			wp_set_current_user( 0 );

			$this->assertSame( 'Another English post already uses the address /team/.', $error['message'] );
			$this->assertSame( array( $german ), array_map( static fn ( array $conflict ): int => $conflict['object']['id'], $error['data']['details']['conflicts'] ) );
			$this->assertSame( $english, $error['data']['details']['conflicts'][0]['conflicts_with']['id'] );
		}

		$this->assertSame( $before, $this->snapshot() );
		$this->assertSame( 'main-menu', get_post_field( 'post_name', $menu ), 'Nothing changed.' );
	}

	public function test_changing_one_site_parts_language_gives_it_a_free_slug_too(): void {
		$this->site_part( 'en', 'wp_navigation', 'main-menu', '<!-- wp:page-list /-->' );
		$menu   = $this->site_part( 'de', 'wp_navigation', 'main-menu', '<!-- wp:page-list /-->' );
		$footer = $this->site_part( 'de', 'wp_navigation', 'footer', '<!-- wp:page-list /-->' );
		$this->login_with_application_password( $this->admin );

		$preview = $this->data( $this->api( 'PATCH', '/content/post/' . $menu, array( 'dry_run' => 'true' ), array( 'edition' => 'en' ) ) );
		$this->assertSame( 'main-menu-2', $preview['new_slug'] ?? null );
		$this->assertSame( 'main-menu', get_post_field( 'post_name', $menu ), 'The dry run changes nothing.' );

		$done = $this->data( $this->api( 'PATCH', '/content/post/' . $menu, array(), array( 'edition' => 'en' ) ) );
		$this->assertSame( 'main-menu-2', $done['new_slug'] ?? null );
		$this->assertSame( 'main-menu-2', get_post_field( 'post_name', $menu ) );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $menu ) ) );

		$this->assertArrayNotHasKey( 'new_slug', $this->data( $this->api( 'PATCH', '/content/post/' . $footer, array(), array( 'edition' => 'en' ) ) ), 'A free slug stays.' );
		$this->assertSame( 'footer', get_post_field( 'post_name', $footer ) );
	}

	public function test_a_member_that_moves_before_it_is_linked_gets_a_free_slug_too(): void {
		$this->add_edition( 'fr', 'French' );
		$this->site_part( 'fr', 'wp_navigation', 'main-menu', '<!-- wp:page-list /-->' );
		$english = $this->site_part( 'en', 'wp_navigation', 'main-menu', '<!-- wp:page-list /-->' );
		$other   = $this->site_part( 'de', 'wp_navigation', 'main-menu', '<!-- wp:page-list /-->' );
		$body    = array(
			'members' => array(
				array(
					'kind' => 'post',
					'id'   => $english,
				),
				array(
					'kind'    => 'post',
					'id'      => $other,
					'edition' => 'fr',
				),
			),
		);
		$this->login_with_application_password( $this->admin );

		$preview = $this->data( $this->api( 'POST', '/groups', array( 'dry_run' => 'true' ), $body ) );
		$done    = $this->data( $this->api( 'POST', '/groups', array(), $body ) );

		$this->assertSame( 'main-menu-2', $preview['assignments'][0]['new_slug'] ?? null );
		$this->assertSame( $preview['assignments'], $done['assignments'] );
		$this->assertSame( 'main-menu-2', get_post_field( 'post_name', $other ) );
	}

	/**
	 * Remove German and move what it has: the dry run and the real call
	 * name the same new slugs, and the posts have them afterwards.
	 *
	 * @param array<int,string|null> $new_slugs Post ID => the slug it gets, null for one that keeps its own.
	 * @param string                 $target    Language it moves to.
	 */
	private function assert_moves( array $new_slugs, string $target ): void {
		$slugs  = array_map( static fn ( int $id ): string => (string) get_post_field( 'post_name', $id ), array_combine( array_keys( $new_slugs ), array_keys( $new_slugs ) ) );
		$before = $this->snapshot();
		$this->login_with_application_password( $this->admin );

		$response = $this->api(
			'DELETE',
			'/editions/de',
			array(
				'reassign_to' => $target,
				'dry_run'     => 'true',
			)
		);
		$preview  = $this->data( $response );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $preview ) );
		$this->assertSame( $before, $this->snapshot(), 'The dry run changes nothing.' );
		foreach ( $slugs as $id => $slug ) {
			$this->assertSame( $slug, get_post_field( 'post_name', $id ), 'The dry run changes no slug.' );
		}

		$done = $this->data( $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => $target ) ) );
		wp_set_current_user( 0 );

		$this->assertSame( $preview['moved'], $done['moved'], 'The dry run says what the real call did.' );
		$renamed = count( array_filter( $new_slugs ) );
		$this->assertCount( $renamed > 0 ? 3 : 2, $done['summary'], 'Nothing is said of what visitors can open: ' . wp_json_encode( $done['summary'] ) );

		if ( $renamed > 0 ) {
			$this->assertStringStartsWith( "$renamed of them ", $preview['summary'][2] );
			$this->assertStringContainsString( $renamed > 1 ? ' get new short names, because ' : ' gets a new short name, because ', $preview['summary'][2] );
			$this->assertStringContainsString( $renamed > 1 ? ' got new short names, because ' : ' got a new short name, because ', $done['summary'][2] );
		}

		$moved = array_column( $done['moved'], null, 'id' );
		foreach ( $new_slugs as $id => $slug ) {
			$this->assertSame( $slug, $moved[ $id ]['new_slug'] ?? null, "The answer for {$slugs[ $id ]}." );
			$this->assertSame( $slug ?? $slugs[ $id ], get_post_field( 'post_name', $id ) );
			$this->assertSame( $target, $this->edition_of( ObjectRef::post( $id ) ) );
		}
	}

	/**
	 * What a visitor's page of a language is built with.
	 *
	 * @param string $path Address.
	 * @return array{header:string,header_id:int|null,navigation:int|null,single:array{0:string,1:string},front:array{0:string,1:string}}
	 */
	private function shown_at( string $path ): array {
		wp_set_current_user( 0 );
		CurrentRequest::detect( WP_TESTS_DOMAIN, $path );
		$this->go_to( home_url( $path ) );

		$single = resolve_block_template( 'single', array( 'single-post-tomatoes.php', 'single-post.php', 'single.php' ), '' );
		$front  = resolve_block_template( 'home', array( 'front-page.php', 'home.php', 'index.php' ), '' );
		$this->assertInstanceOf( WP_Block_Template::class, $single );
		$this->assertInstanceOf( WP_Block_Template::class, $front );

		// Every page is a request of its own; WordPress numbers the menus of one that have the same name.
		( new ReflectionProperty( WP_Navigation_Block_Renderer::class, 'seen_menu_names' ) )->setValue( null, array() );

		return array(
			// WordPress counts the IDs of menu dialogs through the whole request.
			'header'     => (string) preg_replace( '/\bmodal-\d+/', 'modal', do_blocks( '<!-- wp:template-part {"slug":"header","theme":"twentytwentyfive"} /-->' ) ),
			'header_id'  => $this->part_id( 'header' ),
			'navigation' => WP_Navigation_Fallback::get_fallback()?->ID,
			'single'     => array( $single->source, $single->slug ),
			'front'      => array( $front->source, $front->slug ),
		);
	}

	/**
	 * The post of the template part a slug leads to in the current request.
	 *
	 * @param string $slug Slug.
	 */
	private function part_id( string $slug ): ?int {
		$part = get_block_template( 'twentytwentyfive//' . $slug, 'wp_template_part' );

		return $part instanceof WP_Block_Template ? $part->wp_id : null;
	}

	/**
	 * Copy a post into a language and publish the copy.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $edition Language.
	 */
	private function copy( int $post_id, string $edition ): int {
		return (int) ( new PostCopier() )->copy( Actor::system(), $post_id, $edition, 'publish' )['post_id'];
	}

	/**
	 * A published post in a language, with the active theme when it is a
	 * template or template part.
	 *
	 * @param string $edition Language.
	 * @param string $type    Post type.
	 * @param string $slug    Slug.
	 * @param string $content Content.
	 */
	private function site_part( string $edition, string $type, string $slug, string $content ): int {
		$id = EditionContext::creating_in(
			$edition,
			static fn () => wp_insert_post(
				wp_slash(
					array(
						'post_type'    => $type,
						'post_title'   => ucfirst( $slug ),
						'post_name'    => $slug,
						'post_status'  => 'publish',
						'post_date'    => '2026-03-01 10:00:00',
						'post_content' => $content,
					)
				),
				true
			)
		);
		$this->assertIsInt( $id );

		if ( TranslatableTypes::has_fixed_slug( $type ) ) {
			wp_set_object_terms( $id, array( 'twentytwentyfive' ), 'wp_theme' );
		}

		$post = get_post( $id );
		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertSame( $slug, $post->post_name );

		return $id;
	}
}
