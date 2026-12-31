<?php
/**
 * What a block's settings say about the image in it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Some blocks have an image in their own markup beside texts, such as Media
 * & Text, and name it in their settings too. When a translation's image goes
 * into the original's markup, those settings go with it. With the settings
 * of the original's image the editor would call the block invalid.
 */
final class ImageSettings {

	/** The settings about an image. */
	private const NAMES = array( 'id', 'url', 'mediaId', 'mediaUrl', 'mediaLink', 'mediaType', 'mediaSizeSlug', 'focalPoint' );

	/** The comment a block with settings begins with, also as `SegmentedContent::frame()` gives it, without the end of a tag. */
	private const OPENING = '~^(<!--\s+wp:[a-z][a-z0-9_/-]*)(?:\s+(\{.*?\}))?(\s+/?--(?:>|\s))~s';

	/** The comment a block begins or ends with. */
	private const DELIMITER = '~(<!--\s+/?wp:[a-z][a-z0-9_/-]*\s+(?:\{(?:(?!\}\s+/?-->).)*+\}\s+)?/?-->)~s';

	/** A setting: its name and its value as they are written. */
	private const SETTING = '~\G\s*("(?:[^"\\\\]|\\\\.)*+")\s*:\s*("(?:[^"\\\\]|\\\\.)*+"|[^\s"{}\[\],]++|([{\[](?:[^"{}\[\]]|"(?:[^"\\\\]|\\\\.)*+"|(?3))*+[}\]]))\s*,?~s';

	/**
	 * The comment a block begins with, with the settings about its image
	 * that another block has.
	 *
	 * @param string $block Markup of the block.
	 * @param string $other Markup of the other block.
	 * @return string|null Null when the block begins with no comment, or with one that cannot be read.
	 */
	public static function from( string $block, string $other ): ?string {
		if ( ! preg_match( self::OPENING, $block, $opening ) || ! preg_match( self::OPENING, $other, $given ) ) {
			return null;
		}

		$settings = self::settings( $opening[2] );
		$there    = self::settings( $given[2] );

		if ( null === $settings || null === $there ) {
			return null;
		}

		$image    = self::about_image( $there );
		$settings = array_replace( array_diff_key( $settings, array_diff_key( self::about_image( $settings ), $image ) ), $image );
		$written  = array_map( static fn ( string $name, string $value ): string => $name . ':' . $value, array_keys( $settings ), $settings );

		return $opening[1] . ( array() === $written ? '' : ' {' . implode( ',', $written ) . '}' ) . $opening[3];
	}

	/**
	 * How long the comment is that a block begins with.
	 *
	 * @param string $block Markup of the block.
	 * @return int
	 */
	public static function length( string $block ): int {
		return preg_match( self::OPENING, $block, $opening ) ? strlen( $opening[0] ) : 0;
	}

	/**
	 * Whether two versions of a block's own markup differ only in what its
	 * settings say about the image in it.
	 *
	 * @param string $block Markup of the block (`SegmentedContent::frame()`).
	 * @param string $other Markup of the other.
	 * @return bool
	 */
	public static function are_all_between( string $block, string $other ): bool {
		$opening = $block === $other ? null : self::from( $block, $other );

		return null !== $opening && $opening . substr( $block, self::length( $block ) ) === $other;
	}

	/**
	 * Whether a block of the translation is one of the original's but for
	 * the image in it, which a person exchanged. The image is a unit of its
	 * own, and what the settings say about it goes with it.
	 *
	 * @param SegmentedContent $content The translation.
	 * @param Unit             $unit    Its block.
	 * @param SegmentedContent $source  The original.
	 * @return bool
	 */
	public static function are_a_persons( SegmentedContent $content, Unit $unit, SegmentedContent $source ): bool {
		if ( 'block' !== $unit->kind || ! array_filter( $content->inner_units( $unit->key ), static fn ( Unit $inner ): bool => 'block' !== $inner->kind && array() !== ShownMedia::in( $content->fragment( $inner->key ) ) ) ) {
			return false;
		}

		$frame = $content->frame( $unit );

		foreach ( $source->units() as $other ) {
			if ( $other->name === $unit->name && self::are_all_between( $source->frame( $other ), $frame ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The blocks in content that name an image in their settings: what those
	 * say about it, and the media each block shows in its own markup, without
	 * those of the blocks in it. Settings that cannot be read are left out.
	 *
	 * @param string $content Content.
	 * @return list<array{settings:string,shown:list<string>}>
	 */
	public static function named( string $content ): array {
		if ( ! preg_match( '~"(?:' . implode( '|', self::NAMES ) . ')"\s*:~', $content ) ) {
			return array();
		}

		$parts = preg_split( self::DELIMITER, $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts = false === $parts ? array() : $parts;
		$found = array();
		$open  = array();

		foreach ( $parts as $index => $part ) {
			if ( 0 === $index % 2 ) {
				if ( array() !== $open ) {
					$found[ $open[ count( $open ) - 1 ] ]['shown'] .= $part;
				}
				continue;
			}

			if ( preg_match( '~^<!--\s+/~', $part ) ) {
				array_pop( $open );
				continue;
			}

			$settings = preg_match( '~\{.*\}~s', $part, $json ) ? self::settings( $json[0] ) : null;
			$settings = null === $settings ? array() : self::about_image( $settings );
			$found[]  = array(
				'settings' => implode( ',', array_map( static fn ( string $name, string $value ): string => $name . ':' . $value, array_keys( $settings ), $settings ) ),
				'shown'    => '',
			);

			if ( ! str_ends_with( $part, '/-->' ) ) {
				$open[] = count( $found ) - 1;
			}
		}//end foreach

		$blocks = array();

		foreach ( $found as $block ) {
			if ( '' !== $block['settings'] ) {
				$blocks[] = array(
					'settings' => $block['settings'],
					'shown'    => array_values( array_diff( ShownMedia::in( $block['shown'] ), ShownMedia::WITHOUT_ADDRESS ) ),
				);
			}
		}

		return $blocks;
	}

	/**
	 * Whether a unit is the image that the block right around it names in
	 * its settings.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit    Unit of it.
	 * @return bool
	 */
	public static function name( SegmentedContent $content, Unit $unit ): bool {
		$block = 'block' === $unit->kind ? null : $content->enclosing_unit( $unit->key );
		$shown = 'block' === $block?->kind ? ShownMedia::in( $content->fragment( $unit->key ) ) : array();
		$named = array() === $shown || null === $block ? array() : self::named( $content->fragment( $block->key ) );

		return array() !== $named && $shown === $named[0]['shown'];
	}

	/**
	 * Those of a block's settings that are about its image. Any block can
	 * have an anchor of its own as its `id`; that of an image is a number.
	 *
	 * @param array<string,string> $settings Settings (`settings()`).
	 * @return array<string,string>
	 */
	private static function about_image( array $settings ): array {
		$image = array_intersect_key( $settings, array_flip( array_map( static fn ( string $name ): string => '"' . $name . '"', self::NAMES ) ) );

		return array_filter( $image, static fn ( string $value, string $name ): bool => '"id"' !== $name || 1 === preg_match( '~^"?\d+"?$~D', $value ), ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * Settings by name, both as they are written.
	 *
	 * @param string $json Settings of a block.
	 * @return array<string,string>|null The names still have their quotes, so none becomes a number. Null when one of them cannot be read.
	 */
	private static function settings( string $json ): ?array {
		$list = trim( substr( $json, 1, -1 ) );

		if ( ! preg_match_all( self::SETTING, $list, $found, PREG_SET_ORDER ) && '' !== $list ) {
			return null;
		}

		if ( implode( '', array_column( $found, 0 ) ) !== $list ) {
			return null;
		}

		$settings = array();

		foreach ( $found as $setting ) {
			$settings[ $setting[1] ] = $setting[2];
		}

		return $settings;
	}
}
