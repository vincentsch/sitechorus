<?php
/**
 * Runs over theme and plugin texts name them by ID or by a filter.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;
use SiteChorus\Jobs\Selection;
use SiteChorus\Support\ServiceError;

final class RunStringsSelectionTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	public function test_texts_are_selected_by_id_or_by_a_filter_of_the_texts_list(): void {
		$by_id = Selection::parse( array( 'strings' => array( 'ids' => array( 12, 13, 12 ) ) ), array( 'de' ) )['selection'];
		$this->assertTrue( $by_id->is_strings() );
		$this->assertFalse( $by_id->by_filter );
		$this->assertSame( array( 12, 13 ), $by_id->ids );

		$filter = Selection::parse( array( 'strings' => array( 'filter' => array( 'status' => 'untranslated' ) ) ), array( 'de' ) )['selection'];
		$this->assertTrue( $filter->by_filter );
		$this->assertSame( array( 'status' => 'untranslated' ), $filter->filter );
	}

	public function test_texts_are_selected_by_their_context_and_an_unknown_filter_is_refused_naming_every_filter_a_run_takes(): void {
		$by_context = Selection::parse( array( 'strings' => array( 'filter' => array( 'context' => 'button' ) ) ), array( 'de' ) )['selection'];
		$this->assertSame( array( 'context' => 'button' ), $by_context->filter );

		// `shown` filters the texts list but not a run, so the refusal names the filters a run takes.
		try {
			Selection::parse(
				array(
					'strings' => array(
						'filter' => array(
							'context' => 'button',
							'shown'   => 'visitors',
						),
					),
				),
				array( 'de' )
			);
			$this->fail( 'A filter a run does not take must be refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_selection', $error->error_code );
			$this->assertSame( 'The filter "shown" is not one of the filters of the texts list ("edition", "status", "domain", "search", "context"), or its value is not text.', $error->getMessage() );
		}
	}

	/**
	 * Selections that are refused.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function refused(): array {
		return array(
			'a misspelt status, which would select every text' => array( array( 'filter' => array( 'status' => 'untranslatd' ) ) ),
			'an unknown filter'               => array( array( 'filter' => array( 'kind' => 'post' ) ) ),
			'a filter value that is not text' => array( array( 'filter' => array( 'status' => array( 'untranslated' ) ) ) ),
			'IDs that are not positive'       => array( array( 'ids' => array( 0 ) ) ),
			'both IDs and a filter'           => array(
				array(
					'ids'    => array( 1 ),
					'filter' => array(),
				),
			),
		);
	}

	/**
	 * A malformed strings selection is refused before anything is selected.
	 *
	 * @dataProvider refused
	 * @param mixed $strings The `strings` object.
	 */
	public function test_a_malformed_strings_selection_is_refused( mixed $strings ): void {
		try {
			Selection::parse( array( 'strings' => $strings ), array( 'de' ) );
			$this->fail( 'The selection must be refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_selection', $error->error_code );
		}
	}
}
