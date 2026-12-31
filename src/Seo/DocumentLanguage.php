<?php
/**
 * Language and direction of front-end pages.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;

/**
 * `<html lang>` carries the request edition's BCP 47 language tag and `dir`
 * its direction, whether or not WordPress's translation files for its
 * locale are installed.
 */
final class DocumentLanguage {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'language_attributes', array( self::class, 'attributes' ), 10, 2 );
	}

	/**
	 * The language attributes of the `<html>` element.
	 *
	 * @param mixed $output  Attributes WordPress built.
	 * @param mixed $doctype `html` or `xhtml`.
	 * @return mixed
	 */
	public static function attributes( mixed $output, mixed $doctype = 'html' ): mixed {
		if ( ! is_string( $output ) || ! RequestContext::is_front() ) {
			return $output;
		}

		$edition = CurrentRequest::edition();
		$name    = 'xhtml' === $doctype ? 'xml:lang' : 'lang';

		return 'dir="' . esc_attr( $edition->direction ) . '" ' . $name . '="' . esc_attr( $edition->language ) . '"';
	}
}
