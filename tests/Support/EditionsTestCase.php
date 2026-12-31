<?php
/**
 * Base class for tests of editions, groups and copying.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\Backfill;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TermMutationScope;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\SchemaManager;

/**
 * Starts every test on a freshly set up site: real tables, the main edition
 * `en` from the test site's language, and nothing else.
 */
abstract class EditionsTestCase extends SchemaTestCase {

	public function set_up(): void {
		parent::set_up();

		delete_option( SchemaManager::VERSION_OPTION );
		delete_option( EditionsStore::OPTION );
		delete_option( Backfill::STATE_OPTION );
		EditionContext::set_admin_edition( null );
		EditionContext::set_request( null );
		TermMutationScope::end();

		Lifecycle::activate_site();
	}

	public function tear_down(): void {
		EditionContext::set_request( null );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Add a language through the service, live by default.
	 *
	 * @param string              $id     Edition ID.
	 * @param string              $name   Name.
	 * @param bool                $live   Whether to launch it.
	 * @param array<string,mixed> $fields More fields.
	 */
	protected function add_edition( string $id, string $name, bool $live = true, array $fields = array() ): void {
		$service = new EditionService();
		$service->create(
			Actor::system(),
			array_merge(
				array(
					'id'       => $id,
					'language' => $id,
					'locale'   => $id . '_' . strtoupper( $id ),
					'name'     => $name,
				),
				$fields
			)
		);

		if ( $live ) {
			$service->launch( Actor::system(), $id );
		}
	}

	/**
	 * Edition of an object as SiteChorus reads it.
	 *
	 * @param ObjectRef $ref Object.
	 */
	protected function edition_of( ObjectRef $ref ): string {
		$members = new Members();

		return $members->edition_of( $members->objects()->get( $ref ) );
	}

	/**
	 * Edition stored in the taxonomy, or null.
	 *
	 * @param ObjectRef $ref Object.
	 */
	protected function stored_edition( ObjectRef $ref ): ?string {
		$object = ( new ContentObjects() )->get( $ref );

		return ( new EditionTerms() )->edition_of( $object );
	}

	/**
	 * Index row of an object.
	 *
	 * @param ObjectRef $ref Object.
	 * @return array<string,mixed>|null
	 */
	protected function index_row( ObjectRef $ref ): ?array {
		return ( new IndexTable() )->find( $ref );
	}

	/**
	 * Group meta of an object.
	 *
	 * @param ObjectRef $ref Object.
	 * @return array{group:?string,role:?string,source_id:?int,origin:?string}
	 */
	protected function group_meta( ObjectRef $ref ): array {
		return GroupMeta::read( $ref );
	}

	/**
	 * Check that taxonomy, meta and index agree for an object.
	 *
	 * @param ObjectRef $ref Object.
	 */
	protected function assert_consistent( ObjectRef $ref ): void {
		$meta = $this->group_meta( $ref );
		$row  = $this->index_row( $ref );

		$this->assertNotNull( $row, "{$ref->key()} has an index row." );
		$this->assertSame( $this->stored_edition( $ref ), $row['edition'], "{$ref->key()} edition matches." );
		$this->assertSame( (string) $meta['group'], $row['group_id'], "{$ref->key()} group matches." );
		$this->assertSame( (string) $meta['role'], $row['role'], "{$ref->key()} role matches." );
	}

	/**
	 * Actions recorded in the activity log, oldest first.
	 *
	 * @return list<string>
	 */
	protected function activity_actions(): array {
		return array_reverse( array_column( ( new ActivityLog() )->recent( Actor::system(), 200 ), 'action' ) );
	}

	/**
	 * HTML with every `&` in an attribute written one way: `esc_url()`
	 * writes `&#038;`, and the `wp_kses()` of WordPress 7.1 and later writes
	 * the same character as `&amp;` in an attribute it lets through.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	protected static function ampersands( string $html ): string {
		return str_replace( '&#038;', '&amp;', $html );
	}

	/**
	 * Everything SiteChorus and WordPress store that a dry run must leave alone.
	 *
	 * @return array<string,mixed>
	 */
	protected function snapshot(): array {
		global $wpdb;

		wp_cache_flush();

		return array(
			'editions'      => get_option( EditionsStore::OPTION ),
			'index'         => ( new IndexTable() )->all(),
			'activity'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_activity" ),
			'post meta'     => $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_sitechorus%' ORDER BY meta_id", ARRAY_A ),
			'term meta'     => $wpdb->get_results( "SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE meta_key LIKE '\\_sitechorus%' ORDER BY meta_id", ARRAY_A ),
			'relationships' => $wpdb->get_results( "SELECT tr.object_id, tt.taxonomy, tt.term_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt USING (term_taxonomy_id) ORDER BY tr.object_id, tt.term_taxonomy_id", ARRAY_A ),
			'posts'         => $wpdb->get_results( "SELECT ID, post_status, post_parent FROM {$wpdb->posts} ORDER BY ID", ARRAY_A ),
			'terms'         => $wpdb->get_col( "SELECT term_id FROM {$wpdb->terms} ORDER BY term_id" ),
		);
	}
}
