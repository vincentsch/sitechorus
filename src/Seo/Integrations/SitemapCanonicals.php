<?php
/**
 * Custom canonical addresses in a market language's sitemaps.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SiteChorus\Markets\MarketTerms;

/**
 * Yoast SEO and Rank Math leave a post or term out of their sitemaps when
 * someone gave it a canonical address other than its own. A market language
 * shows posts and terms of another language at addresses of its own, where
 * that canonical address does not count (`PluginOutput::market_canonical()`).
 * So while one of its sitemaps is built, the plugins find none for what it
 * shows from other languages. Everything else they read, and the entry of
 * the original's own address, stays as they decide.
 *
 * Neither plugin has a filter for that decision, so this answers where they
 * read the address: Yoast SEO reads all meta of a post at once, and its
 * terms' settings from an option; Rank Math reads one meta key.
 */
final class SitemapCanonicals {

	/**
	 * Yoast SEO's post meta, its option with the terms' settings, and the
	 * address's key there.
	 */
	private const YOAST_POST  = '_yoast_wpseo_canonical';
	private const YOAST_TERMS = 'wpseo_taxonomy_meta';
	private const YOAST_TERM  = 'wpseo_canonical';

	/**
	 * Rank Math's post and term meta.
	 */
	private const RANK_MATH = 'rank_math_canonical_url';

	/**
	 * Whether this class is reading a post's meta itself.
	 *
	 * @var bool
	 */
	private static bool $reading = false;

	/**
	 * Hook what Yoast SEO reads.
	 */
	public static function for_yoast(): void {
		add_filter( 'get_post_metadata', array( self::class, 'yoast_post' ), 10, 4 );
		add_filter( 'option_' . self::YOAST_TERMS, array( self::class, 'yoast_terms' ), 20, 1 );
	}

	/**
	 * Hook what Rank Math reads.
	 */
	public static function for_rank_math(): void {
		add_filter( 'get_post_metadata', array( self::class, 'rank_math_post' ), 10, 3 );
		add_filter( 'get_term_metadata', array( self::class, 'rank_math_term' ), 10, 3 );
	}

	/**
	 * All meta of a post, without Yoast SEO's canonical address where it
	 * does not count.
	 *
	 * @param mixed $value    What another filter answered, null for none.
	 * @param mixed $post_id  Post ID.
	 * @param mixed $meta_key Meta key; empty when all meta is read.
	 * @param mixed $single   Whether one value is asked for.
	 * @return mixed
	 */
	public static function yoast_post( mixed $value, mixed $post_id, mixed $meta_key, mixed $single = false ): mixed {
		if ( null !== $value || '' !== $meta_key || self::$reading || ! PluginOutput::serves_market_sitemap() ) {
			return $value;
		}

		self::$reading = true;
		$meta          = get_metadata_raw( 'post', (int) $post_id );
		self::$reading = false;

		if ( ! is_array( $meta ) || ! isset( $meta[ self::YOAST_POST ] ) || ! PluginOutput::is_at_market_address( get_post( (int) $post_id ), true ) ) {
			return $value;
		}

		unset( $meta[ self::YOAST_POST ] );

		return $single ? array( $meta ) : $meta;
	}

	/**
	 * Yoast SEO's settings of terms, by taxonomy and term ID, without the
	 * canonical addresses that do not count.
	 *
	 * @param mixed $settings The option.
	 * @return mixed
	 */
	public static function yoast_terms( mixed $settings ): mixed {
		if ( ! is_array( $settings ) || ! PluginOutput::serves_market_sitemap() ) {
			return $settings;
		}

		$custom = array();

		foreach ( $settings as $taxonomy => $terms ) {
			foreach ( is_array( $terms ) ? $terms : array() as $term_id => $fields ) {
				if ( is_array( $fields ) && ! empty( $fields[ self::YOAST_TERM ] ) ) {
					$custom[ (int) $term_id ] = $taxonomy;
				}
			}
		}

		MarketTerms::note_ids( array_keys( $custom ) );

		foreach ( $custom as $term_id => $taxonomy ) {
			if ( PluginOutput::is_at_market_address( get_term( $term_id ), true ) ) {
				$settings[ $taxonomy ][ $term_id ][ self::YOAST_TERM ] = '';
			}
		}

		return $settings;
	}

	/**
	 * A post's canonical address in Rank Math, none where it does not count.
	 *
	 * @param mixed $value    What another filter answered, null for none.
	 * @param mixed $post_id  Post ID.
	 * @param mixed $meta_key Meta key.
	 * @return mixed
	 */
	public static function rank_math_post( mixed $value, mixed $post_id, mixed $meta_key ): mixed {
		return null === $value && self::RANK_MATH === $meta_key && PluginOutput::serves_market_sitemap() && PluginOutput::is_at_market_address( get_post( (int) $post_id ), true ) ? array( '' ) : $value;
	}

	/**
	 * A term's canonical address in Rank Math, none where it does not count.
	 *
	 * @param mixed $value    What another filter answered, null for none.
	 * @param mixed $term_id  Term ID.
	 * @param mixed $meta_key Meta key.
	 * @return mixed
	 */
	public static function rank_math_term( mixed $value, mixed $term_id, mixed $meta_key ): mixed {
		return null === $value && self::RANK_MATH === $meta_key && PluginOutput::serves_market_sitemap() && PluginOutput::is_at_market_address( get_term( (int) $term_id ), true ) ? array( '' ) : $value;
	}
}
