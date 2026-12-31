<?php
/**
 * The notice above a page another edition shows in place.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\ObjectEditions;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\SiteLanguage;
use WP_Post;
use WP_Query;

/**
 * When an edition's home shows another edition's front page in place
 * (`FrontPages`, content policy `fallback`), the page's content gets one line
 * above it in the visitor's language, from the plugin's own translations:
 * "This page is not available in German yet. You are reading the English
 * version." The line carries the request edition's `lang` and `dir`, the
 * content below it the original's.
 *
 * It is added through `the_content` for the page shown by the main query in
 * the loop, once per request, which classic themes and block themes (the
 * post content block) both run. The filter `sitechorus_fallback_notice`
 * changes the line or removes it (an empty string); the content keeps its
 * language either way.
 */
final class FallbackNotice {

	/**
	 * The main query whose page got the notice.
	 *
	 * @var WP_Query|null
	 */
	private static ?WP_Query $shown_in = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'the_content', array( self::class, 'filter_content' ), 99, 1 );
	}

	/**
	 * Put the notice above the stand-in front page's content.
	 *
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public static function filter_content( mixed $content ): mixed {
		global $wp_the_query;

		if ( ! is_string( $content ) || ! RequestContext::is_front() || ! $wp_the_query instanceof WP_Query || self::$shown_in === $wp_the_query || ! is_main_query() || ! in_the_loop() || ! is_front_page() ) {
			return $content;
		}

		$post    = get_post();
		$edition = CurrentRequest::edition();

		if ( ! $post instanceof WP_Post || FrontPages::stand_in_front_page( $edition->id ) !== (int) $post->ID || ! FrontPages::is_fallback_stand_in( $post, $edition->id ) ) {
			return $content;
		}

		$original_edition = ( new ObjectEditions() )->of_post( $post );

		if ( null === $original_edition ) {
			return $content;
		}

		self::$shown_in = $wp_the_query;

		return self::wrap( $content, $edition, EditionUrls::current()->edition( $original_edition ), $post );
	}

	/**
	 * The content with the notice above it, each in its own language.
	 *
	 * @param string  $content  Content HTML.
	 * @param Edition $edition  Edition the visitor reads.
	 * @param Edition $original Edition of the page shown.
	 * @param WP_Post $page     Page shown.
	 * @return string
	 */
	public static function wrap( string $content, Edition $edition, Edition $original, WP_Post $page ): string {
		$notice = sprintf(
			'<p class="sitechorus-fallback-notice" lang="%1$s" dir="%2$s">%3$s</p>',
			esc_attr( $edition->language ),
			esc_attr( $edition->direction ),
			esc_html( self::sentence( $edition, $original ) )
		);

		/**
		 * Filters the notice above a page shown in place of a missing translation.
		 *
		 * @param string  $html     Notice HTML; an empty string removes it.
		 * @param Edition $edition  Edition the visitor reads.
		 * @param WP_Post $original Page shown in its place.
		 */
		$notice = apply_filters( 'sitechorus_fallback_notice', $notice, $edition, $page );

		return ( is_string( $notice ) ? $notice : '' ) . sprintf(
			'<div class="sitechorus-fallback-content" lang="%1$s" dir="%2$s">%3$s</div>',
			esc_attr( $original->language ),
			esc_attr( $original->direction ),
			$content
		);
	}

	/**
	 * The notice sentence in the visitor's language. The language names are
	 * written in the language the sentence came out in: the visitor's when
	 * the plugin has a translation for it, else English.
	 *
	 * @param Edition $edition  Edition the visitor reads.
	 * @param Edition $original Edition of the page shown.
	 * @return string
	 */
	public static function sentence( Edition $edition, Edition $original ): string {
		$source = 'This page is not available in %1$s yet. You are reading the %2$s version.';
		/* translators: 1: Name of the language the visitor reads, for example "German". 2: Name of the language of the page shown instead, for example "English". */
		$format = __( 'This page is not available in %1$s yet. You are reading the %2$s version.', 'sitechorus' );
		$in     = $format !== $source ? $edition->language : 'en';

		return sprintf( $format, self::language_name( $edition, $in ), self::language_name( $original, $in ) );
	}

	/**
	 * Name of an edition's language, written in a language.
	 *
	 * @param Edition $edition Edition.
	 * @param string  $in      Language tag to write the name in.
	 * @return string
	 */
	private static function language_name( Edition $edition, string $in ): string {
		$name = SiteLanguage::display_name( $edition->language, $in );

		if ( $name !== $edition->language ) {
			return $name;
		}

		return $in === $edition->language ? $edition->native_name : $edition->name;
	}
}
