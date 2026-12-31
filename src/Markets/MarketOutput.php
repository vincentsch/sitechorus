<?php
/**
 * One market detail printed in content: a shortcode and a block binding.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\FallbackChain;
use SiteChorus\Routing\EditionUrls;
use WP_Block;
use WP_Post;

/**
 * A market detail in posts and patterns without PHP, as text:
 *
 * - the shortcode `[sitechorus_market key="hotline" default=""]` prints
 *   `sitechorus_market_value( key )` along the chain of the language being
 *   served, escaped, else its `default`, also for an empty or invalid key
 *   and for a detail that is true or false (a flag is for code, not for
 *   readers);
 * - the block binding source `sitechorus/market` (`args: { key }`) answers
 *   the same detail for the attributes WordPress binds, by kind: rich text
 *   (a paragraph's, heading's or list item's `content`, a button's `text`,
 *   an image's `caption`), which WordPress puts into the block as HTML, is
 *   answered escaped, so a detail stays text; an image's `alt` and `title`,
 *   which WordPress escapes itself as it sets them, as stored; a link (the
 *   `url` of a button, an image, a navigation link or submenu) only when it
 *   is an address. Anything else answers null, so WordPress keeps the
 *   block's own text or link. In the block editor, a script registers the
 *   same source and shows the values of the post's own language, from data
 *   printed with it (`editor_config()`), without a request per block.
 *
 * Both read the editions document the request has already loaded, so they
 * add no query, and print nothing new on a site without market details:
 * the shortcode prints its default and a bound block keeps its own text.
 */
final class MarketOutput {

	public const SHORTCODE = 'sitechorus_market';
	public const SOURCE    = 'sitechorus/market';
	public const SCRIPT    = 'sitechorus-market-binding';

	/**
	 * Keys a detail can have: the fields and the keys of `data`.
	 */
	public const KEY_PATTERN = '/^[a-z0-9_]{1,64}$/';

	/**
	 * The attributes the binding answers, by block and attribute, with how
	 * WordPress writes them: `text` goes into the block as HTML, `plain` is
	 * escaped by WordPress as it is set, `url` is an address.
	 */
	public const ATTRIBUTES = array(
		'core/paragraph'          => array( 'content' => 'text' ),
		'core/heading'            => array( 'content' => 'text' ),
		'core/list-item'          => array( 'content' => 'text' ),
		'core/button'             => array(
			'text' => 'text',
			'url'  => 'url',
		),
		'core/image'              => array(
			'caption' => 'text',
			'alt'     => 'plain',
			'title'   => 'plain',
			'url'     => 'url',
		),
		'core/navigation-link'    => array( 'url' => 'url' ),
		'core/navigation-submenu' => array( 'url' => 'url' ),
	);

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 10, 0 );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue_editor' ), 10, 0 );
	}

	/**
	 * Register the shortcode and the block binding source.
	 */
	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'render_shortcode' ) );

		if ( null === get_block_bindings_source( self::SOURCE ) ) {
			register_block_bindings_source(
				self::SOURCE,
				array(
					'label'              => __( 'Market details', 'sitechorus' ),
					'get_value_callback' => array( self::class, 'bound_value' ),
				)
			);
		}
	}

	/**
	 * The shortcode: the detail as escaped text, else the `default`.
	 *
	 * @param mixed $attributes Shortcode attributes: `key` and `default`.
	 * @return string
	 */
	public static function render_shortcode( mixed $attributes ): string {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$default    = is_scalar( $attributes['default'] ?? null ) ? (string) $attributes['default'] : '';

		return esc_html( self::text( $attributes['key'] ?? null ) ?? $default );
	}

	/**
	 * What the binding source answers for one bound attribute in the
	 * language being served: the detail escaped for rich text, as stored for
	 * an attribute WordPress escapes, an address for a link; null for a
	 * missing detail, a flag, a link that is no address and an attribute the
	 * source does not know, so the block keeps its own.
	 *
	 * @param array<mixed> $args      The binding's arguments: `key`.
	 * @param mixed        $block     The block being rendered.
	 * @param string       $attribute The bound attribute.
	 * @return string|null
	 */
	public static function bound_value( array $args, mixed $block, string $attribute ): ?string {
		$kind = $block instanceof WP_Block ? ( self::ATTRIBUTES[ $block->name ][ $attribute ] ?? null ) : null;
		$text = null === $kind ? null : self::text( $args['key'] ?? null );

		if ( null === $text ) {
			return null;
		}

		return match ( $kind ) {
			'text'  => esc_html( $text ),
			'url'   => self::address( $text ),
			default => $text,
		};
	}

	/**
	 * A detail as text for readers: the value of a valid key along a
	 * language's chain (the language being served by default) when it is
	 * text or a number, numbers as stored; null for an invalid key, a
	 * missing or empty detail and a flag.
	 *
	 * @param mixed       $key     Detail: `country`, `currency`, `units` or a key of `data`.
	 * @param string|null $edition Language ID; the current one by default.
	 * @return string|null
	 */
	public static function text( mixed $key, ?string $edition = null ): ?string {
		if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
			return null;
		}

		return self::readable( MarketDetails::value( $key, null, $edition ) );
	}

	/**
	 * Load the editor's half of the binding on sites with market details:
	 * the source with the values of the post's own language.
	 */
	public static function enqueue_editor(): void {
		$document = EditionUrls::current()->document();

		if ( ! self::has_market_details( $document ) ) {
			return;
		}

		$asset_file = SITECHORUS_DIR . '/assets/build/market-binding.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();
		$asset      = is_array( $asset ) ? $asset : array();
		$post       = get_post();

		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/build/market-binding.js', SITECHORUS_FILE ),
			is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array( 'wp-blocks', 'wp-escape-html', 'wp-i18n' ),
			is_string( $asset['version'] ?? null ) ? $asset['version'] : SITECHORUS_VERSION,
			true
		);
		wp_add_inline_script( self::SCRIPT, 'window.sitechorusMarketBinding = ' . (string) wp_json_encode( self::editor_config( $post instanceof WP_Post ? $post : null, $document ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_set_script_translations( self::SCRIPT, 'sitechorus', SITECHORUS_DIR . '/languages' );
	}

	/**
	 * What the editor shows bound blocks: the language of the post being
	 * edited (the main language for templates and other screens without a
	 * post of a translatable type) and its details as text, each from the
	 * nearest language of its chain that has it, as visitors will see them
	 * once it is live (hidden languages further down the chain are skipped).
	 * Flags are left out, as the binding prints none. `links` holds the
	 * details a link takes, by key, as the page writes them (`address()`),
	 * so the editor never decides on its own what is an address.
	 *
	 * @param WP_Post|null          $post     The post being edited.
	 * @param EditionsDocument|null $document Editions.
	 * @return array{edition:string,values:array<string,string>,links:array<string,string>}
	 */
	public static function editor_config( ?WP_Post $post, ?EditionsDocument $document = null ): array {
		$document ??= EditionUrls::current()->document();
		$edition    = self::edition_of( $post, $document );
		$market     = MarketDetails::merged( FallbackChain::of( $edition, $document, true ) );
		$values     = array();
		$links      = array();

		foreach ( null === $market ? array() : array_merge( array_intersect_key( $market, array_flip( MarketDetails::FIELDS ) ), $market['data'] ) as $key => $value ) {
			$text = self::readable( $value );

			if ( null === $text || 1 !== preg_match( self::KEY_PATTERN, (string) $key ) ) {
				continue;
			}

			$values[ (string) $key ] = $text;
			$address                 = self::address( $text );

			if ( null !== $address ) {
				$links[ (string) $key ] = $address;
			}
		}

		return array(
			'edition' => $edition->id,
			'values'  => $values,
			'links'   => $links,
		);
	}

	/**
	 * Whether any language has market details.
	 *
	 * @param EditionsDocument $document Editions.
	 * @return bool
	 */
	private static function has_market_details( EditionsDocument $document ): bool {
		foreach ( $document->all() as $edition ) {
			if ( null !== $edition->market ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The language of the post being edited, else the main language.
	 *
	 * @param WP_Post|null     $post     The post being edited.
	 * @param EditionsDocument $document Editions.
	 * @return Edition
	 */
	private static function edition_of( ?WP_Post $post, EditionsDocument $document ): Edition {
		$item = null === $post ? null : ( new ContentObjects() )->find( ObjectRef::post( $post->ID ) );
		$id   = null === $item ? null : ( new EditionTerms() )->edition_of( $item );

		return ( null === $id ? null : $document->find( $id ) ) ?? $document->main();
	}

	/**
	 * A stored detail as text: text as it is, numbers as stored; null for
	 * flags, empty text and anything else.
	 *
	 * @param mixed $value Stored value.
	 * @return string|null
	 */
	private static function readable( mixed $value ): ?string {
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * A detail as a link's address, unescaped, when WordPress takes it as
	 * one unchanged (`esc_url_raw()`); null otherwise.
	 *
	 * @param string $value Detail.
	 * @return string|null
	 */
	private static function address( string $value ): ?string {
		$value = trim( $value );

		return '' !== $value && esc_url_raw( $value ) === $value ? $value : null;
	}
}
