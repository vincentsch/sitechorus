<?php
/**
 * Lab steps for the Settings screen, for the browser tests and the
 * screenshots: read the settings before a test and put them back after it.
 * Runs inside WordPress through `wp eval-file`, on a browser lab. Steps:
 *
 * - wp eval-file tools/lab/settings-scenario.php get
 *       The settings as `GET /settings` reports them, WordPress AI's
 *       monthly cap and the offers to translate a language again, as JSON:
 *       `{ "settings": …, "cap": …, "offers": … }`.
 * - wp eval-file tools/lab/settings-scenario.php restore <base64 JSON>
 *       Puts back what `get` printed (base64 of its JSON): the settings the
 *       Settings tabs change, the monthly cap, and the offers, which saving
 *       notes or glossary entries records.
 * - wp eval-file tools/lab/settings-scenario.php end-tokens <login>
 *       Ends every connected tool and personal access token of that user.
 *       Prints how many.
 * - wp eval-file tools/lab/settings-scenario.php wpml-plugin on|off
 *       Links the fictional plugin written for WPML
 *       (tests/fixtures/wpml-plugin, "Garden Shop Extras") into the plugins
 *       folder and activates it, so SiteChorus reads its wpml-config.xml;
 *       `off` deactivates it and removes the link again. Prints the plugin's
 *       state.
 * - wp eval-file tools/lab/settings-scenario.php indexnow on|off
 *       Stores "Tell search engines about changes" as on, a fictional key
 *       and a last batch that IndexNow accepted directly in the options,
 *       so the card shows them; nothing is queued or scheduled, so nothing
 *       is sent. `off` turns the setting off and removes the key, the last
 *       batch and anything queued or scheduled. Prints the setting's state.
 *
 * Fictional content only; no request leaves the lab.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Auth\Connections;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Seo\IndexNowQueue;
use SiteChorus\Seo\IndexNowState;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\SourceService;
use SiteChorus\Storage\OAuthConnectionsTable;

require_once __DIR__ . '/lab-person.php';

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- WP-CLI passes the step's arguments in $args.

/**
 * The settings the Settings tabs change, as `PATCH /settings` takes them.
 */
const SITECHORUS_LAB_SETTINGS = array(
	'delete_data_on_uninstall',
	'translatable_post_types',
	'translatable_taxonomies',
	'glossary',
	'translation_notes',
	'translatable_meta_keys',
	'copied_meta_keys',
	'ignored_meta_keys',
	'run_paid_jobs_without_confirmation',
	'x_default',
	'suggestion',
	'bases',
	'roles',
	'keep_activity',
	'keep_old_change_records',
);

$sitechorus_step    = (string) ( $args[0] ?? '' );
$sitechorus_person  = sitechorus_lab_person();
$sitechorus_service = new SettingsService();
$sitechorus_sources = new SourceService();

switch ( $sitechorus_step ) {
	case 'get':
		$sitechorus_source = $sitechorus_sources->get( $sitechorus_person, 'wordpress-ai' );

		echo wp_json_encode(
			array(
				'settings' => array_intersect_key( $sitechorus_service->get( $sitechorus_person ), array_flip( SITECHORUS_LAB_SETTINGS ) ),
				'cap'      => $sitechorus_source['usage']['cap'] ?? null,
				// Saving notes or glossary entries offers to translate a language again; the restore puts the offers back as they were.
				'offers'   => TranslateAgainOffers::all(),
			)
		);
		break;

	case 'restore':
		$sitechorus_before = json_decode( (string) base64_decode( (string) ( $args[1] ?? '' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The test passes JSON as base64.

		if ( ! is_array( $sitechorus_before ) || ! is_array( $sitechorus_before['settings'] ?? null ) ) {
			WP_CLI::error( 'Pass what the get step printed, as base64.' );
		}

		$sitechorus_service->update( $sitechorus_person, array_intersect_key( $sitechorus_before['settings'], array_flip( SITECHORUS_LAB_SETTINGS ) ) );
		$sitechorus_sources->update( $sitechorus_person, 'wordpress-ai', array( 'monthly_cap' => is_int( $sitechorus_before['cap'] ?? null ) ? $sitechorus_before['cap'] : null ), false );

		if ( is_array( $sitechorus_before['offers'] ?? null ) && array() !== $sitechorus_before['offers'] ) {
			update_option( TranslateAgainOffers::OPTION, $sitechorus_before['offers'], false );
		} else {
			delete_option( TranslateAgainOffers::OPTION );
		}

		echo 'restored';
		break;

	case 'end-tokens':
		$sitechorus_user  = get_user_by( 'login', (string) ( $args[1] ?? '' ) );
		$sitechorus_ended = 0;

		if ( $sitechorus_user instanceof WP_User ) {
			foreach ( ( new OAuthConnectionsTable() )->ids_for_user( $sitechorus_user->ID ) as $sitechorus_connection ) {
				( new Connections() )->end( $sitechorus_person, (string) $sitechorus_connection );
				++$sitechorus_ended;
			}
		}

		echo (int) $sitechorus_ended;
		break;

	case 'wpml-plugin':
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$sitechorus_plugin = 'garden-shop-extras/garden-shop-extras.php';
		$sitechorus_link   = WP_PLUGIN_DIR . '/garden-shop-extras';

		if ( 'off' === ( $args[1] ?? '' ) ) {
			if ( is_plugin_active( $sitechorus_plugin ) ) {
				deactivate_plugins( $sitechorus_plugin );
			}

			if ( is_link( $sitechorus_link ) ) {
				unlink( $sitechorus_link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the lab's link to the fixture, never the fixture.
			}

			echo 'off';
			break;
		}

		if ( ! is_link( $sitechorus_link ) ) {
			symlink( dirname( __DIR__, 2 ) . '/tests/fixtures/wpml-plugin', $sitechorus_link );
		}

		wp_cache_delete( 'plugins', 'plugins' );
		$sitechorus_result = activate_plugin( $sitechorus_plugin );

		if ( is_wp_error( $sitechorus_result ) ) {
			WP_CLI::error( $sitechorus_result->get_error_message() );
		}

		echo 'on';
		break;

	case 'indexnow':
		$sitechorus_store = new SettingsStore();

		if ( 'off' === ( $args[1] ?? '' ) ) {
			$sitechorus_store->save( $sitechorus_store->get()->with_indexnow( false ) );
			delete_option( IndexNowState::OPTION );
			delete_option( IndexNowQueue::OPTION );
			as_unschedule_all_actions( IndexNow::HOOK );
			echo 'off';
			break;
		}

		$sitechorus_store->save( $sitechorus_store->get()->with_indexnow( true ) );
		$sitechorus_sent = time() - 7 * MINUTE_IN_SECONDS;
		IndexNowState::save(
			array_merge(
				IndexNowState::get(),
				array(
					'key'     => '5f1c0e2b9a4d4c7e8f3a6b1d2c9e0f47',
					'sent_at' => IndexNowState::iso( $sitechorus_sent ),
					'last'    => array(
						'at'        => IndexNowState::iso( $sitechorus_sent ),
						'kind'      => 'changes',
						'edition'   => null,
						'host'      => IndexNow::host_of( home_url() ),
						'addresses' => 12,
						'result'    => 'accepted',
						'status'    => 202,
						'sentence'  => 'Told search engines about 12 new or changed pages.',
					),
				)
			)
		);
		echo 'on';
		break;

	default:
		WP_CLI::error( 'Name a step: get, restore, end-tokens, wpml-plugin or indexnow.' );
}//end switch
