<?php
/**
 * The fake UnSpar's translation jobs: estimates, submissions, replays, runs, settlement and cancelling.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sources;

use SiteChorus\Tests\Support\UnSparTestCase;

/**
 * Drives the fake directly over the WordPress HTTP API, so it is tested on
 * its own, without the plugin's UnSpar source. The base test case checks
 * every answer against UnSpar's OpenAPI document.
 */
final class FakeUnSparJobsTest extends UnSparTestCase {

	private string $key;

	private string $site;

	public function set_up(): void {
		parent::set_up();

		$this->key  = $this->unspar->add_key();
		$this->site = $this->register_site( 'https://birkenhof-gartenbau.de' );
	}

	public function test_an_estimate_prices_billable_words_after_the_free_words_and_offers_a_purchase(): void {
		$this->unspar->set_balance( 1, 3200 );

		$body = $this->body(
			array(
				self::batch(
					'post-7',
					array(
						self::segment( 'title', self::text( 'a', 4000 ) ),
						self::segment( 'body', self::text( 'b', 5000 ) ),
						self::segment( 'own', 'A <1>correction</1> by Lena', array( 'locked' => true ) ),
					)
				),
			)
		);

		$estimate = $this->estimate( $body );

		$this->assertMatchesRegularExpression( '/^est_/', $estimate['estimate_id'] );
		$this->assertSame( $this->site, $estimate['connected_site_id'] );
		$this->assertSame( 'economy', $estimate['quality'], 'The site default.' );
		$this->assertSame( 3, $estimate['segments'] );
		$this->assertSame( 1, $estimate['locked_segments'] );
		$this->assertSame( 0, $estimate['memory_hits'] );
		$this->assertSame( 0, $estimate['duplicate_segments'] );
		$this->assertSame( 9004, $estimate['source_words'], 'Placeholder tags are not words.' );
		$this->assertSame( 9000, $estimate['billable_words'] );
		$this->assertSame( 5, $estimate['credits'], '9,000 words at 1 per 2,000, rounded up.' );
		$this->assertSame( 3200, $estimate['allowance_words_applied'] );
		$this->assertSame( 3, $estimate['credits_after_allowance'], '5,800 words, rounded up.' );
		$this->assertSame( 2, $estimate['credits_missing'] );
		$this->assertSame(
			array(
				'credits'   => 1,
				'per_words' => 2000,
			),
			$estimate['rate']
		);
		$this->assertSame(
			array(
				'url'               => 'https://app.unspar.com/credits/purchase?team=team_01&site=' . $this->site . '&credits=2',
				'suggested_credits' => 2,
			),
			$estimate['purchase']
		);
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, strtotime( $estimate['expires_at'] ), 5 );

		$this->assertSame( 1, $this->unspar->team()['credits'], 'An estimate reserves nothing.' );
		$this->assertSame( 3200, $this->unspar->team()['words_left'] );
		$this->assertSame( 3, $this->unspar->estimates()[ $estimate['estimate_id'] ]['credits_after_allowance'] );

		$standard = $this->estimate( array( 'quality' => 'standard' ) + $body );

		$this->assertSame( 'standard', $standard['quality'] );
		$this->assertSame( 9, $standard['credits'] );
		$this->assertSame( 0, $standard['allowance_words_applied'], 'The free words are for economy only.' );
		$this->assertSame( 9, $standard['credits_after_allowance'] );
		$this->assertSame( 8, $standard['credits_missing'] );

		$this->unspar->set_balance( 3 );
		$covered = $this->estimate( $body );

		$this->assertSame( 0, $covered['credits_missing'] );
		$this->assertArrayNotHasKey( 'purchase', $covered );

		$this->unspar->set_rate( 'economy', 1, 1000 );
		$this->assertSame( 6, $this->estimate( $body )['credits_after_allowance'], 'The rate can be changed.' );
	}

	public function test_memory_makes_a_second_estimate_free_repeats_and_locked_segments_are_free(): void {
		$body = $this->body(
			array(
				self::batch(
					'post-7',
					array(
						self::segment( 'title', 'Hello <1>world</1>, friends' ),
						self::segment( 'heading', 'Hello <1>world</1>, friends' ),
						self::segment( 'own', 'Kept', array( 'locked' => true ) ),
					)
				),
				self::batch( 'post-7', array( self::segment( 'title', 'Hello <1>world</1>, friends' ) ), 'fr' ),
			)
		);

		$first = $this->estimate( $body );

		$this->assertSame( 4, $first['segments'] );
		$this->assertSame( 1, $first['duplicate_segments'], 'The heading repeats the title.' );
		$this->assertSame( 1, $first['locked_segments'] );
		$this->assertSame( 6, $first['billable_words'], 'The French title is another translation.' );

		$job = $this->submit( $body );
		$this->unspar->finish_jobs();
		$done = $this->poll( $job['id'] );

		$this->assertSame( 'completed', $done['status'] );
		$this->assertSame(
			array(
				'key'         => 'title',
				'hash'        => 'h-title',
				'status'      => 'translated',
				'text'        => '[German] Hello <1>world</1>, friends',
				'from_memory' => false,
				'warning'     => null,
			),
			$done['batches'][0]['segments'][0]
		);
		$this->assertSame( '[German] Hello <1>world</1>, friends', $done['batches'][0]['segments'][1]['text'], 'The repeat shares the translation.' );
		$this->assertSame(
			array(
				'key'    => 'own',
				'hash'   => 'h-own',
				'status' => 'skipped',
				'reason' => 'locked',
			),
			$done['batches'][0]['segments'][2]
		);
		$this->assertSame( '[French] Hello <1>world</1>, friends', $done['batches'][1]['segments'][0]['text'] );

		$again = $this->estimate( $body );

		$this->assertSame( 3, $again['memory_hits'] );
		$this->assertSame( 0, $again['duplicate_segments'] );
		$this->assertSame( 0, $again['billable_words'] );
		$this->assertSame( 0, $again['credits'] );

		// Neither the batch ID nor the plugin's hash is part of the memory.
		$renamed = $this->body(
			array(
				self::batch( 'post-99', array( self::segment( 'other', 'Hello <1>world</1>, friends', array( 'hash' => 'new' ) ) ) ),
			)
		);
		$this->assertSame( 1, $this->estimate( $renamed )['memory_hits'] );

		// Everything that shapes the translation is.
		foreach (
			array(
				array( 'context' => array( 'before' => 'Intro' ) ),
				array( 'context' => array( 'max_length' => 40 ) ),
				array( 'existing_translation' => 'Hallo Welt' ),
			) as $extra
		) {
			$changed = $this->body( array( self::batch( 'post-7', array( self::segment( 'title', 'Hello <1>world</1>, friends', $extra ) ) ) ) );
			$this->assertSame( 0, $this->estimate( $changed )['memory_hits'], (string) wp_json_encode( $extra ) );
		}

		$noted = $this->body( array( self::batch( 'post-7', array( self::segment( 'title', 'Hello <1>world</1>, friends' ) ), 'de', array( 'notes' => 'Formal address.' ) ) ) );
		$this->assertSame( 0, $this->estimate( $noted )['memory_hits'] );

		$glossary = $this->body(
			array(
				self::batch(
					'post-7',
					array( self::segment( 'title', 'Hello <1>world</1>, friends' ) ),
					'de',
					array(
						'glossary' => array(
							array(
								'source' => 'world',
								'target' => 'Welt',
							),
						),
					)
				),
			)
		);
		$this->assertSame( 0, $this->estimate( $glossary )['memory_hits'] );

		$austrian = $this->body( array( self::batch( 'post-7', array( self::segment( 'title', 'Hello <1>world</1>, friends' ) ), 'de-at' ) ) );
		$this->assertSame( 0, $this->estimate( $austrian )['memory_hits'], 'The full tag counts.' );

		$standard = $this->estimate( array( 'quality' => 'standard' ) + $body );
		$this->assertSame( 0, $standard['memory_hits'], 'An economy translation does not serve a standard job.' );
		$this->assertSame( 1, $standard['duplicate_segments'] );

		// A job of memory hits and locked segments is done at once and reserves nothing.
		$credits = $this->unspar->team()['credits'];
		$free    = $this->submit( $body );

		$this->assertSame( 'completed', $free['status'] );
		$this->assertSame( 0, $free['credits']['reserved'] );
		$this->assertSame( 0, $free['credits']['charged'] );
		$this->assertTrue( $free['credits']['settled'] );
		$this->assertTrue( $free['batches'][0]['segments'][0]['from_memory'] );
		$this->assertSame( '[German] Hello <1>world</1>, friends', $free['batches'][0]['segments'][1]['text'] );
		$this->assertSame( $credits, $this->unspar->team()['credits'] );
	}

	public function test_requests_are_checked_before_anything_is_priced(): void {
		$ok = static fn ( array $extra = array() ): array => self::segment( 'title', 'Hello', $extra );

		$unsupported = $this->refused( $this->body( array( self::batch( 'post-7', array( $ok() ), 'ja' ) ) ), 422, 'unsupported_language' );
		$this->assertStringContainsString( 'en, de, es, fr, it, nl, pt, pl', $unsupported['details']['batches.0.target_language'][0] );
		$this->assertSame( 200, $this->call( 'POST', '/translation-jobs/estimate', $this->body( array( self::batch( 'post-7', array( $ok() ), 'pt-BR' ) ) ) )['status'] );

		$cases = array(
			array( 'batches.0.segments.0.text', array( self::batch( 'post-7', array( self::segment( 'a', 'An <1>open tag' ) ) ) ) ),
			array( 'batches.0.segments.1.text', array( self::batch( 'post-7', array( $ok(), self::segment( 'b', '<1>crossed <2>tags</1></2>' ) ) ) ) ),
			array( 'batches.0.segments.2.text', array( self::batch( 'post-7', array( $ok(), self::segment( 'b', 'B' ), self::segment( 'c', 'Twice <1/> and <1/>' ) ) ) ) ),
			array( 'batches.0.segments.0.text', array( self::batch( 'post-7', array( self::segment( 'a', ' <1></1> ' ) ) ) ) ),
			array( 'batches.0.segments.0.text', array( self::batch( 'post-7', array( self::segment( 'a', str_repeat( 'x', 20001 ) ) ) ) ) ),
			array( 'batches.0.segments.1.key', array( self::batch( 'post-7', array( $ok(), $ok() ) ) ) ),
			array( 'batches.1.batch_id', array( self::batch( 'post-7', array( $ok() ) ), self::batch( 'post-7', array( $ok() ) ) ) ),
			array( 'batches.0.target_language', array( self::batch( 'post-7', array( $ok() ), 'en' ) ) ),
			array( 'batches.0.segments.0.existing_translation', array( self::batch( 'post-7', array( $ok( array( 'existing_translation' => str_repeat( 'x', 20001 ) ) ) ) ) ) ),
			array( 'batches.0.segments.0.context.before', array( self::batch( 'post-7', array( $ok( array( 'context' => array( 'before' => str_repeat( 'x', 4001 ) ) ) ) ) ) ) ),
			array( 'batches.0.segments.0.context.after', array( self::batch( 'post-7', array( $ok( array( 'context' => array( 'after' => str_repeat( 'x', 4001 ) ) ) ) ) ) ) ),
			array( 'batches.0.notes', array( self::batch( 'post-7', array( $ok() ), 'de', array( 'notes' => str_repeat( 'x', 2001 ) ) ) ) ),
			array(
				'batches.0.glossary',
				array(
					self::batch(
						'post-7',
						array( $ok() ),
						'de',
						array(
							'glossary' => array_fill(
								0,
								201,
								array(
									'source' => 'a',
									'target' => 'b',
								)
							),
						)
					),
				),
			),
			array( 'batches', array_map( static fn ( int $n ): array => self::batch( "post-{$n}", array( self::segment( 'title', 'Hello' ) ) ), range( 1, 201 ) ) ),
		);

		foreach ( $cases as $case ) {
			$error = $this->refused( $this->body( $case[1] ), 422, 'validation_failed' );
			$this->assertArrayHasKey( $case[0], $error['details'], (string) wp_json_encode( $error ) );
		}

		// The same post in two languages is fine.
		$this->assertSame( 200, $this->call( 'POST', '/translation-jobs/estimate', $this->body( array( self::batch( 'post-7', array( $ok() ) ), self::batch( 'post-7', array( $ok() ), 'fr' ) ) ) )['status'] );

		$segments = array_map( static fn ( int $n ): array => self::segment( "s{$n}", "Text {$n}" ), range( 1, 5001 ) );
		$error    = $this->refused( $this->body( array( self::batch( 'post-1', array_slice( $segments, 0, 2500 ) ), self::batch( 'post-2', array_slice( $segments, 2500 ) ) ) ), 422, 'validation_failed' );
		$this->assertStringContainsString( '5001 segments', $error['details']['batches'][0] );

		$long  = array_map( static fn ( int $n ): array => self::segment( "s{$n}", self::text( chr( 97 + $n ), 10000 ) ), range( 0, 24 ) );
		$error = $this->refused( $this->body( array( self::batch( 'post-1', array_merge( $long, array( self::segment( 'one', 'More' ) ) ) ) ) ), 422, 'validation_failed' );
		$this->assertStringContainsString( '250001 source words', $error['details']['batches'][0] );

		$this->refused( array( 'batches' => array( self::batch( 'post-7', array( $ok() ) ) ) ), 422, 'validation_failed' );
		$this->refused( array( 'connected_site_id' => 'site_unknown' ) + $this->body( array( self::batch( 'post-7', array( $ok() ) ) ) ), 404, 'resource_not_found' );

		$gone = $this->register_site( 'https://alt.birkenhof-gartenbau.de' );
		$this->assertSame( 200, $this->call( 'DELETE', '/connected-sites/' . $gone )['status'] );
		$this->refused( array( 'connected_site_id' => $gone ) + $this->body( array( self::batch( 'post-7', array( $ok() ) ) ) ), 409, 'connected_site_disconnected' );

		$read_only = $this->unspar->add_key( 'read_only' );
		$this->assertSame( 403, $this->call( 'POST', '/translation-jobs/estimate', $this->body( array( self::batch( 'post-7', array( $ok() ) ) ) ), array(), $read_only )['status'] );

		$this->assertCount( 2, $this->unspar->estimates(), 'Only the two accepted requests were priced.' );
	}

	public function test_a_submission_naming_an_estimate_is_refused_when_it_expired_does_not_match_or_would_cost_more(): void {
		$body     = $this->body( array( self::batch( 'post-7', array( self::segment( 'body', self::text( 'a', 5000 ) ) ) ) ) );
		$estimate = $this->estimate( $body );
		$job      = $this->submit( array( 'estimate_id' => $estimate['estimate_id'] ) + $body );

		$this->assertSame( $estimate['estimate_id'], $job['estimate_id'] );
		$this->assertSame( 1, $estimate['credits_after_allowance'], '1,800 words after 3,200 free ones.' );
		$this->assertSame( 1, $job['credits']['reserved'] );
		$this->assertSame( 3200, $job['allowance']['words_held'] );

		// A smaller allowance that leaves the rounded credits unchanged is accepted.
		$this->unspar->set_balance( 25, 3200 );
		$estimate = $this->estimate( $body );
		$this->unspar->set_balance( 25, 3100 );
		$job = $this->submit( array( 'estimate_id' => $estimate['estimate_id'] ) + $body );

		$this->assertSame( 1, $job['credits']['reserved'] );
		$this->assertSame( 3100, $job['allowance']['words_held'] );

		$this->unspar->set_balance( 25, 3200 );
		$estimate = $this->estimate( $body );
		$other    = $this->body( array( self::batch( 'post-7', array( self::segment( 'body', self::text( 'b', 5000 ) ) ) ) ) );
		$refusals = array(
			array( 'estimate_mismatch', array( 'estimate_id' => $estimate['estimate_id'] ) + $other ),
			array( 'estimate_mismatch', array( 'estimate_id' => $estimate['estimate_id'] ) + $body + array( 'quality' => 'standard' ) ),
			array( 'estimate_mismatch', array( 'estimate_id' => 'est_unknown' ) + $body ),
		);

		foreach ( $refusals as $refusal ) {
			$this->assertSame( $refusal[0], $this->refused_submission( $refusal[1], 409 ) );
			$this->assertSame( 25, $this->unspar->team()['credits'], 'A refused submission holds nothing.' );
			$this->assertSame( 3200, $this->unspar->team()['words_left'] );
		}

		// Fewer free words now: 3 credits instead of 1.
		$this->unspar->set_balance( 25, 0 );
		$this->assertSame( 'estimate_exceeded', $this->refused_submission( array( 'estimate_id' => $estimate['estimate_id'] ) + $body, 409 ) );
		$this->assertSame( 25, $this->unspar->team()['credits'] );

		// A higher rate now.
		$this->unspar->set_balance( 25, 3200 );
		$this->unspar->set_rate( 'economy', 1, 1000 );
		$this->assertSame( 'estimate_exceeded', $this->refused_submission( array( 'estimate_id' => $estimate['estimate_id'] ) + $body, 409 ) );
		$this->assertSame( 3200, $this->unspar->team()['words_left'] );
		$this->unspar->set_rate( 'economy', 1, 2000 );

		$this->unspar->expire_estimates();
		$this->assertSame( 'estimate_expired', $this->refused_submission( array( 'estimate_id' => $estimate['estimate_id'] ) + $body, 409 ) );

		$this->assertSame( 25, $this->unspar->team()['credits'] );
		$this->assertCount( 2, $this->unspar->jobs() );
	}

	public function test_too_few_credits_is_402_before_anything_is_queued_and_the_refusal_is_replayed(): void {
		$this->unspar->set_balance( 1, 0 );
		$body = $this->body( array( self::batch( 'post-7', array( self::segment( 'body', self::text( 'a', 2500 ) ) ) ) ) );

		$answer = $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => 'submit-1' ) );

		$this->assertSame( 402, $answer['status'] );
		$this->assertSame( 'insufficient_credits', $answer['body']['error']['code'] );
		$this->assertSame(
			array(
				'required_credits'  => 2,
				'available_credits' => 1,
			),
			$answer['body']['error']['details']
		);
		$this->assertSame( array(), $this->unspar->jobs() );
		$this->assertSame( 1, $this->unspar->team()['credits'] );

		// UnSpar keeps client errors for replay: after buying, the same key still answers 402.
		$this->unspar->add_credits( 25 );
		$again = $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => 'submit-1' ) );
		$this->assertSame( 402, $again['status'] );
		$this->assertSame( 'true', $again['replayed'] );
		$this->assertNotSame( $answer['body']['request_id'], $again['body']['request_id'] );

		$this->assertSame( 201, $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => 'submit-2' ) )['status'] );
	}

	public function test_a_replay_returns_the_first_job_and_reserves_once(): void {
		$body  = $this->body( array( self::batch( 'post-7', array( self::segment( 'body', self::text( 'a', 4000 ) ) ) ) ), array( 'quality' => 'standard' ) );
		$first = $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => 'job-1' ) );

		$this->assertSame( 201, $first['status'] );
		$this->assertSame( 4, $first['body']['data']['credits']['reserved'] );
		$this->assertSame( 21, $this->unspar->team()['credits'] );

		// The same body with its keys in another order is the same request.
		$replay = $this->call( 'POST', '/translation-jobs', array_reverse( $body, true ), array( 'Idempotency-Key' => 'job-1' ) );

		$this->assertSame( 201, $replay['status'] );
		$this->assertSame( $first['body'], $replay['body'] );
		$this->assertSame( 'true', $replay['replayed'] );
		$this->assertCount( 1, $this->unspar->jobs() );
		$this->assertSame( 21, $this->unspar->team()['credits'] );

		$conflict = $this->call( 'POST', '/translation-jobs', array( 'quality' => 'economy' ) + $body, array( 'Idempotency-Key' => 'job-1' ) );
		$this->assertSame( 409, $conflict['status'] );
		$this->assertSame( 'idempotency_conflict', $conflict['body']['error']['code'] );

		$missing = $this->call( 'POST', '/translation-jobs', $body );
		$this->assertSame( 422, $missing['status'] );
		$this->assertSame( 'validation_failed', $missing['body']['error']['code'] );
		$this->assertArrayHasKey( 'idempotency_key', $missing['body']['error']['details'] );

		$this->assertSame( 422, $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => 'with space' ) )['status'] );

		$this->unspar->expire_replays();
		$later = $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => 'job-1' ) );
		$this->assertSame( 201, $later['status'] );
		$this->assertNotSame( $first['body']['data']['id'], $later['body']['data']['id'], 'After 24 hours the key is new.' );
		$this->assertCount( 2, $this->unspar->jobs() );
	}

	public function test_a_replay_survives_a_token_refresh_and_a_connector_reaches_only_its_own_site(): void {
		$oauth = $this->connect_site_by_oauth( 'https://example.org' );
		$body  = array(
			'connected_site_id' => $oauth['site'],
			'batches'           => array( self::batch( 'post-7', array( self::segment( 'title', 'Hello' ) ) ) ),
		);
		$first = $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => 'job-1' ), $oauth['access'] );

		$this->assertSame( 201, $first['status'] );

		$access = $this->refresh( $oauth );
		$replay = $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => 'job-1' ), $access );

		$this->assertSame( $first['body'], $replay['body'] );
		$this->assertCount( 1, $this->unspar->jobs() );
		$this->assertSame( 200, $this->call( 'GET', '/translation-jobs/' . $first['body']['data']['id'], null, array(), $access )['status'] );

		// The key's own job of another site, and estimates for it, are not found for the connector.
		$theirs = $this->submit( $this->body( array( self::batch( 'post-7', array( self::segment( 'title', 'Hello' ) ) ) ) ) );

		$this->assertSame( 404, $this->call( 'GET', '/translation-jobs/' . $theirs['id'], null, array(), $access )['status'] );
		$this->assertSame( 404, $this->call( 'POST', '/translation-jobs/' . $theirs['id'] . '/cancel', null, array(), $access )['status'] );
		$this->assertSame( 404, $this->call( 'POST', '/translation-jobs/estimate', $this->body( array( self::batch( 'post-7', array( self::segment( 'title', 'Hello' ) ) ) ) ), array(), $access )['status'] );
		$this->assertSame( 200, $this->call( 'GET', '/translation-jobs/' . $first['body']['data']['id'] )['status'], 'A team key reads every job of the team.' );
	}

	public function test_batches_finish_in_order_one_per_read_or_by_time(): void {
		$this->unspar->script( array( 'batches_per_poll' => 1 ) );
		$job = $this->submit( $this->three_posts() );

		$this->assertSame( 'queued', $job['status'] );
		$this->assertNull( $job['started_at'] );
		$this->assertSame(
			array(
				'pending'    => 3,
				'translated' => 0,
				'skipped'    => 0,
				'error'      => 0,
			),
			$job['progress']
		);

		$read = $this->poll( $job['id'] );
		$this->assertSame( 'running', $read['status'] );
		$this->assertNotNull( $read['started_at'] );
		$this->assertSame( array( 'translated', 'pending', 'pending' ), $this->statuses( $read ) );

		$read = $this->poll( $job['id'] );
		$this->assertSame( array( 'translated', 'translated', 'pending' ), $this->statuses( $read ) );
		$this->assertFalse( $read['credits']['settled'] );

		$read = $this->poll( $job['id'] );
		$this->assertSame( 'completed', $read['status'] );
		$this->assertTrue( $read['credits']['settled'] );
		$this->assertNotNull( $read['finished_at'] );
		$this->assertSame( $read, $this->poll( $job['id'] ), 'A finished job stays as it is.' );

		$this->unspar->script(
			array(
				'batches_per_poll' => null,
				'batch_seconds'    => 10,
			)
		);
		$job = $this->submit( $this->three_posts( 'x' ) );

		$this->assertSame( 'queued', $this->poll( $job['id'] )['status'], 'Nothing is done before ten seconds.' );

		$this->unspar->state['jobs'][ $job['id'] ]['created'] -= 15;
		$this->assertSame( array( 'translated', 'pending', 'pending' ), $this->statuses( $this->poll( $job['id'] ) ) );

		$this->unspar->state['jobs'][ $job['id'] ]['created'] -= 20;
		$this->assertSame( 'completed', $this->poll( $job['id'] )['status'] );
	}

	public function test_a_stalled_job_never_moves_until_it_is_finished_by_hand(): void {
		$this->unspar->script( array( 'stall' => true ) );
		$job = $this->submit( $this->three_posts() );

		for ( $read = 0; $read < 3; $read++ ) {
			$this->assertSame( 'queued', $this->poll( $job['id'] )['status'] );
		}

		$this->unspar->finish_jobs();

		$this->assertSame( 'completed', $this->poll( $job['id'] )['status'] );
	}

	public function test_failed_segments_are_free_and_a_job_with_nothing_translated_fails(): void {
		$this->unspar->set_balance( 25, 0 );
		$this->unspar->fail_segment( '/^bad/', 'placeholder_mismatch' );

		$job = $this->submit(
			$this->body(
				array(
					self::batch(
						'post-7',
						array(
							self::segment( 'good', self::text( 'a', 2000 ) ),
							self::segment( 'bad-1', self::text( 'b', 2000 ) ),
							self::segment( 'repeat', self::text( 'b', 2000 ) ),
						)
					),
				)
			)
		);

		$this->assertSame( 2, $job['credits']['reserved'] );
		$this->assertSame( 23, $this->unspar->team()['credits'] );

		$this->unspar->finish_jobs();
		$done = $this->poll( $job['id'] );

		$this->assertSame( 'completed', $done['status'], 'One segment was translated.' );
		$this->assertSame(
			array(
				'key'    => 'bad-1',
				'hash'   => 'h-bad-1',
				'status' => 'error',
				'error'  => array(
					'code'    => 'placeholder_mismatch',
					'message' => 'The translation did not keep the placeholders, also after a retry.',
				),
			),
			$done['batches'][0]['segments'][1]
		);
		$this->assertSame( 'placeholder_mismatch', $done['batches'][0]['segments'][2]['error']['code'], 'The repeat shares the outcome.' );
		$this->assertSame( 1, $done['credits']['charged'] );
		$this->assertSame( 24, $this->unspar->team()['credits'], 'The rest is released.' );

		$this->unspar->fail_segment( '/./', 'provider_unavailable', 1 );
		$failed = $this->submit( $this->body( array( self::batch( 'post-8', array( self::segment( 'only', self::text( 'c', 100 ) ) ) ) ) ) );
		$this->unspar->finish_jobs();
		$failed = $this->poll( $failed['id'] );

		$this->assertSame( 'failed', $failed['status'] );
		$this->assertSame( 0, $failed['credits']['charged'] );
		$this->assertSame( 24, $this->unspar->team()['credits'] );

		$retry = $this->submit( $this->body( array( self::batch( 'post-8', array( self::segment( 'only', self::text( 'c', 100 ) ) ) ) ) ) );
		$this->unspar->finish_jobs();
		$this->assertSame( 'completed', $this->poll( $retry['id'] )['status'], 'The failure was scripted once.' );
	}

	public function test_settlement_uses_the_held_free_words_first_and_charges_at_most_the_reservation(): void {
		$this->unspar->fail_segment( '/^fails$/', 'empty_output' );

		$job = $this->submit(
			$this->body(
				array(
					self::batch(
						'post-7',
						array(
							self::segment( 'works', self::text( 'a', 3000 ) ),
							self::segment( 'fails', self::text( 'b', 4000 ) ),
						)
					),
				)
			)
		);

		$this->assertSame( 7000, $job['billable_words'] );
		$this->assertSame(
			array(
				'words_held' => 3200,
				'words_used' => null,
			),
			$job['allowance']
		);
		$this->assertSame(
			array(
				'reserved' => 2,
				'charged'  => null,
				'settled'  => false,
			),
			$job['credits']
		);
		$this->assertSame( 23, $this->unspar->team()['credits'] );
		$this->assertSame( 0, $this->unspar->team()['words_left'] );

		$whoami = $this->call( 'GET', '/whoami' )['body']['data']['team'];
		$this->assertSame( 23, $whoami['credits']['balance'], 'The balance is net of the reservation.' );
		$this->assertSame( 0, $whoami['translation_allowance']['words_left'], 'Free words are net of the hold.' );

		$this->unspar->finish_jobs();
		$done = $this->poll( $job['id'] );

		$this->assertSame(
			array(
				'words_held' => 3200,
				'words_used' => 3000,
			),
			$done['allowance']
		);
		$this->assertSame( 0, $done['credits']['charged'], 'The free words covered all translated words.' );
		$this->assertSame( 25, $this->unspar->team()['credits'] );
		$this->assertSame( 200, $this->unspar->team()['words_left'] );
		$this->assertSame( 12400 + 3000, $this->unspar->team()['usage_words'] );

		$job = $this->submit(
			$this->body(
				array(
					self::batch(
						'post-8',
						array(
							self::segment( 'works', self::text( 'c', 1000 ) ),
							self::segment( 'fails', self::text( 'd', 1500 ) ),
						)
					),
				)
			)
		);

		$this->assertSame( 200, $job['allowance']['words_held'] );
		$this->assertSame( 2, $job['credits']['reserved'], '2,300 words, rounded up.' );

		$this->unspar->finish_jobs();
		$done = $this->poll( $job['id'] );

		$this->assertSame( 200, $done['allowance']['words_used'] );
		$this->assertSame( 1, $done['credits']['charged'], '800 words beyond the free words, rounded up.' );
		$this->assertSame( 24, $this->unspar->team()['credits'] );
		$this->assertSame( 0, $this->unspar->team()['words_left'] );
		$this->assertSame( 7 + 1, $this->unspar->team()['usage_credits'] );

		$standard = $this->submit( $this->body( array( self::batch( 'post-9', array( self::segment( 'works', self::text( 'e', 10 ) ) ) ) ), array( 'quality' => 'standard' ) ) );
		$this->assertSame(
			array(
				'words_held' => 0,
				'words_used' => 0,
			),
			$standard['allowance'],
			'A standard job holds no free words.'
		);
	}

	public function test_a_waived_charge_settles_at_nothing_and_gives_the_reservation_back(): void {
		$this->unspar->set_balance( 25, 0 );
		$this->unspar->waive_charges();

		$job = $this->submit( $this->body( array( self::batch( 'post-7', array( self::segment( 'works', self::text( 'a', 4000 ) ) ) ) ) ) );
		$this->assertSame( 2, $job['credits']['reserved'] );
		$this->assertSame( 23, $this->unspar->team()['credits'], 'Reserved while it runs.' );

		$this->unspar->finish_jobs();
		$done = $this->poll( $job['id'] );

		$this->assertSame( 'completed', $done['status'] );
		$this->assertSame(
			array(
				'reserved' => 2,
				'charged'  => 0,
				'settled'  => true,
			),
			$done['credits'],
			'The API says nothing more than a settlement at nothing.'
		);
		$this->assertSame( 25, $this->unspar->team()['credits'], 'The whole reservation went back.' );
		$this->assertSame( 7, $this->unspar->team()['usage_credits'], 'Nothing was charged.' );

		// Charging again from now on.
		$this->unspar->waive_charges( false );
		$charged = $this->submit( $this->body( array( self::batch( 'post-8', array( self::segment( 'works', self::text( 'b', 4000 ) ) ) ) ) ) );
		$this->unspar->finish_jobs();
		$this->assertSame( 2, $this->poll( $charged['id'] )['credits']['charged'] );
		$this->assertSame( 23, $this->unspar->team()['credits'] );
	}

	public function test_cancelling_ends_what_did_not_run_and_settles_once(): void {
		$this->unspar->set_balance( 25, 0 );
		$this->unspar->script( array( 'batches_per_poll' => 1 ) );
		$job = $this->submit( $this->three_posts( 'a', 2000 ) );

		$this->assertSame( 3, $job['credits']['reserved'] );

		$this->poll( $job['id'] );
		$cancel = $this->call( 'POST', '/translation-jobs/' . $job['id'] . '/cancel' );

		$this->assertSame( 200, $cancel['status'] );
		$cancelled = $cancel['body']['data'];
		$this->assertSame( 'cancelled', $cancelled['status'] );
		$this->assertNotNull( $cancelled['cancel_requested_at'] );
		$this->assertSame( array( 'translated', 'error', 'error' ), $this->statuses( $cancelled ) );
		$this->assertSame( 'cancelled', $cancelled['batches'][1]['segments'][0]['error']['code'] );
		$this->assertSame( 1, $cancelled['credits']['charged'], 'The batch that ran is charged.' );
		$this->assertTrue( $cancelled['credits']['settled'] );
		$this->assertSame( 24, $this->unspar->team()['credits'] );

		$this->assertSame( $cancelled, $this->call( 'POST', '/translation-jobs/' . $job['id'] . '/cancel' )['body']['data'], 'Cancelling again changes nothing.' );
		$this->assertSame( $cancelled, $this->poll( $job['id'] ) );
		$this->assertSame( 24, $this->unspar->team()['credits'] );

		// Disconnecting the site cancels its unfinished jobs; a key still reads them.
		$running = $this->submit( $this->three_posts( 'b' ) );
		$this->assertSame( 200, $this->call( 'DELETE', '/connected-sites/' . $this->site )['status'] );

		$this->assertSame( 'cancelled', $this->poll( $running['id'] )['status'] );
		$this->assertSame( 24, $this->unspar->team()['credits'] );
		$this->refused( $this->three_posts(), 409, 'connected_site_disconnected' );
	}

	public function test_an_approval_registers_only_a_site_on_the_host_it_was_approved_for(): void {
		$site = array(
			'name'     => 'Birkenhof Gartenbau',
			'editions' => array(
				array(
					'id'       => 'en',
					'language' => 'en',
					'name'     => 'English',
					'main'     => true,
				),
			),
		);

		// The admin is on another host than the site: UnSpar refuses the first registration, with its own words.
		$oauth   = $this->approve_by_oauth( 'https://admin.birkenhof-gartenbau.de' );
		$refused = $this->call( 'POST', '/connected-sites', array( 'url' => 'https://birkenhof-gartenbau.de' ) + $site, array(), $oauth['access'] );
		$this->assertSame( 409, $refused['status'] );
		$this->assertSame( 'conflict', $refused['body']['error']['code'] );
		$this->assertSame( array( 'This connection was approved for admin.birkenhof-gartenbau.de. Connect this site from its own WordPress admin.' ), $refused['body']['error']['details']['url'] );
		$this->assertSame( array(), array_filter( array_column( $this->unspar->state['authorizations'], 'site' ) ), 'Nothing was bound.' );

		// The same host, with the scheme's default port or another scheme, is the host approved.
		$accepted = $this->call( 'POST', '/connected-sites', array( 'url' => 'http://ADMIN.birkenhof-gartenbau.de:443' ) + $site, array(), $oauth['access'] );
		$this->assertSame( 201, $accepted['status'], (string) wp_json_encode( $accepted['body'] ) );

		// Once bound, another site is the existing refusal.
		$other = $this->call( 'POST', '/connected-sites', array( 'url' => 'https://admin.birkenhof-gartenbau.de/shop' ) + $site, array(), $oauth['access'] );
		$this->assertSame( 409, $other['status'] );
		$this->assertSame( array( 'This approval belongs to another site.' ), $other['body']['error']['details']['url'] );

		// A port other than 80 and 443 belongs to the host.
		$local = $this->approve_by_oauth( 'https://localhost:8443' );
		$this->assertSame( 409, $this->call( 'POST', '/connected-sites', array( 'url' => 'https://localhost' ) + $site, array(), $local['access'] )['status'] );
		$this->assertSame( 201, $this->call( 'POST', '/connected-sites', array( 'url' => 'https://localhost:8443' ) + $site, array(), $local['access'] )['status'] );

		// A team key binds no host.
		$this->assertContains( $this->call( 'POST', '/connected-sites', array( 'url' => 'https://elsewhere.example' ) + $site )['status'], array( 200, 201 ) );
	}

	public function test_an_unknown_job_is_not_found(): void {
		foreach ( array( array( 'GET', '/translation-jobs/job_404' ), array( 'POST', '/translation-jobs/job_404/cancel' ) ) as $request ) {
			$answer = $this->call( $request[0], $request[1] );

			$this->assertSame( 404, $answer['status'] );
			$this->assertSame( 'resource_not_found', $answer['body']['error']['code'] );
		}
	}

	/**
	 * Three posts of one segment each.
	 *
	 * @param string $letter Word of the texts.
	 * @param int    $words  Words per post.
	 * @return array<string,mixed>
	 */
	private function three_posts( string $letter = 'a', int $words = 10 ): array {
		return $this->body(
			array_map(
				static fn ( int $n ): array => self::batch( "post-{$n}", array( self::segment( 'body', self::text( $letter . $n, $words ) ) ) ),
				array( 1, 2, 3 )
			)
		);
	}

	/**
	 * Status of the first segment of every batch.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return list<string>
	 */
	private function statuses( array $job ): array {
		return array_map( static fn ( array $batch ): string => $batch['segments'][0]['status'], $job['batches'] );
	}

	/**
	 * A request body for the site.
	 *
	 * @param list<array<string,mixed>> $batches Batches.
	 * @param array<string,mixed>       $extra   More fields.
	 * @return array<string,mixed>
	 */
	private function body( array $batches, array $extra = array() ): array {
		return $extra + array(
			'connected_site_id' => $this->site,
			'batches'           => $batches,
		);
	}

	/**
	 * A batch in `sitechorus.segments.v1`.
	 *
	 * @param string                    $id       Batch ID.
	 * @param list<array<string,mixed>> $segments Segments.
	 * @param string                    $target   Target language.
	 * @param array<string,mixed>       $extra    More fields.
	 * @return array<string,mixed>
	 */
	private static function batch( string $id, array $segments, string $target = 'de', array $extra = array() ): array {
		return $extra + array(
			'format'          => 'sitechorus.segments.v1',
			'batch_id'        => $id,
			'source_language' => 'en',
			'target_language' => $target,
			'object'          => array(
				'kind' => 'post',
				'id'   => 7,
			),
			'segments'        => $segments,
		);
	}

	/**
	 * A segment.
	 *
	 * @param string              $key   Key.
	 * @param string              $text  Text.
	 * @param array<string,mixed> $extra More fields.
	 * @return array<string,mixed>
	 */
	private static function segment( string $key, string $text, array $extra = array() ): array {
		return $extra + array(
			'key'  => $key,
			'hash' => 'h-' . $key,
			'text' => $text,
		);
	}

	/**
	 * A text of so many words.
	 *
	 * @param string $word  Word.
	 * @param int    $count Words.
	 * @return string
	 */
	private static function text( string $word, int $count ): string {
		return trim( str_repeat( $word . ' ', $count ) );
	}

	/**
	 * An estimate that UnSpar accepts.
	 *
	 * @param array<string,mixed> $body Body.
	 * @return array<string,mixed>
	 */
	private function estimate( array $body ): array {
		$answer = $this->call( 'POST', '/translation-jobs/estimate', $body );

		$this->assertSame( 200, $answer['status'], (string) wp_json_encode( $answer['body'] ) );

		return $answer['body']['data'];
	}

	/**
	 * A submission that UnSpar accepts, with a new Idempotency-Key.
	 *
	 * @param array<string,mixed> $body Body.
	 * @return array<string,mixed> The job.
	 */
	private function submit( array $body ): array {
		$answer = $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => wp_generate_uuid4() ) );

		$this->assertSame( 201, $answer['status'], (string) wp_json_encode( $answer['body'] ) );

		return $answer['body']['data'];
	}

	/**
	 * The error code of a refused submission.
	 *
	 * @param array<string,mixed> $body   Body.
	 * @param int                 $status Expected status.
	 * @return string
	 */
	private function refused_submission( array $body, int $status ): string {
		$answer = $this->call( 'POST', '/translation-jobs', $body, array( 'Idempotency-Key' => wp_generate_uuid4() ) );

		$this->assertSame( $status, $answer['status'], (string) wp_json_encode( $answer['body'] ) );

		return (string) $answer['body']['error']['code'];
	}

	/**
	 * The error of a refused estimate.
	 *
	 * @param array<string,mixed> $body   Body.
	 * @param int                 $status Expected status.
	 * @param string              $code   Expected code.
	 * @return array<string,mixed>
	 */
	private function refused( array $body, int $status, string $code ): array {
		$answer = $this->call( 'POST', '/translation-jobs/estimate', $body );

		$this->assertSame( $status, $answer['status'], (string) wp_json_encode( $answer['body'] ) );
		$this->assertSame( $code, $answer['body']['error']['code'] );

		return $answer['body']['error'];
	}

	/**
	 * Read a job.
	 *
	 * @param string $id Job ID.
	 * @return array<string,mixed>
	 */
	private function poll( string $id ): array {
		$answer = $this->call( 'GET', '/translation-jobs/' . $id );

		$this->assertSame( 200, $answer['status'] );

		return $answer['body']['data'];
	}

	/**
	 * Register a site with the team key.
	 *
	 * @param string $url    Address.
	 * @param string $bearer Credential, the team key when empty.
	 * @return string Site ID.
	 */
	private function register_site( string $url, string $bearer = '' ): string {
		$answer = $this->call(
			'POST',
			'/connected-sites',
			array(
				'url'      => $url,
				'name'     => 'Birkenhof Gartenbau',
				'editions' => array(
					array(
						'id'       => 'en',
						'language' => 'en',
						'name'     => 'English',
						'main'     => true,
					),
				),
			),
			array( 'Idempotency-Key' => wp_generate_uuid4() ),
			$bearer
		);

		$this->assertContains( $answer['status'], array( 200, 201 ) );

		return (string) $answer['body']['data']['id'];
	}

	/**
	 * Connect a site by OAuth against the fake: register a client, approve, exchange the code, register the site.
	 *
	 * @param string $url Site address.
	 * @return array{client:string,redirect:string,access:string,refresh:string,site:string}
	 */
	private function connect_site_by_oauth( string $url ): array {
		$oauth = $this->approve_by_oauth( $url );

		return $oauth + array( 'site' => $this->register_site( $url, $oauth['access'] ) );
	}

	/**
	 * Approve a connection by OAuth against the fake, from an admin at an
	 * address: register a client, approve, exchange the code. No site is
	 * registered yet.
	 *
	 * @param string $admin Address of the WordPress admin's site, the redirect address's base.
	 * @return array{client:string,redirect:string,access:string,refresh:string}
	 */
	private function approve_by_oauth( string $admin ): array {
		$redirect = $admin . '/wp-admin/admin.php?page=sitechorus-unspar-callback';
		$client   = json_decode(
			wp_remote_retrieve_body(
				wp_remote_post(
					'https://app.unspar.com/mcp/oauth/register',
					array(
						'headers' => array( 'Content-Type' => 'application/json' ),
						'body'    => wp_json_encode(
							array(
								'client_name'   => 'SiteChorus on Birkenhof',
								'redirect_uris' => array( $redirect ),
								'scope'         => 'translations',
							)
						),
					)
				)
			),
			true
		);
		$verifier = str_repeat( 'v', 43 );
		$approved = $this->unspar->approve(
			'https://app.unspar.com/mcp/oauth/authorize?' . http_build_query(
				array(
					'response_type'         => 'code',
					'client_id'             => $client['client_id'],
					'redirect_uri'          => $redirect,
					'scope'                 => 'translations',
					'state'                 => 'state-1',
					'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ),
					'code_challenge_method' => 'S256',
				)
			)
		);
		$tokens   = $this->token(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $approved['code'],
				'client_id'     => $client['client_id'],
				'redirect_uri'  => $redirect,
				'code_verifier' => $verifier,
			)
		);

		return array(
			'client'   => (string) $client['client_id'],
			'redirect' => $redirect,
			'access'   => (string) $tokens['access_token'],
			'refresh'  => (string) $tokens['refresh_token'],
		);
	}

	/**
	 * Refresh an OAuth connection.
	 *
	 * @param array{client:string,refresh:string} $oauth Connection.
	 * @return string The new access token.
	 */
	private function refresh( array $oauth ): string {
		$tokens = $this->token(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $oauth['refresh'],
				'client_id'     => $oauth['client'],
			)
		);

		return (string) $tokens['access_token'];
	}

	/**
	 * Call the token endpoint.
	 *
	 * @param array<string,string> $form Form fields.
	 * @return array<string,mixed>
	 */
	private function token( array $form ): array {
		$response = wp_remote_post(
			'https://app.unspar.com/mcp/oauth/token',
			array(
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				'body'    => http_build_query( $form ),
			)
		);
		$tokens   = json_decode( wp_remote_retrieve_body( $response ), true );

		$this->assertIsString( $tokens['access_token'] ?? null, wp_remote_retrieve_body( $response ) );

		return $tokens;
	}

	/**
	 * Call the fake's API.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $path    Path below `/api/v1`.
	 * @param array<string,mixed>|null  $body    JSON body.
	 * @param array<string,string>      $headers More headers.
	 * @param string                    $bearer  Credential, the team key when empty.
	 * @return array{status:int,body:mixed,replayed:string}
	 */
	private function call( string $method, string $path, ?array $body = null, array $headers = array(), string $bearer = '' ): array {
		$response = wp_remote_request(
			'https://app.unspar.com/api/v1' . $path,
			array(
				'method'  => $method,
				'timeout' => 15,
				'headers' => $headers + array(
					'Authorization' => 'Bearer ' . ( '' === $bearer ? $this->key : $bearer ),
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => null === $body ? null : wp_json_encode( $body ),
			)
		);

		$this->assertIsArray( $response );

		return array(
			'status'   => (int) wp_remote_retrieve_response_code( $response ),
			'body'     => json_decode( wp_remote_retrieve_body( $response ), true ),
			'replayed' => (string) wp_remote_retrieve_header( $response, 'idempotent-replayed' ),
		);
	}
}
