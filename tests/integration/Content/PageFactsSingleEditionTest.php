<?php
/**
 * Facts about the page being served on a site with one edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\PageFacts;
use SiteChorus\Tests\Support\RequestsTestCase;

final class PageFactsSingleEditionTest extends RequestsTestCase {

	public function test_an_archive_showing_only_unpublished_items_asks_about_the_whole_archive(): void {
		global $wpdb;

		$this->use_permalinks( '/%postname%/' );
		update_option( 'posts_per_page', 1 );

		$editor = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => 'gardener',
			)
		);
		$this->post_in(
			'en',
			array(
				'post_title'  => 'Pears',
				'post_author' => $editor,
				'post_date'   => '2026-01-01 10:00:00',
			)
		);
		$this->post_in(
			'en',
			array(
				'post_title'  => 'Members only',
				'post_author' => $editor,
				'post_status' => 'private',
				'post_date'   => '2026-01-02 10:00:00',
			)
		);
		wp_set_current_user( $editor );

		$this->visit( 'http://example.org/author/gardener/' );
		$this->assertSame( array( 'Members only' ), $this->main_query_titles() );

		$wpdb->last_error = '';
		$facts            = PageFacts::current();

		$this->assertSame( '', $wpdb->last_error );
		$this->assertTrue( $facts->own_content, 'The published post on page 2 is the archive\'s own.' );
		$this->assertFalse( $facts->stand_in );
	}
}
