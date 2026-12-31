<?php
/**
 * Runs with DeepL and the fake DeepL: estimates in characters with what is
 * left on the plan, new translations, updates with hand edits and `take`,
 * translating again, the monthly cap and `spent` in characters, the
 * glossary, the form of address, the context and the instructions, and
 * languages DeepL does not offer.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\DeepL\Request;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\FakeDeepL;
use SiteChorus\Tests\Support\HttpRecorder;

final class DeepLRunsTest extends DeepLTestCase {

	/**
	 * A published post of three plain paragraphs.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function three_paragraphs( string $title = 'Herb spiral' ): int {
		$content = '';

		foreach ( array( 'Water the beds in the morning.', 'Mulch keeps the soil moist.', 'Harvest the herbs before they flower.' ) as $text ) {
			$content .= "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->\n\n";
		}

		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_excerpt' => '',
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
	}

	/**
	 * The texts DeepL was asked to translate, with SiteChorus's markers again.
	 *
	 * @return list<string>
	 */
	private function sent(): array {
		$texts = array();

		foreach ( $this->translations() as $request ) {
			foreach ( $request['body']['text'] as $text ) {
				$texts[] = Request::from_xml( $text );
			}
		}

		return $texts;
	}

	/**
	 * Characters as SiteChorus counts them.
	 *
	 * @param list<string> $texts Texts.
	 * @return int
	 */
	private static function characters( array $texts ): int {
		return array_sum( array_map( 'mb_strlen', $texts ) );
	}

	/**
	 * Set the site's settings over the API.
	 *
	 * @param array<string,mixed> $settings Settings.
	 */
	private function settings( array $settings ): void {
		$response = $this->api( 'PATCH', '/settings', array(), $settings );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * DeepL as `GET /sources` lists it.
	 *
	 * @return array<string,mixed>
	 */
	private function listed(): array {
		$items = array_column( $this->data( $this->api( 'GET', '/sources' ) )['items'], null, 'id' );

		return $items['deepl'];
	}

	public function test_an_estimate_counts_characters_asks_deepl_once_and_says_what_is_left_on_the_plan(): void {
		$this->save_key();
		$post = $this->format_post( 'blocks-post.html', 'Watering tomatoes' );

		$estimate = $this->estimate( self::deepl_body( array( $post ) ) )['estimate'];

		$this->assertSame( array( 'GET /v2/usage' ), $this->calls(), 'One usage call and nothing translated.' );
		$this->assertSame( 'characters', $estimate['unit'] );
		$this->assertTrue( $estimate['paid'] );
		$this->assertNull( $estimate['cost'], 'DeepL bills a plan, not a price SiteChorus knows.' );
		$this->assertGreaterThan( $estimate['words'], $estimate['characters'] );
		$this->assertSame(
			array(
				'used'  => 20000,
				'limit' => 500000,
				'left'  => 480000,
				'unit'  => 'characters',
			),
			array_diff_key( $estimate['allowance'], array( 'checked_at' => true ) )
		);
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $estimate['allowance']['checked_at'] );
		$this->assertSame(
			sprintf(
				'1 post, %1$s, %2$s. DeepL counts characters against your plan. Your DeepL plan has 480,000 characters left.',
				Labels::amount( $estimate['words'], 'words' ),
				Labels::about_characters( $estimate['characters'] )
			),
			$estimate['sentence']
		);

		// The estimate route says the same within the minute, from the same answer.
		$this->deepl->requests = array();
		$route                 = $this->data( $this->api( 'POST', '/jobs/estimate', array(), self::deepl_body( array( $post ) ) ) );
		$this->assertSame( $estimate['characters'], $route['characters'] );
		$this->assertSame( 480000, $route['allowance']['left'] );
		$this->assertSame( $estimate['allowance']['checked_at'], $route['allowance']['checked_at'] );
		$this->assertSame( array(), $this->calls(), 'DeepL is asked at most once a minute.' );

		// A minute later the confirmed start asks again, and the run's reservation is the estimate's characters.
		$this->let_a_minute_pass();
		$this->deepl->requests = array();
		$started               = $this->api( 'POST', '/jobs', array(), self::deepl_body( array( $post ) ) + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->assertSame( $estimate['characters'], $this->data( $started )['reserved'] );
		$this->assertSame( array( 'GET /v2/usage' ), $this->calls() );
	}

	public function test_an_estimate_within_the_minute_counts_what_a_run_had_translated_since_deepl_answered(): void {
		$this->save_key();
		$first  = $this->format_post( 'blocks-post.html', 'Watering tomatoes' );
		$second = $this->format_post( 'blocks-post.html', 'Sowing beans' );

		$before = $this->estimate( self::deepl_body( array( $second ) ) )['estimate'];
		$this->assertSame( 480000, $before['allowance']['left'] );

		$run = $this->start_confirmed( self::deepl_body( array( $first ) ) );
		$job = $this->work( (string) $run['job']['id'] );
		$this->assertSame( 'done', $job['status'] );
		$this->assertGreaterThan( 0, $job['spent'] );

		$this->deepl->requests = array();
		$after                 = $this->estimate( self::deepl_body( array( $second ) ) )['estimate'];
		$this->assertSame( array(), $this->calls(), 'DeepL is not asked again within the minute.' );
		$this->assertSame( $before['allowance']['checked_at'], $after['allowance']['checked_at'] );
		$this->assertSame( 480000 - $job['spent'], $after['allowance']['left'], 'The characters the run translated are no longer left.' );
		$this->assertSame( 20000 + $job['spent'], $after['allowance']['used'] );

		// A minute later DeepL is asked again, and its answer replaces what the site counted.
		$this->let_a_minute_pass();
		$this->estimate( self::deepl_body( array( $second ) ) );
		$this->assertSame( array( 'GET /v2/usage' ), $this->calls() );
		$this->assertSame( 0, ( new Account() )->usage()['spent'] ?? null );
	}

	public function test_a_plan_without_a_limit_has_no_allowance_and_an_estimate_goes_on_without_an_answer(): void {
		$this->save_key( FakeDeepL::PAID_KEY );
		$post = $this->three_paragraphs();

		$estimate = $this->estimate( self::deepl_body( array( $post ) ) )['estimate'];

		$this->assertNull( $estimate['allowance'], 'DeepL reports no real limit.' );
		$this->assertStringEndsWith( 'characters. DeepL counts characters against your plan.', $estimate['sentence'] );
		$this->assertSame( FakeDeepL::PAID, $this->deepl->requests[0]['host'], 'A paid key goes to DeepL API Pro.' );
		$this->assertNull( $this->data( $this->api( 'GET', '/sources/deepl' ) )['plan_usage']['limit'] );

		// DeepL does not answer the usage call: the estimate and the start go on.
		$this->deepl->fail( '#^/v2/usage$#', 'timeout' );
		$this->deepl->fail( '#^/v2/usage$#', 503 );
		$started = $this->start_confirmed( self::deepl_body( array( $post ) ) );

		$this->assertNull( $started['estimate']['allowance'] );
		$this->assertTrue( $this->data( $this->api( 'GET', '/sources/deepl' ) )['ready'] );
		$this->assertSame( 'done', $this->work( (string) $started['job']['id'] )['status'] );
	}

	public function test_an_estimate_over_what_is_left_warns_and_the_run_may_still_start(): void {
		$this->save_key();
		$this->deepl->set_usage( FakeDeepL::FREE_KEY, 499990, 500000 );
		$post = $this->three_paragraphs();

		$started = $this->start_confirmed( self::deepl_body( array( $post ) ) );

		$this->assertSame( 10, $started['estimate']['allowance']['left'] );
		$this->assertStringEndsWith(
			sprintf( 'DeepL counts characters against your plan. This run needs %s, but your DeepL plan has 10 left. DeepL stops translating when they run out.', Labels::about_characters( $started['estimate']['characters'] ) ),
			$started['estimate']['sentence']
		);
		$this->assertSame( 'queued', $started['job']['status'], 'The warning does not stop the run.' );
	}

	public function test_a_refused_key_stops_an_estimate_before_anything_is_sent(): void {
		$this->save_key();
		$this->deepl->revoke_key( FakeDeepL::FREE_KEY );
		$post = $this->three_paragraphs();

		$response = $this->api( 'POST', '/jobs', array(), self::deepl_body( array( $post ) ) + array( 'dry_run' => true ) );
		$error    = $this->assert_error( $response, 409, 'sitechorus_source_unavailable' );

		$this->assertSame( 'DeepL is not ready, so nothing was started.', $error['message'] );
		$this->assertSame( 'key_refused', $error['data']['details']['reason'] );
		$this->assertSame( 'Replace the key in Translation sources.', $error['data']['next_step']['text'] );
		$this->assertSame( array( 'GET /v2/usage' ), $this->calls() );

		$item = $this->data( $this->api( 'GET', '/sources/deepl' ) );
		$this->assertFalse( $item['ready'] );
		$this->assertSame( 'key_refused', $item['reason'] );

		// Later estimates are refused too: within the minute without asking DeepL again, after it with one usage call, so a key DeepL accepts again works again.
		$this->deepl->requests = array();
		$this->assert_error( $this->api( 'POST', '/jobs', array(), self::deepl_body( array( $post ) ) + array( 'dry_run' => true ) ), 409, 'sitechorus_source_unavailable' );
		$this->assertSame( array(), $this->calls() );

		$this->let_a_minute_pass();
		$this->assert_error( $this->api( 'POST', '/jobs', array(), self::deepl_body( array( $post ) ) + array( 'dry_run' => true ) ), 409, 'sitechorus_source_unavailable' );
		$this->assertSame( array( 'GET /v2/usage' ), $this->calls() );
	}

	public function test_without_a_key_a_run_is_refused_and_nothing_is_sent(): void {
		$error = $this->assert_error( $this->api( 'POST', '/jobs', array(), self::deepl_body( array( $this->three_paragraphs() ) ) + array( 'dry_run' => true ) ), 409, 'sitechorus_source_unavailable' );

		$this->assertSame( 'no_key', $error['data']['details']['reason'] );
		$this->assertSame( 'Add your key in Translation sources.', $error['data']['next_step']['text'] );
		$this->assertSame( array(), $this->deepl->requests );
	}

	public function test_a_run_translates_new_pages_with_their_markers_and_counts_characters_everywhere(): void {
		$this->save_key();
		$posts                 = array( $this->format_post( 'blocks-post.html', 'Watering tomatoes' ), $this->long_post( 4, 2 ) );
		$started               = $this->start_confirmed( self::deepl_body( $posts ) );
		$this->deepl->requests = array();

		$run = $this->work( (string) $started['job']['id'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( 'POST /v2/translate', 'POST /v2/translate' ), $this->calls(), 'One call per page, nothing else.' );

		foreach ( $this->translations() as $index => $request ) {
			$this->assertSame( FakeDeepL::FREE, $request['host'] );
			$this->assertSame( 'DE', $request['body']['target_lang'] );
			$this->assertSame( 'EN', $request['body']['source_lang'] );
			$this->assertSame( 'xml', $request['body']['tag_handling'] );
			$this->assertSame( array( 'Watering tomatoes', 'A long post' )[ $index ], $request['body']['context'], 'The title is the context.' );
			$this->assertArrayNotHasKey( 'formality', $request['body'], 'The language\'s default form of address sends none.' );
			$this->assertArrayNotHasKey( 'glossary_id', $request['body'], 'No glossary without terms.' );
			$this->assertLessThanOrEqual( FakeDeepL::MAX_BODY, $request['bytes'] );
		}

		// The markers travel as XML elements and come back as the page's own markup.
		$this->assertContains( 'Paragraph number 2 about the <x1>garden</x1>.', $this->translations()[1]['body']['text'] );
		$german = ( new Sync() )->member_for( $posts[1], 'de' );
		$this->assertNotNull( $german );
		$content = (string) get_post_field( 'post_content', $german->ref->id );
		$this->assertStringContainsString( '[DE] Paragraph number 2 about the <a href="https://garden.example/2">garden</a>.', $content );
		$this->assertStringContainsString( '[DE] Paragraph number 1 about the garden.', $content );
		$this->assertSame( '[DE] A long post', get_post_field( 'post_title', $german->ref->id ) );
		$this->assertSame( 'machine:deepl', get_post_meta( $german->ref->id, GroupMeta::ORIGIN, true ) );

		$tomatoes = ( new Sync() )->member_for( $posts[0], 'de' );
		$this->assertNotNull( $tomatoes );
		$this->assertStringContainsString( '<a href="https://garden.example/morning" target="_blank" rel="noreferrer noopener">', (string) get_post_field( 'post_content', $tomatoes->ref->id ) );

		foreach ( $posts as $post ) {
			$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		}

		// What it spent is SiteChorus's count of the characters sent, the same count the estimate and the cap use.
		$characters = self::characters( $this->sent() );
		$this->assertSame( $started['estimate']['characters'], $characters );
		$this->assertSame( $characters, $run['spent'] );
		$this->assertSame( $characters, $run['reserved'] );
		$this->assertSame( 0, $run['released'] );
		$this->assertSame( 'characters', $run['unit'] );
		$this->assertMatchesRegularExpression( '/^[\d,]+ words, ' . preg_quote( Labels::amount( $characters, 'characters' ), '/' ) . '\.$/', (string) $run['cost_sentence'] );
		$this->assertSame( Labels::amount( $characters, 'characters' ), Labels::run_cost( $run ), 'The Jobs screen\'s Cost cell.' );
		$this->assertSame( $characters, $this->listed()['usage']['spent'], 'The monthly use counts the same characters.' );

		$lines = array_values( array_filter( ( new ActivityLog() )->recent( Actor::system(), 50 ), static fn ( array $entry ): bool => 'run_finished' === $entry['action'] ) );
		$this->assertCount( 1, $lines );
		$this->assertSame( 'DeepL translated 2 items into German. ' . $run['cost_sentence'], $lines[0]['message'] );
	}

	public function test_a_page_larger_than_one_request_is_cut_within_deepls_limits(): void {
		$this->save_key();
		$post                  = $this->long_post( 120, 7 );
		$started               = $this->start_confirmed( self::deepl_body( array( $post ) ) );
		$this->deepl->requests = array();

		$run = $this->work( (string) $started['job']['id'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$parts = count( ( new PostSegmenter() )->segment( get_post( $post ), true )->segments() );
		$this->assertGreaterThan( 100, $parts );
		$this->assertCount( (int) ceil( $parts / 50 ), $this->translations(), 'In chunks of at most 50 parts.' );

		foreach ( $this->translations() as $request ) {
			$this->assertLessThanOrEqual( 50, count( $request['body']['text'] ) );
			$this->assertLessThanOrEqual( FakeDeepL::MAX_BODY, $request['bytes'] );
		}

		$this->assertCount( $parts, $this->sent(), 'Every part once.' );
		$this->assertSame( $started['estimate']['characters'], $run['spent'] );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_large_chunk_stays_under_the_request_size_in_any_script(): void {
		$this->save_key();

		// 60 paragraphs of 600 Chinese characters, three bytes each in UTF-8: more than one chunk of characters.
		$content = '';
		for ( $i = 1; $i <= 60; $i++ ) {
			$content .= "<!-- wp:paragraph -->\n<p>" . str_repeat( '浇水', 300 ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		}
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Watering',
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);

		$run = $this->work( $this->start_deepl( array( $post ) ) );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertGreaterThan( 1, count( $this->translations() ) );

		foreach ( $this->translations() as $request ) {
			$this->assertLessThanOrEqual( FakeDeepL::MAX_BODY, $request['bytes'], 'No request reaches DeepL\'s 128 KiB.' );
		}
	}

	public function test_an_update_sends_only_the_changed_parts_keeps_a_hand_edit_and_take_sends_that_part(): void {
		$this->save_key();
		$post   = $this->three_paragraphs();
		$run    = $this->work( $this->start_deepl( array( $post ) ) );
		$target = (int) $run['items'][0]['translation'];
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );

		$morning = $this->key_of( $post, 'Water the beds in the morning.' );
		$mulch   = $this->key_of( $post, 'Mulch keeps the soil moist.' );
		$this->edit_parts( $target, array( $mulch => 'Mulch hält den Boden feucht.' ) );
		$this->edit(
			$post,
			array(
				'Water the beds in the morning.' => 'Water the beds early in the morning.',
				'Mulch keeps the soil moist.'    => 'Mulch keeps the soil moist for days.',
			)
		);
		$this->deepl->requests = array();

		// The update with DeepL: only the changed part not edited by hand is sent and counted.
		$body = array(
			'edition' => 'de',
			'source'  => 'deepl',
		);
		$dry  = $this->data( $this->api( 'POST', '/content/post/' . $post . '/sync', array(), $body + array( 'dry_run' => true ) ) );
		$this->assertSame( 1, $dry['estimate']['segments'] );
		$this->assertSame( 1, $dry['estimate']['kept'], 'The hand edit is kept and not counted.' );
		$this->assertSame( mb_strlen( 'Water the beds early in the morning.' ), $dry['estimate']['characters'] );

		$started = $this->api( 'POST', '/content/post/' . $post . '/sync', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$update = $this->work( (string) $this->data( $started )['job']['id'] );

		$this->assertSame( 'kept_for_decision', $update['items'][0]['status'], (string) wp_json_encode( $update['items'] ) );
		$this->assertSame( array( 'Water the beds early in the morning.' ), $this->sent() );
		$this->assertSame( mb_strlen( 'Water the beds early in the morning.' ), $update['spent'] );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( '[DE] Water the beds early in the morning.', $content );
		$this->assertStringContainsString( 'Mulch hält den Boden feucht.', $content, 'The hand edit stays.' );
		$this->assertSame( array( $mulch ), array_column( $this->sync_report( $post )['conflicts'], 'key' ) );
		$this->assertNotSame( $morning, $mulch );

		// Take a new translation of the part edited by hand: a one-part run.
		$this->deepl->requests = array();
		$take                  = array(
			'edition'    => 'de',
			'key'        => $mulch,
			'resolution' => 'take',
			'source'     => 'deepl',
		);
		$dry                   = $this->data( $this->api( 'POST', '/content/post/' . $post . '/conflicts', array(), $take + array( 'dry_run' => true ) ) );
		$this->assertSame( 1, $dry['estimate']['segments'] );
		$this->assertSame( mb_strlen( 'Mulch keeps the soil moist for days.' ), $dry['estimate']['characters'] );

		$took = $this->api( 'POST', '/content/post/' . $post . '/conflicts', array(), $take + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $took->get_status(), (string) wp_json_encode( $took->get_data() ) );
		$this->assertSame( 'take', $this->data( $took )['job']['operation'] );
		$this->assertSame( 'done', $this->work( (string) $this->data( $took )['job']['id'] )['status'] );

		$this->assertSame( array( 'Mulch keeps the soil moist for days.' ), $this->sent() );
		$this->assertStringContainsString( '[DE] Mulch keeps the soil moist for days.', (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_translating_again_sends_every_part_but_those_edited_by_hand_unless_they_are_included(): void {
		$this->save_key();
		$post   = $this->three_paragraphs();
		$run    = $this->work( $this->start_deepl( array( $post ) ) );
		$target = (int) $run['items'][0]['translation'];
		$mulch  = $this->key_of( $post, 'Mulch keeps the soil moist.' );
		$this->edit_parts( $target, array( $mulch => 'Mulch hält den Boden feucht.' ) );
		$this->deepl->requests = array();

		$again = $this->start_confirmed( self::deepl_body( array( $post ), array( 'de' ), array( 'again' => true ) ) );
		$this->assertSame( 'again', $again['estimate']['operation'] );
		$this->assertSame( 'done', $this->work( (string) $again['job']['id'] )['status'] );

		$sent = $this->sent();
		sort( $sent );
		$this->assertSame( array( 'Harvest the herbs before they flower.', 'Herb spiral', 'Water the beds in the morning.' ), $sent, 'Every part but the one edited by hand, without the current translation.' );
		$this->assertSame( self::characters( $sent ), $again['estimate']['characters'] );
		$this->assertStringContainsString( 'Mulch hält den Boden feucht.', (string) get_post_field( 'post_content', $target ) );

		// With the parts edited by hand included, that part is translated again too.
		$this->deepl->requests = array();
		$included              = $this->start_confirmed(
			self::deepl_body(
				array( $post ),
				array( 'de' ),
				array(
					'again'          => true,
					'include_edited' => true,
				)
			)
		);
		$this->assertSame( 'done', $this->work( (string) $included['job']['id'] )['status'] );
		$this->assertContains( 'Mulch keeps the soil moist.', $this->sent() );
		$this->assertStringContainsString( '[DE] Mulch keeps the soil moist.', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_the_monthly_cap_counts_characters(): void {
		$this->save_key();
		$first      = $this->three_paragraphs( 'Herb spiral' );
		$second     = $this->three_paragraphs( 'Raised beds' );
		$characters = $this->estimate( self::deepl_body( array( $first ) ) )['estimate']['characters'];

		$capped = $this->data( $this->api( 'PATCH', '/sources/deepl', array(), array( 'monthly_cap' => 2 * $characters - 1 ) ) );
		$this->assertSame( 2 * $characters - 1, $capped['source']['usage']['cap'] );

		$this->start_deepl( array( $first ) );

		$body    = self::deepl_body( array( $second ) );
		$dry     = $this->estimate( $body );
		$refused = $this->assert_error( $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) ), 409, 'sitechorus_spending_cap_reached' );

		$this->assertSame(
			sprintf(
				'This run would pass your monthly cap of %1$s characters. Used or reserved this month: %2$s characters. This run needs %3$s characters. Nothing was started.',
				number_format_i18n( 2 * $characters - 1 ),
				number_format_i18n( $characters ),
				number_format_i18n( $dry['estimate']['characters'] )
			),
			$refused['message']
		);
		$this->assertSame( '/sources/deepl', $refused['data']['next_step']['api']['path'] );
		$this->assertSame( array( $characters, $characters - 1 ), array( $this->listed()['usage']['reserved'], $this->listed()['usage']['remaining'] ) );

		// The right plural for a cap of one.
		$this->api( 'PATCH', '/sources/deepl', array(), array( 'monthly_cap' => 1 ) );
		$one = $this->assert_error( $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) ), 409, 'sitechorus_spending_cap_reached' );
		$this->assertStringStartsWith( 'This run would pass your monthly cap of 1 character. ', $one['message'] );
	}

	public function test_spent_stays_sitechorus_count_when_deepl_counts_more(): void {
		$this->save_key();
		$this->deepl->count_more( 5 );
		$post    = $this->three_paragraphs();
		$started = $this->start_confirmed( self::deepl_body( array( $post ) ) );

		$run = $this->work( (string) $started['job']['id'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( $started['estimate']['characters'], $run['spent'], 'Never replaced by DeepL\'s own count.' );
		$this->assertSame( 20000 + $run['spent'] + 5 * count( $this->sent() ), $this->deepl->usage( FakeDeepL::FREE_KEY )['used'], 'DeepL counted more itself.' );

		// What DeepL counted shows on the card after the next check.
		$this->assertSame( 200, $this->api( 'POST', '/sources/deepl/test' )->get_status() );
		$this->assertSame( $this->deepl->usage( FakeDeepL::FREE_KEY )['used'], $this->data( $this->api( 'GET', '/sources/deepl' ) )['plan_usage']['used'] );
	}

	public function test_the_glossary_is_made_once_reused_changed_in_place_and_made_again_when_deepl_lost_it(): void {
		$this->save_key();
		$this->settings(
			array(
				'glossary' => array(
					array(
						'term'         => 'Raised bed',
						'translations' => array( 'de' => 'Hochbeet' ),
						'note'         => 'Never "high bed".',
					),
					array( 'term' => 'Herb spiral' ),
				),
			)
		);
		$this->assertSame( array(), $this->deepl->requests, 'Saving the glossary contacts nobody.' );

		// The first run makes the glossary, then translates with it.
		$this->work( $this->start_deepl( array( $this->three_paragraphs( 'Raised bed' ) ) ) );
		$glossaries = $this->deepl->glossaries();
		$this->assertCount( 1, $glossaries );
		$id = (string) array_key_first( $glossaries );
		$this->assertSame( array( 'POST /v3/glossaries', 'POST /v2/translate' ), array_values( array_filter( $this->calls(), static fn ( string $call ): bool => 'GET /v2/usage' !== $call ) ) );
		$this->assertSame( array( 'Raised bed' => 'Hochbeet' ), $glossaries[ $id ]['dictionaries']['en>de']['entries'], 'Only terms with a German translation.' );
		$this->assertSame( $id, $this->translations()[0]['body']['glossary_id'] );
		$this->assertSame( 'EN', $this->translations()[0]['body']['source_lang'] );
		$this->assertArrayHasKey( 'custom_instructions', $this->translations()[0]['body'], 'DeepL takes instructions together with a glossary.' );

		// The next run reuses it.
		$this->deepl->requests = array();
		$this->work( $this->start_deepl( array( $this->three_paragraphs( 'Compost' ) ) ) );
		$this->assertSame( array( 'POST /v2/translate' ), array_values( array_filter( $this->calls(), static fn ( string $call ): bool => 'GET /v2/usage' !== $call ) ) );
		$this->assertSame( $id, $this->translations()[0]['body']['glossary_id'] );

		// Changed entries replace the pair's entries in place.
		$this->settings(
			array(
				'glossary' => array(
					array(
						'term'         => 'Raised bed',
						'translations' => array( 'de' => 'Hochbeet' ),
					),
					array(
						'term'         => 'Mulch',
						'translations' => array( 'de' => 'Mulch' ),
					),
				),
			)
		);
		$this->deepl->requests = array();
		$this->work( $this->start_deepl( array( $this->three_paragraphs( 'Mulching' ) ) ) );
		$this->assertSame( array( 'PUT /v3/glossaries/' . $id . '/dictionaries', 'POST /v2/translate' ), array_values( array_filter( $this->calls(), static fn ( string $call ): bool => 'GET /v2/usage' !== $call ) ) );
		$this->assertSame(
			array(
				'Raised bed' => 'Hochbeet',
				'Mulch'      => 'Mulch',
			),
			$this->deepl->glossaries()[ $id ]['dictionaries']['en>de']['entries']
		);
		$this->assertCount( 1, $this->deepl->glossaries(), 'Still one glossary.' );

		// Someone deletes the glossary in the DeepL account: it is made again once and the request repeated.
		$this->deepl->delete_glossary( $id );
		$this->deepl->requests = array();
		$run                   = $this->work( $this->start_deepl( array( $this->three_paragraphs( 'Watering' ) ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$new = (string) array_key_first( $this->deepl->glossaries() );
		$this->assertNotSame( $id, $new );
		$this->assertSame( array( 'POST /v2/translate', 'GET /v3/glossaries/' . $id, 'POST /v3/glossaries', 'POST /v2/translate' ), array_values( array_filter( $this->calls(), static fn ( string $call ): bool => 'GET /v2/usage' !== $call ) ) );
		$this->assertSame( $new, $this->translations()[1]['body']['glossary_id'] );

		// Someone deletes the pair's entries: they are added again once.
		$this->deepl->delete_dictionary( $new, 'en', 'de' );
		$this->deepl->requests = array();
		$run                   = $this->work( $this->start_deepl( array( $this->three_paragraphs( 'Seeds' ) ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( 'POST /v2/translate', 'GET /v3/glossaries/' . $new, 'PUT /v3/glossaries/' . $new . '/dictionaries', 'POST /v2/translate' ), array_values( array_filter( $this->calls(), static fn ( string $call ): bool => 'GET /v2/usage' !== $call ) ) );
		$this->assertSame( $run['reserved'], $run['spent'], 'The refused request counted nothing.' );
	}

	public function test_the_form_of_address_title_and_notes_reach_deepl_where_it_takes_them(): void {
		$this->save_key();
		$this->add_edition( 'pl', 'Polish' );
		$this->add_edition( 'ko', 'Korean' );
		$this->add_edition( 'pt', 'Portuguese', true, array( 'locale' => 'pt_BR' ) );
		$this->assertSame( 200, $this->api( 'POST', '/sources/deepl/test' )->get_status() );
		$this->settings(
			array(
				'translation_notes' => array(
					'de' => array(
						'form_of_address' => 'formal',
						'instructions'    => 'Keep product names in English.',
					),
					'pl' => array( 'form_of_address' => 'informal' ),
					'ko' => array( 'form_of_address' => 'formal' ),
				),
			)
		);
		$this->deepl->requests = array();

		$run = $this->work( $this->start_deepl( array( $this->three_paragraphs( 'Herb spiral' ) ), array( 'de', 'pl', 'ko', 'pt' ) ) );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$bodies = array_column( array_column( $this->translations(), 'body' ), null, 'target_lang' );
		$codes  = array_keys( $bodies );
		sort( $codes );
		$this->assertSame( array( 'DE', 'KO', 'PL', 'PT-BR' ), $codes );

		// German: formality, and the other lines as instructions in their order, the site's own last.
		$this->assertSame( 'prefer_more', $bodies['DE']['formality'] );
		$this->assertSame( 'Herb spiral', $bodies['DE']['context'] );
		$this->assertSame( 'Instructions from the site: Keep product names in English.', end( $bodies['DE']['custom_instructions'] ) );
		$this->assertNotContains( 'Address the reader in the formal form.', $bodies['DE']['custom_instructions'], 'The form of address travels as formality.' );
		$this->assertLessThanOrEqual( 10, count( $bodies['DE']['custom_instructions'] ) );

		// Polish has formality but takes no instructions.
		$this->assertSame( 'prefer_less', $bodies['PL']['formality'] );
		$this->assertArrayNotHasKey( 'custom_instructions', $bodies['PL'] );

		// Korean has no formal and informal forms: the form of address is one of the instructions.
		$this->assertSame( 'Address the reader in the formal form.', $bodies['KO']['custom_instructions'][0] );

		// Portuguese takes the variant of the locale; the language's default form sends no formality.
		$this->assertArrayNotHasKey( 'formality', $bodies['PT-BR'] );
	}

	public function test_the_notes_lines_say_honestly_what_deepl_follows_per_language(): void {
		$this->add_edition( 'pl', 'Polish' );
		$this->add_edition( 'th', 'Thai' );
		$this->assertEquals( (object) array(), (object) $this->data( $this->api( 'GET', '/sources/deepl' ) )['notes'], 'Nothing without a key.' );

		$this->save_key();
		$this->settings(
			array(
				'glossary'          => array(
					array(
						'term'         => 'Raised bed',
						'translations' => array(
							'de' => 'Hochbeet',
							'pl' => 'Grządka podwyższona',
							'th' => 'แปลงยกสูง',
						),
					),
				),
				'translation_notes' => array(
					'de' => array( 'form_of_address' => 'formal' ),
					'pl' => array( 'form_of_address' => 'formal' ),
					'th' => array( 'form_of_address' => 'formal' ),
				),
			)
		);
		$this->deepl->requests = array();

		$notes = $this->data( $this->api( 'GET', '/sources/deepl' ) )['notes'];

		$this->assertSame( array(), $this->deepl->requests, 'From stored facts only.' );
		$this->assertSame( 'For German, DeepL follows your glossary, the form of address and your other notes.', $notes['de']['sentence'] );
		$this->assertSame( array( 'glossary', 'form_of_address', 'instructions' ), $notes['de']['followed'] );
		$this->assertSame( 'For Polish, DeepL follows your glossary and the form of address only: it has no instructions for Polish.', $notes['pl']['sentence'] );
		$this->assertSame( array( 'instructions' ), $notes['pl']['not_followed'] );
		$this->assertSame( 'For Thai, DeepL follows none of your notes: it has no glossaries, formal and informal forms or instructions for Thai.', $notes['th']['sentence'] );
		$this->assertFalse( $notes['de']['left_out'] );

		// A pair DeepL has no glossaries for runs without one.
		$run = $this->work( $this->start_deepl( array( $this->three_paragraphs() ), array( 'th' ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array(), $this->deepl->glossaries() );
		$this->assertArrayNotHasKey( 'glossary_id', $this->translations()[0]['body'] );
		$this->assertArrayNotHasKey( 'custom_instructions', $this->translations()[0]['body'] );

		// Instructions longer than DeepL takes are cut at sentence ends, and the card says what is left out.
		$this->settings( array( 'translation_notes' => array( 'de' => array( 'instructions' => 'Keep product names in English. ' . str_repeat( 'y', 280 ) . '.' ) ) ) );
		$notes = $this->data( $this->api( 'GET', '/sources/deepl' ) )['notes'];
		$this->assertTrue( $notes['de']['left_out'] );
		$this->assertStringEndsWith( 'Part of your instructions is left out: DeepL takes at most 10 instructions of up to 300 characters.', $notes['de']['sentence'] );
	}

	public function test_a_language_deepl_does_not_offer_is_refused_before_anything_is_sent(): void {
		$this->save_key();
		$this->add_edition( 'ga', 'Irish' );

		$error = $this->assert_error( $this->api( 'POST', '/jobs/estimate', array(), self::deepl_body( array( $this->three_paragraphs() ), array( 'ga' ) ) ), 409, 'sitechorus_unsupported_language' );

		$this->assertSame( 'DeepL does not translate into Irish.', $error['message'] );
		$this->assertSame( array( 'ga' ), $error['data']['details']['editions'] );
		$this->assertSame( array(), $this->deepl->requests, 'Not even the usage call.' );
	}

	public function test_reading_sources_and_runs_never_contacts_deepl(): void {
		$this->save_key();
		$job = $this->start_deepl( array( $this->three_paragraphs() ) );
		$this->work( $job );
		$this->deepl->requests = array();
		HttpRecorder::reset();

		$this->api( 'GET', '/sources' );
		$this->api( 'GET', '/sources/deepl' );
		$this->api( 'GET', '/jobs/' . $job );
		$this->api( 'GET', '/jobs' );
		$this->api( 'GET', '/' );

		$this->assertSame( array(), $this->deepl->requests );
		$this->assertSame( array(), HttpRecorder::urls() );
	}
}
