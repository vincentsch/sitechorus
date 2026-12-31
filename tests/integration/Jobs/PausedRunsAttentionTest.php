<?php
/**
 * Paused runs under Needs attention: one row per source, which counts the
 * runs when there are several, so an outage that pauses every automatic
 * run does not push the other rows out. And a try after midnight names its
 * day.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\RunPause;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Tests\Support\DeepLTestCase;

final class PausedRunsAttentionTest extends DeepLTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->save_key();
		$this->add_edition( 'fr', 'French' );
		update_option( 'time_format', 'H:i' );
	}

	/**
	 * A published post.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function note( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>{$title} in the shade.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * Let a run wait for its source, as the runner leaves it.
	 *
	 * @param string   $run         Run ID.
	 * @param string   $source      Source.
	 * @param int|null $next_try_at Unix time of the next try, null for five minutes from now.
	 */
	private function pause( string $run, string $source, ?int $next_try_at = null ): void {
		$pause = RunPause::start( $source, time() );

		if ( null !== $next_try_at ) {
			$pause = new RunPause( $pause->since, gmdate( 'Y-m-d H:i:s', $next_try_at ), $pause->reason, $source, 1 );
		}

		( new JobsTable() )->update(
			$run,
			array(
				'status' => Job::RUNNING,
				'paused' => $pause,
			)
		);
	}

	/**
	 * The rows under Needs attention.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function attention(): array {
		return $this->data( $this->api( 'GET', '/status' ) )['attention'];
	}

	public function test_paused_runs_have_one_row_per_source_and_the_other_rows_still_show(): void {
		$before = array_column( $this->attention(), 'kind' );

		// Three runs with WordPress AI, into German and French, then one with DeepL.
		$ai    = array(
			$this->start_ai( array( $this->note( 'Sow beets' ) ) ),
			$this->start_ai( array( $this->note( 'Thin carrots' ) ) ),
			$this->start_ai( array( $this->note( 'Water leeks' ) ), array( 'fr' ) ),
		);
		$deepl = $this->start_deepl( array( $this->note( 'Cut herbs' ) ) );

		foreach ( $ai as $run ) {
			$this->pause( $run, 'wordpress-ai' );
		}

		$this->pause( $deepl, 'deepl' );

		$rows   = $this->attention();
		$paused = array_values( array_filter( $rows, static fn ( array $row ): bool => 'run_paused' === $row['kind'] ) );

		$this->assertCount( 2, $paused );
		$this->assertSame( 'A run into German is paused: DeepL cannot translate right now. It goes on by itself when DeepL works again.', $paused[0]['sentence'], 'The source with the newest paused run comes first.' );
		$this->assertSame( array( 'Open the run', 'GET /jobs/' . $deepl ), array( $paused[0]['action']['label'], $paused[0]['action']['api'] ) );
		$this->assertSame( 'de', $paused[0]['edition'] );
		$this->assertSame( '3 runs are paused: WordPress AI cannot translate right now. They go on by themselves when WordPress AI works again.', $paused[1]['sentence'] );
		$this->assertSame( array( 'Open Jobs', 'GET /jobs?status=running' ), array( $paused[1]['action']['label'], $paused[1]['action']['api'] ) );
		$this->assertStringContainsString( 'page=sitechorus-jobs&status=running', (string) $paused[1]['action']['url'] );
		$this->assertNull( $paused[1]['edition'], 'Its runs go into two languages.' );
		$this->assertNull( $paused[1]['object'] );
		$this->assertArrayNotHasKey( 'secondary', $paused[1] );

		// An outage that pauses as many runs as the list has rows leaves room for the others.
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->pause( $this->start_ai( array( $this->note( 'Hoe bed ' . $i ) ) ), 'wordpress-ai' );
		}

		$rows = $this->attention();
		$this->assertCount( 2, $this->paused_row_of( $rows, '' ) );
		$this->assertStringStartsWith( '8 runs are paused: WordPress AI', (string) $this->paused_row_of( $rows, 'WordPress AI' )[0]['sentence'] );
		$this->assertSame( 'wordpress-ai', str_contains( (string) $this->paused_row_of( $rows, '' )[0]['sentence'], 'WordPress AI' ) ? 'wordpress-ai' : 'deepl', 'Its newest paused run is newer now.' );
		$this->assertNotSame( array(), $before );

		foreach ( $before as $kind ) {
			$this->assertContains( $kind, array_column( $rows, 'kind' ), 'The other rows still show.' );
		}

		// Two runs go on, and then the French one: the others go into German only.
		foreach ( array_slice( $ai, 0, 2 ) as $run ) {
			( new JobsTable() )->update( $run, array( 'paused' => null ) );
		}

		$this->assertStringStartsWith( '6 runs are paused: WordPress AI', (string) $this->paused_row_of( $this->attention(), 'WordPress AI' )[0]['sentence'] );
		$this->assertNull( $this->paused_row_of( $this->attention(), 'WordPress AI' )[0]['edition'] );

		( new JobsTable() )->update( $ai[2], array( 'paused' => null ) );
		$row = $this->paused_row_of( $this->attention(), 'WordPress AI' )[0];

		$this->assertSame( '5 runs are paused: WordPress AI cannot translate right now. They go on by themselves when WordPress AI works again.', $row['sentence'] );
		$this->assertSame( 'de', $row['edition'] );

		// A run someone stopped waits for nothing.
		( new JobsTable() )->update( $deepl, array( 'cancel_requested' => 1 ) );
		$this->assertSame( array(), $this->paused_row_of( $this->attention(), 'DeepL' ) );
		$this->assertCount( 1, $this->paused_row_of( $this->attention(), '' ) );
	}

	/**
	 * The paused rows whose sentence names a source.
	 *
	 * @param list<array<string,mixed>> $rows  Rows.
	 * @param string                    $label The source's name, empty for every paused row.
	 * @return list<array<string,mixed>>
	 */
	private function paused_row_of( array $rows, string $label ): array {
		return array_values( array_filter( $rows, static fn ( array $row ): bool => 'run_paused' === $row['kind'] && str_contains( (string) $row['sentence'], $label ) ) );
	}

	public function test_a_try_after_midnight_names_its_day(): void {
		$run      = $this->start_ai( array( $this->note( 'Sow beets' ) ) );
		$tomorrow = ( new \DateTimeImmutable( 'tomorrow 09:00', wp_timezone() ) )->getTimestamp();

		$this->pause( $run, 'wordpress-ai', $tomorrow );
		$this->assertSame( 'Paused: WordPress AI cannot translate right now. SiteChorus tries again tomorrow at 09:00 and goes on by itself when WordPress AI works again. Nothing waiting was charged.', $this->job( $run )['paused']['sentence'] );

		$soon = time() + 120;
		$this->pause( $run, 'wordpress-ai', $soon );
		$today = wp_date( 'Y-m-d', $soon ) === wp_date( 'Y-m-d' );
		$this->assertSame( 'Paused: WordPress AI cannot translate right now. SiteChorus tries again ' . ( $today ? '' : 'tomorrow ' ) . 'at ' . wp_date( 'H:i', $soon ) . ' and goes on by itself when WordPress AI works again. Nothing waiting was charged.', $this->job( $run )['paused']['sentence'] );
	}
}
