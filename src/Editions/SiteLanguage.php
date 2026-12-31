<?php
/**
 * The main edition derived from the site's language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

use Locale;

/**
 * Turns a WordPress locale into an edition, so a site that installs
 * SiteChorus keeps its language at its current addresses.
 */
final class SiteLanguage {

	/**
	 * Regions that are the usual one for a language, so `de_DE` becomes the
	 * plain language tag `de` while `de_AT` keeps its region as `de-AT`.
	 */
	private const USUAL_REGIONS = array(
		'ar' => 'SA',
		'cs' => 'CZ',
		'da' => 'DK',
		'el' => 'GR',
		'en' => 'US',
		'et' => 'EE',
		'fa' => 'IR',
		'he' => 'IL',
		'hi' => 'IN',
		'ja' => 'JP',
		'ko' => 'KR',
		'nb' => 'NO',
		'nn' => 'NO',
		'sl' => 'SI',
		'sv' => 'SE',
		'uk' => 'UA',
		'vi' => 'VN',
	);

	/**
	 * Languages written right to left.
	 */
	private const RTL_LANGUAGES = array( 'ar', 'arc', 'ckb', 'dv', 'fa', 'ha', 'he', 'khw', 'ks', 'ps', 'sd', 'ug', 'ur', 'yi' );

	/**
	 * The main edition for a site in a locale: root address, live.
	 *
	 * @param string $locale WordPress locale, for example `de_DE`.
	 * @return Edition
	 */
	public static function main_edition( string $locale ): Edition {
		$language = self::language_tag( $locale );
		$name     = self::display_name( $language, 'en' );

		return new Edition(
			strtolower( $language ),
			$language,
			self::is_valid_locale( $locale ) ? $locale : 'en_US',
			$name,
			self::display_name( $language, $language ),
			EditionAddress::root(),
			self::direction( $language ),
			Edition::STATE_LIVE,
			0
		);
	}

	/**
	 * The language tag for a WordPress locale: `de_DE` → `de`, `de_AT` → `de-AT`,
	 * `pt_BR` → `pt-BR`. Variants such as `_formal` are dropped.
	 *
	 * @param string $locale WordPress locale.
	 * @return string
	 */
	public static function language_tag( string $locale ): string {
		if ( 1 !== preg_match( '/^([a-z]{2,3})(?:_([A-Z]{2}|[0-9]{3}))?/', $locale, $match ) ) {
			return 'en';
		}

		$language = $match[1];
		$region   = $match[2] ?? '';

		if ( '' === $region || strtoupper( $language ) === $region || ( self::USUAL_REGIONS[ $language ] ?? '' ) === $region ) {
			return $language;
		}

		return $language . '-' . $region;
	}

	/**
	 * Writing direction of a language.
	 *
	 * @param string $language Language tag.
	 * @return string `ltr` or `rtl`.
	 */
	public static function direction( string $language ): string {
		$primary = strtolower( explode( '-', $language )[0] );

		return in_array( $primary, self::RTL_LANGUAGES, true ) ? 'rtl' : 'ltr';
	}

	/**
	 * Whether a string looks like a WordPress locale: `de_DE`, `ja`, `de_DE_formal`.
	 *
	 * @param string $locale Locale.
	 * @return bool
	 */
	public static function is_valid_locale( string $locale ): bool {
		return 1 === preg_match( '/^[a-z]{2,3}(?:_(?:[A-Z]{2}|[0-9]{3}))?(?:_[a-z0-9]{2,12})?$/', $locale );
	}

	/**
	 * Name of a language, from PHP's intl data when available.
	 *
	 * @param string $language Language tag.
	 * @param string $in       Language to write the name in.
	 * @return string
	 */
	public static function display_name( string $language, string $in ): string {
		if ( class_exists( Locale::class ) ) {
			$name = Locale::getDisplayName( $language, $in );

			if ( is_string( $name ) && '' !== $name && strtolower( $name ) !== strtolower( $language ) ) {
				return function_exists( 'mb_convert_case' ) && $in === $language ? mb_convert_case( mb_substr( $name, 0, 1 ), MB_CASE_UPPER ) . mb_substr( $name, 1 ) : $name;
			}
		}

		return $language;
	}
}
