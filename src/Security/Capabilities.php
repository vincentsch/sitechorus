<?php
/**
 * SiteChorus capabilities.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Security;

use SiteChorus\Settings\SettingsStore;

/**
 * Grants SiteChorus capabilities to roles. The grants carry a version so a
 * later release can add capabilities to existing sites exactly once. Once
 * a site changed who may translate (the `roles` setting), that setting is
 * the source of truth: every later grant applies it instead of the
 * defaults, so a version bump never gives back a right the site took away.
 */
final class Capabilities {

	public const MANAGE         = 'sitechorus_manage';
	public const TRANSLATE      = 'sitechorus_translate';
	public const VERSION        = 1;
	public const VERSION_OPTION = 'sitechorus_capabilities_version';
	public const PREFIX         = 'sitechorus_';

	/**
	 * Role names and the capabilities each one receives.
	 *
	 * @return array<string,list<string>>
	 */
	public static function grants(): array {
		return array(
			'administrator' => array( self::MANAGE, self::TRANSLATE ),
			'editor'        => array( self::TRANSLATE ),
		);
	}

	/**
	 * Whether the stored grants are older than this code's.
	 *
	 * @return bool
	 */
	public static function needs_update(): bool {
		return (int) get_option( self::VERSION_OPTION, 0 ) < self::VERSION;
	}

	/**
	 * Grant the capabilities to their roles and store the grant version.
	 *
	 * With a stored `roles` setting, exactly those rights are applied, adding
	 * and removing capabilities. Without it the defaults are added. Roles that
	 * do not exist on the site are skipped.
	 */
	public static function grant(): void {
		$stored = ( new SettingsStore() )->get()->roles;

		if ( null !== $stored ) {
			self::apply( $stored );
		} else {
			$roles = wp_roles();

			foreach ( self::grants() as $role_name => $capabilities ) {
				$role = $roles->get_role( $role_name );

				if ( null === $role ) {
					continue;
				}

				foreach ( $capabilities as $capability ) {
					$role->add_cap( $capability );
				}
			}
		}

		update_option( self::VERSION_OPTION, self::VERSION, true );
	}

	/**
	 * Give roles exactly these rights: `translate` is `sitechorus_translate`,
	 * `manage` is `sitechorus_manage`. Roles not named keep theirs; roles
	 * that do not exist are skipped.
	 *
	 * @param array<string,array{translate:bool,manage:bool}> $rights Rights by role name.
	 */
	public static function apply( array $rights ): void {
		$roles = wp_roles();

		foreach ( $rights as $role_name => $role_rights ) {
			$role = $roles->get_role( $role_name );

			if ( null === $role ) {
				continue;
			}

			foreach ( array(
				self::TRANSLATE => $role_rights['translate'],
				self::MANAGE    => $role_rights['manage'],
			) as $capability => $granted ) {
				if ( $granted && empty( $role->capabilities[ $capability ] ) ) {
					$role->add_cap( $capability );
				} elseif ( ! $granted && isset( $role->capabilities[ $capability ] ) ) {
					$role->remove_cap( $capability );
				}
			}
		}
	}

	/**
	 * Who may translate and manage, for every role on the site in
	 * WordPress's order: the stored `roles` setting, or the defaults as
	 * they are applied for roles it does not name.
	 *
	 * @param array<string,array{translate:bool,manage:bool}>|null $stored The stored setting, null when never changed.
	 * @return array<string,array{translate:bool,manage:bool}>
	 */
	public static function rights( ?array $stored ): array {
		$defaults = self::grants();
		$rights   = array();

		foreach ( array_keys( wp_roles()->roles ) as $role_name ) {
			$role_name = (string) $role_name;
			$granted   = $defaults[ $role_name ] ?? array();

			$rights[ $role_name ] = $stored[ $role_name ] ?? array(
				'translate' => in_array( self::TRANSLATE, $granted, true ),
				'manage'    => in_array( self::MANAGE, $granted, true ),
			);
		}

		return $rights;
	}

	/**
	 * Grant the capabilities if the stored version is older than this code's.
	 */
	public static function ensure_current(): void {
		if ( self::needs_update() ) {
			self::grant();
		}
	}

	/**
	 * Remove every SiteChorus capability from every role and user of the current site.
	 *
	 * Covers capabilities later releases add, such as per-language translator capabilities.
	 */
	public static function remove_all(): void {
		$roles = wp_roles();

		foreach ( array_keys( $roles->roles ) as $role_name ) {
			$role = $roles->get_role( (string) $role_name );

			if ( null === $role ) {
				continue;
			}

			foreach ( array_keys( $role->capabilities ) as $capability ) {
				if ( str_starts_with( (string) $capability, self::PREFIX ) ) {
					$role->remove_cap( (string) $capability );
				}
			}
		}

		$users = get_users(
			array(
				'blog_id'      => get_current_blog_id(),
				'fields'       => 'all',
				'meta_key'     => self::capabilities_meta_key(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Uninstall only.
				'meta_value'   => self::PREFIX, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Uninstall only.
				'meta_compare' => 'LIKE',
			)
		);

		foreach ( $users as $user ) {
			foreach ( array_keys( $user->caps ) as $capability ) {
				if ( str_starts_with( (string) $capability, self::PREFIX ) ) {
					$user->remove_cap( (string) $capability );
				}
			}
		}

		delete_option( self::VERSION_OPTION );
	}

	/**
	 * User meta key holding per-site capabilities.
	 *
	 * @return string
	 */
	private static function capabilities_meta_key(): string {
		global $wpdb;

		return $wpdb->get_blog_prefix() . 'capabilities';
	}
}
