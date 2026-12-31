<?php
/**
 * Everything SiteChorus stores.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Privacy;

use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\SchemaManager;

/**
 * The list uninstall works from. Tables come from the migrations and
 * scheduled events from ScheduledEvents; everything else SiteChorus stores
 * must use one of the names or prefixes below, so uninstall stays complete.
 */
final class DataInventory {

	/**
	 * Prefix of every option, site option and transient.
	 */
	public const OPTION_PREFIX = 'sitechorus_';

	/**
	 * Options of imports from other plugins (covered by `OPTION_PREFIX`):
	 * the record of each import (`sitechorus_import_<id>`) and what
	 * SiteChorus keeps about a site's Polylang past (`sitechorus_polylang`).
	 * Neither holds translated texts or secrets.
	 */
	public const IMPORT_OPTIONS = array( 'sitechorus_import_', 'sitechorus_polylang' );

	/**
	 * Options of the layer for code written for WPML (covered by
	 * `OPTION_PREFIX`): the rules read from themes' and plugins'
	 * `wpml-config.xml` with the files that declared them
	 * (`sitechorus_wpml_config`, not autoloaded), what every request needs
	 * of them (`sitechorus_wpml_defaults`, autoloaded) and the keys of the
	 * texts registered through WPML's string hook
	 * (`sitechorus_wpml_strings`). None holds translated texts, personal
	 * data or secrets.
	 */
	public const WPML_OPTIONS = array( 'sitechorus_wpml_config', 'sitechorus_wpml_defaults', 'sitechorus_wpml_strings' );

	/**
	 * Options of the UnSpar connection (covered by `OPTION_PREFIX`): the
	 * connection with its team, credits, usage and who connected it in
	 * WordPress (`sitechorus_unspar`, not autoloaded; its access and refresh
	 * tokens or team API key are sealed with `Security\SecretBox`), and one
	 * transient per approval in progress (`sitechorus_unspar_state_<state>`,
	 * ten minutes). Uninstall always removes them, whatever
	 * `delete_data_on_uninstall` says. A secret-free view of the option is
	 * `Sources\UnSpar\Connection::export()`.
	 */
	public const UNSPAR_OPTIONS = array( 'sitechorus_unspar', 'sitechorus_unspar_state_' );

	/**
	 * Option of the DeepL key (covered by `OPTION_PREFIX`, not autoloaded):
	 * the key sealed with `Security\SecretBox`, its last four characters,
	 * its plan, who saved it, the plan's use as DeepL last reported it,
	 * DeepL's languages and the IDs and fingerprints of the glossaries
	 * SiteChorus made (`sitechorus_deepl`). Uninstall always removes it,
	 * whatever `delete_data_on_uninstall` says. A secret-free view is
	 * `Sources\DeepL\Account::export()`.
	 */
	public const DEEPL_OPTIONS = array( 'sitechorus_deepl' );

	/**
	 * Options of automatic updates (covered by `OPTION_PREFIX`, not
	 * autoloaded): the originals waiting for their automatic update, by
	 * source and edition (`sitechorus_auto_updates`, post IDs and times),
	 * the new pages and posts waiting for their automatic translation, by
	 * source and edition (`sitechorus_auto_translations`, post IDs and
	 * times), the number and times of the tries of both
	 * (`sitechorus_auto_updates_tries`, `sitechorus_auto_translations_tries`),
	 * and why an automatic update or translation could not run, for "Needs
	 * attention", with the IDs of its posts
	 * (`sitechorus_auto_update_problems`). None holds
	 * texts or secrets; who turned automatic updates on is a user ID in the
	 * settings document, and who turned a language's automatic translation
	 * on is a user ID in the editions document.
	 */
	public const AUTO_UPDATE_OPTIONS = array( 'sitechorus_auto_updates', 'sitechorus_auto_updates_tries', 'sitechorus_auto_translations', 'sitechorus_auto_translations_tries', 'sitechorus_auto_update_problems' );

	/**
	 * Options of IndexNow (covered by `OPTION_PREFIX`, not autoloaded): the
	 * key, when the last run sent, the wait IndexNow asked for, the last
	 * refusal per host and the last run's result (`sitechorus_indexnow`),
	 * and the pages and languages that wait to be sent
	 * (`sitechorus_indexnow_queue`, post IDs and edition IDs). Neither holds
	 * texts, personal data or secrets: the key is public by design, since
	 * IndexNow reads it from the key file.
	 */
	public const INDEXNOW_OPTIONS = array( 'sitechorus_indexnow', 'sitechorus_indexnow_queue' );

	/**
	 * Option of the SEO check (covered by `OPTION_PREFIX`, not autoloaded):
	 * the check that is queued or running, with IDs and numbers only, and
	 * the last finished result, whose findings name pages and images by ID,
	 * title and address (`sitechorus_seo_check`). It holds no personal data
	 * or secrets, not even who started a check.
	 */
	public const SEO_CHECK_OPTIONS = array( 'sitechorus_seo_check' );

	/**
	 * Options of an erasure in progress (covered by `OPTION_PREFIX`, not
	 * autoloaded): the totals of the closing Activity line between the pages
	 * of WordPress's Erase Personal Data, numbers and the time of the last
	 * page only, one per person (`sitechorus_erasure_<user ID>`). The last
	 * page deletes it, and so does deleting the user; totals older than a
	 * day count for nothing, and the daily cleanup deletes them.
	 */
	public const ERASURE_OPTIONS = array( 'sitechorus_erasure_' );

	/**
	 * Prefix of every post, term and user meta key. SiteChorus's user meta:
	 * what a person last chose when starting a run
	 * (`_sitechorus_run_choices`), the language they last listed
	 * translations in (`_sitechorus_translations_edition`) and the result of
	 * a change waiting to show in the editor (`_sitechorus_editor_notice`).
	 * The personal data export lists every such key and the erasure deletes
	 * it, found by the prefix.
	 */
	public const META_PREFIX = '_sitechorus_';

	/**
	 * Taxonomies that assign posts and terms to languages.
	 */
	public const TAXONOMIES = array( 'sitechorus_edition', 'sitechorus_term_edition' );

	/**
	 * Full names of all SiteChorus tables for the current site.
	 *
	 * @return list<string>
	 */
	public static function tables(): array {
		return ( new SchemaManager() )->all_table_names();
	}

	/**
	 * SiteChorus's user meta keys of a person, found by `META_PREFIX`, so a
	 * key added later is covered too. User meta belongs to the whole
	 * network on multisite.
	 *
	 * @param int $user_id User ID.
	 * @return list<string>
	 */
	public static function user_meta_keys( int $user_id ): array {
		$meta = get_user_meta( $user_id );

		return array_values( array_filter( array_map( 'strval', array_keys( is_array( $meta ) ? $meta : array() ) ), static fn ( string $key ): bool => str_starts_with( $key, self::META_PREFIX ) ) );
	}

	/**
	 * Prefix of every capability.
	 *
	 * @return string
	 */
	public static function capability_prefix(): string {
		return Capabilities::PREFIX;
	}

	/**
	 * WP-Cron hooks SiteChorus schedules.
	 *
	 * @return list<string>
	 */
	public static function cron_hooks(): array {
		return ScheduledEvents::cron_hooks();
	}

	/**
	 * Action Scheduler group of all SiteChorus actions.
	 *
	 * @return string
	 */
	public static function action_group(): string {
		return ScheduledEvents::ACTION_GROUP;
	}
}
