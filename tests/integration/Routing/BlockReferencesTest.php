<?php
/**
 * Synced patterns and navigation menus in the request's language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Content\BlockReferences;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\RequestsTestCase;

final class BlockReferencesTest extends RequestsTestCase {

	public function test_a_synced_pattern_shows_the_request_editions_published_member(): void {
		$this->add_german();
		$english = $this->site_post( 'en', 'wp_block', 'Visit the harbour' );
		$german  = $this->site_post( 'de', 'wp_block', 'Besuchen Sie den Hafen' );
		$this->link( 'post', $english, $german );

		$markup = '<!-- wp:block {"ref":' . $english . '} /-->';

		$this->visit( 'http://example.org/de/' );
		$this->assertStringContainsString( 'Besuchen Sie den Hafen', do_blocks( $markup ) );

		$this->visit( 'http://example.org/' );
		$this->assertStringContainsString( 'Visit the harbour', do_blocks( $markup ) );

		// A reference to the German member shows the English one on English pages.
		$this->assertStringContainsString( 'Visit the harbour', do_blocks( '<!-- wp:block {"ref":' . $german . '} /-->' ) );
	}

	public function test_a_navigation_block_points_at_the_request_editions_menu(): void {
		$this->add_german();
		$english = $this->site_post( 'en', 'wp_navigation', 'Main menu' );
		$german  = $this->site_post( 'de', 'wp_navigation', 'Hauptmenü' );
		$this->link( 'post', $english, $german );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( $german, $this->swapped( 'core/navigation', $english ) );

		$this->visit( 'http://example.org/' );
		$this->assertSame( $english, $this->swapped( 'core/navigation', $english ) );

		// Other blocks are left alone.
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( $english, $this->swapped( 'core/paragraph', $english ) );
	}

	public function test_without_a_published_member_the_reference_stays(): void {
		$this->add_german();
		$this->add_edition( 'fr', 'French', true, array( 'locale' => 'fr_FR' ) );
		$english = $this->site_post( 'en', 'wp_block', 'Visit the harbour' );
		$draft   = $this->site_post( 'de', 'wp_block', 'Entwurf', 'draft' );
		$this->link( 'post', $english, $draft );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( $english, $this->swapped( 'core/block', $english ), 'A draft member is not shown.' );

		$this->visit( 'http://example.org/fr/' );
		$this->assertSame( $english, $this->swapped( 'core/block', $english ), 'No member: the main edition\'s stays.' );

		$alone = $this->site_post( 'en', 'wp_block', 'Unlinked' );
		$this->assertSame( $alone, $this->swapped( 'core/block', $alone ) );
	}

	public function test_hidden_editions_reach_only_people_who_may_see_them(): void {
		$this->add_hidden_french();
		$english = $this->site_post( 'en', 'wp_navigation', 'Main menu' );
		$french  = $this->site_post( 'fr', 'wp_navigation', 'Menu principal' );
		$this->link( 'post', $english, $french );

		$this->visit( 'http://example.org/fr/' );
		$this->assertSame( $english, $this->swapped( 'core/navigation', $english ) );

		$swapped = $this->as_role(
			'administrator',
			function () use ( $english ): int {
				$this->visit( 'http://example.org/fr/' );

				return $this->swapped( 'core/navigation', $english );
			}
		);
		$this->assertSame( $french, $swapped );
	}

	public function test_editors_see_the_stored_reference(): void {
		$this->add_german();
		$english = $this->site_post( 'en', 'wp_block', 'Visit the harbour' );
		$german  = $this->site_post( 'de', 'wp_block', 'Besuchen Sie den Hafen' );
		$this->link( 'post', $english, $german );

		$this->visit( 'http://example.org/de/' );
		RequestContext::enter_rest( null );

		try {
			$this->assertSame( $english, $this->swapped( 'core/block', $english ) );
		} finally {
			RequestContext::leave_rest( null );
		}

		set_current_screen( 'edit' );

		try {
			$this->assertSame( $english, $this->swapped( 'core/block', $english ) );
		} finally {
			unset( $GLOBALS['current_screen'] );
		}
	}

	public function test_one_lookup_per_reference_then_none(): void {
		global $wpdb;

		$this->add_german();
		$english = $this->site_post( 'en', 'wp_navigation', 'Main menu' );
		$german  = $this->site_post( 'de', 'wp_navigation', 'Hauptmenü' );
		$this->link( 'post', $english, $german );

		$this->visit( 'http://example.org/de/' );
		$this->swapped( 'core/navigation', $english );

		$before = $wpdb->num_queries;
		$this->assertSame( $german, $this->swapped( 'core/navigation', $english ) );
		$this->assertSame( $german, $this->swapped( 'core/navigation', $english ) );
		$this->assertSame( $before, $wpdb->num_queries, 'A reference already looked up costs no query.' );

		// The index changed: the lookup is made again, once.
		IndexTable::changed();
		$before = $wpdb->num_queries;
		$this->swapped( 'core/navigation', $english );
		$this->assertSame( 1, $wpdb->num_queries - $before, 'A new lookup is one query.' );
	}

	public function test_a_site_with_one_language_makes_no_lookup(): void {
		global $wpdb;

		$english = $this->site_post( 'en', 'wp_block', 'Visit the harbour' );

		$this->visit( 'http://example.org/' );
		$before = $wpdb->num_queries;
		$this->assertSame( $english, $this->swapped( 'core/block', $english ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * The reference a block renders with after the filter.
	 *
	 * @param string $name Block name.
	 * @param int    $ref  Stored reference.
	 * @return int
	 */
	private function swapped( string $name, int $ref ): int {
		$block = array(
			'blockName'    => $name,
			'attrs'        => array( 'ref' => $ref ),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);

		$filtered = BlockReferences::swap( $block );
		$this->assertIsArray( $filtered );

		return (int) $filtered['attrs']['ref'];
	}

	/**
	 * A synced pattern or navigation menu in an edition.
	 *
	 * @param string $edition Edition ID.
	 * @param string $type    `wp_block` or `wp_navigation`.
	 * @param string $text    Title and text.
	 * @param string $status  Post status.
	 * @return int
	 */
	private function site_post( string $edition, string $type, string $text, string $status = 'publish' ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'    => $type,
				'post_title'   => $text,
				'post_status'  => $status,
				'post_content' => "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->",
			)
		);
	}
}
