<?php
/**
 * Uninstall.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Runtime;

use SiteChorus\Privacy\DataInventory;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\PendingApprovals;
use SiteChorus\Storage\StringsSiteFolderMigration;
use SiteChorus\Strings\Compiler;
use wpdb;

/**
 * Removes SiteChorus data on uninstall, but only on sites whose setting
 * `delete_data_on_uninstall` is on. Everything is kept otherwise, except
 * the UnSpar connection with its secrets and pending approvals and the
 * DeepL key, which are always forgotten (without contacting UnSpar or
 * DeepL).
 *
 * User meta and network options are shared by all sites of a network, so
 * they are removed only when no site keeps its SiteChorus data.
 */
final class Uninstaller {

	/**
	 * Run uninstall for the whole installation.
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			if ( ! self::uninstall_site() ) {
				return;
			}

			self::remove_shared_data();
			return;
		}

		$a_site_keeps_data = false;

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );

			try {
				if ( ! self::uninstall_site() && self::has_settings() ) {
					$a_site_keeps_data = true;
				}
			} finally {
				restore_current_blog();
			}
		}

		if ( ! $a_site_keeps_data ) {
			self::remove_shared_data();
		}
	}

	/**
	 * Remove the current site's data if its setting allows it.
	 *
	 * @return bool Whether the site's data was removed.
	 */
	public static function uninstall_site(): bool {
		// The UnSpar connection holds secrets, so it never outlives the plugin. UnSpar is not
		// contacted: the connection ends there by itself after 30 days without use.
		self::remove_unspar_connection();
		// The DeepL key is a secret too. Glossaries SiteChorus made stay in the DeepL account.
		Account::forget();

		if ( ! ( new SettingsStore() )->get()->delete_data_on_uninstall ) {
			return false;
		}

		ScheduledEvents::clear();
		self::remove_actions();
		self::remove_language_terms();
		self::remove_meta( 'post' );
		self::remove_meta( 'term' );
		Capabilities::remove_all();
		self::remove_tables();
		StringsSiteFolderMigration::remove_files_not_moved();
		Compiler::remove_all();
		self::remove_options();

		return true;
	}

	/**
	 * Whether the current site has a settings document, which every site
	 * SiteChorus was set up on has until its data is removed.
	 *
	 * @return bool
	 */
	private static function has_settings(): bool {
		return false !== get_option( SettingsStore::OPTION, false );
	}

	/**
	 * Remove Action Scheduler actions and logs in the SiteChorus group.
	 * Action Scheduler is not loaded during uninstall, so this works on its tables directly.
	 */
	private static function remove_actions(): void {
		$db      = self::db();
		$actions = $db->prefix . 'actionscheduler_actions';
		$groups  = $db->prefix . 'actionscheduler_groups';
		$logs    = $db->prefix . 'actionscheduler_logs';

		if ( ! self::table_exists( $actions ) || ! self::table_exists( $groups ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of Action Scheduler rows; its API is not loaded here.
		$group_id = (int) $db->get_var( $db->prepare( 'SELECT group_id FROM %i WHERE slug = %s', $groups, DataInventory::action_group() ) );

		if ( 0 === $group_id ) {
			return;
		}

		if ( self::table_exists( $logs ) ) {
			$db->query( $db->prepare( 'DELETE logs FROM %i AS logs INNER JOIN %i AS actions ON actions.action_id = logs.action_id WHERE actions.group_id = %d', $logs, $actions, $group_id ) );
		}

		$db->query( $db->prepare( 'DELETE FROM %i WHERE group_id = %d', $actions, $group_id ) );
		$db->query( $db->prepare( 'DELETE FROM %i WHERE group_id = %d', $groups, $group_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Remove the terms of the language taxonomies and their relationships.
	 */
	private static function remove_language_terms(): void {
		foreach ( DataInventory::TAXONOMIES as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, array(), array( 'public' => false ) );
			}

			self::remove_relationships( $taxonomy );

			$term_ids = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);

			foreach ( is_array( $term_ids ) ? $term_ids : array() as $term_id ) {
				wp_delete_term( (int) $term_id, $taxonomy );
			}

			unregister_taxonomy( $taxonomy );
		}//end foreach
	}

	/**
	 * Remove every object relationship of a taxonomy in bulk; per-object API
	 * calls would time out on large sites.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	private static function remove_relationships( string $taxonomy ): void {
		$db = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall lookup.
		$term_taxonomy_ids = $db->get_col( $db->prepare( 'SELECT term_taxonomy_id FROM %i WHERE taxonomy = %s', $db->term_taxonomy, $taxonomy ) );

		foreach ( $term_taxonomy_ids as $term_taxonomy_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk relationship removal during uninstall.
			$db->delete( $db->term_relationships, array( 'term_taxonomy_id' => (int) $term_taxonomy_id ), array( '%d' ) );
		}
	}

	/**
	 * Remove all SiteChorus meta of one object type.
	 *
	 * @param string $meta_type `post`, `term` or `user`.
	 */
	private static function remove_meta( string $meta_type ): void {
		$table = _get_meta_table( $meta_type );

		if ( false === $table ) {
			return;
		}

		$db = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finds the keys to delete; deletion goes through the metadata API.
		$keys = $db->get_col( $db->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s', $table, $db->esc_like( DataInventory::META_PREFIX ) . '%' ) );

		foreach ( $keys as $key ) {
			delete_metadata( $meta_type, 0, (string) $key, '', true );
		}
	}

	/**
	 * Drop the current site's SiteChorus tables.
	 */
	private static function remove_tables(): void {
		$db     = self::db();
		$prefix = $db->prefix . DataInventory::OPTION_PREFIX;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Also catches tables left by older releases.
		$found  = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix ) . '%' ) );
		$tables = array_unique( array_merge( DataInventory::tables(), array_map( 'strval', $found ) ) );

		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes the plugin's own tables.
			$db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Remove the current site's UnSpar connection and its pending approvals.
	 */
	private static function remove_unspar_connection(): void {
		Connection::delete();

		$db = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finds the transients to delete; deletion goes through the options API.
		$names = $db->get_col(
			$db->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$db->options,
				$db->esc_like( '_transient_' . PendingApprovals::PREFIX ) . '%'
			)
		);

		foreach ( $names as $name ) {
			delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
		}
	}

	/**
	 * Remove the current site's options and transients.
	 */
	private static function remove_options(): void {
		$db = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finds the names to delete; deletion goes through the options API.
		$names = $db->get_col(
			$db->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$db->options,
				$db->esc_like( DataInventory::OPTION_PREFIX ) . '%',
				$db->esc_like( '_transient_' . DataInventory::OPTION_PREFIX ) . '%',
				$db->esc_like( '_transient_timeout_' . DataInventory::OPTION_PREFIX ) . '%'
			)
		);

		foreach ( $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * Remove data shared by all sites: user meta, and network options on a network.
	 */
	private static function remove_shared_data(): void {
		self::remove_meta( 'user' );

		if ( ! is_multisite() ) {
			return;
		}

		$db = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finds the names to delete; deletion goes through the network options API.
		$rows = $db->get_results(
			$db->prepare(
				'SELECT site_id, meta_key FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s',
				$db->sitemeta,
				$db->esc_like( DataInventory::OPTION_PREFIX ) . '%',
				$db->esc_like( '_site_transient_' . DataInventory::OPTION_PREFIX ) . '%',
				$db->esc_like( '_site_transient_timeout_' . DataInventory::OPTION_PREFIX ) . '%'
			)
		);

		if ( ! is_array( $rows ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			delete_network_option( (int) $row->site_id, (string) $row->meta_key );
		}
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private static function table_exists( string $table ): bool {
		$db = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table inspection during uninstall.
		return $table === $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) );
	}

	/**
	 * The database connection.
	 *
	 * @return wpdb
	 */
	private static function db(): wpdb {
		global $wpdb;

		return $wpdb;
	}
}
