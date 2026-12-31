<?php
/**
 * Content shown only in chosen languages.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\CurrentRequest;

/**
 * "Show in languages": the server-rendered block `sitechorus/show-in`
 * (inner blocks and an `editions` attribute) and the shortcode
 * `[sitechorus_show editions="de,de-at"]…[/sitechorus_show]` print their
 * content only when the request's language is in the list, on pages,
 * feeds and REST alike. IDs that are no language never match, and an empty
 * list shows nothing. It reads the request's language the request already
 * knows, so it adds no query, and it loads no script or style on the front
 * end.
 */
final class ShowInLanguages {

	public const BLOCK     = 'sitechorus/show-in';
	public const SHORTCODE = 'sitechorus_show';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 10, 0 );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_config' ), 10, 0 );
	}

	/**
	 * Register the block and the shortcode.
	 */
	public static function register(): void {
		$block = SITECHORUS_DIR . '/assets/build/show-in-block';

		if ( is_readable( $block . '/block.json' ) && ! \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			register_block_type( $block, array( 'render_callback' => array( self::class, 'render_block' ) ) );
		}

		add_shortcode( self::SHORTCODE, array( self::class, 'render_shortcode' ) );
	}

	/**
	 * The languages the block's settings offer, before its editor script.
	 */
	public static function editor_config(): void {
		$handle = generate_block_asset_handle( self::BLOCK, 'editorScript' );

		if ( ! wp_script_is( $handle, 'registered' ) ) {
			return;
		}

		$editions = array();

		foreach ( ( new EditionRegistry() )->all() as $edition ) {
			$editions[] = array(
				'id'   => $edition->id,
				'name' => $edition->name,
			);
		}

		wp_add_inline_script( $handle, 'window.sitechorusShowInConfig = ' . (string) wp_json_encode( array( 'editions' => $editions ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Render the block: its inner blocks, or nothing.
	 *
	 * @param array<mixed> $attributes Block attributes.
	 * @param string       $content    Rendered inner blocks.
	 * @return string
	 */
	public static function render_block( array $attributes, string $content = '' ): string {
		$editions = is_array( $attributes['editions'] ?? null ) ? $attributes['editions'] : array();

		return self::shows( $editions ) ? $content : '';
	}

	/**
	 * Render the shortcode: its content, or nothing.
	 *
	 * @param mixed       $attributes Shortcode attributes.
	 * @param string|null $content    Enclosed content.
	 * @return string
	 */
	public static function render_shortcode( mixed $attributes, ?string $content = null ): string {
		$list = is_array( $attributes ) && is_string( $attributes['editions'] ?? null ) ? explode( ',', $attributes['editions'] ) : array();

		return null !== $content && self::shows( $list ) ? do_shortcode( $content ) : '';
	}

	/**
	 * Whether the request's language is in a list of language IDs.
	 *
	 * @param array<mixed> $editions Language IDs.
	 * @return bool
	 */
	public static function shows( array $editions ): bool {
		$current = self::current();

		foreach ( $editions as $edition ) {
			if ( is_string( $edition ) && strtolower( trim( $edition ) ) === $current ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The plain texts of a post's "Show in languages" blocks and shortcodes
	 * the request's language does not show, for code that reads the raw
	 * content instead of rendering it (an SEO plugin's generated
	 * description). Whitespace is collapsed.
	 *
	 * @param string $content Post content.
	 * @return list<string>
	 */
	public static function hidden_texts( string $content ): array {
		if ( ! str_contains( $content, self::BLOCK ) && ! str_contains( $content, '[' . self::SHORTCODE ) ) {
			return array();
		}

		$texts = array();

		foreach ( self::hidden_blocks( parse_blocks( $content ) ) as $html ) {
			$texts[] = self::plain( $html );
		}

		if ( preg_match_all( '/\[' . self::SHORTCODE . '\b([^\]]*)\](.*?)\[\/' . self::SHORTCODE . '\]/s', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$attributes = shortcode_parse_atts( $match[1] );
				$list       = is_array( $attributes ) && is_string( $attributes['editions'] ?? null ) ? explode( ',', $attributes['editions'] ) : array();

				if ( ! self::shows( $list ) ) {
					$texts[] = self::plain( $match[2] );
				}
			}
		}

		return array_values( array_filter( $texts, static fn ( string $text ): bool => '' !== $text ) );
	}

	/**
	 * The inner markup of hidden "Show in languages" blocks among parsed blocks.
	 *
	 * @param array<mixed> $blocks Parsed blocks.
	 * @return list<string>
	 */
	private static function hidden_blocks( array $blocks ): array {
		$found = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( self::BLOCK === ( $block['blockName'] ?? null ) ) {
				$editions = is_array( $block['attrs']['editions'] ?? null ) ? $block['attrs']['editions'] : array();

				if ( ! self::shows( $editions ) ) {
					$found[] = serialize_blocks( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() ) . ( is_string( $block['innerHTML'] ?? null ) ? $block['innerHTML'] : '' );
					continue;
				}
			}

			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				$found = array_merge( $found, self::hidden_blocks( $block['innerBlocks'] ) );
			}
		}

		return $found;
	}

	/**
	 * Markup as plain text with collapsed whitespace.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	public static function plain( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * The language the request is served in (the main one outside pages,
	 * feeds and prefixed REST requests).
	 *
	 * @return string
	 */
	private static function current(): string {
		return CurrentRequest::edition()->id;
	}
}
