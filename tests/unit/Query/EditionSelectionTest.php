<?php
/**
 * Edition conditions for queries.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Query;

use PHPUnit\Framework\TestCase;
use SiteChorus\Query\EditionSelection;
use SiteChorus\Tests\Unit\Routing\EditionsFixture;

final class EditionSelectionTest extends TestCase {

	private function condition( ?array $editions, array $excluded = array() ): ?string {
		return ( new EditionSelection( $editions, $excluded ) )->condition( 'i.edition', EditionsFixture::document() );
	}

	public function test_the_main_edition_includes_objects_without_an_edition(): void {
		$this->assertSame( "(i.edition IN ('en') OR i.edition IS NULL)", $this->condition( array( 'en' ) ) );
	}

	public function test_other_editions_need_their_own_rows(): void {
		$this->assertSame( "i.edition IN ('de')", $this->condition( array( 'de' ) ) );
		$this->assertSame( "i.edition IN ('de', 'fr')", $this->condition( array( 'de', 'fr', 'xx' ) ) );
	}

	public function test_all_editions_need_no_condition_unless_some_are_left_out(): void {
		$this->assertNull( $this->condition( null ) );
		$this->assertNull( $this->condition( array( 'en', 'de', 'de-at', 'fr', 'it' ) ) );
		$this->assertSame( "(i.edition IS NULL OR i.edition NOT IN ('it'))", $this->condition( null, array( 'it' ) ) );
	}

	public function test_left_out_editions_stay_out_when_asked_for(): void {
		$this->assertSame( '1 = 0', $this->condition( array( 'it' ), array( 'it' ) ) );
		$this->assertSame( "i.edition IN ('de')", $this->condition( array( 'de', 'it' ), array( 'it' ) ) );
		$this->assertSame( '1 = 0', $this->condition( array( 'xx' ) ) );
	}

	public function test_arguments(): void {
		$this->assertSame(
			array(
				'all'      => false,
				'editions' => array( 'de' ),
			),
			EditionSelection::parse_argument( 'de' )
		);
		$this->assertSame(
			array(
				'all'      => false,
				'editions' => array( 'de', 'fr' ),
			),
			EditionSelection::parse_argument( 'de, fr' )
		);
		$this->assertSame(
			array(
				'all'      => true,
				'editions' => array( 'all' ),
			),
			EditionSelection::parse_argument( array( 'all' ) )
		);
		$this->assertNull( EditionSelection::parse_argument( '' ) );
		$this->assertNull( EditionSelection::parse_argument( null ) );
	}
}
