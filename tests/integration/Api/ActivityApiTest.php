<?php
/**
 * The activity log through `GET /activity`: kinds, filters and paging.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\ApiTestCase;

final class ActivityApiTest extends ApiTestCase {

	private int $lena;

	private int $tom;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', ( new ActivityLog() )->name() ) );

		$this->lena = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		$this->tom  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->login_with_application_password( $this->lena );
	}

	public function test_entries_carry_their_kind_and_every_filter_narrows_the_list(): void {
		$tool = '01JC0000000000000000000000';
		$this->entry( 'edition_created', 'Added the language German (de).', Actor::user( $this->lena ), null, 'de', '2026-11-01 09:00:00' );
		$this->entry( 'run_started', 'Started a run: 2 posts into German and French with WordPress AI.', Actor::user( $this->tom ), null, 'de,fr', '2026-11-03 10:00:00' );
		$this->entry( 'marked_up_to_date', 'Marked post 41 as up to date.', Actor::client( $this->lena, 'sitechorus-cli', $tool ), ObjectRef::post( 41 ), 'fr', '2026-11-05 11:00:00' );
		$this->entry( 'roles_changed', 'Changed who can translate.', Actor::user( $this->lena ), null, '', '2026-11-07 12:00:00' );
		$this->entry( 'tool_connected', 'Connected the tool "SiteChorus CLI".', Actor::client( $this->lena, 'sitechorus-cli', $tool ), null, '', '2026-11-09 13:00:00' );
		$this->entry( 'linked', 'Linked term 7 (German) and term 8 (English) as translations of each other.', Actor::user( $this->tom ), ObjectRef::term( 7 ), 'de', '2026-11-09 14:00:00' );

		$all = $this->data( $this->api( 'GET', '/activity' ) );
		$this->assertSame( array( 'linked', 'tool_connected', 'roles_changed', 'marked_up_to_date', 'run_started', 'edition_created' ), array_column( $all['items'], 'action' ) );
		$this->assertSame( array( 'translations', 'tools', 'settings', 'translations', 'runs', 'languages' ), array_column( $all['items'], 'kind' ) );

		$this->assertSame( array( 'linked', 'marked_up_to_date' ), $this->actions( array( 'kind' => 'translations' ) ) );
		$this->assertSame( array( 'tool_connected' ), $this->actions( array( 'kind' => 'tools' ) ) );
		$this->assertSame( array( 'linked', 'run_started' ), $this->actions( array( 'user' => (string) $this->tom ) ) );
		$this->assertSame( array( 'tool_connected', 'marked_up_to_date' ), $this->actions( array( 'connection' => $tool ) ) );
		$this->assertSame( array( 'linked', 'run_started', 'edition_created' ), $this->actions( array( 'edition' => 'de' ) ), 'A run over several languages counts for each.' );
		$this->assertSame( array( 'marked_up_to_date', 'run_started' ), $this->actions( array( 'edition' => 'fr' ) ) );
		$this->assertSame( array( 'marked_up_to_date' ), $this->actions( array( 'object' => 'post:41' ) ) );
		$this->assertSame( array( 'linked' ), $this->actions( array( 'object' => 'term:7' ) ) );
		$this->assertSame( array(), $this->actions( array( 'object' => 'post:7' ) ) );
		$this->assertSame(
			array( 'roles_changed', 'marked_up_to_date' ),
			$this->actions(
				array(
					'after'  => '2026-11-05',
					'before' => '2026-11-08',
				)
			)
		);
		$this->assertSame( array( 'linked' ), $this->actions( array( 'after' => '2026-11-09T15:30:00+02:00' ) ), 'Times with a zone are compared in UTC.' );
		$this->assertSame(
			array( 'run_started' ),
			$this->actions(
				array(
					'kind'    => 'runs',
					'edition' => 'fr',
					'user'    => (string) $this->tom,
				)
			),
			'Filters combine.'
		);
	}

	public function test_filtered_lists_page_with_the_cursor(): void {
		for ( $index = 1; $index <= 7; $index++ ) {
			$this->entry( 'run_started', 'Started run ' . $index . '.', Actor::user( $this->lena ), null, 'de', '2026-11-0' . $index . ' 08:00:00' );
			$this->entry( 'edition_updated', 'Changed German ' . $index . '.', Actor::user( $this->lena ), null, 'de', '2026-11-0' . $index . ' 09:00:00' );
		}

		$first = $this->data(
			$this->api(
				'GET',
				'/activity',
				array(
					'kind'  => 'runs',
					'limit' => '3',
				)
			)
		);
		$this->assertSame( array( 'Started run 7.', 'Started run 6.', 'Started run 5.' ), array_column( $first['items'], 'message' ) );
		$this->assertIsString( $first['next_cursor'] );

		$second = $this->data(
			$this->api(
				'GET',
				'/activity',
				array(
					'kind'   => 'runs',
					'limit'  => '3',
					'cursor' => $first['next_cursor'],
				)
			)
		);
		$this->assertSame( array( 'Started run 4.', 'Started run 3.', 'Started run 2.' ), array_column( $second['items'], 'message' ) );

		$third = $this->data(
			$this->api(
				'GET',
				'/activity',
				array(
					'kind'   => 'runs',
					'limit'  => '3',
					'cursor' => $second['next_cursor'],
				)
			)
		);
		$this->assertSame( array( 'Started run 1.' ), array_column( $third['items'], 'message' ) );
		$this->assertNull( $third['next_cursor'] );
	}

	public function test_filters_that_are_not_valid_are_listed(): void {
		// The schema refuses an unknown kind and a malformed object before the handler.
		$error = $this->assert_error(
			$this->api(
				'GET',
				'/activity',
				array(
					'kind'   => 'everything',
					'object' => '41',
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assertSame( array( 'kind', 'object' ), array_keys( $error['data']['details']['params'] ) );

		$error = $this->assert_error(
			$this->api(
				'GET',
				'/activity',
				array(
					'connection' => 'not-a-connection',
					'edition'    => 'German',
					'after'      => 'yesterday',
					'before'     => '2026-11-10 12:00',
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assertSame( array( 'connection', 'edition', 'after', 'before' ), array_column( $error['data']['details']['errors'], 'field' ) );
	}

	public function test_only_people_who_manage_read_the_log(): void {
		$this->login_with_application_password( $this->tom );

		$this->assert_error( $this->api( 'GET', '/activity' ), 403, 'sitechorus_forbidden' );
	}

	/**
	 * Actions of the entries a filtered request lists.
	 *
	 * @param array<string,string> $query Filters.
	 * @return list<string>
	 */
	private function actions( array $query ): array {
		return array_column( $this->data( $this->api( 'GET', '/activity', $query ) )['items'], 'action' );
	}

	/**
	 * An entry written at a given time.
	 *
	 * @param string         $action  Action.
	 * @param string         $message Sentence.
	 * @param Actor          $actor   Who.
	 * @param ObjectRef|null $item    Object.
	 * @param string         $edition Edition IDs.
	 * @param string         $time    UTC time.
	 */
	private function entry( string $action, string $message, Actor $actor, ?ObjectRef $item, string $edition, string $time ): void {
		global $wpdb;

		$log = new ActivityLog();
		$id  = $log->record( $actor, $action, $message, $item, $edition );
		$wpdb->update( $log->name(), array( 'created_at' => $time ), array( 'activity_id' => $id ) );
	}
}
