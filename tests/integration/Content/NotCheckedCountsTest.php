<?php
/**
 * After an import from Polylang, every surface shows the same Not checked
 * yet number, and translated terms count as up to date.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Cli\StatusCommand;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationState;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Tests\Support\ImportedPolylangTestCase;

final class NotCheckedCountsTest extends ImportedPolylangTestCase {

	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$_GET = array();

		parent::tear_down();
	}

	/**
	 * Not checked yet in German on every surface that counts it.
	 *
	 * @return array<string,int>
	 */
	private function not_checked_everywhere(): array {
		$actor = Actor::current();

		// The Overview's Coverage column sums the post and the term rows of the coverage, as `GET /coverage` reports them.
		$coverage = 0;
		foreach ( ( new Coverage() )->rows( $actor ) as $row ) {
			if ( 'de' === $row['edition'] ) {
				$coverage += $row['unknown_baseline'];
			}
		}

		$attention = 0;
		foreach ( ( new SiteStatus() )->status( $actor )['attention'] as $row ) {
			if ( 'not_checked' === $row['kind'] && 'de' === $row['edition'] ) {
				$this->assertSame( 1, preg_match( '/^(\d+) German translations? /', $row['sentence'], $match ), $row['sentence'] );
				$attention = (int) $match[1];
			}
		}

		$command = 0;
		foreach ( StatusCommand::report( Actor::command_line() )['editions'] as $edition ) {
			if ( 'de' === $edition['edition'] ) {
				$command = (int) $edition['unknown_baseline'];
			}
		}

		$_GET = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de',
		);
		ob_start();
		TranslationsScreen::render();
		$html = (string) ob_get_clean();
		$this->assertSame( 1, preg_match( '/>Not checked yet <b>(\d+)<\/b>/', $html, $chip ) );

		return array(
			'coverage'     => $coverage,
			'attention'    => $attention,
			'command'      => $command,
			'translations' => (int) $chip[1],
		);
	}

	public function test_every_surface_shows_the_same_not_checked_number_until_all_are_marked(): void {
		// The German page and post linked by Polylang; the German category is a term and never counts.
		$this->assertSame(
			array(
				'coverage'     => 2,
				'attention'    => 2,
				'command'      => 2,
				'translations' => 2,
			),
			$this->not_checked_everywhere()
		);

		$this->assertSame( 2, ( new TranslationActions() )->mark_all_not_checked( Actor::command_line(), 'de', false )['marked'] );

		$this->assertSame(
			array(
				'coverage'     => 0,
				'attention'    => 0,
				'command'      => 0,
				'translations' => 0,
			),
			$this->not_checked_everywhere()
		);
	}

	public function test_translated_terms_count_and_list_as_up_to_date(): void {
		$terms = array_values( array_filter( ( new Coverage() )->rows( Actor::current() ), static fn ( array $row ): bool => 'de' === $row['edition'] && ObjectRef::TERM === $row['kind'] ) )[0];

		$this->assertSame( 0, $terms['unknown_baseline'] );
		$this->assertSame( 1, $terms['up_to_date'], 'Garden has its German translation.' );
		$this->assertSame( $terms['total'], $terms['up_to_date'] + $terms['missing'] + $terms['left_untranslated'] );

		$listed = static fn ( string $status ): array => array_column(
			( new ContentCatalog() )->list(
				Actor::current(),
				array(
					'edition' => 'de',
					'status'  => $status,
					'kind'    => ObjectRef::TERM,
				),
				100
			)['items'],
			'id'
		);

		$this->assertSame( array(), $listed( TranslationState::STATUS_UNKNOWN_BASELINE ) );
		$this->assertSame( array( $this->ids['garden'] ), $listed( TranslationState::STATUS_UP_TO_DATE ) );
		$this->assertSame(
			TranslationState::STATUS_UP_TO_DATE,
			( new ContentCatalog() )->get( Actor::current(), ObjectRef::term( $this->ids['garten'] ) )['status']
		);
	}
}
