<?php
/**
 * Checks run inside the package smoke site through `wp eval-file`.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_failures = array();
$sitechorus_check    = static function ( bool $ok, string $what ) use ( &$sitechorus_failures ): void {
	if ( ! $ok ) {
		$sitechorus_failures[] = $what;
	}
};

$sitechorus_plugin_dir = realpath( WP_PLUGIN_DIR . '/sitechorus' );
$sitechorus_check( false !== $sitechorus_plugin_dir && ! is_link( WP_PLUGIN_DIR . '/sitechorus' ), 'The plugin is installed as a real directory, not a link.' );
$sitechorus_check( is_plugin_active( 'sitechorus/sitechorus.php' ), 'SiteChorus is active.' );
$sitechorus_check( class_exists( 'SiteChorus\Plugin', false ), 'SiteChorus booted.' );

$sitechorus_class_file = class_exists( 'SiteChorus\Plugin', false ) ? (string) ( new ReflectionClass( 'SiteChorus\Plugin' ) )->getFileName() : '';
$sitechorus_check( 0 === strpos( $sitechorus_class_file, (string) $sitechorus_plugin_dir . '/' ), 'Classes load from the installed package.' );

$sitechorus_installed = json_decode( (string) file_get_contents( $sitechorus_plugin_dir . '/vendor/composer/installed.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
$sitechorus_check( is_array( $sitechorus_installed ) && false === $sitechorus_installed['dev'], 'Composer autoloading is production only.' );
$sitechorus_check( ! is_dir( $sitechorus_plugin_dir . '/vendor/phpunit' ) && ! is_dir( $sitechorus_plugin_dir . '/vendor/wp-cli' ), 'No development packages are shipped.' );
foreach ( array( 'tests', 'tools', '.vroni', '.lab', '.github', 'phpcs.xml.dist', 'phpstan.neon.dist', 'CONTRIBUTING.md' ) as $sitechorus_entry ) {
	$sitechorus_check( ! file_exists( $sitechorus_plugin_dir . '/' . $sitechorus_entry ), "The package leaves out {$sitechorus_entry}." );
}

foreach ( array( 'LICENSE', 'THIRD_PARTY_NOTICES.txt', 'readme.txt', 'languages/sitechorus.pot', 'vendor/woocommerce/action-scheduler/license.txt' ) as $sitechorus_entry ) {
	$sitechorus_check( is_file( $sitechorus_plugin_dir . '/' . $sitechorus_entry ), "The package includes {$sitechorus_entry}." );
}

$sitechorus_check( class_exists( 'ActionScheduler', false ), 'Action Scheduler is loaded.' );
$sitechorus_check( null !== SiteChorus\Settings\SettingsStore::decode( get_option( 'sitechorus_settings' ) ), 'The settings document exists.' );
$sitechorus_check( is_numeric( get_option( 'sitechorus_schema_version' ) ), 'The schema version is stored.' );
$sitechorus_check( get_role( 'administrator' )->has_cap( 'sitechorus_manage' ), 'Administrators can manage SiteChorus.' );
$sitechorus_check( get_role( 'editor' )->has_cap( 'sitechorus_translate' ), 'Editors can translate.' );

if ( array() !== $sitechorus_failures ) {
	WP_CLI::error( "Package checks failed:\n- " . implode( "\n- ", $sitechorus_failures ) );
}

WP_CLI::success( 'Package checks passed.' );
