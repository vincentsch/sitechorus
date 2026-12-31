<?php
/**
 * Flag images of the switcher.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Editions\Edition;

/**
 * The bundled flag set (`assets/flags/<code>.svg`): an edition's flag is
 * its own `flag` field, else its language's default from the languages
 * table. The filter `sitechorus_flag_url` (`string $url, Edition $edition`)
 * replaces the address, for example with another set.
 */
final class Flags {

	/**
	 * Every flag of the bundled set, by code, each with the name people
	 * know it by: the country's name in the person's language ("Austria"),
	 * and its own name for a flag that is not a country's ("Catalonia",
	 * "Arabic (Arab League)"), sorted by name.
	 *
	 * @param string $locale The person's locale, such as `de_DE`.
	 * @return array<string,string> Code to name.
	 */
	public static function names( string $locale ): array {
		$files = glob( SITECHORUS_DIR . '/assets/flags/*.svg' );
		$names = array();

		foreach ( is_array( $files ) ? $files : array() as $file ) {
			$code           = basename( $file, '.svg' );
			$names[ $code ] = self::name( $code, $locale );
		}

		asort( $names, SORT_NATURAL | SORT_FLAG_CASE );

		return $names;
	}

	/**
	 * The name of one flag of the bundled set; its code in capitals when
	 * no name is known.
	 *
	 * @param string $code   Flag code, such as `at` or `es-ct`.
	 * @param string $locale The person's locale.
	 * @return string
	 */
	public static function name( string $code, string $locale ): string {
		$own = match ( strtolower( $code ) ) {
			'arab'   => __( 'Arabic (Arab League)', 'sitechorus' ),
			'es-ct'  => __( 'Catalonia', 'sitechorus' ),
			'es-ga'  => __( 'Galicia', 'sitechorus' ),
			'es-pv'  => __( 'Basque Country', 'sitechorus' ),
			'gb-sct' => __( 'Scotland', 'sitechorus' ),
			'gb-wls' => __( 'Wales', 'sitechorus' ),
			default  => '',
		};

		if ( '' !== $own ) {
			return $own;
		}

		$region = strtoupper( $code );
		$name   = 1 === preg_match( '/^[A-Z]{2}$/', $region ) && class_exists( \Locale::class ) ? \Locale::getDisplayRegion( 'und-' . $region, $locale ) : '';

		return is_string( $name ) && '' !== $name && $region !== $name ? $name : $region;
	}

	/**
	 * The flag image address of an edition, or null when it has none.
	 *
	 * @param Edition $edition Edition.
	 * @return string|null
	 */
	public static function url( Edition $edition ): ?string {
		$code = $edition->flag ?? Languages::default_flag( $edition );
		$code = is_string( $code ) ? strtolower( $code ) : '';
		$url  = '';

		if ( 1 === preg_match( '/^[a-z]{2,8}(?:-[a-z0-9]{1,8})?$/', $code ) && is_readable( SITECHORUS_DIR . '/assets/flags/' . $code . '.svg' ) ) {
			$url = plugins_url( 'assets/flags/' . $code . '.svg', SITECHORUS_FILE );
		}

		/**
		 * Filters the flag image of a language in the switcher.
		 *
		 * @param string  $url     Image address; empty when the bundled set has none.
		 * @param Edition $edition The language.
		 */
		$url = apply_filters( 'sitechorus_flag_url', $url, $edition );

		return is_string( $url ) && '' !== $url ? $url : null;
	}
}
