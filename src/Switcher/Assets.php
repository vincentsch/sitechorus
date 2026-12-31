<?php
/**
 * Front-end files of the switcher and the suggestion bar.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

/**
 * Registers the built files in `assets/build` and enqueues them only on
 * pages that use them: the switcher's stylesheet when a switcher renders,
 * its dropdown script when a standalone dropdown renders, and the
 * suggestion bar's script when the bar is on. A page without them loads
 * nothing of SiteChorus.
 */
final class Assets {

	public const STYLE      = 'sitechorus-switcher';
	public const DROPDOWN   = 'sitechorus-switcher';
	public const SUGGESTION = 'sitechorus-suggestion';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 5, 0 );
	}

	/**
	 * Register the files with WordPress.
	 */
	public static function register(): void {
		$style = self::built( 'switcher.css' );

		if ( null !== $style ) {
			wp_register_style( self::STYLE, $style, array(), self::version( 'switcher' ) );
			wp_style_add_data( self::STYLE, 'path', SITECHORUS_DIR . '/assets/build/switcher.css' );
		}

		foreach ( array(
			self::DROPDOWN   => 'switcher',
			self::SUGGESTION => 'suggestion',
		) as $handle => $name ) {
			$script = self::built( $name . '.js' );

			if ( null !== $script ) {
				wp_register_script(
					$handle,
					$script,
					self::dependencies( $name ),
					self::version( $name ),
					array(
						'strategy'  => 'defer',
						'in_footer' => true,
					)
				);
			}
		}
	}

	/**
	 * Enqueue the switcher's stylesheet, and its script for a dropdown.
	 *
	 * @param bool $dropdown Whether a standalone dropdown renders.
	 */
	public static function switcher( bool $dropdown ): void {
		self::ensure_registered();
		wp_enqueue_style( self::STYLE );

		if ( $dropdown ) {
			wp_enqueue_script( self::DROPDOWN );
		}
	}

	/**
	 * Enqueue the suggestion bar's script.
	 */
	public static function suggestion(): void {
		self::ensure_registered();
		wp_enqueue_script( self::SUGGESTION );
	}

	/**
	 * Register the files when something renders before `init` ran (tests, early callers).
	 */
	private static function ensure_registered(): void {
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			self::register();
		}
	}

	/**
	 * The address of a built file, or null when it is missing.
	 *
	 * @param string $file File name in `assets/build`.
	 * @return string|null
	 */
	private static function built( string $file ): ?string {
		return is_readable( SITECHORUS_DIR . '/assets/build/' . $file ) ? plugins_url( 'assets/build/' . $file, SITECHORUS_FILE ) : null;
	}

	/**
	 * The dependencies the build recorded for a script.
	 *
	 * @param string $name Entry name.
	 * @return list<string>
	 */
	private static function dependencies( string $name ): array {
		$asset = self::asset( $name );

		return array_values( array_filter( is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array(), 'is_string' ) );
	}

	/**
	 * The version the build recorded for an entry, else the plugin's.
	 *
	 * @param string $name Entry name.
	 * @return string
	 */
	private static function version( string $name ): string {
		$version = self::asset( $name )['version'] ?? null;

		return is_string( $version ) ? $version : SITECHORUS_VERSION;
	}

	/**
	 * The build's `<name>.asset.php` data.
	 *
	 * @param string $name Entry name.
	 * @return array<mixed>
	 */
	private static function asset( string $name ): array {
		$file = SITECHORUS_DIR . '/assets/build/' . $name . '.asset.php';

		if ( ! is_readable( $file ) ) {
			return array();
		}

		$asset = require $file;

		return is_array( $asset ) ? $asset : array();
	}
}
