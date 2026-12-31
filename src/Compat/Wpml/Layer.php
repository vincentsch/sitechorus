<?php
/**
 * WPML's documented language hooks on a site that does not run WPML.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Wpml;

use SiteChorus\Compat\Polylang\Layer as PolylangLayer;

/**
 * Answers the language hooks themes and plugins written for WPML call, so
 * they work on a SiteChorus site without any change. Registered on
 * `plugins_loaded` (priority 1, before other plugins' callbacks run):
 *
 * - only when WPML is not active (`ICL_SITEPRESS_VERSION` is not defined);
 * - nor Polylang, which answers WPML's hooks itself while both plugins are
 *   active, as they are between activating SiteChorus and the import;
 * - unless the filter `sitechorus_wpml_compat` (default true; add it from a
 *   plugin or mu-plugin, themes load too late) turns the layer off.
 *
 * Filters `wpml_object_id`, `wpml_current_language`,
 * `wpml_default_language`, `wpml_active_languages`,
 * `wpml_element_language_details`, `wpml_permalink` and
 * `wpml_translate_single_string`, the
 * action `wpml_register_single_string`, and the old function
 * `icl_object_id()` when no other code defines it. Each callback does work
 * only when code calls it.
 *
 * SiteChorus never defines `ICL_LANGUAGE_CODE`, `ICL_SITEPRESS_VERSION` or
 * the `SitePress` class: many plugins switch their whole WPML integration
 * on when they see them, and would then call internals that do not exist.
 */
final class Layer {

	public const FILTER = 'sitechorus_wpml_compat';

	/**
	 * Whether the hooks were registered in this request.
	 *
	 * @var bool
	 */
	private static bool $loaded = false;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'plugins_loaded', array( self::class, 'load' ), 1, 0 );
		FileRules::register_hooks();
	}

	/**
	 * Register the hooks, unless WPML or Polylang is active or the layer is
	 * off.
	 */
	public static function load(): void {
		if ( self::$loaded || FileRules::wpml_is_active() || PolylangLayer::polylang_is_active() || ! self::allowed() ) {
			return;
		}

		add_filter( 'wpml_object_id', array( Answers::class, 'object_id' ), 10, 4 );
		add_filter( 'wpml_current_language', array( Answers::class, 'current_language' ), 10, 1 );
		add_filter( 'wpml_default_language', array( Answers::class, 'default_language' ), 10, 1 );
		add_filter( 'wpml_active_languages', array( Answers::class, 'active_languages' ), 10, 2 );
		add_filter( 'wpml_element_language_details', array( Answers::class, 'element_language_details' ), 10, 2 );
		add_filter( 'wpml_permalink', array( Answers::class, 'permalink' ), 10, 3 );
		add_action( 'wpml_register_single_string', array( Strings::class, 'register' ), 10, 3 );
		add_filter( 'wpml_translate_single_string', array( Strings::class, 'translate' ), 10, 4 );

		require_once __DIR__ . '/functions.php';

		self::$loaded = true;
	}

	/**
	 * Whether the hooks were registered.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::$loaded;
	}

	/**
	 * The hooks the layer answers.
	 *
	 * @return list<string>
	 */
	public static function hooks(): array {
		return array(
			'wpml_object_id',
			'wpml_current_language',
			'wpml_default_language',
			'wpml_active_languages',
			'wpml_element_language_details',
			'wpml_permalink',
			'wpml_register_single_string',
			'wpml_translate_single_string',
		);
	}

	/**
	 * Whether the filter allows the layer.
	 *
	 * @return bool
	 */
	private static function allowed(): bool {
		/**
		 * Filters whether SiteChorus answers WPML's language hooks and
		 * defines `icl_object_id()` while neither WPML nor Polylang is active.
		 *
		 * @param bool $enabled Whether the layer is on. Default true.
		 */
		return (bool) apply_filters( 'sitechorus_wpml_compat', true );
	}
}
