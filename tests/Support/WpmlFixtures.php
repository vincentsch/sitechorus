<?php
/**
 * The fictional plugins written for WPML, installed on the test site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Compat\Wpml\ConfigReader;
use SiteChorus\Compat\Wpml\FileRules;
use SiteChorus\Options\TranslatableOptions;

/**
 * "Garden Shop Extras" (`tests/fixtures/wpml-plugin`) and "Garden Shop
 * Broken Add-on" (`tests/fixtures/wpml-plugin-broken`), linked into the test
 * site's plugins folder so WordPress can activate them and the reader finds
 * their wpml-config.xml where it looks on a real site.
 */
trait WpmlFixtures {

	/**
	 * Plugin folders and main files of the fixtures.
	 *
	 * @var array<string,array{fixture:string,file:string}>
	 */
	private static array $wpml_plugins = array(
		'garden-shop-extras' => array(
			'fixture' => 'wpml-plugin',
			'file'    => 'garden-shop-extras/garden-shop-extras.php',
		),
		'garden-shop-broken' => array(
			'fixture' => 'wpml-plugin-broken',
			'file'    => 'garden-shop-broken/garden-shop-broken.php',
		),
	);

	/**
	 * Link a fixture plugin into the plugins folder.
	 *
	 * @param string $folder Plugin folder, a key of `$wpml_plugins`.
	 * @return string The plugin's main file, relative to the plugins folder.
	 */
	protected static function install_wpml_plugin( string $folder ): string {
		$plugin = self::$wpml_plugins[ $folder ];
		$link   = WP_PLUGIN_DIR . '/' . $folder;

		if ( ! is_dir( WP_PLUGIN_DIR ) ) {
			mkdir( WP_PLUGIN_DIR, 0777, true );
		}

		if ( ! is_link( $link ) ) {
			symlink( dirname( __DIR__ ) . '/fixtures/' . $plugin['fixture'], $link );
		}

		wp_cache_delete( 'plugins', 'plugins' );

		return $plugin['file'];
	}

	/**
	 * Remove the fixture plugins' links, never the fixtures.
	 */
	protected static function remove_wpml_plugins(): void {
		foreach ( array_keys( self::$wpml_plugins ) as $folder ) {
			$link = WP_PLUGIN_DIR . '/' . $folder;

			if ( is_link( $link ) ) {
				unlink( $link );
			}
		}

		wp_cache_delete( 'plugins', 'plugins' );
	}

	/**
	 * Store Garden Shop Extras' rules as the reader would after its
	 * activation, without activating it; register its type, taxonomy and
	 * block.
	 *
	 * @param array<string,string> $texts Current admin text values by key, for the length limit.
	 */
	protected function store_garden_shop_rules( array $texts = array() ): void {
		require_once dirname( __DIR__ ) . '/fixtures/wpml-plugin/garden-shop-extras.php';
		garden_shop_extras_register();

		FileRules::save(
			ConfigReader::merge(
				array(
					array(
						'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
						'plugin' => 'Garden Shop Extras',
					) + ConfigReader::read_file( dirname( __DIR__ ) . '/fixtures/wpml-plugin/wpml-config.xml' ),
				),
				static fn ( string $key ): ?string => $texts[ $key ] ?? null
			)
		);
		TranslatableOptions::forget();
	}

	/**
	 * Forget every stored file rule.
	 */
	protected function forget_wpml_rules(): void {
		delete_option( FileRules::OPTION );
		delete_option( FileRules::DEFAULTS_OPTION );
		FileRules::forget();
	}
}
