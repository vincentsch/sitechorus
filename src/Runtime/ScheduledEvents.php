<?php
/**
 * Scheduled events owned by SiteChorus.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Runtime;

use ActionScheduler;

/**
 * The WP-Cron hooks and the Action Scheduler group SiteChorus schedules work
 * under. Add every new WP-Cron hook to the list, and schedule every Action
 * Scheduler action in the group, so deactivation and uninstall find them.
 */
final class ScheduledEvents {

	/**
	 * Action Scheduler group for all SiteChorus actions.
	 */
	public const ACTION_GROUP = 'sitechorus';

	/**
	 * Daily WP-Cron hook that removes expired idempotency keys.
	 */
	public const PRUNE_IDEMPOTENCY_KEYS = 'sitechorus_prune_idempotency_keys';

	/**
	 * Daily WP-Cron hook that removes expired OAuth tokens and codes and
	 * client registrations that never completed a login.
	 */
	public const PRUNE_OAUTH = 'sitechorus_prune_oauth';

	/**
	 * Daily WP-Cron hook of the cleanup of what the site keeps only for a
	 * while: baselines of records that are gone and all but the newest
	 * previous baseline per record (`Sync\SyncHooks::prune()`), then, as
	 * the settings say, Activity entries older than "Keep activity for" and
	 * previous baselines replaced longer ago than "Keep old change records
	 * for", and whatever the settings, where tools nobody uses registered
	 * from and the marks of languages that are gone (`Privacy\Retention`).
	 * The daily SEO check starts on it too
	 * (`Seo\SeoCheck::run_daily()`): an event of its own would never be
	 * scheduled on the sites that already run SiteChorus.
	 */
	public const PRUNE_BASELINES = 'sitechorus_prune_baselines';

	/**
	 * Hourly WP-Cron hook that drops expired estimates and resumes runs whose
	 * background action was lost.
	 */
	public const RUN_UPKEEP = 'sitechorus_run_upkeep';

	/**
	 * WP-Cron hooks SiteChorus schedules.
	 *
	 * @return list<string>
	 */
	public static function cron_hooks(): array {
		return array( self::PRUNE_IDEMPOTENCY_KEYS, self::PRUNE_OAUTH, self::PRUNE_BASELINES, self::RUN_UPKEEP );
	}

	/**
	 * Schedule the recurring WP-Cron events that are not scheduled yet.
	 */
	public static function schedule(): void {
		foreach ( self::cron_hooks() as $hook ) {
			if ( false === wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, self::RUN_UPKEEP === $hook ? 'hourly' : 'daily', $hook );
			}
		}
	}

	/**
	 * Remove every scheduled SiteChorus event on the current site.
	 */
	public static function clear(): void {
		foreach ( self::cron_hooks() as $hook ) {
			wp_unschedule_hook( $hook );
		}

		if ( self::action_scheduler_ready() ) {
			as_unschedule_all_actions( '', array(), self::ACTION_GROUP );
		}
	}

	/**
	 * Whether Action Scheduler is loaded and has its tables on the current site.
	 * On a network, a site's tables appear only after Action Scheduler first ran there.
	 *
	 * @return bool
	 */
	public static function action_scheduler_ready(): bool {
		global $wpdb;

		if ( ! function_exists( 'as_unschedule_all_actions' ) || ! class_exists( ActionScheduler::class, false ) || ! ActionScheduler::is_initialized() ) {
			return false;
		}

		$table = $wpdb->prefix . 'actionscheduler_actions';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deactivation only.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
