<?php
/**
 * Plugin Name: SiteChorus lab: WordPress AI without a provider
 * Description: Backs the WordPress AI translation source with the fake AI client of the tests, so runs can be tried on a lab site without any key or provider. Installed on the formats, SEO and browser labs, with SiteChorus linked from the repository.
 *
 * Two lab options steer it, for the browser tests and screenshots:
 * `sitechorus_lab_fake_ai_queue` (a list of the fake client's answers, such
 * as `["http_error"]`, used up one per call across requests) and
 * `sitechorus_lab_fake_ai_unavailable` (WordPress without the AI client, as
 * before 7.0). A third, `sitechorus_lab_hold_runs`, keeps Action Scheduler
 * from working queued actions in web requests (WP-Cron and its async
 * runner), so a test sees a run wait until it works the queue with WP-CLI.
 *
 * @package SiteChorus\Tools
 */

add_filter(
	'sitechorus_sources',
	static function ( array $sources ): array {
		$fake = WP_PLUGIN_DIR . '/sitechorus/tests/Support/FakeAiClient.php';

		if ( ! class_exists( \SiteChorus\Sources\WordPressAiSource::class ) || ! is_readable( $fake ) ) {
			return $sources;
		}

		require_once $fake;

		// One client per request, so the answers queued for it are used up once.
		static $client = null;

		if ( null === $client ) {
			$client            = new \SiteChorus\Tests\Support\FakeAiClient();
			$client->available = ! get_option( 'sitechorus_lab_fake_ai_unavailable' );
			$queue             = get_option( 'sitechorus_lab_fake_ai_queue', array() );

			if ( is_array( $queue ) && array() !== $queue ) {
				$client->queue = array_values( array_map( 'strval', $queue ) );

				// Keep what this request did not use for the next one.
				add_action(
					'shutdown',
					static function () use ( $client ): void {
						update_option( 'sitechorus_lab_fake_ai_queue', $client->queue, false );
					}
				);
			}
		}

		$sources['wordpress-ai'] = new \SiteChorus\Sources\WordPressAiSource( $client );

		return $sources;
	}
);

add_filter(
	'action_scheduler_queue_runner_concurrent_batches',
	static function ( $batches ) {
		return ( ! defined( 'WP_CLI' ) || ! WP_CLI ) && get_option( 'sitechorus_lab_hold_runs' ) ? 0 : $batches;
	}
);
