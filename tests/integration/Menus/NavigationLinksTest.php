<?php
/**
 * Navigation blocks on the pages of each edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Menus;

use SiteChorus\Content\PostCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;

final class NavigationLinksTest extends RequestsTestCase {

	/**
	 * A page in an edition.
	 *
	 * @param string $edition Edition ID.
	 * @param string $title   Title.
	 * @param string $status  Status.
	 * @return int
	 */
	private function page( string $edition, string $title, string $status = 'publish' ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_status' => $status,
			)
		);
	}

	/**
	 * A navigation link block to a page.
	 *
	 * @param int    $page  Page ID.
	 * @param string $label Label.
	 * @return string
	 */
	private static function link_block( int $page, string $label ): string {
		return '<!-- wp:navigation-link ' . wp_json_encode( self::attrs( $page, $label ) ) . ' /-->';
	}

	/**
	 * A submenu block to a page.
	 *
	 * @param int    $page  Page ID.
	 * @param string $label Label.
	 * @param string $inner Inner blocks.
	 * @return string
	 */
	private static function submenu_block( int $page, string $label, string $inner ): string {
		return '<!-- wp:navigation-submenu ' . wp_json_encode( self::attrs( $page, $label ) ) . ' -->' . $inner . '<!-- /wp:navigation-submenu -->';
	}

	/**
	 * Attributes of a link to a page.
	 *
	 * @param int    $page  Page ID.
	 * @param string $label Label.
	 * @return array<string,mixed>
	 */
	private static function attrs( int $page, string $label ): array {
		return array(
			'label' => $label,
			'type'  => 'page',
			'id'    => $page,
			'url'   => get_permalink( $page ),
			'kind'  => 'post-type',
		);
	}

	/**
	 * A navigation post in an edition.
	 *
	 * @param string $edition Edition ID.
	 * @param string $content Blocks.
	 * @return int
	 */
	private function navigation( string $edition, string $content ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Navigation',
				'post_content' => $content,
			)
		);
	}

	/**
	 * Links of rendered markup in order: list of [address, label].
	 *
	 * @param string $html Markup.
	 * @return list<array{0:string,1:string}>
	 */
	private static function links( string $html ): array {
		preg_match_all( '#<a[^>]*href="([^"]*)"[^>]*>(.*?)</a>#s', $html, $matches, PREG_SET_ORDER );

		return array_map( static fn ( array $found ): array => array( html_entity_decode( $found[1] ), trim( wp_strip_all_tags( $found[2] ) ) ), $matches );
	}

	/**
	 * Render a navigation block showing a navigation post.
	 *
	 * @param int $ref Navigation post.
	 * @return string
	 */
	private static function render( int $ref ): string {
		return do_blocks( '<!-- wp:navigation {"ref":' . $ref . ',"overlayMenu":"never"} /-->' );
	}

	public function test_german_pages_show_the_german_navigation_post_with_german_links(): void {
		$this->add_german();
		$about = $this->page( 'en', 'About' );
		$ueber = $this->page( 'de', 'Über uns' );
		$this->link( 'post', $about, $ueber );

		$english = $this->navigation( 'en', self::link_block( $about, 'About us' ) );
		$copy    = ( new PostCopier() )->copy( Actor::system(), $english, 'de', 'publish' );
		$german  = (int) $copy['post_id'];

		$this->assertStringContainsString( '"id":' . $ueber, get_post_field( 'post_content', $german ), 'The copy points to the German page.' );

		wp_update_post(
			array(
				'ID'           => $german,
				'post_content' => str_replace( 'About us', 'Wer wir sind', get_post_field( 'post_content', $german ) ),
			)
		);

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array( array( get_permalink( $ueber ), 'Wer wir sind' ) ), self::links( self::render( $english ) ), 'The German navigation post keeps its own labels.' );

		$this->visit( 'http://example.org/' );
		$this->assertSame( array( array( get_permalink( $about ), 'About us' ) ), self::links( self::render( $english ) ) );
	}

	public function test_without_a_translated_navigation_post_links_point_to_german_pages_with_their_titles(): void {
		$this->add_german( true, array( 'content_policy' => 'fallback' ) );
		$about   = $this->page( 'en', 'About' );
		$ueber   = $this->page( 'de', 'Über uns' );
		$pricing = $this->page( 'en', 'Pricing' );
		$preise  = $this->page( 'de', 'Preise', 'draft' );
		$this->link( 'post', $about, $ueber );
		$this->link( 'post', $pricing, $preise );

		$english = $this->navigation( 'en', self::link_block( $about, 'About us' ) . self::link_block( $pricing, 'Prices' ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame(
			array(
				array( get_permalink( $ueber ), 'Über uns' ),
				array( get_permalink( $pricing ), 'Pricing' ),
			),
			self::links( self::render( $english ) ),
			'German pages, and the English original of a German draft.'
		);
	}

	public function test_a_left_out_submenu_keeps_its_children_in_its_place(): void {
		$this->add_german();
		$home     = $this->page( 'en', 'Home' );
		$start    = $this->page( 'de', 'Start' );
		$services = $this->page( 'en', 'Services' );
		$design   = $this->page( 'en', 'Design' );
		$gestalt  = $this->page( 'de', 'Gestaltung' );
		$hosting  = $this->page( 'en', 'Hosting' );
		$contact  = $this->page( 'en', 'Contact' );
		$kontakt  = $this->page( 'de', 'Kontakt' );
		$this->link( 'post', $home, $start );
		$this->link( 'post', $design, $gestalt );
		$this->link( 'post', $contact, $kontakt );

		$english = $this->navigation(
			'en',
			self::link_block( $home, 'Home' )
			. self::submenu_block( $services, 'Services', self::link_block( $design, 'Design' ) . self::link_block( $hosting, 'Hosting' ) )
			. self::link_block( $contact, 'Contact' )
		);

		$this->visit( 'http://example.org/de/' );
		$html = self::render( $english );

		$this->assertSame(
			array(
				array( get_permalink( $start ), 'Start' ),
				array( get_permalink( $gestalt ), 'Gestaltung' ),
				array( get_permalink( $kontakt ), 'Kontakt' ),
			),
			self::links( $html ),
			'Under hide the untranslated submenu and link are left out; the submenu\'s translated child takes its place.'
		);
		$this->assertStringNotContainsString( 'wp-block-navigation-submenu', $html );
	}

	public function test_the_classic_menu_fallback_is_made_from_the_main_menu_in_the_main_edition(): void {
		$this->add_german();
		$about = $this->page( 'en', 'About' );
		$ueber = $this->page( 'de', 'Über uns' );
		$this->link( 'post', $about, $ueber );

		$menu = (int) wp_create_nav_menu( 'Main menu' );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-object-id' => $about,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
		( new \SiteChorus\Menus\MenuVersionService() )->translate( Actor::system(), $menu, 'de' );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

		try {
			// A navigation block without a menu, on a German page of a site without navigation posts.
			$this->visit( 'http://example.org/de/' );
			$html = do_blocks( '<!-- wp:navigation {"overlayMenu":"never"} /-->' );

			$created = get_posts(
				array(
					'post_type'   => 'wp_navigation',
					'post_status' => 'publish',
					'edition'     => 'all',
				)
			);
			$this->assertCount( 1, $created );
			$this->assertSame( 'en', $this->stored_edition( \SiteChorus\Content\ObjectRef::post( $created[0]->ID ) ) ?? 'en', 'WordPress\'s conversion is made in the main edition.' );
			$this->assertMatchesRegularExpression( '/"id":"?' . $about . '"?[,}]/', $created[0]->post_content, 'It is made from the main menu.' );
			$this->assertSame( array( array( get_permalink( $ueber ), 'Über uns' ) ), self::links( $html ), 'German pages map its links.' );
		} finally {
			remove_theme_mod( 'nav_menu_locations' );
		}
	}

	public function test_a_page_list_lists_the_editions_pages(): void {
		$this->add_german();
		$about = $this->page( 'en', 'About' );
		$ueber = $this->page( 'de', 'Über uns' );
		$this->link( 'post', $about, $ueber );
		$this->page( 'en', 'Only in English' );

		$this->visit( 'http://example.org/de/' );
		$labels = array_column( self::links( do_blocks( '<!-- wp:page-list /-->' ) ), 1 );

		$this->assertSame( array( 'Über uns' ), $labels );
	}
}
