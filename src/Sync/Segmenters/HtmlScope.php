<?php
/**
 * Options for segmenting HTML.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use Closure;

/**
 * Where HTML sits and which rules apply: the key prefix, the post field,
 * whether its top-level elements are units, the unit its text belongs to
 * when no element is one, and which elements are structure, whose
 * attributes are never translated.
 */
final class HtmlScope {

	/**
	 * Create options.
	 *
	 * @param string       $scope           Key prefix, such as `html` or `blocks/3`.
	 * @param string       $field           Post field: `content`, `title` or `excerpt`.
	 * @param bool         $top_level_units Whether top-level elements and text are units (false inside a block, which is the unit).
	 * @param string       $fallback_unit   Unit of text that sits in no unit element; empty to make such text a unit.
	 * @param Closure|null $structure       Receives a start tag token; true marks a structure element, whose attributes are never translated.
	 */
	public function __construct(
		public readonly string $scope,
		public readonly string $field = 'content',
		public readonly bool $top_level_units = true,
		public readonly string $fallback_unit = '',
		public readonly ?Closure $structure = null
	) {
	}
}
