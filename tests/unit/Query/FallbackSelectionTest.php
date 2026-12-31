<?php
/**
 * Which editions stand in for missing content.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Query;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Query\FallbackSelection;
use SiteChorus\Tests\Unit\Routing\EditionsFixture;

final class FallbackSelectionTest extends TestCase {

	private function document( array $changes ): EditionsDocument {
		$document = EditionsFixture::document();

		foreach ( $changes as $id => $fields ) {
			$document = $document->with( $document->get( $id )->with( $fields ) );
		}

		return $document;
	}

	public function test_only_the_fallback_policy_outside_the_main_edition_falls_back(): void {
		$document = $this->document( array( 'en' => array( 'content_policy' => 'fallback' ) ) );

		$this->assertNull( FallbackSelection::for_edition( $document->get( 'de' ), $document, true ) );
		$this->assertNull( FallbackSelection::for_edition( $document->get( 'en' ), $document, true ) );

		$document = $this->document( array( 'de' => array( 'content_policy' => 'market_pages' ) ) );
		$this->assertNull( FallbackSelection::for_edition( $document->get( 'de' ), $document, true ) );
	}

	public function test_the_fallback_edition_comes_before_the_main_edition(): void {
		$document = $this->document(
			array(
				'de'    => array( 'content_policy' => 'fallback' ),
				'de-at' => array(
					'content_policy'   => 'fallback',
					'fallback_edition' => 'de',
				),
			)
		);

		$this->assertSame( array( 'en' ), FallbackSelection::for_edition( $document->get( 'de' ), $document, true )->stand_ins );
		$this->assertSame( array( 'de', 'en' ), FallbackSelection::for_edition( $document->get( 'de-at' ), $document, true )->stand_ins );
	}

	public function test_a_hidden_fallback_edition_stands_in_only_for_users_who_may_see_it(): void {
		$document = $this->document(
			array(
				'de' => array(
					'content_policy'   => 'fallback',
					'fallback_edition' => 'it',
				),
			)
		);

		$this->assertSame( array( 'en' ), FallbackSelection::for_edition( $document->get( 'de' ), $document, true )->stand_ins );
		$this->assertSame( array( 'it', 'en' ), FallbackSelection::for_edition( $document->get( 'de' ), $document, false )->stand_ins );
	}

	public function test_site_building_content_always_falls_back_to_the_main_edition(): void {
		$document = EditionsFixture::document();

		$this->assertSame( array( 'en' ), FallbackSelection::always( 'de', $document )->stand_ins );
		$this->assertNull( FallbackSelection::always( 'en', $document ) );
		$this->assertNull( FallbackSelection::always( 'xx', $document ) );
	}

	public function test_the_condition_lists_own_posts_and_one_stand_in_per_group(): void {
		$document  = EditionsFixture::document();
		$condition = ( new FallbackSelection( 'de-at', array( 'de', 'en' ) ) )->condition( 'ei', 'wp_sitechorus_index', 'wp_posts', $document );

		$this->assertSame(
			"(ei.edition IN ('de-at')"
			. " OR (ei.edition IN ('de') AND COALESCE(ei.role, '') <> 'market_only' AND (ei.group_id IS NULL OR ei.group_id = '' OR NOT EXISTS (SELECT 1 FROM `wp_sitechorus_index` AS sitechorus_fm INNER JOIN wp_posts AS sitechorus_fp ON sitechorus_fp.ID = sitechorus_fm.object_id WHERE sitechorus_fm.object_type = 'post' AND sitechorus_fm.group_id = ei.group_id AND sitechorus_fm.edition IN ('de-at') AND sitechorus_fp.post_status = 'publish')))"
			. " OR ((ei.edition IN ('en') OR ei.edition IS NULL) AND COALESCE(ei.role, '') <> 'market_only' AND (ei.group_id IS NULL OR ei.group_id = '' OR NOT EXISTS (SELECT 1 FROM `wp_sitechorus_index` AS sitechorus_fm INNER JOIN wp_posts AS sitechorus_fp ON sitechorus_fp.ID = sitechorus_fm.object_id WHERE sitechorus_fm.object_type = 'post' AND sitechorus_fm.group_id = ei.group_id AND sitechorus_fm.edition IN ('de-at', 'de') AND sitechorus_fp.post_status = 'publish'))))",
			$condition
		);
	}

	public function test_site_building_content_falls_back_whatever_its_role(): void {
		$document  = EditionsFixture::document();
		$selection = FallbackSelection::always( 'de', $document );

		$this->assertNotNull( $selection );
		$this->assertStringNotContainsString( 'role', $selection->condition( 'ei', 'wp_sitechorus_index', 'wp_posts', $document ) );
	}

	public function test_editions_lists_the_edition_first(): void {
		$selection = new FallbackSelection( 'de', array( 'de', 'en' ) );

		$this->assertSame( array( 'de', 'en' ), $selection->editions() );
		$this->assertTrue( $selection->has_stand_ins() );
		$this->assertFalse( ( new FallbackSelection( 'de', array( 'de' ) ) )->has_stand_ins() );
	}
}
