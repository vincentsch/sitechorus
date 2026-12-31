<?php
/**
 * The two rules of the abilities that are stricter than the REST API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Abilities;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Tests\Support\AbilitiesTestCase;

final class AbilitySafetyTest extends AbilitiesTestCase {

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
	 * Runs and estimates in the jobs table.
	 */
	private static function stored_runs(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ( new JobsTable() )->name() ) );
	}

	/**
	 * A German translation with two parts edited by hand whose originals
	 * then changed: two decisions.
	 *
	 * @return array{source:int,target:int,keys:list<string>}
	 */
	private function decisions(): array {
		$source = $this->format_post( 'classic-page.html', 'Our allotment' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		$this->edit_parts(
			$target,
			array(
				'html/h3' => 'Was wir anbauen',
				$this->key_of( $target, 'Tomatoes and peppers' ) => 'Tomaten und Paprika',
			)
		);
		$this->edit(
			$source,
			array(
				'What we grow'         => 'What we grow each year',
				'Tomatoes and peppers' => 'Tomatoes and sweet peppers',
			)
		);

		$keys = array_column( $this->sync_report( $source )['conflicts'], 'key' );
		$this->assertCount( 2, $keys );

		return array(
			'source' => $source,
			'target' => $target,
			'keys'   => $keys,
		);
	}

	public function test_destructive_abilities_change_the_site_only_with_confirm(): void {
		$this->add_edition( 'fr', 'French', false );

		$error = $this->run_ability( 'sitechorus/launch-edition', array( 'id' => 'fr' ) );
		$data  = $this->assert_refused( $error, 'sitechorus_confirmation_required', 400 );
		$this->assertSame( 'Run it with dry_run: true, show the summary to the person, and run it again with confirm: true if they agree.', $data['next_step']['text'] );
		$this->assertStringStartsWith( 'This changes the site only with confirm: true. Nothing was changed. ', $error->get_error_message() );
		$this->assertFalse( ( new EditionRegistry() )->get( 'fr' )->is_live() );

		$preview = $this->answer(
			'sitechorus/launch-edition',
			array(
				'id'      => 'fr',
				'dry_run' => true,
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertFalse( ( new EditionRegistry() )->get( 'fr' )->is_live(), 'A dry run launches nothing.' );

		$this->answer(
			'sitechorus/launch-edition',
			array(
				'id'      => 'fr',
				'confirm' => true,
			)
		);
		$this->assertTrue( ( new EditionRegistry() )->get( 'fr' )->is_live() );

		// Recording a translation as current, and settling a decision, ask the same.
		$decisions = $this->decisions();
		$address   = array(
			'kind'    => 'post',
			'id'      => $decisions['source'],
			'edition' => 'de',
		);

		$this->assert_refused( $this->run_ability( 'sitechorus/mark-up-to-date', $address ), 'sitechorus_confirmation_required', 400 );

		$keep = $address + array(
			'key'        => $decisions['keys'][0],
			'resolution' => 'keep',
		);
		$this->assert_refused( $this->run_ability( 'sitechorus/resolve-conflict', $keep ), 'sitechorus_confirmation_required', 400 );
		$this->assertCount( 2, $this->sync_report( $decisions['source'] )['conflicts'] );

		$kept = $this->answer( 'sitechorus/resolve-conflict', $keep + array( 'confirm' => true ) );
		$this->assertSame( array( $decisions['keys'][1] ), array_column( $kept['conflicts'], 'key' ) );

		$keep_other = $address + array(
			'key'        => $decisions['keys'][1],
			'resolution' => 'keep',
			'confirm'    => true,
		);
		$this->answer( 'sitechorus/resolve-conflict', $keep_other );

		$marked = $this->answer( 'sitechorus/mark-up-to-date', $address + array( 'confirm' => true ) );
		$this->assertSame( 'up_to_date', $marked['status'], (string) wp_json_encode( $marked ) );
	}

	public function test_a_run_with_a_paid_source_starts_only_with_a_confirmed_estimate_even_with_the_site_setting_on(): void {
		$post = $this->format_post( 'blocks-post.html' );
		$run  = array(
			'selection' => array( 'ids' => array( $post ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);

		foreach ( array( false, true ) as $setting ) {
			$this->paid_runs_without_confirmation( $setting );

			foreach ( array( array(), array( 'dry_run' => true ) ) as $more ) {
				$error = $this->run_ability( 'sitechorus/create-job', $run + $more );
				$data  = $this->assert_refused( $error, 'sitechorus_estimate_required', 409 );

				$this->assertSame( array( 'source' => 'wordpress-ai' ), $data['details'] );
				$this->assertSame( 'Call sitechorus/estimate-job with the same arguments and show the estimate to the person. If they agree, call sitechorus/create-job again with confirm_estimate set to the estimate\'s id.', $data['next_step']['text'] );
				$this->assertStringStartsWith( 'WordPress AI costs money, so sitechorus/create-job needs confirm_estimate. Nothing was started. ', $error->get_error_message() );
			}
		}

		$this->assertSame( 0, self::stored_runs(), 'Nothing was estimated or started.' );

		$estimate = $this->answer( 'sitechorus/estimate-job', $run );
		$this->assertIsString( $estimate['id'] );

		$started = $this->answer( 'sitechorus/create-job', $run + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( $estimate['id'], $started['job']['id'] );
		$this->assertSame( 'queued', $started['job']['status'] );

		// A retry of failed items without a source uses the paid source of the run it retries.
		$retry = $this->run_ability( 'sitechorus/create-job', array( 'selection' => array( 'job_items_failed_of' => $estimate['id'] ) ) );
		$this->assertSame( array( 'source' => 'wordpress-ai' ), $this->assert_refused( $retry, 'sitechorus_estimate_required', 409 )['details'] );

		// A free source needs no estimate.
		$copied = $this->answer( 'sitechorus/create-job', array( 'source' => 'manual' ) + $run );
		$this->assertSame( 'queued', $copied['job']['status'] );
	}

	public function test_a_confirmed_take_with_a_paid_source_needs_the_estimate_of_its_one_part_run(): void {
		$decisions = $this->decisions();
		$take      = array(
			'kind'       => 'post',
			'id'         => $decisions['source'],
			'edition'    => 'de',
			'key'        => $decisions['keys'][0],
			'resolution' => 'take',
			'source'     => 'wordpress-ai',
		);

		// The confirm rule comes first.
		$this->assert_refused( $this->run_ability( 'sitechorus/resolve-conflict', $take ), 'sitechorus_confirmation_required', 400 );

		$estimate = null;

		foreach ( array( false, true ) as $setting ) {
			$this->paid_runs_without_confirmation( $setting );

			$error = $this->run_ability( 'sitechorus/resolve-conflict', $take + array( 'confirm' => true ) );
			$data  = $this->assert_refused( $error, 'sitechorus_estimate_required', 409 );

			$estimate = $data['details']['estimate'];
			$this->assertSame( $estimate['id'], $data['details']['estimate_id'] );
			$this->assertSame( 1, $estimate['segments'], 'The estimate of the one-part run.' );
			$this->assertTrue( $estimate['paid'] );
			$this->assertSame( 'take', $estimate['operation'] );
			$this->assertSame( 'Show the estimate to the person. If they agree, call sitechorus/resolve-conflict again with confirm: true and confirm_estimate set to the estimate\'s id.', $data['next_step']['text'] );
			$this->assertStringStartsWith( 'This take costs money, so sitechorus/resolve-conflict needs confirm_estimate. Nothing was changed. ', $error->get_error_message() );
			$this->assertSame( array(), array_filter( array_column( $this->data( $this->api( 'GET', '/jobs' ) )['items'], 'status' ), static fn ( string $status ): bool => 'estimated' !== $status ), 'No run started.' );
		}

		$started = $this->answer(
			'sitechorus/resolve-conflict',
			$take + array(
				'confirm'          => true,
				'confirm_estimate' => $estimate['id'],
			)
		);
		$this->assertSame( $estimate['id'], $started['job']['id'] );
		$this->assertSame( 'queued', $started['job']['status'] );

		// A dry run answers the estimate without the confirm rule.
		$take['key'] = $decisions['keys'][1];
		$preview     = $this->answer( 'sitechorus/resolve-conflict', $take + array( 'dry_run' => true ) );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 1, $preview['estimate']['segments'] );
	}

	public function test_a_take_of_a_part_the_original_no_longer_has_goes_on_without_an_estimate(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		$this->edit_parts( $target, array( 'blocks/4/1/p' => 'Deine Tomaten danken es dir.' ) );
		$this->edit( $source, array( "\n\n<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->" => '' ) );
		$this->assertSame( array( 'removed/blocks/4/1/p' ), array_column( $this->sync_report( $source )['conflicts'], 'key' ) );

		$taken = $this->answer(
			'sitechorus/resolve-conflict',
			array(
				'kind'       => 'post',
				'id'         => $source,
				'edition'    => 'de',
				'key'        => 'removed/blocks/4/1/p',
				'resolution' => 'take',
				'confirm'    => true,
			)
		);

		$this->assertSame( array(), $taken['conflicts'] );
		$this->assertStringNotContainsString( 'Deine Tomaten danken es dir.', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_an_ability_runs_as_the_wordpress_user_even_when_the_request_carries_a_token(): void {
		$admin  = get_current_user_id();
		$tokens = $this->device_login( $this->translator(), 'read write translate' );

		// The translator's token reaches the server with the administrator's own login.
		wp_set_current_user( $admin );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['access_token'];

		$created = $this->answer(
			'sitechorus/create-edition',
			array(
				'id'       => 'fr',
				'language' => 'fr',
				'locale'   => 'fr_FR',
				'name'     => 'French',
			)
		);

		$this->assertTrue( $created['changed'] );
		$this->assertSame( $admin, get_current_user_id() );

		$entry = $this->activity_of( $admin )[0];
		$this->assertSame( 'edition_created', $entry['action'] );
		$this->assertSame( 'api', $entry['channel'] );
		$this->assertSame( '', $entry['connection'], 'Not the connection of the token.' );
	}
}
