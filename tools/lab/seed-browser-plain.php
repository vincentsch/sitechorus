<?php
/**
 * Turn a lab seeded with the plain seed into the first-run lab of the admin
 * browser tests (`browser-plain`). Runs inside WordPress through
 * `wp eval-file`, after `tools/lab.sh create <name> --seed plain`:
 *
 * - the site's language becomes German (`de_DE`), so the first run adds
 *   English, as `ux.md` 6.1 tells it. WordPress's own German files are not
 *   installed, because labs make no outside requests, so the option is
 *   stored directly (WordPress's settings accept installed languages only)
 *   and the screens show the missing language files, in English;
 * - SiteChorus's data is removed and the plugin deactivated, so the tests
 *   start where a person starts: activating it on the Plugins screen;
 * - a second administrator `night` (password `password`) uses the Midnight
 *   colour scheme, for screenshots in a dark scheme.
 *
 * Prints the accounts as JSON. Fictional content only.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Runtime\Uninstaller;
use SiteChorus\Settings\SettingsStore;

$sitechorus_store = new SettingsStore();
$sitechorus_store->save( $sitechorus_store->get()->with_delete_data_on_uninstall( true ) );
Uninstaller::uninstall_site();
deactivate_plugins( 'sitechorus/sitechorus.php', true );

global $wpdb;
$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lab seed; see above.
	$wpdb->options,
	array(
		'option_name'  => 'WPLANG',
		'option_value' => 'de_DE',
		'autoload'     => 'on',
	)
);
wp_cache_delete( 'alloptions', 'options' );
wp_cache_delete( 'WPLANG', 'options' );

$sitechorus_night = get_user_by( 'login', 'night' );
$sitechorus_night = false === $sitechorus_night
	? wp_insert_user(
		array(
			'user_login' => 'night',
			'user_pass'  => 'password',
			'user_email' => 'night@lab.invalid',
			'role'       => 'administrator',
		)
	)
	: $sitechorus_night->ID;

if ( ! is_int( $sitechorus_night ) ) {
	throw new RuntimeException( 'The dark-scheme user could not be created: ' . $sitechorus_night->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
}

update_user_meta( $sitechorus_night, 'admin_color', 'midnight' );

echo wp_json_encode(
	array(
		'admins' => array(
			'default' => array(
				'login'    => 'admin',
				'password' => 'password',
			),
			'dark'    => array(
				'login'    => 'night',
				'password' => 'password',
			),
		),
		'plugin' => 'sitechorus/sitechorus.php',
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
) . "\n";
