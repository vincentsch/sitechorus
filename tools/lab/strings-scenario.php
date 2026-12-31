<?php
/**
 * Lab steps for the Strings screen, for the browser tests and the
 * screenshots. Runs inside WordPress through `wp eval-file`, on a browser
 * lab (the bilingual seed plus tools/lab/seed-browser.php). Steps:
 *
 * - wp eval-file tools/lab/strings-scenario.php reset
 *       No texts, no scan, no translations, no compiled files and no fake
 *       language pack: Strings as before its first scan.
 * - wp eval-file tools/lab/strings-scenario.php scanning
 *       A scan halfway through its sources, as the screen shows it while
 *       Action Scheduler works.
 * - wp eval-file tools/lab/strings-scenario.php scan
 *       A whole scan, now.
 * - wp eval-file tools/lab/strings-scenario.php pack
 *       A fake German language pack for the active theme (a few of its
 *       footer texts), then a scan, so some rows read "Translated · from
 *       the language pack".
 * - wp eval-file tools/lab/strings-scenario.php translate <original> <translation>
 *       Translate the active theme's text into German as a person would.
 *
 * Fictional texts only; no request leaves the lab.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Security\Actor;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\Scanner;
use SiteChorus\Strings\StringSource;
use SiteChorus\Strings\StringsService;

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- WP-CLI passes the step's arguments in $args.

$sitechorus_step   = (string) ( $args[0] ?? '' );
$sitechorus_theme  = wp_get_theme();
$sitechorus_domain = (string) $sitechorus_theme->get( 'TextDomain' );
$sitechorus_pack   = WP_LANG_DIR . '/themes/' . $sitechorus_domain . '-de_DE.l10n.php';

switch ( $sitechorus_step ) {
	case 'reset':
		global $wpdb;

		$sitechorus_catalogue = new Catalogue();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $sitechorus_catalogue->translations_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lab reset.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $sitechorus_catalogue->strings_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lab reset.
		delete_option( Scanner::STATE_OPTION );
		delete_option( Scanner::PACKS_OPTION );
		Compiler::remove_all();

		if ( is_file( $sitechorus_pack ) ) {
			wp_delete_file( $sitechorus_pack );
		}

		echo "reset\n";
		break;

	case 'scanning':
		$sitechorus_sources = array_map( static fn ( StringSource $source ): array => $source->to_array(), StringSource::active() );
		update_option(
			Scanner::STATE_OPTION,
			array(
				'status'      => Scanner::RUNNING,
				'started_at'  => gmdate( 'Y-m-d H:i:s' ),
				'finished_at' => '',
				'user'        => 0,
				'channel'     => Actor::CHANNEL_SYSTEM,
				'sources'     => $sitechorus_sources,
				'next'        => 1,
				'found'       => 0,
				'from_packs'  => 0,
				'packs'       => array(),
			),
			false
		);
		echo "scanning\n";
		break;

	case 'pack':
		wp_mkdir_p( dirname( $sitechorus_pack ) );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A lab fixture.
			$sitechorus_pack,
			'<?php return ' . var_export( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- A lab fixture.
				array(
					'domain'       => $sitechorus_domain,
					'plural-forms' => 'nplurals=2; plural=(n != 1);',
					'language'     => 'de_DE',
					'messages'     => array(
						'Subscribe' => 'Abonnieren',
						'Events'    => 'Veranstaltungen',
						'Authors'   => 'Autorinnen und Autoren',
					),
				),
				true
			) . ';'
		);
		// The next step scans with the pack in place.
		// Fall through.

	case 'scan':
		$sitechorus_scan = ( new StringsService() )->scan_now( Actor::command_line() );
		echo esc_html( (string) $sitechorus_scan['sentence'] ) . "\n";
		break;

	case 'translate':
		$sitechorus_original = (string) ( $args[1] ?? '' );
		$sitechorus_text     = (string) ( $args[2] ?? '' );

		foreach ( ( new Catalogue() )->page( 'de', 'all', $sitechorus_domain, $sitechorus_original, array(), 20 ) as $sitechorus_row ) {
			if ( $sitechorus_row['string']->original === $sitechorus_original && '' === $sitechorus_row['string']->context && CatalogueString::FROM_THEME === $sitechorus_row['string']->source_kind ) {
				( new StringsService() )->set( Actor::command_line(), $sitechorus_row['string']->id, 'de', array( 'text' => $sitechorus_text ) );
				echo (int) $sitechorus_row['string']->id . "\n";
				break 2;
			}
		}

		fwrite( STDERR, "No such text.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP-CLI step output.
		exit( 1 );

	default:
		fwrite( STDERR, "Unknown step.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP-CLI step output.
		exit( 1 );
}//end switch
