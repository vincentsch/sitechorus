<?php
/**
 * Which translation a link may point to.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Content;

use PHPUnit\Framework\TestCase;
use SiteChorus\Content\VisibleTargets;
use SiteChorus\Tests\Unit\Routing\EditionsFixture;

final class VisibleTargetsTest extends TestCase {

	/**
	 * Members of a group: English 1 (published), German 2 with a status, French 3 (published).
	 *
	 * @param string $german German status.
	 * @return list<array{id:int,edition:string,status:string|null}>
	 */
	private static function members( string $german ): array {
		return array(
			array(
				'id'      => 1,
				'edition' => 'en',
				'status'  => 'publish',
			),
			array(
				'id'      => 2,
				'edition' => 'de',
				'status'  => $german,
			),
			array(
				'id'      => 3,
				'edition' => 'fr',
				'status'  => 'publish',
			),
		);
	}

	public function test_the_published_member_of_the_edition_comes_first(): void {
		$this->assertSame( 2, VisibleTargets::choose( self::members( 'publish' ), array( 'de', 'en' ) ) );
	}

	public function test_a_draft_is_never_a_target(): void {
		$this->assertSame( 1, VisibleTargets::choose( self::members( 'draft' ), array( 'de', 'en' ) ), 'Under fallback the stand-in.' );
		$this->assertNull( VisibleTargets::choose( self::members( 'draft' ), array( 'de' ) ), 'Under hide nothing.' );
		$this->assertNull( VisibleTargets::choose( self::members( 'private' ), array( 'de' ) ) );
	}

	public function test_stand_ins_come_in_edition_order_and_terms_are_always_visible(): void {
		$this->assertSame( 3, VisibleTargets::choose( self::members( 'draft' ), array( 'de', 'fr', 'en' ) ) );

		$terms = array(
			array(
				'id'      => 7,
				'edition' => 'en',
				'status'  => null,
			),
		);
		$this->assertSame( 7, VisibleTargets::choose( $terms, array( 'de', 'en' ) ) );
		$this->assertNull( VisibleTargets::choose( $terms, array( 'de' ) ) );
	}

	public function test_the_editions_follow_the_content_policy(): void {
		$document = EditionsFixture::document();
		$document = $document->with( $document->get( 'de' )->with( array( 'content_policy' => 'fallback' ) ) );

		$this->assertSame( array( 'de', 'en' ), VisibleTargets::editions_for( $document->get( 'de' ), $document, true ) );
		$this->assertSame( array( 'en' ), VisibleTargets::editions_for( $document->get( 'en' ), $document, true ) );

		$hide = EditionsFixture::document();
		$this->assertSame( array( 'de' ), VisibleTargets::editions_for( $hide->get( 'de' ), $hide, true ) );
	}
}
