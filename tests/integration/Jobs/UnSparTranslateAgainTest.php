<?php
/**
 * Translating again with UnSpar: afresh, without the current translation,
 * with the lines of the notes, free where UnSpar's memory already has the
 * same inputs, and with the requests the estimate priced.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class UnSparTranslateAgainTest extends UnSparRunsTestCase {

	public function set_up(): void {
		parent::set_up();

		// Credits for every run here and no free words, so each input is either in memory or paid.
		$this->unspar->set_balance( 100000, 0 );
	}

	/**
	 * Posts translated into German with UnSpar.
	 *
	 * @param int $count How many.
	 * @return list<int>
	 */
	private function translated_posts( int $count ): array {
		$posts = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$posts[] = $this->format_post( 'blocks-post.html', 'Watering tomatoes ' . $i );
		}

		$job = $this->work_unspar( $this->start_unspar( $posts )['job'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );

		foreach ( $posts as $post ) {
			$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		}

		return $posts;
	}

	/**
	 * The segments of a request body to UnSpar.
	 *
	 * @param array<string,mixed> $body Body.
	 * @return list<array<string,mixed>>
	 */
	private static function segments( array $body ): array {
		$segments = array();

		foreach ( $body['batches'] as $batch ) {
			foreach ( $batch['segments'] as $segment ) {
				$segments[] = $segment;
			}
		}

		return $segments;
	}

	public function test_translating_again_sends_no_current_translation_and_unchanged_inputs_come_from_memory(): void {
		$posts                  = $this->translated_posts( 2 );
		$this->unspar->requests = array();

		$estimate = $this->unspar_estimate( $posts, array( 'de' ), array( 'again' => true ) );

		$this->assertSame( 'again', $estimate['operation'] );
		$this->assertSame( 2, (int) $estimate['existing'] );
		$this->assertSame( 2, (int) $estimate['items']['update'] );
		$this->assertGreaterThan( 0.9 * (int) $estimate['source_words'], (int) $estimate['memory_words'], 'Unchanged notes and texts come from UnSpar\'s memory, free; only parts whose neighbours differ from the first translation, such as the title next to the slug, are new inputs.' );
		$this->assertLessThanOrEqual( 1, (int) $estimate['cost'] );
		$this->assertStringContainsString( 'words were translated before and are free.', (string) $estimate['sentence'] );

		$estimated = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$this->assertCount( 1, $estimated );

		$lines = TranslationNotes::lines( ( new SettingsStore() )->get()->translation_note( 'de' ), ( new EditionRegistry() )->get( 'de' ) );

		foreach ( $estimated[0]['body']['batches'] as $batch ) {
			$this->assertSame( implode( ' ', $lines ), $batch['notes'], 'The notes are the lines every source gets.' );
		}

		foreach ( self::segments( $estimated[0]['body'] ) as $segment ) {
			$this->assertArrayNotHasKey( 'existing_translation', $segment, 'Afresh: UnSpar would otherwise keep today\'s wording.' );
			$this->assertNotSame( 'slug', $segment['key'], 'Addresses never change.' );
		}

		// The confirmed start asks UnSpar nothing and submits what the estimate priced.
		$response = $this->api( 'POST', '/jobs', array(), self::unspar_body( $posts, array( 'de' ), array( 'again' => true ) ) + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( 1, $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'Nothing was estimated again.' );

		$job = $this->work_unspar( (string) $this->data( $response )['job']['id'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );
		$this->assertSame( 'again', $job['operation'] );

		$submitted = $this->submissions();
		$this->assertCount( 1, $submitted );
		$this->assertSame(
			array_map( static fn ( array $segment ): string => $segment['key'] . '|' . $segment['hash'], self::segments( $estimated[0]['body'] ) ),
			array_map( static fn ( array $segment ): string => $segment['key'] . '|' . $segment['hash'], self::segments( $submitted[0]['body'] ) ),
			'The run sends the segments the estimate priced, so its binding holds.'
		);

		foreach ( self::segments( $submitted[0]['body'] ) as $segment ) {
			$this->assertArrayNotHasKey( 'existing_translation', $segment );
		}

		$this->assertSame( (int) $estimate['cost'], (int) $job['spent'], 'The run costs exactly its estimate.' );
	}

	public function test_new_notes_make_the_inputs_new_so_they_are_paid_and_the_estimate_matches_the_run(): void {
		$posts = $this->translated_posts( 1 );

		$changed = $this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'translation_notes' => array(
					'de' => array(
						'readers'      => 'Austria',
						'instructions' => 'Use Austrian German.',
					),
				),
			)
		);
		$this->assertSame( 200, $changed->get_status(), (string) wp_json_encode( $changed->get_data() ) );

		$this->unspar->requests = array();
		$run                    = $this->start_unspar( $posts, array( 'de' ), array( 'again' => true ) );

		$this->assertSame( 0, (int) $run['estimate']['memory_words'], 'The notes are part of every input, so nothing comes from memory.' );
		$this->assertGreaterThan( 0, (int) $run['estimate']['cost'] );

		$estimated = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$this->assertStringContainsString( 'The readers live in this country or region: Austria.', (string) $estimated[0]['body']['batches'][0]['notes'] );
		$this->assertStringEndsWith( 'Instructions from the site: Use Austrian German.', (string) $estimated[0]['body']['batches'][0]['notes'] );

		$job = $this->work_unspar( $run['job'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );
		$this->assertSame( (int) $run['estimate']['cost'], (int) $job['spent'], 'The run costs exactly its estimate.' );
		$this->assertSame( array(), \SiteChorus\Jobs\TranslateAgainOffers::all(), 'The run that translated German again settled its offer.' );
	}
}
