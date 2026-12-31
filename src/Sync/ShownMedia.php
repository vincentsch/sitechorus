<?php
/**
 * What markup shows besides text.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Finds the media in markup: addresses in attributes, block settings,
 * styles and Markdown images; blocks rendered by the site; shortcodes with
 * attributes; and elements that show something without an address, such as a
 * form or a ruler.
 */
final class ShownMedia {

	/**
	 * What counts as a medium.
	 */
	private const PATTERN = '~<!--\s+wp:(?<block>[a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)(?:[^-]|-(?!->))*+(?<=/)-->'
		. '|"(?:url|src|mediaUrl|backgroundUrl)":"(?<setting>[^"]+)"'
		. '|\b(?:src|poster|data-src)\s*=\s*["\']?(?<source>[^"\'\s>]+)'
		. '|url\(\s*["\']?(?<style>[^"\')]+)'
		. '|!\[(?:\\\\.|[^\]\\\\])*\]\(\s*<?(?<image>[^)\s>]+)'
		. '|(?<shortcode>\[[a-z][\w-]*\s+[\w-]+=[^\]]*\])'
		. '|<(?<element>form|svg|canvas|object|embed|iframe|hr)\b~is';

	/**
	 * What is named only by its element, so two of a kind have the same name.
	 */
	public const WITHOUT_ADDRESS = array( 'form', 'svg', 'canvas', 'object', 'embed', 'iframe', 'hr' );

	/**
	 * Longest name kept as it is. An image written into the content itself
	 * can be megabytes long.
	 */
	private const MAX_LENGTH = 300;

	/**
	 * The media in markup, in order.
	 *
	 * @param string $markup Markup.
	 * @return list<string>
	 */
	public static function in( string $markup ): array {
		if ( ! preg_match_all( self::PATTERN, $markup, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL ) ) {
			return array();
		}

		$media = array();

		foreach ( $matches as $match ) {
			$name    = strtolower( (string) ( $match['block'] ?? $match['element'] ) ) . ( $match['setting'] ?? $match['source'] ?? $match['style'] ?? $match['image'] ?? $match['shortcode'] ?? '' );
			$media[] = strlen( $name ) > self::MAX_LENGTH ? 'sha256:' . hash( 'sha256', $name ) : $name;
		}

		return $media;
	}

	/**
	 * The addresses markup links to, named apart from media.
	 *
	 * @param string $markup Markup.
	 * @return list<string>
	 */
	public static function links( string $markup ): array {
		$markup = (string) preg_replace( '~!\[(?:\\\\.|[^\]\\\\])*\]\([^)]*\)~', '', $markup );

		preg_match_all( '~\bhref\s*=\s*["\']?([^"\'\s>]+)|\]\(\s*<?([^)\s>]+)~i', $markup, $matches, PREG_SET_ORDER );

		return array_map( static fn ( array $found ): string => 'link:' . (string) end( $found ), $matches );
	}

	/**
	 * What one list has more than another, counting repeats.
	 *
	 * @param string[] $media Media.
	 * @param string[] $less  Media taken from it.
	 * @phpstan-param list<string> $media
	 * @phpstan-param list<string> $less
	 * @return list<string>
	 */
	public static function without( array $media, array $less ): array {
		foreach ( $less as $medium ) {
			$index = array_search( $medium, $media, true );

			if ( false !== $index ) {
				unset( $media[ $index ] );
			}
		}

		return array_values( $media );
	}
}
