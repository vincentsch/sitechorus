<?php
/**
 * The HTML filtering of one write follows the person it is for, not the
 * request that runs it, and the filters come back as they were.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Security;

use RuntimeException;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class HtmlFilteringTest extends TestCase {

	/**
	 * The filters WordPress adds for people who may not post unfiltered HTML.
	 */
	private const FILTERS = array(
		array( 'title_save_pre', 'wp_filter_kses', 10 ),
		array( 'content_save_pre', 'wp_filter_global_styles_post', 9 ),
		array( 'content_filtered_save_pre', 'wp_filter_global_styles_post', 9 ),
		array( 'content_save_pre', 'wp_filter_post_kses', 10 ),
		array( 'excerpt_save_pre', 'wp_filter_post_kses', 10 ),
		array( 'content_filtered_save_pre', 'wp_filter_post_kses', 10 ),
		array( 'sanitize_post_meta_footnotes', '_wp_filter_post_meta_footnotes', 10 ),
	);

	protected function set_up(): void {
		parent::set_up();
		sitechorus_fake_reset();
	}

	protected function tear_down(): void {
		sitechorus_fake_reset();
		parent::tear_down();
	}

	/**
	 * A request whose user may not post unfiltered HTML, such as a queue run
	 * by WP-Cron or a request without a logged-in user: WordPress's filters
	 * are on.
	 */
	private static function filtered_request(): void {
		foreach ( self::FILTERS as $filter ) {
			add_filter( $filter[0], $filter[1], $filter[2] );
		}
	}

	/**
	 * Whether a save in the write would be filtered, checked on every hook.
	 *
	 * @return bool|null True when every filter is on, false when none is, null for a mix.
	 */
	private static function filtered_now(): ?bool {
		$on = array_map( static fn ( array $filter ): bool => false !== has_filter( $filter[0], $filter[1] ), self::FILTERS );

		if ( ! in_array( false, $on, true ) ) {
			return true;
		}

		return in_array( true, $on, true ) ? null : false;
	}

	public function test_trusted_callers_and_people_who_may_post_any_html_write_unfiltered_in_a_filtered_request(): void {
		self::filtered_request();
		$GLOBALS['sitechorus_fake_caps'][7]['unfiltered_html'] = true;

		foreach ( array( Actor::system(), Actor::initiator( 0, Actor::CHANNEL_CLI ), Actor::user( 7 ), Actor::automatic( 7 ), Actor::initiator( 7, Actor::CHANNEL_API ) ) as $actor ) {
			$this->assertFalse( HtmlFiltering::write( $actor, static fn (): ?bool => self::filtered_now() ), $actor->channel );
			$this->assertTrue( self::filtered_now(), 'The request is filtered again afterwards.' );
		}
	}

	public function test_people_who_may_not_post_any_html_write_filtered_also_in_an_unfiltered_request(): void {
		// The request's own user may post unfiltered HTML, so WordPress added no filter.
		$this->assertFalse( self::filtered_now() );

		foreach ( array( Actor::user( 8 ), Actor::automatic( 8 ), Actor::user( 0 ) ) as $actor ) {
			$this->assertTrue( HtmlFiltering::write( $actor, static fn (): ?bool => self::filtered_now() ) );
			$this->assertFalse( self::filtered_now(), 'The request is unfiltered again afterwards.' );
		}

		$this->assertTrue( HtmlFiltering::filters( Actor::user( 8 ) ) );
		$this->assertFalse( HtmlFiltering::filters( Actor::system() ) );
	}

	public function test_the_filters_are_restored_exactly_also_after_a_write_that_throws(): void {
		// A plugin moved one of WordPress's filters; another one is missing.
		self::filtered_request();
		remove_filter( 'content_save_pre', 'wp_filter_post_kses', 10 );
		add_filter( 'content_save_pre', 'wp_filter_post_kses', 20 );
		remove_filter( 'title_save_pre', 'wp_filter_kses', 10 );
		$before = HtmlFiltering::state();

		foreach ( array( Actor::system(), Actor::user( 9 ) ) as $actor ) {
			try {
				HtmlFiltering::write(
					$actor,
					static function (): void {
						$error = new RuntimeException( 'The save failed.' );
						throw $error;
					}
				);
				$this->fail( 'The write\'s error reaches the caller.' );
			} catch ( RuntimeException $error ) {
				$this->assertSame( 'The save failed.', $error->getMessage() );
			}

			$this->assertSame( $before, HtmlFiltering::state() );
			$this->assertSame( 20, has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
			$this->assertFalse( has_filter( 'title_save_pre', 'wp_filter_kses' ) );
		}
	}

	public function test_the_write_returns_what_it_wrote(): void {
		$this->assertSame( 42, HtmlFiltering::write( Actor::system(), static fn (): int => 42 ) );
	}
}
