<?php
/**
 * Coverage right after an upgrade from the foundation.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionService;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class CoverageUpgradeTest extends UpgradeTestCase {

	public function test_coverage_is_right_before_any_post_is_saved_and_terms_keep_their_statuses(): void {
		global $wpdb;

		$this->start_at_schema_version( 3 );
		( new EditionService() )->create(
			Actor::system(),
			array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			)
		);

		$seed    = $this->seed_existing_site();
		$english = $seed['posts'][0];
		$german  = self::factory()->post->create(
			array(
				'post_title'  => 'Ein Spaziergang am alten Hafen',
				'post_status' => 'publish',
			)
		);
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);
		( new PostCopier() )->copy( Actor::system(), $seed['posts'][1], 'de', 'draft', false, false );

		$hafen = self::factory()->tag->create( array( 'name' => 'Hafen' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $seed['terms'][1] ),
				array(
					'id'      => $hafen,
					'edition' => 'de',
				),
			)
		);

		// The foundation tracked nothing and counted no words.
		foreach ( array( 'records', 'baselines' ) as $suffix ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sitechorus_{$suffix}" );
		}
		delete_post_meta_by_key( WordCounts::META );
		delete_option( WordCounts::STATE_OPTION );
		wp_clear_scheduled_hook( ScheduledEvents::PRUNE_BASELINES );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertGreaterThan( 0, ( new WordCounts() )->remaining(), 'No post was counted or saved yet.' );

		$rows = $this->by_kind( ( new Coverage() )->rows( Actor::system() ), 'de' );

		// German: the published linked post is not checked yet and the page is missing. The draft original is
		// not published, so it and its copy are not counted.
		$this->assertSame( 2, $rows['post']['total'] );
		$this->assertSame( 1, $rows['post']['unknown_baseline'] );
		$this->assertSame( 0, $rows['post']['draft'] );
		$this->assertSame( 1, $rows['post']['missing'] );
		$this->assertSame( 0, $rows['post']['up_to_date'] + $rows['post']['outdated'] + $rows['post']['needs_update'] + $rows['post']['conflicts'] );
		$this->assertSame( '', get_post_meta( $seed['posts'][2], WordCounts::META, true ), 'Coverage reads the raw words and stores no count.' );
		$this->assertSame( WordCounts::of( get_post( $seed['posts'][2] ) ), $rows['post']['words_to_translate'], 'Raw words of the missing page.' );
		$this->assertSame( 0, $rows['post']['words_outdated'] );

		// Terms: the linked tag is up to date (terms are never Not checked yet), the categories are missing.
		$this->assertSame( 1, $rows['term']['up_to_date'] );
		$this->assertSame( 0, $rows['term']['unknown_baseline'] );
		$this->assertGreaterThanOrEqual( 1, $rows['term']['missing'] );
		$this->assertSame( $rows['term']['total'], $rows['term']['missing'] + $rows['term']['up_to_date'] );

		// The counts are what the content list finds for each status, among the published originals.
		foreach ( ContentCatalog::STATUSES as $status ) {
			foreach ( array( 'post', 'term' ) as $kind ) {
				$listed = ( new ContentCatalog() )->list(
					Actor::system(),
					array(
						'edition' => 'de',
						'status'  => $status,
						'kind'    => $kind,
					),
					200
				);

				$published = array_filter( $listed['items'], static fn ( array $item ): bool => 'term' === $item['kind'] || 'publish' === $item['post_status'] );

				$this->assertCount( $rows[ $kind ][ 'market_page' === $status ? 'market_pages' : $status ], $published, "{$kind} {$status}" );
			}
		}

		// By type: one row per post type and taxonomy.
		$types = array();
		foreach ( ( new Coverage() )->rows( Actor::system(), Coverage::BY_TYPE ) as $row ) {
			if ( 'de' === $row['edition'] ) {
				$types[ $row['type'] ] = $row['total'];
			}
		}
		$this->assertSame( 1, $types['post'] );
		$this->assertSame( 1, $types['page'] );
		$this->assertSame( 1, $types['post_tag'] );
		$this->assertSame( $rows['term']['total'], $types['category'] + $types['post_tag'] );
	}

	/**
	 * Rows of one edition by kind.
	 *
	 * @param list<array<string,mixed>> $rows    Rows.
	 * @param string                    $edition Edition.
	 * @return array<string,array<string,mixed>>
	 */
	private function by_kind( array $rows, string $edition ): array {
		$found = array();

		foreach ( $rows as $row ) {
			if ( $edition === $row['edition'] ) {
				$found[ $row['kind'] ] = $row;
			}
		}

		return $found;
	}
}
