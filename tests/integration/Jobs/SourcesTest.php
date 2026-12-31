<?php
/**
 * Translation sources: readiness, settings, tests and WordPress AI's calls.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\JobsTestCase;
use WP_Error;

final class SourcesTest extends JobsTestCase {

	public function test_reads_report_local_facts_and_stored_checks_without_contacting_a_provider(): void {
		$sources = $this->data( $this->api( 'GET', '/sources' ) )['items'];

		$this->assertSame( array( 'manual', 'agent', 'wordpress-ai', 'deepl', 'unspar' ), array_column( $sources, 'id' ) );
		$this->assertSame( array( 'By hand', 'Coding agent', 'WordPress AI', 'DeepL', 'UnSpar' ), array_column( $sources, 'label' ) );
		$this->assertSame( array( true, true, null, false, false ), array_column( $sources, 'ready' ) );
		$this->assertSame( 'no_key', $sources[3]['reason'] );
		$this->assertSame( 'characters', $sources[3]['unit'] );
		$this->assertFalse( $sources[3]['key']['saved'] );
		$this->assertSame( 'not_connected', $sources[4]['reason'] );
		$this->assertSame( 'credits', $sources[4]['unit'] );
		$this->assertNull( $sources[4]['connection'] );
		$this->assertSame( 'not_checked', $sources[2]['reason'] );
		$this->assertTrue( $sources[2]['paid'] );
		$this->assertSame( 'words', $sources[2]['unit'] );
		$this->assertFalse( $sources[1]['runnable'] );
		$this->assertNull( $sources[0]['usage'] );
		$this->assertSame( gmdate( 'Y-m' ), $sources[2]['usage']['month'] );

		$discovery = $this->data( $this->api( 'GET', '/' ) );
		$this->assertTrue( $discovery['features']['jobs'] );
		$this->assertSame(
			array(
				array(
					'id'     => 'manual',
					'ready'  => true,
					'reason' => null,
				),
				array(
					'id'     => 'agent',
					'ready'  => true,
					'reason' => null,
				),
				array(
					'id'     => 'wordpress-ai',
					'ready'  => null,
					'reason' => 'not_checked',
				),
				array(
					'id'     => 'deepl',
					'ready'  => false,
					'reason' => 'no_key',
				),
				array(
					'id'     => 'unspar',
					'ready'  => false,
					'reason' => 'not_connected',
				),
			),
			$discovery['features']['sources']
		);

		$this->assertSame( 0, $this->ai->checks, 'Reads never run the provider check.' );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_a_source_test_runs_the_real_check_and_stores_it(): void {
		$tested = $this->data( $this->api( 'POST', '/sources/wordpress-ai/test' ) );

		$this->assertTrue( $tested['ok'] );
		$this->assertTrue( $tested['source']['ready'] );
		$this->assertNotNull( $tested['source']['checked_at'] );
		$this->assertSame( 1, $this->ai->checks );
		$this->assertCount( 1, $this->ai->calls, 'The test sends a tiny prompt.' );

		// Later reads report the stored check.
		$this->assertTrue( $this->data( $this->api( 'GET', '/sources' ) )['items'][2]['ready'] );
		$this->assertSame( 1, $this->ai->checks );

		// Without a provider for text the check fails and is stored.
		$this->ai->text_generation = false;
		$failed                    = $this->data( $this->api( 'POST', '/sources/wordpress-ai/test' ) );
		$this->assertFalse( $failed['ok'] );
		$this->assertSame( 'no_ai_provider', $failed['source']['reason'] );
		$this->assertSame( 'no_ai_provider', $this->data( $this->api( 'GET', '/' ) )['features']['sources'][2]['reason'] );

		// A start refuses a source that is not ready, with its next step.
		$refused = $this->api(
			'POST',
			'/jobs',
			array( 'dry_run' => true ),
			array(
				'selection' => array( 'ids' => array( $this->format_post( 'blocks-post.html' ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$error   = $this->assert_error( $refused, 409, 'sitechorus_source_unavailable' );
		$this->assertSame( 'no_ai_provider', $error['data']['details']['reason'] );
		$this->assertStringContainsString( 'AI provider', $error['data']['next_step']['text'] );

		$this->assertSame( 'test_source', $this->data( $this->api( 'POST', '/sources/manual/test' ) )['action'] );
		$this->assertTrue( $this->data( $this->api( 'POST', '/sources/manual/test' ) )['ok'] );
	}

	public function test_wordpress_before_7_and_disabled_ai_are_reported_locally(): void {
		$this->ai->available = false;
		$this->ai->version   = '6.9.11';
		$this->assertSame( array( false, 'needs_wordpress_7' ), array( $this->data( $this->api( 'GET', '/sources' ) )['items'][2]['ready'], $this->data( $this->api( 'GET', '/sources' ) )['items'][2]['reason'] ) );

		// WordPress 7.0 or later without the AI client: updating WordPress would not help.
		$this->ai->version = '7.1.4';
		$source            = $this->data( $this->api( 'GET', '/sources' ) )['items'][2];
		$this->assertSame( array( false, 'ai_unavailable', 'WordPress AI is not available on this site.' ), array( $source['ready'], $source['reason'], $source['next_step'] ) );
		$this->ai->version = null;

		$this->ai->available = true;
		$this->ai->enabled   = false;
		$this->assertSame( 'ai_disabled', $this->data( $this->api( 'GET', '/sources' ) )['items'][2]['reason'] );
		$this->assertSame( 0, $this->ai->checks );

		// The real client on this WordPress.
		$real    = ( new WordPressAiSource( null ) )->is_ready();
		$missing = version_compare( (string) get_bloginfo( 'version' ), '7.0', '<' ) ? 'needs_wordpress_7' : 'ai_unavailable';
		$this->assertSame( function_exists( 'wp_ai_client_prompt' ) ? 'not_checked' : $missing, $real->reason );
	}

	public function test_the_agent_cannot_run_and_says_how_to_translate_instead(): void {
		$post    = $this->format_post( 'blocks-post.html' );
		$refused = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'agent',
			)
		);
		$error   = $this->assert_error( $refused, 409, 'sitechorus_source_not_runnable' );

		$this->assertSame( 'Fetch the parts with "sitechorus segments get ' . $post . ' --edition de --json", translate them and send them back.', $error['data']['next_step']['text'] );

		// One post: the route names the post and the language, so the next step has the route too.
		$single = $this->api(
			'POST',
			'/content/post/' . $post . '/translations',
			array(),
			array(
				'edition' => 'de',
				'method'  => 'translate',
				'source'  => 'agent',
			)
		);
		$this->assertSame( '/content/post/' . $post . '/segments?edition=de', $this->assert_error( $single, 409, 'sitechorus_source_not_runnable' )['data']['next_step']['api']['path'] );
		$this->assert_error(
			$this->api(
				'POST',
				'/jobs',
				array(),
				array(
					'selection' => array( 'ids' => array( $post ) ),
					'editions'  => array( 'de' ),
					'source'    => 'babelfish',
				)
			),
			404,
			'sitechorus_source_not_found'
		);
	}

	public function test_an_invalid_third_party_source_is_skipped_and_logged(): void {
		$log = (string) tempnam( sys_get_temp_dir(), 'sitechorus-log' );
		$old = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Captures the log line this test checks, then restores it.

		$broken = static function ( array $sources ): array {
			$sources['not-a-source'] = new \stdClass();
			$sources['Bad ID']       = $sources['manual'];

			return $sources;
		};
		add_filter( 'sitechorus_sources', $broken, 20 );

		$ids = array_column( $this->data( $this->api( 'GET', '/sources' ) )['items'], 'id' );

		remove_filter( 'sitechorus_sources', $broken, 20 );
		ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the log.
		$logged = (string) file_get_contents( $log );
		unlink( $log );

		$this->assertSame( array( 'manual', 'agent', 'wordpress-ai', 'deepl', 'unspar' ), $ids );
		$this->assertStringContainsString( 'not-a-source', $logged );
		$this->assertStringContainsString( 'Bad ID', $logged );
	}

	public function test_only_paid_sources_take_a_monthly_cap(): void {
		$dry = $this->data(
			$this->api(
				'PATCH',
				'/sources/wordpress-ai',
				array(),
				array(
					'monthly_cap' => 50000,
					'dry_run'     => true,
				)
			)
		);
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( 50000, $dry['source']['usage']['cap'] );
		$this->assertNull( $this->data( $this->api( 'GET', '/sources' ) )['items'][2]['usage']['cap'], 'A dry run changes nothing.' );

		$this->assertSame( 50000, $this->data( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => 50000 ) ) )['source']['usage']['cap'] );
		$this->assertSame( array( 'wordpress-ai' => array( 'monthly_cap' => 50000 ) ), $this->data( $this->api( 'GET', '/settings' ) )['sources'] );

		$this->assert_error( $this->api( 'PATCH', '/sources/manual', array(), array( 'monthly_cap' => 10 ) ), 400, 'sitechorus_invalid_setting' );
		$this->assert_error( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => -1 ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'sources' => array() ) ), 400, 'sitechorus_invalid_setting' );
		$this->assert_error( $this->api( 'PATCH', '/sources/unknown', array(), array( 'monthly_cap' => 1 ) ), 404, 'sitechorus_source_not_found' );

		$activity = $this->data( $this->api( 'GET', '/activity' ) )['items'][0];
		$this->assertSame( 'source_changed', $activity['action'] );
	}

	public function test_the_answer_of_each_failure_says_whether_it_was_charged(): void {
		$cases = array(
			'http error'      => array( new WP_Error( 'prompt_client_error', 'Bad request', array( 'status' => 400 ) ), 'sitechorus_source_failed', SourceFailure::CHARGED_NO, false ),
			'rate limit'      => array( new WP_Error( 'prompt_client_error', 'Too many', array( 'status' => 429 ) ), 'sitechorus_rate_limited', SourceFailure::CHARGED_NO, true ),
			'unavailable'     => array( new WP_Error( 'prompt_upstream_server_error', 'Unavailable', array( 'status' => 503 ) ), 'sitechorus_source_failed', SourceFailure::CHARGED_NO, true ),
			'server error'    => array( new WP_Error( 'prompt_upstream_server_error', 'Oops', array( 'status' => 500 ) ), 'sitechorus_source_failed', SourceFailure::CHARGED_NO, false ),
			'timeout'         => array( new WP_Error( 'prompt_network_error', 'Network error: cURL error 28: Operation timed out after 60001 milliseconds', array( 'status' => 503 ) ), 'sitechorus_outcome_unclear', SourceFailure::CHARGED_UNCLEAR, false ),
			'no connection'   => array( new WP_Error( 'prompt_network_error', 'Network error: cURL error 7: Failed to connect to api.example.test port 443', array( 'status' => 503 ) ), 'sitechorus_source_failed', SourceFailure::CHARGED_NO, true ),
			'gateway timeout' => array( new WP_Error( 'prompt_upstream_server_error', 'Gateway timeout', array( 'status' => 504 ) ), 'sitechorus_outcome_unclear', SourceFailure::CHARGED_UNCLEAR, false ),
			'cut off'         => array( new WP_Error( 'prompt_token_limit_reached', 'Limit', array( 'status' => 400 ) ), 'sitechorus_invalid_answer', SourceFailure::CHARGED_YES, false ),
			'prevented'       => array( new WP_Error( 'prompt_prevented', 'Prevented', array( 'status' => 503 ) ), 'sitechorus_source_unavailable', SourceFailure::CHARGED_NO, false ),
			'unknown'         => array( new WP_Error( 'prompt_builder_error', 'Something', array( 'status' => 500 ) ), 'sitechorus_outcome_unclear', SourceFailure::CHARGED_UNCLEAR, false ),
		);

		foreach ( $cases as $name => $failure_case ) {
			$failure = WordPressAiSource::failure( $failure_case[0] );

			$this->assertSame( array( $failure_case[1], $failure_case[2], $failure_case[3] ), array( $failure->error_code, $failure->charged, $failure->retryable ), $name );
			$this->assertStringNotContainsString( 'api.example.test', $failure->getMessage(), 'The provider\'s raw message stays out of the sentence.' );
		}
	}

	public function test_a_refusal_and_a_provider_that_did_not_answer_share_one_code_and_differ_in_their_reason(): void {
		$cases = array(
			'http error'    => array( new WP_Error( 'prompt_client_error', 'Invalid API key sk-123', array( 'status' => 401 ) ), SourceFailure::REASON_REFUSED ),
			'bad argument'  => array( new WP_Error( 'prompt_invalid_argument', 'Model gpt-x does not exist', array( 'status' => 400 ) ), SourceFailure::REASON_REFUSED ),
			'unavailable'   => array( new WP_Error( 'prompt_upstream_server_error', 'Unavailable', array( 'status' => 503 ) ), SourceFailure::REASON_NO_ANSWER ),
			'server error'  => array( new WP_Error( 'prompt_upstream_server_error', 'Oops', array( 'status' => 500 ) ), SourceFailure::REASON_NO_ANSWER ),
			'no connection' => array( new WP_Error( 'prompt_network_error', 'Network error: cURL error 7: Failed to connect to api.example.test port 443', array( 'status' => 503 ) ), SourceFailure::REASON_NO_ANSWER ),
		);

		foreach ( $cases as $name => $failure_case ) {
			$failure = WordPressAiSource::failure( $failure_case[0] );

			$this->assertSame( 'sitechorus_source_failed', $failure->error_code, $name );
			$this->assertSame( $failure_case[1], $failure->reason(), $name );
			$this->assertSame( $failure_case[1], $failure->details['reason'], $name );
			$this->assertStringNotContainsString( $failure_case[0]->get_error_message(), $failure->getMessage() . (string) wp_json_encode( $failure->details ), 'The provider\'s text stays out.' );
		}

		$this->assertSame( '', WordPressAiSource::failure( new WP_Error( 'prompt_client_error', 'Too many', array( 'status' => 429 ) ) )->reason(), 'Only sitechorus_source_failed carries a reason.' );
	}

	public function test_unusable_answers_are_charged_and_good_parts_are_kept(): void {
		$batch = $this->batch( $this->format_post( 'blocks-post.html' ) );

		try {
			WordPressAiSource::read_answer( $batch, 'Sure! Here you go.' );
			$this->fail( 'A malformed answer is a failure.' );
		} catch ( SourceFailure $failure ) {
			$this->assertSame( array( 'sitechorus_invalid_answer', SourceFailure::CHARGED_YES ), array( $failure->error_code, $failure->charged ) );
		}

		$this->ai->queue = array( 'drop_placeholders' );
		$submission      = ( new WordPressAiSource( $this->ai ) )->submit( $batch );
		$problems        = array_column( $submission->rejected, 'code', 'key' );

		$this->assertNotSame( array(), $problems );
		$this->assertSame( array( 'sitechorus_placeholder_mismatch' ), array_values( array_unique( $problems ) ) );
		$this->assertCount( count( $batch->keys() ) - count( $problems ), $submission->texts, 'The parts without markers are usable.' );
	}

	public function test_a_call_carries_the_glossary_notes_and_context_and_asks_for_json(): void {
		$this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'glossary'          => array(
					array(
						'term'         => 'watering can',
						'translations' => array( 'de' => 'Gießkanne' ),
						'note'         => 'Garden tool.',
					),
				),
				'translation_notes' => array(
					'de' => array(
						'form_of_address' => 'informal',
						'instructions'    => 'Keep it short.',
					),
				),
			)
		);

		$batch = $this->batch( $this->format_post( 'blocks-post.html' ) );
		( new WordPressAiSource( $this->ai ) )->submit( $batch );

		$call   = $this->ai->calls[0];
		$prompt = json_decode( $call['prompt'], true );

		$this->assertStringContainsString( '"watering can" → "Gießkanne" (Garden tool.)', $call['instructions'] );
		$lines = $batch->document['notes']['lines'];

		$this->assertSame( TranslationNotes::lines( ( new SettingsStore() )->get()->translation_note( 'de' ), ( new EditionRegistry() )->get( 'de' ) ), $lines, 'The batch carries the lines of German\'s notes.' );
		$this->assertSame( 'Address the reader in the informal form.', $lines[0] );
		$this->assertSame( 'Instructions from the site: Keep it short.', end( $lines ) );
		$this->assertContains( 'Write numbers, dates and times the way readers of the target language write them.', $lines );
		$this->assertStringContainsString( "\nTranslate meaning and tone for readers of the target language. Add nothing that the site's notes below do not ask for.\n" . implode( "\n", $lines ) . "\nAlways translate these terms this way:\n", $call['instructions'], 'The prompt carries the batch\'s lines as they are, after the sentence that lets them ask for hints and converted values.' );
		$this->assertStringNotContainsString( 'Do not add explanations', $call['instructions'] );
		$this->assertStringNotContainsString( 'Address readers informally in German', $call['instructions'], 'The sentence for people is never sent.' );
		$this->assertStringContainsString( 'JSON object', $call['instructions'] );
		$this->assertStringContainsString( '"de"', $call['instructions'] );
		$this->assertSame( 'Watering tomatoes', $prompt['page']['title'] );
		$this->assertSame( $batch->keys(), array_column( $prompt['parts'], 'key' ) );
		$this->assertArrayHasKey( 'after', $prompt['parts'][0] );
		$this->assertSame( 60, $call['timeout'] );
	}

	public function test_runs_record_counts_but_never_texts(): void {
		global $wpdb;

		$job_id = $this->start_ai( array( $this->format_post( 'blocks-post.html' ) ) );
		$this->work( $job_id );

		$activity = (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . 'sitechorus_activity' ), ARRAY_A ) );

		$this->assertStringContainsString( 'run_started', $activity );
		$this->assertStringContainsString( 'run_finished', $activity );
		$this->assertStringNotContainsString( 'watering can', strtolower( $activity ) );
		$this->assertStringNotContainsString( 'DE ', $activity );
		$this->assertSame( array(), HttpRecorder::urls(), 'Runs reach the provider only through the AI client.' );
	}

	/**
	 * Every part of a post as a batch for German.
	 *
	 * @param int $post_id Post.
	 * @return TranslationBatch
	 */
	private function batch( int $post_id ): TranslationBatch {
		$segmented = ( new PostSegmenter() )->segment( get_post( $post_id ), false );
		$document  = ( new SegmentBatch() )->for_post( get_post( $post_id ), 'de', false );

		return TranslationBatch::of( $document, $segmented->segments() );
	}
}
