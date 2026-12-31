<?php
/**
 * Site texts on the pages of each edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Options;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;

/**
 * On the front end and in feeds of an edition other than the main one,
 * every registered site text reads as that edition's text: `get_option()`
 * of its option, and so `bloginfo()`, the document title and SEO plugins,
 * gets the edition's value; for an array option only the named path
 * changes. A text the edition does not have reads as the main one. The
 * admin, REST internals, WP-Cron and WP-CLI read the real options.
 */
final class SiteTextFilters {

	/**
	 * Whether option reads should return the stored values.
	 *
	 * @var bool
	 */
	private static bool $reading_stored = false;

	/**
	 * Register hooks. The option filters are added once plugins have
	 * registered their texts.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_option_filters' ), 100, 0 );
	}

	/**
	 * Filter every option that holds a registered site text.
	 */
	public static function register_option_filters(): void {
		foreach ( TranslatableOptions::option_names() as $option ) {
			add_filter( 'option_' . $option, array( self::class, 'filter' ), 10, 2 );
		}
	}

	/**
	 * An option as the request edition reads it.
	 *
	 * @param mixed $value  Stored value.
	 * @param mixed $option Option name.
	 * @return mixed
	 */
	public static function filter( mixed $value, mixed $option ): mixed {
		if ( self::$reading_stored || ! is_string( $option ) || ! RequestContext::is_front() ) {
			return $value;
		}

		$texts = SiteTexts::stored();

		if ( $texts->is_empty() ) {
			return $value;
		}

		$document = EditionUrls::current()->document();
		$edition  = CurrentRequest::edition()->id;

		if ( $document->is_main( $edition ) ) {
			return $value;
		}

		foreach ( TranslatableOptions::all() as $entry ) {
			$text = $entry['option'] === $option ? $texts->text( $edition, $entry['key'] ) : null;

			if ( null !== $text ) {
				$value = TranslatableOptions::with_text_at( $value, $entry['path'], $text );
			}
		}

		return $value;
	}

	/**
	 * An option as stored, without any edition's text.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	public static function stored( string $option ): mixed {
		$previous             = self::$reading_stored;
		self::$reading_stored = true;

		try {
			return get_option( $option );
		} finally {
			self::$reading_stored = $previous;
		}
	}
}
