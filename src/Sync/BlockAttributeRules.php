<?php
/**
 * Decides which block comment attributes are translated.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use Closure;
use WP_Block_Type_Registry;

/**
 * A block attribute stored in the block comment is translated when the block
 * type registers it with `"role": "content"`, it has no `source` (so it is
 * not read from the block's HTML, which is segmented already) and it is a
 * string. Attributes that hold URLs, IDs, link targets, `rel` values and
 * similar are never translated, even with that role. The filter
 * `sitechorus_translatable_block_attributes` adjusts the list per block type.
 */
final class BlockAttributeRules {

	/**
	 * Attribute names that never hold text to translate.
	 */
	private const STRUCTURAL = '/^(url|href|src|id|ids|rel|target|linkTarget|ref|anchor|className|style|lock|metadata|kind|type|slug|mediaType|mimeType|providerNameSlug|tagName)$|(Url|URL|Id|ID|Ids|IDs|Link|Href|Src|Target|Rel|Slug|Type)$/';

	/**
	 * Attribute names among those that hold an address: `url`, `href`,
	 * `src` and names ending in `Url`, `Link`, `Href` or `Src`. The link
	 * index reads the addresses of this site in them.
	 */
	private const ADDRESSES = '/^(url|href|src)$|(Url|URL|Link|Href|Src)$/';

	/**
	 * Translatable attribute names by block name.
	 *
	 * @var array<string,list<string>>
	 */
	private array $cache = array();

	/**
	 * Create the rules.
	 *
	 * @param Closure      $definitions Receives a block name, returns its registered attribute definitions or null.
	 * @param Closure|null $adjust      Receives the attribute names and the block name, returns the adjusted list.
	 */
	public function __construct( private readonly Closure $definitions, private readonly ?Closure $adjust = null ) {
	}

	/**
	 * The rules of this site: WordPress's block type registry and the
	 * `sitechorus_translatable_block_attributes` filter.
	 *
	 * @return self
	 */
	public static function for_site(): self {
		return new self(
			static function ( string $name ): ?array {
				$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );

				return null === $type || ! is_array( $type->attributes ) ? null : $type->attributes;
			},
			static fn ( array $attributes, string $name ): array => self::filtered( array_values( array_filter( $attributes, 'is_string' ) ), $name )
		);
	}

	/**
	 * Attribute names after the `sitechorus_translatable_block_attributes` filter.
	 *
	 * @param array  $attributes Attribute names.
	 * @param string $name       Block name.
	 * @phpstan-param list<string> $attributes
	 * @return array<mixed>
	 */
	private static function filtered( array $attributes, string $name ): array {
		/**
		 * Filters the block comment attributes of a block type whose text is translated.
		 *
		 * @param array $attributes Attribute names.
		 * @param string       $name       Block name, such as `core/search`.
		 * @phpstan-param list<string> $attributes
		 */
		$adjusted = apply_filters( 'sitechorus_translatable_block_attributes', $attributes, $name );

		return is_array( $adjusted ) ? $adjusted : $attributes;
	}

	/**
	 * Whether a block comment attribute holds an address, by its name.
	 *
	 * @param string $name Attribute name.
	 * @return bool
	 */
	public static function holds_address( string $name ): bool {
		return 1 === preg_match( self::ADDRESSES, $name ) && 1 === preg_match( self::STRUCTURAL, $name );
	}

	/**
	 * Names of the translatable comment attributes of a block type.
	 *
	 * @param string $name Block name.
	 * @return list<string>
	 */
	public function translatable( string $name ): array {
		if ( isset( $this->cache[ $name ] ) ) {
			return $this->cache[ $name ];
		}

		$names       = array();
		$definitions = ( $this->definitions )( $name );

		foreach ( is_array( $definitions ) ? $definitions : array() as $attribute => $definition ) {
			if ( ! is_string( $attribute ) || ! is_array( $definition ) || 1 === preg_match( self::STRUCTURAL, $attribute ) ) {
				continue;
			}

			$role = $definition['role'] ?? $definition['__experimentalRole'] ?? null;

			if ( 'content' === $role && ! isset( $definition['source'] ) && 'string' === ( $definition['type'] ?? null ) ) {
				$names[] = $attribute;
			}
		}

		if ( null !== $this->adjust ) {
			$names = array_values( array_filter( (array) ( $this->adjust )( $names, $name ), 'is_string' ) );
		}

		$this->cache[ $name ] = $names;

		return $names;
	}
}
