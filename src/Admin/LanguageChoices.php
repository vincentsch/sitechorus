<?php
/**
 * The languages the add dialog offers.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Editions\Edition;
use SiteChorus\Switcher\Languages;

/**
 * The bundled languages table (`Switcher\Languages`) shaped for "Add a
 * language" (`ux.md` 5.2.1): one row per language, the "Common" group
 * first, the regional variants of each language for the region select,
 * search over English name, native name and tag, and the edition input a
 * chosen row makes. No request leaves the site.
 *
 * @phpstan-type Row array{tag:string,name:string,native_name:string,direction:string,locale:string,flag:string}
 */
final class LanguageChoices {

	/**
	 * The "Common" group, in this order.
	 */
	public const COMMON = array( 'en', 'de', 'fr', 'es', 'it', 'nl', 'pt', 'pl' );

	/**
	 * Languages a person picks from: every plain language, and the variants
	 * of a language the table has no plain row for (Chinese has only
	 * regional rows). Regional variants of a plain language are its
	 * regions instead.
	 *
	 * @return array<string,Row> By tag, sorted by English name.
	 */
	public static function languages(): array {
		$all  = Languages::all();
		$rows = array();

		foreach ( $all as $tag => $row ) {
			$base = self::base( $tag );

			if ( $base === $tag || ! isset( $all[ $base ] ) ) {
				$rows[ $tag ] = $row;
			}
		}

		uasort( $rows, static fn ( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] ) );

		return $rows;
	}

	/**
	 * The regional variants of a language, such as United Kingdom and United
	 * States for English.
	 *
	 * @param string $tag Tag of the language.
	 * @return array<string,Row> By tag, sorted by English name.
	 */
	public static function regions( string $tag ): array {
		$all  = Languages::all();
		$rows = array();

		if ( ! isset( $all[ $tag ] ) || self::base( $tag ) !== $tag ) {
			return array();
		}

		foreach ( $all as $other => $row ) {
			if ( $other !== $tag && self::base( $other ) === $tag ) {
				$rows[ $other ] = $row;
			}
		}

		uasort( $rows, static fn ( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] ) );

		return $rows;
	}

	/**
	 * The regional variants of a language that are not on the site yet. A
	 * language the site has can be added again with one of them, such as
	 * German (Austria) beside German.
	 *
	 * @param string $tag      Tag of the language.
	 * @param array  $editions The site's editions.
	 * @phpstan-param list<Edition> $editions
	 * @return array<string,Row> By tag, sorted by English name.
	 */
	public static function free_regions( string $tag, array $editions ): array {
		return array_filter( self::regions( $tag ), static fn ( array $row ): bool => ! self::is_added( $row, $editions ) );
	}

	/**
	 * The region's own name, such as "United Kingdom" from "English
	 * (United Kingdom)".
	 *
	 * @param array $row Row of a regional variant.
	 * @phpstan-param Row $row
	 * @return string
	 */
	public static function region_name( array $row ): string {
		return 1 === preg_match( '/\(([^)]+)\)\s*$/', $row['name'], $match ) ? $match[1] : $row['name'];
	}

	/**
	 * Rows with a word of their English name, native name or tag, or of one
	 * of their regions, that starts with the search ("eng" finds English,
	 * not Bengali; "Austria" finds German).
	 *
	 * @param array<string,Row> $rows   Rows.
	 * @param string            $search Search text; empty for every row.
	 * @return array<string,Row>
	 */
	public static function search( array $rows, string $search ): array {
		$search = self::folded( trim( $search ) );

		if ( '' === $search ) {
			return $rows;
		}

		return array_filter( $rows, static fn ( array $row ): bool => self::matches( self::search_text( $row ), $search ) || self::matches( self::region_text( $row ), $search ) );
	}

	/**
	 * Whether the search starts a word of a row's text. Both are folded;
	 * anything but letters and digits separates words, so "pt-br" finds
	 * "pt-BR".
	 *
	 * @param string $text   The text a row is found by.
	 * @param string $search Search text.
	 * @return bool
	 */
	public static function matches( string $text, string $search ): bool {
		$words  = static fn ( string $value ): string => trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', self::folded( $value ) ) );
		$wanted = $words( $search );

		return '' === $wanted || str_contains( ' ' . $words( $text ) . ' ', ' ' . $wanted );
	}

	/**
	 * The text a row is found by, folded for comparing.
	 *
	 * @param array $row Row.
	 * @phpstan-param Row $row
	 * @return string
	 */
	public static function search_text( array $row ): string {
		return self::folded( $row['name'] . ' ' . $row['native_name'] . ' ' . $row['tag'] );
	}

	/**
	 * The text a row is found by through its regions: their names and tags,
	 * folded for comparing. Empty for a language without regions.
	 *
	 * @param array $row Row.
	 * @phpstan-param Row $row
	 * @return string
	 */
	public static function region_text( array $row ): string {
		return implode( ' ', array_map( array( self::class, 'search_text' ), self::regions( $row['tag'] ) ) );
	}

	/**
	 * Whether a language of the table is on the site already.
	 *
	 * @param array $row      Row.
	 * @phpstan-param Row $row
	 * @param array $editions The site's editions.
	 * @phpstan-param list<Edition> $editions
	 * @return bool
	 */
	public static function is_added( array $row, array $editions ): bool {
		foreach ( $editions as $edition ) {
			if ( strtolower( $edition->language ) === strtolower( $row['tag'] ) || self::edition_id( $row['tag'] ) === $edition->id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The table row a person chose: the region when one of the language's
	 * regions was chosen, else the language.
	 *
	 * @param string $language Tag of the chosen language.
	 * @param string $region   Tag of the chosen region; empty for none.
	 * @return Row|null
	 */
	public static function chosen( string $language, string $region ): ?array {
		$all = Languages::all();

		if ( '' !== $region && isset( $all[ $region ] ) && ( '' === $language || self::base( $region ) === $language ) ) {
			return $all[ $region ];
		}

		return $all[ $language ] ?? null;
	}

	/**
	 * What a person does with a language the site has already: choose one of
	 * its regions.
	 *
	 * @param array $row      Row of the language.
	 * @phpstan-param Row $row
	 * @param array $editions The site's editions.
	 * @phpstan-param list<Edition> $editions
	 * @return string Empty when the language is not on the site, or has no region left.
	 */
	public static function region_needed( array $row, array $editions ): string {
		$free = self::is_added( $row, $editions ) ? self::free_regions( $row['tag'], $editions ) : array();

		if ( array() === $free ) {
			return '';
		}

		/* translators: 1: Language name, such as "German", 2: Region, such as "Austria". */
		return sprintf( __( '%1$s is already on your site. To add it for another country, choose a region, such as %2$s.', 'sitechorus' ), $row['name'], self::region_name( $free[ array_key_first( $free ) ] ) );
	}

	/**
	 * The edition ID and default prefix a tag gets: the tag in lowercase.
	 *
	 * @param string $tag Tag.
	 * @return string
	 */
	public static function edition_id( string $tag ): string {
		return strtolower( $tag );
	}

	/**
	 * The base language of a tag (`en` for `en-GB`).
	 *
	 * @param string $tag Tag.
	 * @return string
	 */
	public static function base( string $tag ): string {
		return (string) strtok( $tag, '-' );
	}

	/**
	 * Text in lowercase without accents, for comparing searches.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function folded( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( remove_accents( $text ) ) : strtolower( remove_accents( $text ) );
	}
}
