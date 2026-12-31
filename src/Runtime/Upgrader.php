<?php
/**
 * The upgrade routine.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Runtime;

use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;

/**
 * Brings a site's schema and capabilities up to what the code expects.
 *
 * The same routine runs on activation and whenever the cheap version check on
 * page load finds an older stored version on a site where SiteChorus is
 * already active, so sites pick up new migrations without being reactivated.
 */
final class Upgrader {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'check_versions' ), 20, 0 );
		add_action( 'admin_init', array( self::class, 'repair' ), 10, 0 );
		add_action( 'admin_notices', array( self::class, 'render_failure_notice' ), 10, 0 );
	}

	/**
	 * Upgrade on activation. Retries a migration that failed before.
	 *
	 * @param SchemaManager|null $schema Schema manager.
	 * @return UpgradeStatus
	 */
	public static function install( ?SchemaManager $schema = null ): UpgradeStatus {
		$status = ( $schema ?? new SchemaManager() )->upgrade( true );
		Capabilities::grant();

		return $status;
	}

	/**
	 * Version check on page load.
	 */
	public static function check_versions(): void {
		self::maybe_upgrade();
	}

	/**
	 * Cheap version check; upgrades when something is pending.
	 *
	 * @param SchemaManager|null $schema Schema manager.
	 * @return UpgradeStatus
	 */
	public static function maybe_upgrade( ?SchemaManager $schema = null ): UpgradeStatus {
		$schema = $schema ?? new SchemaManager();
		$status = $schema->needs_upgrade() ? $schema->upgrade() : UpgradeStatus::Current;

		Capabilities::ensure_current();

		return $status;
	}

	/**
	 * Recreate missing tables on admin page loads.
	 */
	public static function repair(): void {
		if ( wp_doing_ajax() ) {
			return;
		}

		( new SchemaManager() )->repair();
	}

	/**
	 * Tell people who manage SiteChorus that a database update failed.
	 *
	 * @param SchemaManager|null $schema Schema manager.
	 */
	public static function render_failure_notice( ?SchemaManager $schema = null ): void {
		if ( ! current_user_can( Capabilities::MANAGE ) && ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$schema = $schema ?? new SchemaManager();

		if ( ! $schema->needs_upgrade() || null === $schema->failure() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'SiteChorus could not finish updating its database tables, so it will not try again on its own. To try again, deactivate SiteChorus and activate it again. If the problem stays, ask your host whether the database user may create and change tables.', 'sitechorus' )
		);
	}
}
