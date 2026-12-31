<?php
/**
 * Load sitechorus.php in a minimal fake WordPress and check that a failed
 * requirement shows exactly one notice and leaves the plugin inert.
 *
 * Usage:
 *   php tools/runtime-guard-smoke.php php     run on PHP older than 8.2
 *   php tools/runtime-guard-smoke.php core    pretends WordPress 6.8.3
 *   php tools/runtime-guard-smoke.php files   loads a copy without vendor/
 *
 * Written in old PHP syntax so it runs on the unsupported versions it checks.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.NamingConventions, WordPress.WP.GlobalVariablesOverride, Squiz.Commenting, Generic.Commenting, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.Files.SeparateFunctionsFromOO -- Isolated CLI script that fakes WordPress.

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$scenario = isset( $argv[1] ) ? $argv[1] : '';
$root     = dirname( __DIR__ );
$plugin   = $root . '/sitechorus.php';

$GLOBALS['smoke_actions'] = array();
$GLOBALS['smoke_can']     = true;
$GLOBALS['wp_version']    = '6.9.11';

define( 'ABSPATH', sys_get_temp_dir() . '/' );

function add_action( $hook, $callback ) {
	$GLOBALS['smoke_actions'][] = array( $hook, $callback );
}

function current_user_can( $capability ) {
	return $GLOBALS['smoke_can'];
}

function __( $text, $domain ) {
	if ( 'sitechorus' !== $domain ) {
		smoke_fail( 'Wrong text domain: ' . $domain );
	}
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function smoke_fail( $message ) {
	fwrite( STDERR, 'FAIL: ' . $message . "\n" );
	exit( 1 );
}

if ( 'php' === $scenario ) {
	if ( version_compare( PHP_VERSION, '8.2', '>=' ) ) {
		smoke_fail( 'The php scenario must run on PHP older than 8.2; this is PHP ' . PHP_VERSION . '.' );
	}
	$expect = 'needs PHP 8.2';
} elseif ( 'core' === $scenario ) {
	$GLOBALS['wp_version'] = '6.8.3';
	$expect                = 'needs WordPress 6.9';
} elseif ( 'files' === $scenario ) {
	$copy = sys_get_temp_dir() . '/sitechorus-guard-smoke-' . getmypid();
	if ( ! is_dir( $copy ) && ! mkdir( $copy ) ) {
		smoke_fail( 'Could not create ' . $copy );
	}
	copy( $plugin, $copy . '/sitechorus.php' );
	$plugin = $copy . '/sitechorus.php';
	$expect = 'missing some of its files';
} else {
	smoke_fail( 'Usage: php tools/runtime-guard-smoke.php php|core|files' );
}

require $plugin;

if ( 'files' === $scenario ) {
	unlink( $plugin );
	rmdir( dirname( $plugin ) );
}

$hooks = array();
foreach ( $GLOBALS['smoke_actions'] as $action ) {
	$hooks[] = $action[0];
}
sort( $hooks );

if ( array( 'admin_notices', 'network_admin_notices' ) !== $hooks ) {
	smoke_fail( 'Expected only the two notice hooks, got: ' . implode( ', ', $hooks ) );
}

if ( class_exists( 'SiteChorus\Plugin', false ) ) {
	smoke_fail( 'The plugin booted although a requirement failed.' );
}

ob_start();
call_user_func( $GLOBALS['smoke_actions'][0][1] );
$output = ob_get_clean();

if ( 1 !== substr_count( $output, '<div class="notice notice-error">' ) || false === strpos( $output, $expect ) ) {
	smoke_fail( 'Expected one notice containing "' . $expect . '", got: ' . $output );
}

$GLOBALS['smoke_can'] = false;
ob_start();
call_user_func( $GLOBALS['smoke_actions'][0][1] );
if ( '' !== ob_get_clean() ) {
	smoke_fail( 'The notice was shown to someone who cannot manage plugins.' );
}

fwrite( STDOUT, 'OK: ' . $scenario . ' guard on PHP ' . PHP_VERSION . ': ' . smoke_strip_tags( $output ) . "\n" );

function smoke_strip_tags( $html ) {
	return trim( preg_replace( '/<[^>]+>/', '', $html ) );
}
