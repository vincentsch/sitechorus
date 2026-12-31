<?php
/**
 * SiteChorus in WordPress's privacy tools, and its daily cleanup.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Privacy;

use SiteChorus\Runtime\ScheduledEvents;

/**
 * Hooks SiteChorus into WordPress's privacy tools: Tools → Export Personal
 * Data, Tools → Erase Personal Data (whose totals between pages go with a
 * deleted user) and the privacy policy guide. The
 * daily `sitechorus_prune_baselines` event also deletes what the site no
 * longer keeps (`Retention`), after the baselines' own cleanup.
 */
final class PrivacyHooks {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( PersonalDataExporter::class, 'register' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( PersonalDataEraser::class, 'register' ) );
		add_action( 'deleted_user', array( PersonalDataEraser::class, 'forget_totals' ), 10, 1 );
		// On a network WordPress says `deleted_user` once, but removes the person from each site, where each keeps its own totals.
		add_action( 'remove_user_from_blog', array( PersonalDataEraser::class, 'forget_totals' ), 10, 1 );
		add_action( 'admin_init', array( PrivacyPolicyText::class, 'add' ), 10, 0 );
		add_action( ScheduledEvents::PRUNE_BASELINES, array( Retention::class, 'run_daily' ), 20, 0 );
	}
}
