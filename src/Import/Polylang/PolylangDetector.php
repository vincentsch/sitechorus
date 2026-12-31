<?php
/**
 * Whether a site has Polylang data to take over.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

/**
 * One cached check whether Polylang's `language` taxonomy has terms. Only
 * the Overview, the discovery document, the agent guide, Settings →
 * Connected tools and the import routes ask; front-end requests never do.
 * The answer is kept in a few bytes of the autoloaded option
 * `sitechorus_polylang_check` (`{ found, checked }`), so asking costs no
 * query; it is checked again after an hour, and right away when a Polylang
 * language is added or removed. On a site without Polylang data this
 * option is the only thing the importer stores.
 *
 * It also decides, once per request when the plugin boots, whether
 * SiteChorus is waiting for the import: Polylang is active and has data no
 * finished import has taken over. While it waits, SiteChorus leaves
 * everything visitors receive and the editing screens to Polylang
 * (`Plugin::boot()`). A site without Polylang active reads one option
 * WordPress has already loaded and nothing else.
 */
final class PolylangDetector {

	/**
	 * Option holding the answer and when it was checked.
	 */
	public const CACHE = 'sitechorus_polylang_check';

	/**
	 * How long the answer is kept.
	 */
	public const CACHE_SECONDS = HOUR_IN_SECONDS;

	/**
	 * Whether SiteChorus waits for the import in this request, once decided.
	 *
	 * @var bool|null
	 */
	private static ?bool $waiting = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'created_' . PolylangReader::LANGUAGE_TAXONOMY, array( self::class, 'forget' ), 10, 0 );
		add_action( 'delete_' . PolylangReader::LANGUAGE_TAXONOMY, array( self::class, 'forget' ), 10, 0 );
	}

	/**
	 * Whether the site has Polylang languages.
	 *
	 * @param PolylangReader|null $reader Reader.
	 * @return bool
	 */
	public static function has_data( ?PolylangReader $reader = null ): bool {
		$cached = get_option( self::CACHE, null );

		if ( is_array( $cached ) && is_bool( $cached['found'] ?? null ) && is_int( $cached['checked'] ?? null ) && time() - $cached['checked'] < self::CACHE_SECONDS ) {
			return $cached['found'];
		}

		$found = ( $reader ?? new PolylangReader() )->has_languages();

		update_option(
			self::CACHE,
			array(
				'found'   => $found,
				'checked' => time(),
			),
			true
		);

		return $found;
	}

	/**
	 * Whether there is Polylang data and no import has finished yet: the
	 * discovery document's `features.polylang_data`.
	 *
	 * @return bool
	 */
	public static function importable(): bool {
		return self::has_data() && ! PolylangRecord::stored()->finished();
	}

	/**
	 * Whether the Overview shows its card: importable data that nobody
	 * dismissed.
	 *
	 * @return bool
	 */
	public static function offers_import(): bool {
		// The cached check first: a site without Polylang data reads nothing else.
		if ( ! self::has_data() ) {
			return false;
		}

		$record = PolylangRecord::stored();

		return ! $record->finished() && ! $record->dismissed;
	}

	/**
	 * Whether SiteChorus is waiting for the import from Polylang in this
	 * request, as decided when the plugin booted.
	 *
	 * @return bool
	 */
	public static function waiting_for_import(): bool {
		return self::$waiting ?? self::decide_waiting();
	}

	/**
	 * Decide whether SiteChorus waits for the import: Polylang is active
	 * (the loaded `active_plugins` option) and, only then, has data that no
	 * finished import has taken over.
	 *
	 * @return bool
	 */
	public static function decide_waiting(): bool {
		self::$waiting = self::waits_now();

		return self::$waiting;
	}

	/**
	 * Whether the current site waits for the import as its options say now,
	 * past the answer remembered when the plugin booted. Background work
	 * asks this: it may run for another site of a network than the one the
	 * request booted on (network activation), and long after the boot.
	 *
	 * @return bool
	 */
	public static function waits_now(): bool {
		return null !== ImportPlanner::plugin_file() && self::importable();
	}

	/**
	 * The import started and switched Polylang off: the waiting ends.
	 */
	public static function stop_waiting(): void {
		self::$waiting = false;
	}

	/**
	 * Forget the cached answer.
	 */
	public static function forget(): void {
		delete_option( self::CACHE );
	}
}
