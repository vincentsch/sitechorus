<?php
/**
 * A language's feeds list only items in that language, whatever its
 * listing policy.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Query;

use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;

final class FeedListingsTest extends RequestsTestCase {

	private int $garden;

	public function set_up(): void {
		parent::set_up();

		$this->add_german();
		$this->garden = $this->term_in( 'en', 'category', array( 'name' => 'Garden' ) );
		$garten       = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Garten',
				'slug' => 'garten',
			)
		);
		$this->link( 'term', $this->garden, $garten );

		$tomatoes = $this->post_in(
			'en',
			array(
				'post_title'    => 'Tomatoes',
				'post_date'     => '2026-01-01 10:00:00',
				'post_category' => array( $this->garden ),
			)
		);
		$tomaten  = $this->post_in(
			'de',
			array(
				'post_title'    => 'Tomaten',
				'post_date'     => '2026-01-02 10:00:00',
				'post_category' => array( $garten ),
			)
		);
		$this->link( 'post', $tomatoes, $tomaten );
		$this->post_in(
			'en',
			array(
				'post_title'    => 'Beans',
				'post_date'     => '2026-01-03 10:00:00',
				'post_category' => array( $this->garden ),
			)
		);
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function policies(): array {
		return array(
			'leave it out'      => array( 'hide' ),
			'show the original' => array( 'fallback' ),
		);
	}

	/**
	 * @dataProvider policies
	 */
	public function test_german_feeds_list_only_german_posts( string $policy ): void {
		( new EditionService() )->update( Actor::system(), 'de', array( 'content_policy' => $policy ) );

		$this->visit( 'http://example.org/de/feed/' );
		$this->assertTrue( is_feed() );
		$this->assertSame( array( 'Tomaten' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/de/category/garten/feed/' );
		$this->assertTrue( is_feed() );
		$this->assertSame( array( 'Tomaten' ), $this->main_query_titles(), 'The German category feed takes no English posts of its counterpart.' );

		// The page itself still fills up under "Show the original".
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'fallback' === $policy ? array( 'Beans', 'Tomaten' ) : array( 'Tomaten' ), $this->main_query_titles() );
	}
}
