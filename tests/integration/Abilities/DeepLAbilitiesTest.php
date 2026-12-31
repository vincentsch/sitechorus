<?php
/**
 * The abilities with DeepL: what an agent reads about DeepL, its estimate
 * in characters with what is left on the plan, the confirmed estimate a
 * run and a take need, and a key DeepL refused.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Abilities;

use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\AbilitiesTestCase;
use SiteChorus\Tests\Support\FakeDeepL;
use SiteChorus\Tests\Support\HttpRecorder;

/**
 * Every ability here runs through `WP_Ability::execute()`, so WordPress
 * checks DeepL's answers (the key's facts, the plan's use, the estimate's
 * characters and allowance) against the schemas the abilities build from
 * the routes.
 */
final class DeepLAbilitiesTest extends AbilitiesTestCase {

	private FakeDeepL $deepl;

	public function set_up(): void {
		parent::set_up();

		delete_option( Account::OPTION );

		$this->deepl = new FakeDeepL();
		$this->deepl->install();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$this->deepl->uninstall();
		delete_option( Account::OPTION );

		parent::tear_down();
	}

	/**
	 * Save the fake's Free key over the API, then forget the calls its check made.
	 */
	private function save_key(): void {
		$response = $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => FakeDeepL::FREE_KEY ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$this->deepl->requests = array();
		// Saved a minute ago: the next estimate asks DeepL for the plan's use again.
		FakeDeepL::let_a_minute_pass();
	}

	/**
	 * Turn the site's "Start paid runs without confirming the estimate" on or off.
	 *
	 * @param bool $on Whether paid runs start without a confirmed estimate.
	 */
	private function paid_runs_without_confirmation( bool $on ): void {
		$response = $this->api( 'PATCH', '/settings', array(), array( 'run_paid_jobs_without_confirmation' => $on ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Everything DeepL was asked, as `METHOD /path`.
	 *
	 * @return list<string>
	 */
	private function calls(): array {
		return array_map( static fn ( array $request ): string => $request['method'] . ' ' . $request['path'], $this->deepl->requests );
	}

	/**
	 * DeepL as `sitechorus/list-sources` lists it.
	 *
	 * @return array<string,mixed>
	 */
	private function listed(): array {
		$answer = $this->answer( 'sitechorus/list-sources' );
		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, (string) wp_json_encode( $answer ), 'Never the key.' );

		return array_column( $answer['items'], null, 'id' )['deepl'];
	}

	/**
	 * A published post of three plain paragraphs.
	 *
	 * @return int
	 */
	private function three_paragraphs(): int {
		$content = '';

		foreach ( array( 'Water the beds in the morning.', 'Mulch keeps the soil moist.', 'Harvest the herbs before they flower.' ) as $text ) {
			$content .= "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->\n\n";
		}

		return self::factory()->post->create(
			array(
				'post_title'   => 'Herb spiral',
				'post_excerpt' => '',
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
	}

	public function test_an_agent_estimates_a_deepl_run_in_characters_and_starts_it_only_with_that_estimate(): void {
		$this->save_key();
		$post = $this->format_post( 'blocks-post.html', 'Watering tomatoes' );
		$run  = array(
			'selection' => array( 'ids' => array( $post ) ),
			'editions'  => array( 'de' ),
			'source'    => 'deepl',
		);

		// What an agent reads about DeepL, from stored facts only.
		$deepl = $this->listed();
		$this->assertTrue( $deepl['ready'] );
		$this->assertTrue( $deepl['paid'] );
		$this->assertSame( 'characters', $deepl['unit'] );
		$this->assertSame(
			array(
				'saved'     => true,
				'ends_with' => '3f9a',
				'plan'      => 'free',
				'state'     => 'ok',
			),
			array_diff_key( $deepl['key'], array( 'saved_at' => true ) )
		);
		$this->assertSame( 480000, $deepl['plan_usage']['left'] );
		$this->assertIsArray( $this->answer( 'sitechorus/get-status' ) );
		$this->assertSame( array(), $this->calls(), 'Reading the sources and the status never contacts DeepL.' );

		// Without the estimate's ID the run is refused before anything is sent, also with the site's setting on.
		foreach ( array( false, true ) as $setting ) {
			$this->paid_runs_without_confirmation( $setting );

			$error = $this->run_ability( 'sitechorus/create-job', $run );
			$data  = $this->assert_refused( $error, 'sitechorus_estimate_required', 409 );

			$this->assertSame( array( 'source' => 'deepl' ), $data['details'] );
			$this->assertStringStartsWith( 'DeepL costs money, so sitechorus/create-job needs confirm_estimate. Nothing was started. ', $error->get_error_message() );
		}

		$this->assertSame( array(), $this->calls(), 'The refusals asked DeepL nothing.' );

		// The estimate counts characters and says what is left on the plan, from one usage call.
		$estimate = $this->answer( 'sitechorus/estimate-job', $run );

		$this->assertSame( 'characters', $estimate['unit'] );
		$this->assertTrue( $estimate['paid'] );
		$this->assertNull( $estimate['cost'] );
		$this->assertIsInt( $estimate['characters'] );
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
		$this->assertStringEndsWith( 'Your DeepL plan has 480,000 characters left.', $estimate['sentence'] );
		$this->assertSame( array( 'GET /v2/usage' ), $this->calls() );

		// With it, the run starts, reserves the estimate's characters and spends what it sent.
		$started = $this->answer( 'sitechorus/create-job', $run + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( $estimate['id'], $started['job']['id'] );
		$this->assertSame( 'queued', $started['job']['status'] );
		$this->assertSame( $estimate['characters'], $started['reserved'] );

		$this->work( $estimate['id'] );

		$job = $this->answer( 'sitechorus/get-job', array( 'id' => $estimate['id'] ) );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 'characters', $job['unit'] );
		$this->assertSame( $estimate['characters'], $job['spent'] );
		$this->assertSame( $estimate['characters'], $this->listed()['usage']['spent'], 'The monthly use counts the same characters.' );
	}

	public function test_a_confirmed_take_with_deepl_needs_the_estimate_of_its_one_part_run(): void {
		$this->save_key();
		$post = $this->three_paragraphs();
		$this->assertSame( 'done', $this->work( (string) $this->start_confirmed( self::deepl_run( $post ) )['job']['id'] )['status'] );

		$translation = ( new Sync() )->member_for( $post, 'de' );
		$this->assertNotNull( $translation );
		$mulch = $this->key_of( $post, 'Mulch keeps the soil moist.' );
		$this->edit_parts( $translation->ref->id, array( $mulch => 'Mulch hält den Boden feucht.' ) );
		$this->edit( $post, array( 'Mulch keeps the soil moist.' => 'Mulch keeps the soil moist for days.' ) );
		$this->assertSame( array( $mulch ), array_column( $this->sync_report( $post )['conflicts'], 'key' ) );

		$take = array(
			'kind'       => 'post',
			'id'         => $post,
			'edition'    => 'de',
			'key'        => $mulch,
			'resolution' => 'take',
			'source'     => 'deepl',
			'confirm'    => true,
		);

		// Refused with the one-part estimate in characters, also with the site's setting on.
		$this->paid_runs_without_confirmation( true );
		FakeDeepL::let_a_minute_pass();
		$this->deepl->requests = array();

		$error    = $this->run_ability( 'sitechorus/resolve-conflict', $take );
		$data     = $this->assert_refused( $error, 'sitechorus_estimate_required', 409 );
		$estimate = $data['details']['estimate'];

		$this->assertSame( $estimate['id'], $data['details']['estimate_id'] );
		$this->assertSame( 'take', $estimate['operation'] );
		$this->assertSame( 1, $estimate['segments'] );
		$this->assertSame( 'characters', $estimate['unit'] );
		$this->assertSame( mb_strlen( 'Mulch keeps the soil moist for days.' ), $estimate['characters'] );
		$this->assertIsInt( $estimate['allowance']['left'] );
		$this->assertSame( array( 'GET /v2/usage' ), $this->calls(), 'The dry run asked for the plan\'s use and translated nothing.' );
		$this->assertSame( array( $mulch ), array_column( $this->sync_report( $post )['conflicts'], 'key' ), 'The decision is still open.' );

		// With the estimate's ID the one-part run starts and translates that part.
		$started = $this->answer( 'sitechorus/resolve-conflict', $take + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( $estimate['id'], $started['job']['id'] );

		$job = $this->work( $estimate['id'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( mb_strlen( 'Mulch keeps the soil moist for days.' ), $job['spent'] );
		$this->assertStringContainsString( '[DE] Mulch keeps the soil moist for days.', (string) get_post_field( 'post_content', $translation->ref->id ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_key_deepl_refused_reaches_the_agent_with_its_next_step(): void {
		$this->save_key();
		$this->deepl->revoke_key( FakeDeepL::FREE_KEY );

		$error = $this->run_ability( 'sitechorus/estimate-job', self::deepl_run( $this->three_paragraphs() ) );
		$data  = $this->assert_refused( $error, 'sitechorus_source_unavailable', 409 );

		$this->assertSame( 'key_refused', $data['details']['reason'] );
		$this->assertSame( 'Replace the key in Translation sources.', $data['next_step']['text'] );
		$this->assertSame( array( 'GET /v2/usage' ), $this->calls(), 'Nothing was translated.' );

		$this->deepl->requests = array();
		$deepl                 = $this->listed();

		$this->assertFalse( $deepl['ready'] );
		$this->assertSame( 'key_refused', $deepl['reason'] );
		$this->assertSame( 'refused', $deepl['key']['state'] );
		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, (string) wp_json_encode( $this->answer( 'sitechorus/get-status' ) ) );
		$this->assertSame( array(), $this->calls() );
	}

	/**
	 * The body of a run of one post into German with DeepL.
	 *
	 * @param int $post Post.
	 * @return array<string,mixed>
	 */
	private static function deepl_run( int $post ): array {
		return array(
			'selection' => array( 'ids' => array( $post ) ),
			'editions'  => array( 'de' ),
			'source'    => 'deepl',
		);
	}
}
