<?php
/**
 * SiteChorus's languages as DeepL names them.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\DeepL;

/**
 * Turns a language's tag and WordPress locale into DeepL's codes, from the
 * language lists stored at the last key check:
 *
 * - The target is the variant DeepL offers for the locale or the tag
 *   (`en_GB` → `EN-GB`, `pt_BR` → `PT-BR`, `zh_TW` → `ZH-HANT`, `es_MX` →
 *   `ES-419`), else the plain language when DeepL lists it (`DE`), else the
 *   language's usual variant (`EN-US`, `PT-PT`, `ZH-HANS`) for a locale
 *   without an exact one, and English that writes British spelling
 *   (Australia, New Zealand, Ireland, South Africa, India) takes `EN-GB`.
 *   Null when DeepL does not translate into the language.
 * - The source is DeepL's code of the base language (`EN`, `PT`), or null
 *   when DeepL does not list it, and DeepL then detects the language.
 * - Glossaries name languages by their lowercase base code (`en`, `pt`).
 */
final class LanguageCodes {

	/**
	 * Regions whose English writes British spelling.
	 */
	private const BRITISH_ENGLISH = array( 'GB', 'UK', 'AU', 'NZ', 'IE', 'ZA', 'IN' );

	/**
	 * Regions of Latin American Spanish.
	 */
	private const LATIN_AMERICAN_SPANISH = array( '419', 'MX', 'AR', 'CO', 'CL', 'PE', 'VE', 'EC', 'GT', 'CU', 'BO', 'DO', 'HN', 'PY', 'SV', 'NI', 'CR', 'PR', 'PA', 'UY', 'US' );

	/**
	 * Regions that write Chinese in traditional script.
	 */
	private const TRADITIONAL_CHINESE = array( 'TW', 'HK', 'MO' );

	/**
	 * The lowercase base language of a tag or locale (`pt-BR` → `pt`).
	 *
	 * @param string $tag Tag, locale or DeepL code.
	 * @return string
	 */
	public static function base( string $tag ): string {
		return strtolower( (string) strtok( str_replace( '_', '-', $tag ), '-' ) );
	}

	/**
	 * DeepL's target code for a language.
	 *
	 * @param string   $tag     The language's tag, such as `en-GB`.
	 * @param string   $locale  Its WordPress locale, such as `en_GB`.
	 * @param string[] $targets DeepL's target codes, such as `EN-GB`.
	 * @phpstan-param list<string> $targets
	 * @return string|null Null when DeepL does not translate into it.
	 */
	public static function target( string $tag, string $locale, array $targets ): ?string {
		$codes = array_map( 'strtoupper', $targets );
		$base  = strtoupper( self::base( '' === $tag ? $locale : $tag ) );

		if ( '' === $base ) {
			return null;
		}

		$wanted = array();

		foreach ( array( $locale, $tag ) as $name ) {
			$parts = preg_split( '/[-_]/', strtoupper( $name ) );
			$parts = is_array( $parts ) ? $parts : array();

			if ( ( $parts[0] ?? '' ) !== $base ) {
				continue;
			}

			foreach ( array_slice( $parts, 1 ) as $part ) {
				$wanted = array_merge( $wanted, self::variants( $base, $part ) );
			}
		}

		$wanted[] = $base;
		$wanted[] = match ( $base ) {
			'EN' => 'EN-US',
			'PT' => 'PT-PT',
			'ZH' => 'ZH-HANS',
			default => $base,
		};

		foreach ( $wanted as $code ) {
			if ( in_array( $code, $codes, true ) ) {
				return $code;
			}
		}

		// The first variant DeepL lists for the language.
		foreach ( $codes as $code ) {
			if ( str_starts_with( $code, $base . '-' ) ) {
				return $code;
			}
		}

		return null;
	}

	/**
	 * DeepL's source code for a language, or null when DeepL does not list
	 * it.
	 *
	 * @param string   $tag     The language's tag or locale.
	 * @param string[] $sources DeepL's source codes, such as `EN`.
	 * @phpstan-param list<string> $sources
	 * @return string|null
	 */
	public static function source( string $tag, array $sources ): ?string {
		$base = strtoupper( self::base( $tag ) );

		return '' !== $base && in_array( $base, array_map( 'strtoupper', $sources ), true ) ? $base : null;
	}

	/**
	 * The variants a subtag of a tag or locale asks for, best first.
	 *
	 * @param string $base The base language, uppercase.
	 * @param string $part A subtag, uppercase: a region or a script.
	 * @return list<string>
	 */
	private static function variants( string $base, string $part ): array {
		if ( 'ZH' === $base ) {
			if ( 'HANT' === $part || in_array( $part, self::TRADITIONAL_CHINESE, true ) ) {
				return array( 'ZH-HANT' );
			}

			return 'HANS' === $part || 2 === strlen( $part ) ? array( 'ZH-HANS' ) : array();
		}

		if ( 'EN' === $base && 2 === strlen( $part ) ) {
			return in_array( $part, self::BRITISH_ENGLISH, true ) ? array( 'EN-GB' ) : array( 'EN-' . $part, 'EN-US' );
		}

		if ( 'PT' === $base && 2 === strlen( $part ) ) {
			return 'BR' === $part ? array( 'PT-BR' ) : array( 'PT-' . $part, 'PT-PT' );
		}

		if ( 'ES' === $base && in_array( $part, self::LATIN_AMERICAN_SPANISH, true ) ) {
			return array( 'ES-419' );
		}

		return 2 === strlen( $part ) || 4 === strlen( $part ) || '419' === $part ? array( $base . '-' . $part ) : array();
	}
}
