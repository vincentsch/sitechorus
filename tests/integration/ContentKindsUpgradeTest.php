<?php
/**
 * Upgrading a site with runs and templates to job items of every kind.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Api\RestApi;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\ContentHooks;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Jobs\Runner;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ContentKindsMigration;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Tests\Support\UpgradeTestCase;
use WP_REST_Request;

final class ContentKindsUpgradeTest extends UpgradeTestCase {

	public function test_old_runs_read_as_posts_and_existing_templates_join_the_main_edition(): void {
		global $wpdb;

		$items_table = $wpdb->prefix . 'sitechorus_job_items';
		$jobs_table  = $wpdb->prefix . 'sitechorus_jobs';

		// A run made on the current schema, whose rows are then put back into
		// the tables exactly as the schema 5 migration creates them.
		$this->start_at_schema_version( ( new SchemaManager() )->target_version() );
		( new EditionService() )->create(
			Actor::system(),
			array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			)
		);
		$seed   = $this->seed_existing_site();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$source = $seed['posts'][0];
		$job_id = $this->finished_manual_run( $admin, $source );

		$jobs  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $jobs_table ), ARRAY_A );
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $items_table ), ARRAY_A );
		$this->assertCount( 1, $items );

		$wpdb->query( "DROP TABLE IF EXISTS {$jobs_table}, {$items_table}" );
		$this->start_at_schema_version( 5 );

		foreach ( $jobs as $row ) {
			$wpdb->insert( $jobs_table, $row );
		}
		foreach ( $items as $row ) {
			unset( $row['object_kind'] );
			$this->assertNotFalse( $wpdb->insert( $items_table, $row ) );
		}

		$this->assertNotContains( 'object_kind', $this->columns( $items_table ) );
		$this->assertSame( array( 'source_post', 'edition' ), $this->pair_columns( $items_table ) );

		// Templates and parts that existed before they were translatable: no edition.
		remove_action( 'wp_insert_post', array( ContentHooks::class, 'post_saved' ), 10 );
		try {
			$part     = $this->site_post( 'wp_template_part', 'header', 'Header' );
			$template = $this->site_post( 'wp_template', 'single', 'Single Posts' );
		} finally {
			ContentHooks::register_hooks();
		}
		wp_set_object_terms( $part, array( 'header' ), 'wp_template_part_area' );

		$old_keys = array_values(
			array_filter(
				( new TranslatableTypes() )->keys(),
				static fn ( string $key ): bool => ! in_array( substr( $key, strlen( ObjectRef::POST ) + 1 ), TranslatableTypes::SITE_BUILDING_POST_TYPES, true )
			)
		);
		update_option(
			Backfill::STATE_OPTION,
			array(
				'covered' => $old_keys,
				'pending' => array(),
			),
			false
		);
		as_unschedule_all_actions( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		// Sites before schema 6 have no own counts.
		delete_metadata( 'term', 0, OwnCounts::META, '', true );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );

		// Terms count their published posts straight away.
		$this->assertSame( 1, OwnCounts::of( $seed['terms'][0] ) );
		$this->assertSame( 1, OwnCounts::of( $seed['terms'][1] ) );

		// The table gained the kind, every old row is a post, and the key covers the kind.
		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assertContains( 'object_kind', $this->columns( $items_table ) );
		$this->assertSame( JobItemsTable::PAIR_COLUMNS, $this->pair_columns( $items_table ) );
		$this->assertSame( 'post', $wpdb->get_var( $wpdb->prepare( 'SELECT object_kind FROM %i', $items_table ) ) );

		$stored = ( new JobItemsTable() )->for_job( $job_id );
		$this->assertSame( ObjectRef::POST, $stored[0]->object_kind );
		$this->assertSame( $source, $stored[0]->source_post );

		$job = $this->get_job( $admin, $job_id );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( $source, $job['items'][0]['post'] );
		$this->assertSame( 'done', $job['items'][0]['status'] );
		$this->assertSame( (int) $items[0]['target_post'], $job['items'][0]['translation'] );

		// The new types are worked through in the background.
		$backfill = new Backfill();
		$this->assertContains( 'post:wp_template_part', $backfill->pending() );
		$this->assertContains( 'post:wp_template', $backfill->pending() );
		$this->assertNotFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ) );
		$this->assertNull( ( new EditionTerms() )->edition_of( ( new \SiteChorus\Content\ContentObjects() )->get( ObjectRef::post( $part ) ) ) );

		$runs = 0;
		while ( array() !== $backfill->pending() && $runs < 20 ) {
			$backfill->run_batch();
			++$runs;
		}

		foreach ( array( $part, $template ) as $id ) {
			$this->assertSame( 'en', ( new EditionTerms() )->edition_of( ( new \SiteChorus\Content\ContentObjects() )->get( ObjectRef::post( $id ) ) ) );
			$this->assertSame( 'en', ( new IndexTable() )->find( ObjectRef::post( $id ) )['edition'] ?? null );
		}
		$this->assertSame( 'header', get_post_field( 'post_name', $part ), 'Joining the edition keeps the slug.' );

		$this->assert_existing_site_intact( $seed );

		// Running the step again changes nothing; a lost table comes back in its final shape.
		( new ContentKindsMigration() )->setup();
		$this->assertSame( JobItemsTable::PAIR_COLUMNS, $this->pair_columns( $items_table ) );

		$wpdb->query( "DROP TABLE IF EXISTS {$items_table}" );
		$this->assertContains( $items_table, ( new SchemaManager() )->repair() );
		$this->assertContains( 'object_kind', $this->columns( $items_table ) );
		$this->assertSame( JobItemsTable::PAIR_COLUMNS, $this->pair_columns( $items_table ) );
	}

	public function test_a_new_site_gets_the_final_shape_through_every_step(): void {
		global $wpdb;

		$items_table = $wpdb->prefix . 'sitechorus_job_items';
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sitechorus_jobs, {$items_table}" );

		$this->start_at_schema_version( ( new SchemaManager() )->target_version() );

		$this->assertContains( 'object_kind', $this->columns( $items_table ) );
		$this->assertSame( JobItemsTable::PAIR_COLUMNS, $this->pair_columns( $items_table ) );
		$this->assertNull( ( new SchemaManager() )->failure() );
	}

	/**
	 * A finished copy run of one post into German, started by a person.
	 *
	 * @param int $admin  Administrator.
	 * @param int $source Post.
	 * @return string Run ID.
	 */
	private function finished_manual_run( int $admin, int $source ): string {
		wp_set_current_user( $admin );

		try {
			$started = ( new JobService() )->start(
				Actor::user( $admin ),
				RunRequest::from_body(
					array(
						'selection' => array( 'ids' => array( $source ) ),
						'editions'  => array( 'de' ),
						'source'    => 'manual',
					)
				),
				false
			);
			$job_id  = (string) $started['job']['id'];

			$actions = 0;
			while ( $actions < 10 && 'done' !== $this->get_job( $admin, $job_id )['status'] ) {
				( new Runner() )->run( $job_id );
				++$actions;
			}
		} finally {
			wp_set_current_user( 0 );
		}

		$this->assertSame( 'done', $this->get_job( $admin, $job_id )['status'] );

		return $job_id;
	}

	/**
	 * `GET /jobs/{id}` as an administrator.
	 *
	 * @param int    $admin  Administrator.
	 * @param string $job_id Run ID.
	 * @return array<string,mixed>
	 */
	private function get_job( int $admin, string $job_id ): array {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( $admin );
		$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();

		try {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/jobs/' . $job_id ) );
		} finally {
			unset( $GLOBALS['wp_rest_application_password_uuid'] );
			remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		}

		$data = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );

		return $data;
	}

	/**
	 * A published template or template part of the active theme.
	 *
	 * @param string $type  Post type.
	 * @param string $slug  Slug.
	 * @param string $title Title.
	 * @return int
	 */
	private function site_post( string $type, string $slug, string $title ): int {
		$id = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_name'    => $slug,
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>{$title}</p>\n<!-- /wp:paragraph -->",
			),
			true
		);
		$this->assertIsInt( $id );
		wp_set_object_terms( $id, array( get_stylesheet() ), 'wp_theme' );

		return $id;
	}

	/**
	 * Columns of the `pair` key, in order.
	 *
	 * @param string $table Table.
	 * @return list<string>
	 */
	private function pair_columns( string $table ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'pair' ), ARRAY_A );
		usort( $rows, static fn ( array $a, array $b ): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'] );

		return array_map( static fn ( array $row ): string => strtolower( (string) $row['Column_name'] ), $rows );
	}
}
