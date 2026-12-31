<?php
/**
 * Base class for tests that create and drop real tables.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Storage\SchemaManager;
use WP_UnitTestCase;

/**
 * The WordPress test suite turns CREATE TABLE into temporary tables, which
 * SHOW TABLES cannot see, and rolls back each test in a transaction. Schema
 * tests need real tables, and MySQL commits implicitly on every schema
 * change, so this class restores the committed state itself afterwards.
 */
abstract class SchemaTestCase extends WP_UnitTestCase {

	/**
	 * SiteChorus options and the roles option as they were before the test.
	 *
	 * @var list<array<string,string>>
	 */
	private array $saved_options = array();

	/**
	 * Highest IDs before the test, to remove rows that a schema change committed.
	 *
	 * @var array<string,int>
	 */
	private array $max_ids = array();

	/**
	 * The site's own address options before the test.
	 *
	 * @var list<array<string,string>>
	 */
	private array $saved_addresses = array();

	public function set_up(): void {
		parent::set_up();

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		global $wpdb;

		$this->saved_options = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s OR option_name = %s',
				$wpdb->options,
				'%sitechorus%',
				$wpdb->prefix . 'user_roles'
			),
			ARRAY_A
		);

		$this->max_ids = array(
			'posts'   => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ),
			'terms'   => (int) $wpdb->get_var( "SELECT MAX(term_id) FROM {$wpdb->terms}" ),
			'users'   => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ),
			'actions' => (int) $wpdb->get_var( "SELECT MAX(action_id) FROM {$wpdb->prefix}actionscheduler_actions" ),
		);

		// A test that moves the site (an HTTPS address) or adds a network site
		// must not leave either behind when a schema change commits them.
		$this->saved_addresses = $wpdb->get_results(
			$wpdb->prepare( 'SELECT option_name, option_value, autoload FROM %i WHERE option_name IN (%s, %s)', $wpdb->options, 'home', 'siteurl' ),
			ARRAY_A
		);

		if ( is_multisite() ) {
			$this->max_ids['sites'] = (int) $wpdb->get_var( "SELECT MAX(blog_id) FROM {$wpdb->blogs}" );
		}

		self::keep_cron_events_due_now();
	}

	/**
	 * The WordPress test bootstrap turns WP-Cron off (`DISABLE_WP_CRON`), so
	 * the test site's own events grow overdue while a long run goes on, and
	 * after an hour every status would report its scheduled tasks as
	 * stalled. Overdue events are moved to now, so only the tests about
	 * scheduled tasks, which set the events themselves, see a stalled site.
	 */
	private static function keep_cron_events_due_now(): void {
		$cron  = _get_cron_array();
		$now   = time();
		$fresh = array();
		$moved = false;

		foreach ( $cron as $timestamp => $hooks ) {
			$due   = (int) $timestamp < $now ? $now : (int) $timestamp;
			$moved = $moved || $due !== (int) $timestamp;

			foreach ( $hooks as $hook => $events ) {
				$fresh[ $due ][ $hook ] = array_merge( $fresh[ $due ][ $hook ] ?? array(), $events );
			}
		}

		if ( $moved ) {
			ksort( $fresh );
			_set_cron_array( $fresh );
		}
	}

	public function tear_down(): void {
		parent::tear_down();

		global $wpdb;

		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'sitechorus_' ) . '%' ) ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name = %s', $wpdb->options, '%sitechorus%', $wpdb->prefix . 'user_roles' ) );
		foreach ( $this->saved_options as $option ) {
			$wpdb->insert( $wpdb->options, $option );
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id > %d", $this->max_ids['posts'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE object_id > %d", $this->max_ids['posts'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE ID > %d", $this->max_ids['posts'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN (SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id > %d)", $this->max_ids['terms'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE term_id > %d", $this->max_ids['terms'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_id > %d", $this->max_ids['terms'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->terms} WHERE term_id > %d", $this->max_ids['terms'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE user_id > %d", $this->max_ids['users'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->users} WHERE ID > %d", $this->max_ids['users'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", '%sitechorus%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id > %d", $this->max_ids['actions'] ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id > %d", $this->max_ids['actions'] ) );
		foreach ( $this->saved_addresses as $option ) {
			$wpdb->update( $wpdb->options, array( 'option_value' => $option['option_value'] ), array( 'option_name' => $option['option_name'] ) );
		}
		if ( isset( $this->max_ids['sites'] ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->blogmeta} WHERE blog_id > %d", $this->max_ids['sites'] ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->blogs} WHERE blog_id > %d", $this->max_ids['sites'] ) );
		}
		$wpdb->query( 'COMMIT' );

		wp_cache_flush();
		wp_roles()->for_site();

		// Give the next test the tables of the shipped migrations again, as the test bootstrap left them.
		( new SchemaManager() )->repair();
		$wpdb->query( 'COMMIT' );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	protected function table_exists( string $table ): bool {
		global $wpdb;

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Column names of a table.
	 *
	 * @param string $table Full table name.
	 * @return list<string>
	 */
	protected function columns( string $table ): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
	}
}
