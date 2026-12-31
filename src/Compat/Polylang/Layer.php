<?php
/**
 * Polylang's public functions on a site that no longer runs Polylang.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Polylang;

/**
 * Loads Polylang's documented public functions (`functions.php`) on
 * `plugins_loaded`, before other plugins' callbacks run, so themes,
 * plugins and snippets written for Polylang keep working after the
 * import. Each function is a thin wrapper around the classes of this
 * namespace, which answer from SiteChorus's own services.
 *
 * - Only when Polylang is not active: `POLYLANG_VERSION` is not defined
 *   and `pll_current_language()` does not exist. With Polylang active,
 *   SiteChorus defines nothing and changes nothing of Polylang's.
 * - The filter `sitechorus_polylang_compat` (default true; add it from a
 *   plugin or mu-plugin, themes load too late) turns the layer off. Read
 *   again whenever the layer acts, so it also switches off how Polylang's
 *   switcher menu items are rendered.
 * - SiteChorus never defines `PLL()`, `POLYLANG_VERSION` or any `PLL_*`
 *   class: SEO plugins switch their own Polylang integrations on when they
 *   see them, and would then call internals that do not exist.
 */
final class Layer {

	public const FILTER = 'sitechorus_polylang_compat';

	/**
	 * Whether the functions were defined in this request.
	 *
	 * @var bool
	 */
	private static bool $loaded = false;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'plugins_loaded', array( self::class, 'load' ), 1, 0 );
	}

	/**
	 * Define the functions, unless Polylang is active or the layer is off.
	 */
	public static function load(): void {
		if ( self::$loaded || self::polylang_is_active() || ! self::allowed() ) {
			return;
		}

		require_once __DIR__ . '/functions.php';

		self::$loaded = true;
	}

	/**
	 * Whether the layer is active: its functions are defined and the filter
	 * still allows it.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::$loaded && self::allowed();
	}

	/**
	 * Whether Polylang itself is loaded.
	 *
	 * @return bool
	 */
	public static function polylang_is_active(): bool {
		return defined( 'POLYLANG_VERSION' ) || ( ! self::$loaded && function_exists( 'pll_current_language' ) );
	}

	/**
	 * The functions the layer defines: Polylang's documented public
	 * functions, in the order of its function reference.
	 *
	 * @return list<string>
	 */
	public static function functions(): array {
		return array(
			'pll_the_languages',
			'pll_current_language',
			'pll_default_language',
			'pll_get_post',
			'pll_get_term',
			'pll_home_url',
			'pll_register_string',
			'pll__',
			'pll_esc_html__',
			'pll_esc_attr__',
			'pll_e',
			'pll_esc_html_e',
			'pll_esc_attr_e',
			'pll_translate_string',
			'pll_is_translated_post_type',
			'pll_is_translated_taxonomy',
			'pll_languages_list',
			'pll_get_post_language',
			'pll_get_term_language',
			'pll_set_post_language',
			'pll_set_term_language',
			'pll_get_post_translations',
			'pll_get_term_translations',
			'pll_save_post_translations',
			'pll_save_term_translations',
			'pll_count_posts',
			'pll_switch_language',
			'pll_insert_post',
			'pll_update_post',
			'pll_insert_term',
			'pll_update_term',
		);
	}

	/**
	 * Whether the filter allows the layer.
	 *
	 * @return bool
	 */
	private static function allowed(): bool {
		/**
		 * Filters whether SiteChorus answers Polylang's public functions
		 * and renders Polylang's switcher menu items while Polylang is not
		 * active.
		 *
		 * @param bool $enabled Whether the layer is on. Default true.
		 */
		return (bool) apply_filters( 'sitechorus_polylang_compat', true );
	}
}
