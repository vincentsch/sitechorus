<?php
/**
 * Idempotency keys on API writes.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Api\Caller;
use SiteChorus\Api\Idempotency;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Storage\IdempotencyTable;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_REST_Request;
use WP_REST_Response;

final class IdempotencyTest extends ApiTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->admin = $this->admin();
		$this->login_with_application_password( $this->admin );
	}

	/**
	 * POST /editions with a key.
	 *
	 * @param string              $key    Idempotency key.
	 * @param array<string,mixed> $fields Edition fields.
	 * @param array<string,mixed> $query  Query parameters.
	 */
	private function create( string $key, array $fields = array(), array $query = array() ): WP_REST_Response {
		return $this->api(
			'POST',
			'/editions',
			$query,
			$fields + array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			),
			array( 'Idempotency-Key' => $key )
		);
	}

	private function edition_ids(): array {
		wp_cache_flush();

		return array_column( ( new EditionsStore() )->load()->to_array()['editions'], 'id' );
	}

	private function records(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_idempotency" );
	}

	public function test_a_repeat_returns_the_first_response_without_changing_anything_again(): void {
		$first    = $this->create( 'create-de-1' );
		$activity = $this->activity_actions();

		$this->assertSame( 201, $first->get_status() );
		$this->assertArrayNotHasKey( Idempotency::REPLAYED_HEADER, $first->get_headers() );

		$repeat = $this->create( 'create-de-1' );

		$this->assertSame( 201, $repeat->get_status() );
		$this->assertSame( $this->data( $first ), $this->data( $repeat ) );
		$this->assertSame( 'true', $repeat->get_headers()[ Idempotency::REPLAYED_HEADER ] );
		$this->assertSame( array( 'en', 'de' ), $this->edition_ids() );
		$this->assertSame( $activity, $this->activity_actions(), 'Nothing ran again.' );
	}

	public function test_the_same_key_with_different_parameters_or_another_route_is_a_conflict(): void {
		$this->create( 'shared-key' );

		$this->assert_error( $this->create( 'shared-key', array( 'name' => 'Deutsch' ) ), 409, 'sitechorus_idempotency_conflict' );
		$this->assert_error( $this->api( 'POST', '/editions/de/launch', array(), null, array( 'Idempotency-Key' => 'shared-key' ) ), 409, 'sitechorus_idempotency_conflict' );
		$this->assertSame( 'hidden', $this->data( $this->api( 'GET', '/editions/de' ) )['state'], 'The launch did not run.' );
	}

	public function test_two_users_with_the_same_key_never_see_each_others_results(): void {
		$this->create( 'my-key' );

		$other = $this->admin();
		$this->login_with_application_password( $other );

		// The same request runs for the other user, and is refused because German exists now.
		$this->assert_error( $this->create( 'my-key' ), 409, 'sitechorus_edition_exists' );

		$french = $this->create(
			'my-key-2',
			array(
				'id'       => 'fr',
				'language' => 'fr',
				'locale'   => 'fr_FR',
				'name'     => 'French',
			)
		);
		$this->assertSame( 201, $french->get_status() );
		$this->assertSame( array( 'en', 'de', 'fr' ), $this->edition_ids() );

		// The first user's key still answers with their own result.
		$this->login_with_application_password( $this->admin );
		$repeat = $this->create( 'my-key' );
		$this->assertSame( 201, $repeat->get_status() );
		$this->assertSame( 'de', $this->data( $repeat )['edition']['id'] );
	}

	public function test_a_duplicate_arriving_while_the_first_runs_is_told_to_retry_and_only_one_change_happens(): void {
		$duplicates = array();

		// The duplicate arrives while the first request is saving the editions.
		$arrive = function () use ( &$duplicates, &$arrive ): void {
			remove_action( 'update_option_' . EditionsStore::OPTION, $arrive );
			$duplicates[] = $this->create( 'double-click' );
			$duplicates[] = $this->create( 'double-click', array( 'name' => 'Deutsch' ) );
		};
		add_action( 'update_option_' . EditionsStore::OPTION, $arrive );

		$first = $this->create( 'double-click' );

		$this->assertSame( 201, $first->get_status() );
		$this->assertCount( 2, $duplicates );

		$this->assert_error( $duplicates[0], 409, 'sitechorus_idempotency_in_progress' );
		$this->assertSame( (string) Idempotency::RETRY_AFTER, $duplicates[0]->get_headers()['Retry-After'] );
		$this->assert_error( $duplicates[1], 409, 'sitechorus_idempotency_conflict' );

		$this->assertSame( array( 'en', 'de' ), $this->edition_ids() );
		$this->assertSame( 1, count( array_keys( $this->activity_actions(), 'edition_created', true ) ), 'One change.' );

		// Once the first finished, the duplicate gets its response.
		$this->assertSame( $this->data( $first ), $this->data( $this->create( 'double-click' ) ) );
	}

	public function test_a_dry_run_neither_reads_nor_stores_the_key(): void {
		$preview = $this->create( 'try-then-do', array(), array( 'dry_run' => 'true' ) );

		$this->assertSame( 200, $preview->get_status() );
		$this->assertTrue( $this->data( $preview )['dry_run'] );
		$this->assertSame( 0, $this->records() );
		$this->assertSame( array( 'en' ), $this->edition_ids() );

		$real = $this->create( 'try-then-do' );
		$this->assertSame( 201, $real->get_status() );
		$this->assertFalse( $this->data( $real )['dry_run'] );
		$this->assertSame( array( 'en', 'de' ), $this->edition_ids() );

		// A dry run after the real call is still a dry run, not a replay.
		$again = $this->create( 'try-then-do', array(), array( 'dry_run' => 'true' ) );
		$this->assert_error( $again, 409, 'sitechorus_edition_exists' );
		$this->assertArrayNotHasKey( Idempotency::REPLAYED_HEADER, $again->get_headers() );
	}

	public function test_query_parameters_are_part_of_the_fingerprint_of_a_delete(): void {
		$this->create( 'setup-de' );
		$this->create(
			'setup-fr',
			array(
				'id'       => 'fr',
				'language' => 'fr',
				'locale'   => 'fr_FR',
				'name'     => 'French',
			)
		);
		self::factory()->post->create();
		$german = self::factory()->post->create();
		$this->api(
			'POST',
			'/groups',
			array(),
			array(
				'members' => array(
					array(
						'kind' => 'post',
						'id'   => $german - 1,
					),
					array(
						'kind'    => 'post',
						'id'      => $german,
						'edition' => 'de',
					),
				),
			)
		);

		$headers = array( 'Idempotency-Key' => 'delete-de' );
		$deleted = $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'fr' ), null, $headers );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertSame( 'fr', $this->data( $deleted )['reassign_to'] );

		$this->assert_error( $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'en' ), null, $headers ), 409, 'sitechorus_idempotency_conflict' );

		$repeat = $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'fr' ), null, $headers );
		$this->assertSame( $this->data( $deleted ), $this->data( $repeat ) );
		$this->assertSame( 'true', $repeat->get_headers()[ Idempotency::REPLAYED_HEADER ] );
	}

	public function test_a_replayed_delete_still_names_what_it_removed_by_title(): void {
		$this->add_edition( 'de', 'German' );
		$english = self::factory()->post->create( array( 'post_title' => 'Rye bread' ) );
		$german  = self::factory()->post->create( array( 'post_title' => 'Roggenbrot' ) );
		$this->api(
			'POST',
			'/groups',
			array(),
			array(
				'members' => array(
					array(
						'kind' => 'post',
						'id'   => $english,
					),
					array(
						'kind'    => 'post',
						'id'      => $german,
						'edition' => 'de',
					),
				),
			)
		);
		$term = \SiteChorus\Editions\EditionContext::creating_in( 'de', fn () => self::factory()->category->create( array( 'name' => 'Brot' ) ) );

		$query   = array( 'delete_content' => 'true' );
		$preview = $this->data( $this->api( 'DELETE', '/editions/de', $query + array( 'dry_run' => 'true' ) ) );
		$this->assertSame(
			array(
				array(
					'kind'         => 'post',
					'id'           => $german,
					'type'         => 'post',
					'title'        => 'Roggenbrot',
					'left_group'   => true,
					'group_member' => null,
				),
			),
			$preview['trashed']
		);
		$this->assertSame( 'Brot', $preview['deleted_terms'][0]['title'] );
		$this->assertNull( $preview['deleted_terms'][0]['group_member'], 'A deleted term never names a member.' );
		$this->assertSame( 'category', $preview['deleted_terms'][0]['type'] );
		$this->assertFalse( $preview['deleted_terms'][0]['left_group'], 'The German category was never linked.' );

		$headers = array( 'Idempotency-Key' => 'delete-german' );
		$deleted = $this->api( 'DELETE', '/editions/de', $query, null, $headers );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertNull( get_term( $term ), 'The term is gone.' );
		$this->assertSame( $preview['trashed'], $this->data( $deleted )['trashed'] );
		$this->assertSame( $preview['deleted_terms'], $this->data( $deleted )['deleted_terms'] );

		// The stored answer keeps the term's name although the term no longer exists.
		$replayed = $this->api( 'DELETE', '/editions/de', $query, null, $headers );
		$this->assertSame( 'true', $replayed->get_headers()[ Idempotency::REPLAYED_HEADER ] );
		$this->assertSame( 'Brot', $this->data( $replayed )['deleted_terms'][0]['title'] );
		$this->assertSame( $this->data( $deleted ), $this->data( $replayed ) );

		// The real call says what it did, and the replay repeats it.
		$this->assertSame( array( 'Delete the language German.', 'Move 1 post to the trash.', 'Delete 1 term.' ), $preview['summary'] );
		$this->assertSame( array( 'Deleted the language German.', 'Moved 1 post to the trash.', 'Deleted 1 term.' ), $this->data( $deleted )['summary'] );
		$this->assertSame( $this->data( $deleted )['summary'], $this->data( $replayed )['summary'] );
	}

	public function test_a_replayed_move_still_names_the_member_that_stays_in_each_group(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );
		$link = function ( string $kind, int $french, int $german ): void {
			$this->api(
				'POST',
				'/groups',
				array(),
				array(
					'members' => array(
						array(
							'kind'    => $kind,
							'id'      => $french,
							'edition' => 'fr',
						),
						array(
							'kind'    => $kind,
							'id'      => $german,
							'edition' => 'de',
						),
					),
				)
			);
		};

		// French bread and pastry, each already translated into German.
		$bread   = self::factory()->post->create( array( 'post_title' => 'Pain de seigle au levain' ) );
		$brot    = self::factory()->post->create( array( 'post_title' => 'Roggenbrot mit Sauerteig' ) );
		$pastry  = self::factory()->category->create( array( 'name' => 'Pâtisserie' ) );
		$gebaeck = self::factory()->category->create( array( 'name' => 'Gebäck' ) );
		$link( 'post', $bread, $brot );
		$link( 'term', $pastry, $gebaeck );
		$alone    = \SiteChorus\Editions\EditionContext::creating_in( 'fr', fn () => self::factory()->post->create( array( 'post_title' => 'Tarte aux pommes' ) ) );
		$expected = array(
			array(
				'kind'         => 'post',
				'id'           => $bread,
				'type'         => 'post',
				'title'        => 'Pain de seigle au levain',
				'left_group'   => true,
				'group_member' => array(
					'id'    => $brot,
					'title' => 'Roggenbrot mit Sauerteig',
				),
				'post_status'  => 'publish',
				'role'         => null,
				'original'     => null,
			),
			array(
				'kind'         => 'post',
				'id'           => $alone,
				'type'         => 'post',
				'title'        => 'Tarte aux pommes',
				'left_group'   => false,
				'group_member' => null,
				'post_status'  => 'publish',
				'role'         => null,
				'original'     => null,
			),
			array(
				'kind'         => 'term',
				'id'           => $pastry,
				'type'         => 'category',
				'title'        => 'Pâtisserie',
				'left_group'   => true,
				'group_member' => array(
					'id'    => $gebaeck,
					'title' => 'Gebäck',
				),
				'post_status'  => null,
				'role'         => null,
				'original'     => null,
			),
		);

		$query   = array( 'reassign_to' => 'de' );
		$preview = $this->data( $this->api( 'DELETE', '/editions/fr', $query + array( 'dry_run' => 'true' ) ) );
		$this->assertSame( $expected, $preview['moved'] );

		$headers = array( 'Idempotency-Key' => 'delete-french' );
		$deleted = $this->api( 'DELETE', '/editions/fr', $query, null, $headers );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertSame( $expected, $this->data( $deleted )['moved'] );
		$this->assertNull( \SiteChorus\Content\GroupMeta::read( \SiteChorus\Content\ObjectRef::post( $bread ) )['group'], 'The French bread left its group and is a separate German post now.' );

		$replayed = $this->api( 'DELETE', '/editions/fr', $query, null, $headers );
		$this->assertSame( 'true', $replayed->get_headers()[ Idempotency::REPLAYED_HEADER ] );
		$this->assertSame( $expected, $this->data( $replayed )['moved'] );
	}

	public function test_refusals_are_stored_and_checks_run_before_any_replay(): void {
		$this->create( 'first' );

		$refused = $this->create( 'second' );
		$this->assert_error( $refused, 409, 'sitechorus_edition_exists' );

		$replayed = $this->create( 'second' );
		$this->assert_error( $replayed, 409, 'sitechorus_edition_exists' );
		$this->assertSame( 'true', $replayed->get_headers()[ Idempotency::REPLAYED_HEADER ] );

		// After losing the capability, the stored response is not handed out.
		( new \WP_User( $this->admin ) )->set_role( 'editor' );
		$this->assert_error( $this->create( 'first' ), 403, 'sitechorus_forbidden' );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$this->assert_error( $this->create( 'first' ), 401, 'sitechorus_authentication_required' );
	}

	public function test_a_replay_rechecks_access_to_the_objects_involved(): void {
		$this->add_edition( 'de', 'German' );
		add_role( 'sitechorus_test_translator', 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );
		$translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_translator' ) );
		$author     = self::factory()->user->create( array( 'role' => 'author' ) );
		$own        = static fn (): int => self::factory()->post->create(
			array(
				'post_author' => $translator,
				'post_status' => 'draft',
			)
		);
		$hand_over  = static fn ( int $post ): int => wp_update_post(
			array(
				'ID'          => $post,
				'post_author' => $author,
			)
		);
		$hand_back  = static fn ( int $post ): int => wp_update_post(
			array(
				'ID'          => $post,
				'post_author' => $translator,
			)
		);

		$this->login_with_application_password( $translator );

		// Copy: once the draft source belongs to someone else, the stored 201 is not handed out.
		$source = $own();
		$copy   = fn (): WP_REST_Response => $this->api( 'POST', "/content/post/{$source}/translations", array(), array( 'edition' => 'de' ), array( 'Idempotency-Key' => 'copy-source' ) );
		$first  = $copy();
		$this->assertSame( 201, $first->get_status() );

		$hand_over( $source );
		$this->assert_error( $copy(), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->api( 'POST', "/content/post/{$source}/translations", array(), array( 'edition' => 'de' ) ), 403, 'sitechorus_forbidden' );

		$hand_back( $source );
		$replay = $copy();
		$this->assertSame( 'true', $replay->get_headers()[ Idempotency::REPLAYED_HEADER ], 'The record stayed.' );
		$this->assertSame( $this->data( $first ), $this->data( $replay ) );

		// Link.
		$first_member = $own();
		$second       = $own();
		$link         = fn (): WP_REST_Response => $this->api(
			'POST',
			'/groups',
			array(),
			array(
				'members' => array(
					array(
						'kind' => 'post',
						'id'   => $first_member,
					),
					array(
						'kind'    => 'post',
						'id'      => $second,
						'edition' => 'de',
					),
				),
			),
			array( 'Idempotency-Key' => 'link-pair' )
		);
		$this->assertSame( 201, $link()->get_status() );
		$hand_over( $second );
		$this->assert_error( $link(), 403, 'sitechorus_forbidden_objects' );

		// Unlink.
		$hand_back( $second );
		$group  = $this->group_meta( ObjectRef::post( $second ) )['group'];
		$unlink = fn (): WP_REST_Response => $this->api( 'DELETE', "/groups/{$group}/members/post/{$second}", array(), null, array( 'Idempotency-Key' => 'unlink-second' ) );
		$this->assertSame( 200, $unlink()->get_status() );
		$hand_over( $second );
		$this->assert_error( $unlink(), 403, 'sitechorus_forbidden_objects' );
	}

	public function test_replaying_an_edition_delete_rechecks_the_moved_objects(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );
		add_role(
			'sitechorus_test_manager',
			'Language manager',
			array(
				'read'                 => true,
				'edit_posts'           => true,
				'edit_others_posts'    => true,
				'edit_published_posts' => true,
				Capabilities::MANAGE   => true,
			)
		);
		$manager = self::factory()->user->create( array( 'role' => 'sitechorus_test_manager' ) );
		$post    = self::factory()->post->create( array( 'post_author' => $this->admin ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $post ), 'de' );

		$this->login_with_application_password( $manager );
		$delete = fn (): WP_REST_Response => $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'fr' ), null, array( 'Idempotency-Key' => 'delete-german' ) );

		$first = $delete();
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( array( $post ), array_column( $this->data( $first )['moved'], 'id' ) );

		get_role( 'sitechorus_test_manager' )->remove_cap( 'edit_others_posts' );
		$error = $this->assert_error( $delete(), 403, 'sitechorus_forbidden_objects' );
		$this->assertSame( array( $post ), array_column( $error['data']['details']['objects'], 'id' ) );

		get_role( 'sitechorus_test_manager' )->add_cap( 'edit_others_posts' );
		$this->assertSame( $this->data( $first ), $this->data( $delete() ) );
	}

	public function test_invalid_keys_are_refused_and_nothing_runs(): void {
		$this->assert_error( $this->create( str_repeat( 'k', 256 ) ), 400, 'sitechorus_invalid_idempotency_key' );
		$this->assert_error( $this->create( 'has space' ), 400, 'sitechorus_invalid_idempotency_key' );
		$this->assertSame( array( 'en' ), $this->edition_ids() );
	}

	public function test_an_abandoned_claim_expires_after_five_minutes_and_records_after_a_day(): void {
		global $wpdb;

		$table = new IdempotencyTable();
		$hash  = hash( 'sha256', 'user:' . $this->admin . "\ncrashed" );

		// A request claimed the key and crashed before it finished.
		$this->assertNull( $table->claim( $hash, $this->admin, '', 'POST', '/sitechorus/v1/editions', 'x', Idempotency::RETENTION, Idempotency::ABANDON_AFTER ) );
		$this->assert_error( $this->create( 'crashed' ), 409, 'sitechorus_idempotency_conflict' );

		$wpdb->update( $table->name(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 6 * MINUTE_IN_SECONDS ) ), array( 'key_hash' => $hash ) );
		$this->assertSame( 201, $this->create( 'crashed' )->get_status() );

		// A day later the key is free again.
		$wpdb->update( $table->name(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ) ), array( 'key_hash' => $hash ) );
		$this->assert_error( $this->create( 'crashed', array( 'name' => 'Deutsch' ) ), 409, 'sitechorus_edition_exists' );

		// The daily cleanup removes old records only.
		$this->create( 'fresh', array( 'id' => 'fr' ) );
		$wpdb->update( $table->name(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ) ), array( 'key_hash' => $hash ) );
		$this->assertSame( 1, ( new Idempotency() )->prune() );
		$this->assertSame( 1, $this->records() );
	}

	public function test_a_write_that_fails_unexpectedly_gives_the_key_back(): void {
		$request = new WP_REST_Request( 'POST', '/sitechorus/v1/editions' );
		$request->set_header( Idempotency::HEADER, 'unlucky' );
		$caller = Caller::wordpress_login( $this->admin, Caller::METHOD_APPLICATION_PASSWORD );

		try {
			( new Idempotency() )->run(
				$request,
				$caller,
				static function (): WP_REST_Response {
					throw new \RuntimeException( 'Disk full.' );
				}
			);
			$this->fail( 'The failure was swallowed.' );
		} catch ( \RuntimeException $failure ) {
			$this->assertSame( 'Disk full.', $failure->getMessage() );
		}

		$this->assertSame( 0, $this->records(), 'The key is free for a retry.' );

		$retry = ( new Idempotency() )->run( $request, $caller, static fn (): WP_REST_Response => new WP_REST_Response( array( 'ok' => true ), 201 ) );
		$this->assertSame( 201, $retry->get_status() );
		$this->assertSame( 1, $this->records() );
	}

	public function test_the_daily_cleanup_is_scheduled_on_activation(): void {
		$this->assertNotFalse( wp_next_scheduled( 'sitechorus_prune_idempotency_keys' ) );
		$this->assertSame( 'daily', wp_get_schedule( 'sitechorus_prune_idempotency_keys' ) );
		$this->assertTrue( has_action( 'sitechorus_prune_idempotency_keys' ) );
	}
}
