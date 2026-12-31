<?php
/**
 * The options every switcher placement shares.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

/**
 * The five options of the block, the shortcode, the template function and
 * the classic menu item, with the same names everywhere. Unknown values read
 * as the default. Immutable.
 */
final class Options {

	public const LAYOUTS = array( 'list', 'dropdown', 'links' );
	public const NAMES   = array( 'native', 'translated', 'code', 'title' );
	public const FLAGS   = array( 'off', 'on' );
	public const CURRENT = array( 'show', 'hide' );
	public const MISSING = array( 'home', 'disabled', 'hide' );

	/**
	 * Choices of each option, the first being the default.
	 */
	public const CHOICES = array(
		'layout'  => self::LAYOUTS,
		'names'   => self::NAMES,
		'flags'   => self::FLAGS,
		'current' => self::CURRENT,
		'missing' => self::MISSING,
	);

	/**
	 * Create options.
	 *
	 * @param string $layout  `list`, `dropdown` or `links` (the other languages only).
	 * @param string $names   `native`, `translated`, `code` or `title` (the title of the version each entry links to).
	 * @param string $flags   `off` or `on`.
	 * @param string $current `show` or `hide`.
	 * @param string $missing `home`, `disabled` or `hide`.
	 */
	public function __construct(
		public readonly string $layout = 'list',
		public readonly string $names = 'native',
		public readonly string $flags = 'off',
		public readonly string $current = 'show',
		public readonly string $missing = 'home'
	) {
	}

	/**
	 * Options from input (block attributes, shortcode attributes, menu item
	 * fields, function arguments); unknown values read as the default.
	 *
	 * @param array<mixed> $input Input.
	 * @return self
	 */
	public static function from_array( array $input ): self {
		$values = array();

		foreach ( self::CHOICES as $name => $choices ) {
			$value           = $input[ $name ] ?? null;
			$value           = is_bool( $value ) ? ( $value ? 'on' : 'off' ) : $value;
			$values[ $name ] = is_string( $value ) && in_array( strtolower( trim( $value ) ), $choices, true ) ? strtolower( trim( $value ) ) : $choices[0];
		}

		return new self( $values['layout'], $values['names'], $values['flags'], $values['current'], $values['missing'] );
	}

	/**
	 * Whether the input names only known options with valid values.
	 *
	 * @param array<mixed> $input Input.
	 * @return bool
	 */
	public static function is_valid( array $input ): bool {
		foreach ( $input as $name => $value ) {
			if ( ! is_string( $name ) || ! isset( self::CHOICES[ $name ] ) || ! is_string( $value ) || ! in_array( $value, self::CHOICES[ $name ], true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The options as data.
	 *
	 * @return array{layout:string,names:string,flags:string,current:string,missing:string}
	 */
	public function to_array(): array {
		return array(
			'layout'  => $this->layout,
			'names'   => $this->names,
			'flags'   => $this->flags,
			'current' => $this->current,
			'missing' => $this->missing,
		);
	}

	/**
	 * Whether the current language is listed (never in the `links` layout).
	 *
	 * @return bool
	 */
	public function shows_current(): bool {
		return 'show' === $this->current && 'links' !== $this->layout;
	}

	/**
	 * Whether flags are shown.
	 *
	 * @return bool
	 */
	public function shows_flags(): bool {
		return 'on' === $this->flags;
	}
}
