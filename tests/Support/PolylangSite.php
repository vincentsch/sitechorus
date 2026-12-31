<?php
/**
 * The pinned Polylang in the test site, and its fixture site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use ReflectionFunction;
use RuntimeException;
use SiteChorusLabPolylangSite;
use WP_Taxonomy;

/**
 * The test site of the `polylang` group. Polylang is loaded after
 * SiteChorus as WP-CLI loads it (its admin context, so its public functions
 * exist), without its compatibility code and its overriding of text domains.
 * `build()` makes the small bilingual site of `tools/lab/polylang-site.php`
 * through Polylang's own functions, inside the test's transaction, then
 * switches Polylang off: its hooks are removed and its taxonomies
 * unregistered, as on a site where it is inactive. `reactivate()` puts both
 * back, as activating Polylang again would.
 */
final class PolylangSite {

	/**
	 * Main file of the plugin, relative to the plugins directory.
	 */
	public const FILE = 'polylang/polylang.php';

	/**
	 * The theme location of the fixture's menus.
	 */
	public const LOCATION = 'primary';

	/**
	 * Polylang's hooks as they were registered: hook => priority => callbacks.
	 *
	 * @var array<string,array<int,array<string,array<string,mixed>>>>|null
	 */
	private static ?array $hooks = null;

	/**
	 * Polylang's taxonomies as it registered them.
	 *
	 * @var array<string,WP_Taxonomy>
	 */
	private static array $taxonomies = array();

	/**
	 * Load the plugin now; it initialises on `plugins_loaded`.
	 */
	public static function load(): void {
		foreach ( array(
			'PLL_ADMIN'          => true,
			'PLL_OLT'            => false,
			'PLL_PLUGINS_COMPAT' => false,
		) as $name => $value ) {
			if ( ! defined( $name ) ) {
				define( $name, $value );
			}
		}

		require WP_PLUGIN_DIR . '/' . self::FILE;
	}

	/**
	 * Whether Polylang is loaded in this test process.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return defined( 'POLYLANG_VERSION' ) && function_exists( 'PLL' );
	}

	/**
	 * Build the fixture site with Polylang active, then switch Polylang off.
	 *
	 * @return array<string,mixed> The manifest, with the permalinks and the translations Polylang showed.
	 * @throws RuntimeException When Polylang is not loaded.
	 */
	public static function build(): array {
		if ( ! self::available() ) {
			throw new RuntimeException( 'Polylang is not loaded. Run the polylang group with SITECHORUS_TEST_POLYLANG=1.' );
		}

		require_once dirname( __DIR__, 2 ) . '/tools/lab/product-type.php';
		require_once dirname( __DIR__, 2 ) . '/tools/lab/polylang-site.php';

		if ( ! post_type_exists( 'product' ) ) {
			sitechorus_lab_register_product_type();
		}

		register_nav_menus( array( self::LOCATION => 'Primary menu' ) );

		self::reactivate();
		$manifest = SiteChorusLabPolylangSite::build( self::LOCATION );
		self::forget_caches();

		$manifest['permalinks']   = array();
		$manifest['translations'] = array();

		foreach ( $manifest['posts'] as $key => $id ) {
			$language = PLL()->model->post->get_language( $id );

			// The address visitors see with Polylang: its links model for the site's permalinks adds the language as on the front end.
			$manifest['permalinks'][ $key ]   = false === $language ? (string) get_permalink( $id ) : (string) PLL()->model->get_links_model()->add_language_to_link( (string) get_permalink( $id ), $language );
			$manifest['translations'][ $key ] = pll_get_post_translations( $id );
		}

		foreach ( $manifest['terms'] as $key => $id ) {
			$manifest['translations'][ 'term:' . $key ] = pll_get_term_translations( $id );
		}

		$manifest['polylang_view'] = self::polylang_view( $manifest );

		self::deactivate();

		return $manifest;
	}

	/**
	 * What Polylang's functions show for the fixture: languages, each
	 * object's language and translations, and the menus by location.
	 *
	 * @param array<string,mixed> $manifest Manifest.
	 * @return array<string,mixed>
	 */
	public static function polylang_view( array $manifest ): array {
		self::forget_caches();

		$view = array(
			'languages' => pll_languages_list( array( 'fields' => 'slug' ) ),
			'default'   => pll_default_language(),
			'objects'   => array(),
			'menus'     => PLL()->options->get( 'nav_menus' ),
			'strings'   => pll_translate_string( SiteChorusLabPolylangSite::SITE_TITLE, 'de' ),
		);

		foreach ( $manifest['posts'] as $key => $id ) {
			$view['objects'][ $key ] = array( pll_get_post_language( $id ), pll_get_post_translations( $id ) );
		}

		foreach ( $manifest['terms'] as $key => $id ) {
			$view['objects'][ 'term:' . $key ] = array( pll_get_term_language( $id ), pll_get_term_translations( $id ) );
		}

		return $view;
	}

	/**
	 * Switch Polylang off: remove its hooks and its taxonomies.
	 */
	public static function deactivate(): void {
		global $wp_filter, $wp_taxonomies;

		self::remember();

		// Every Polylang callback registered now, also those it added while the site was built.
		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( self::is_polylang( $callback['function'] ) ) {
						$wp_hook->remove_filter( (string) $hook, $callback['function'], (int) $priority );
					}
				}
			}
		}

		foreach ( array_keys( self::$taxonomies ) as $taxonomy ) {
			unset( $wp_taxonomies[ $taxonomy ] );
		}
	}

	/**
	 * Switch Polylang on again: its hooks and taxonomies back, its caches
	 * emptied, so its functions read the database as it is now.
	 */
	public static function reactivate(): void {
		global $wp_taxonomies;

		self::remember();

		foreach ( self::$hooks ?? array() as $hook => $priorities ) {
			foreach ( $priorities as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( false === has_filter( $hook, $callback['function'] ) ) {
						add_filter( $hook, $callback['function'], $priority, (int) $callback['accepted_args'] );
					}
				}
			}
		}

		foreach ( self::$taxonomies as $name => $taxonomy ) {
			$wp_taxonomies[ $name ] = $taxonomy; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores Polylang's own registration.
		}

		self::forget_caches();
	}

	/**
	 * A checksum of everything Polylang stores: its option, its terms and
	 * their relationships and meta, its post meta, and the posts and menus
	 * its data points to (IDs, addresses, titles, statuses, parents, dates).
	 *
	 * @return string
	 */
	public static function checksum(): string {
		global $wpdb;

		$taxonomies = "'language','term_language','post_translations','term_translations'";
		$rows       = array(
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test checksum over fixed tables.
			$wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'polylang'" ),
			$wpdb->get_results( "SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent, tt.count FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt USING (term_id) WHERE tt.taxonomy IN ({$taxonomies}) ORDER BY tt.term_taxonomy_id", ARRAY_A ),
			$wpdb->get_results( "SELECT tr.object_id, tr.term_taxonomy_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt USING (term_taxonomy_id) WHERE tt.taxonomy IN ({$taxonomies}) ORDER BY tr.term_taxonomy_id, tr.object_id", ARRAY_A ),
			$wpdb->get_results( "SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE meta_key LIKE '\\_pll\\_%' ORDER BY meta_id", ARRAY_A ),
			$wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_pll\\_%' OR meta_key LIKE '\\_menu\\_item\\_%' ORDER BY meta_id", ARRAY_A ),
			$wpdb->get_results( "SELECT ID, post_name, post_title, post_status, post_parent, post_date, post_type, menu_order, guid FROM {$wpdb->posts} ORDER BY ID", ARRAY_A ),
			$wpdb->get_results( "SELECT t.term_id, t.name, t.slug, tt.parent FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt USING (term_id) WHERE tt.taxonomy NOT LIKE 'sitechorus\\_%' ORDER BY t.term_id", ARRAY_A ),
			// phpcs:enable
		);

		return hash( 'sha256', (string) wp_json_encode( $rows ) );
	}

	/**
	 * Polylang's callbacks and taxonomies, read once while it is active.
	 */
	private static function remember(): void {
		global $wp_filter, $wp_taxonomies;

		if ( null !== self::$hooks ) {
			return;
		}

		self::$hooks = array();

		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $id => $callback ) {
					if ( self::is_polylang( $callback['function'] ) ) {
						self::$hooks[ (string) $hook ][ (int) $priority ][ (string) $id ] = $callback;
					}
				}
			}
		}

		foreach ( array( 'language', 'term_language', 'post_translations', 'term_translations' ) as $taxonomy ) {
			if ( isset( $wp_taxonomies[ $taxonomy ] ) ) {
				self::$taxonomies[ $taxonomy ] = $wp_taxonomies[ $taxonomy ];
			}
		}
	}

	/**
	 * Whether a callback belongs to Polylang.
	 *
	 * @param mixed $callback Callback.
	 * @return bool
	 */
	private static function is_polylang( mixed $callback ): bool {
		$dir = wp_normalize_path( WP_PLUGIN_DIR . '/polylang/' );

		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];

			if ( ! class_exists( $class, false ) ) {
				return false;
			}

			$file = ( new \ReflectionClass( $class ) )->getFileName();

			return is_string( $file ) && str_starts_with( wp_normalize_path( $file ), $dir );
		}

		if ( $callback instanceof \Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
			$file = ( new ReflectionFunction( $callback ) )->getFileName();

			return is_string( $file ) && str_starts_with( wp_normalize_path( $file ), $dir );
		}

		if ( is_object( $callback ) ) {
			$file = ( new \ReflectionClass( $callback ) )->getFileName();

			return is_string( $file ) && str_starts_with( wp_normalize_path( $file ), $dir );
		}

		return false;
	}

	/**
	 * Empty Polylang's caches of languages and translations.
	 */
	private static function forget_caches(): void {
		if ( function_exists( 'PLL' ) && isset( PLL()->model ) ) {
			PLL()->model->clean_languages_cache();
		}

		wp_cache_flush();
	}
}
