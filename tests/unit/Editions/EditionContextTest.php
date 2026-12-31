<?php
/**
 * Editions given to new objects for a while.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Editions;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SiteChorus\Editions\EditionContext;
use stdClass;

/**
 * Whoever enters an edition ends its own entry, also when something else
 * never ended, or ended too late.
 */
final class EditionContextTest extends TestCase {

	public function test_leaving_ends_everything_entered_since(): void {
		$outer = new stdClass();
		$entry = EditionContext::enter_creating( 'de', $outer );
		EditionContext::enter_creating( 'fr', new stdClass() );
		$last = EditionContext::enter_creating( null, new stdClass() );

		EditionContext::leave_creating( $last );
		$this->assertNotSame( $outer, EditionContext::creating_for() );

		EditionContext::leave_creating( $entry );
		$this->assertNull( EditionContext::creating_for() );
	}

	public function test_leaving_twice_ends_nobody_elses_entry(): void {
		$entry = EditionContext::enter_creating( 'de' );
		EditionContext::leave_creating( $entry );

		$other = new stdClass();
		$later = EditionContext::enter_creating( 'fr', $other );
		EditionContext::leave_creating( $entry );
		$this->assertSame( $other, EditionContext::creating_for() );

		EditionContext::leave_creating( $later );
		$this->assertNull( EditionContext::creating_for() );
	}

	public function test_dropping_ends_one_entry_and_none_entered_since(): void {
		$first = EditionContext::enter_creating( 'de', new stdClass() );
		$other = new stdClass();
		$later = EditionContext::enter_creating( 'fr', $other );

		EditionContext::drop_creating( $first );
		$this->assertSame( $other, EditionContext::creating_for() );

		EditionContext::leave_creating( $later );
		EditionContext::drop_creating( $later );
		$this->assertNull( EditionContext::creating_for() );
	}

	public function test_a_callback_leaves_nothing_behind(): void {
		$outer = new stdClass();
		$entry = EditionContext::enter_creating( 'de', $outer );

		EditionContext::creating_in( 'fr', static fn (): int => EditionContext::enter_creating( 'es', new stdClass() ) );
		$this->assertSame( $outer, EditionContext::creating_for() );

		try {
			EditionContext::creating_in(
				'fr',
				static function (): void {
					EditionContext::enter_creating( 'es', new stdClass() );
					throw new RuntimeException( 'Stopped.' );
				}
			);
		} catch ( RuntimeException $stopped ) {
			$this->assertSame( $outer, EditionContext::creating_for() );
		}

		EditionContext::leave_creating( $entry );
		$this->assertNull( EditionContext::creating_for() );
	}
}
