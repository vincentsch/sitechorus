<?php
/**
 * WPML's old public function, answered by SiteChorus while neither WPML nor
 * Polylang is active. Loaded by `Layer`. Developer notes: docs/developers.md, "Code
 * written for WPML".
 *
 * @package SiteChorus
 */

declare(strict_types=1);

use SiteChorus\Compat\Wpml\Answers;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WPML's own public function name, which code written for WPML calls.

if ( ! function_exists( 'icl_object_id' ) ) {
	/**
	 * An object's translation in a language: the same as the filter
	 * `wpml_object_id`.
	 *
	 * @param int         $element_id                 Object ID.
	 * @param string      $element_type               Post type, taxonomy, or `post`, `page`, `category`, `post_tag`.
	 * @param bool        $return_original_if_missing Whether to return the ID itself when there is no translation.
	 * @param string|null $language_code              Language code, the current language by default.
	 * @return int|null
	 */
	function icl_object_id( $element_id, $element_type = 'post', $return_original_if_missing = false, $language_code = null ) {
		return Answers::object_id( $element_id, $element_type, $return_original_if_missing, $language_code );
	}
}
