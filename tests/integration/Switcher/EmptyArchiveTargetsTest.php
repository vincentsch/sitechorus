<?php
/**
 * The switcher never links an archive that lists nothing in its language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Switcher;

use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\RequestsTestCase;

final class EmptyArchiveTargetsTest extends RequestsTestCase {

	private int $garden;

	private int $garten;

	public function set_up(): void {
		parent::set_up();

		$this->add_german();
		$this->garden = $this->term_in( 'en', 'category', array( 'name' => 'Garden' ) );
		$this->garten = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Garten',
				'slug' => 'garten',
			)
		);
		$this->link( 'term', $this->garden, $this->garten );

		// March: English only. January: both.
		$this->post_in(
			'en',
			array(
				'post_title'    => 'Beans',
				'post_date'     => '2026-03-05 10:00:00',
				'post_category' => array( $this->garden ),
			)
		);
		$this->post_in(
			'en',
			array(
				'post_title' => 'Plums',
				'post_date'  => '2026-01-05 10:00:00',
			)
		);
		$this->post_in(
			'de',
			array(
				'post_title' => 'Roggenbrot',
				'post_date'  => '2026-01-10 10:00:00',
			)
		);
	}

	/**
	 * The German entry of the switcher on an address.
	 *
	 * @param string $url Address.
	 */
	private function german_target( string $url ): Target {
		$this->visit( $url );
		Targets::forget();

		foreach ( Targets::current( new Options() ) as $target ) {
			if ( 'de' === $target->edition->id ) {
				return $target;
			}
		}

		$this->fail( 'The switcher has no German entry on ' . $url );
	}

	public function test_under_leave_it_out_an_empty_archive_is_linked_through_the_languages_home(): void {
		$march = $this->german_target( 'http://example.org/2026/03/' );
		$this->assertSame( Target::HOME, $march->kind, 'No German post in March 2026.' );
		$this->assertSame( 'http://example.org/de/', $march->url );

		$january = $this->german_target( 'http://example.org/2026/01/' );
		$this->assertSame( Target::VERSION, $january->kind );
		$this->assertSame( 'http://example.org/de/2026/01/', $january->url );

		$year = $this->german_target( 'http://example.org/2026/' );
		$this->assertSame( Target::VERSION, $year->kind, 'The year has a German post.' );

		$category = $this->german_target( get_term_link( $this->garden ) );
		$this->assertSame( Target::HOME, $category->kind, 'Garten has no German post.' );
		$this->assertSame( 'http://example.org/de/', $category->url );

		$author = $this->german_target( get_author_posts_url( (int) get_post_field( 'post_author', $this->post_in( 'en', array( 'post_author' => self::factory()->user->create() ) ) ) ) );
		$this->assertSame( Target::HOME, $author->kind, 'This author wrote nothing in German.' );
	}

	public function test_under_show_the_original_the_archive_is_linked_as_it_fills_up(): void {
		( new EditionService() )->update( Actor::system(), 'de', array( 'content_policy' => 'fallback' ) );

		$march = $this->german_target( 'http://example.org/2026/03/' );
		$this->assertSame( Target::VERSION, $march->kind );
		$this->assertSame( 'http://example.org/de/2026/03/', $march->url );
	}

	public function test_an_empty_english_archive_links_the_english_home(): void {
		$this->post_in(
			'de',
			array(
				'post_title' => 'Sauerkraut',
				'post_date'  => '2025-11-10 10:00:00',
			)
		);
		$this->visit( 'http://example.org/de/2025/11/' );
		Targets::forget();

		$english = null;

		foreach ( Targets::current( new Options() ) as $target ) {
			if ( 'en' === $target->edition->id ) {
				$english = $target;
			}
		}

		$this->assertNotNull( $english );
		$this->assertSame( Target::HOME, $english->kind );
		$this->assertSame( 'http://example.org/', $english->url );
	}
}
