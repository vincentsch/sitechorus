<?php
/**
 * Names elements inside one scope for segment and unit keys.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

/**
 * Counts elements per tag in a scope and turns each into a path:
 * `<scope>/<tag>` when the scope has one element of that tag, otherwise
 * `<scope>/<tag>/<n>` counted from 0 in document order.
 */
final class ElementNames {

	/**
	 * Elements counted so far, by tag.
	 *
	 * @var array<string,int>
	 */
	private array $counts = array();

	/**
	 * Create the namer.
	 *
	 * @param string $scope Key prefix, such as `html` or `blocks/3`.
	 */
	public function __construct( public readonly string $scope ) {
	}

	/**
	 * Count an element and return its reference.
	 *
	 * @param string $tag Tag name, or `text` for text outside text containers.
	 * @return array{0:string,1:int}
	 */
	public function add( string $tag ): array {
		$ordinal              = $this->counts[ $tag ] ?? 0;
		$this->counts[ $tag ] = $ordinal + 1;

		return array( $tag, $ordinal );
	}

	/**
	 * The path of a counted element, once every element is counted.
	 *
	 * @param array{0:string,1:int} $element Reference from `add()`.
	 * @return string
	 */
	public function path( array $element ): string {
		$path = $this->scope . '/' . $element[0];

		return ( $this->counts[ $element[0] ] ?? 0 ) > 1 ? $path . '/' . $element[1] : $path;
	}
}
