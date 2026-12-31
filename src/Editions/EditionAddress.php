<?php
/**
 * Where an edition lives.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

/**
 * An edition's address: the site's own address (`root`), a path prefix such
 * as `/de/`, or a domain of its own.
 */
final class EditionAddress {

	public const ROOT   = 'root';
	public const PREFIX = 'prefix';
	public const DOMAIN = 'domain';

	public const MODES = array( self::ROOT, self::PREFIX, self::DOMAIN );

	/**
	 * Create an address.
	 *
	 * @param string      $mode   `root`, `prefix` or `domain`.
	 * @param string|null $prefix Path prefix without slashes, for `prefix`.
	 * @param string|null $domain Host name, for `domain`.
	 */
	public function __construct(
		public readonly string $mode,
		public readonly ?string $prefix = null,
		public readonly ?string $domain = null
	) {
	}

	/**
	 * The site's own address.
	 *
	 * @return self
	 */
	public static function root(): self {
		return new self( self::ROOT );
	}

	/**
	 * A path prefix.
	 *
	 * @param string $prefix Prefix without slashes, for example `de`.
	 * @return self
	 */
	public static function prefix( string $prefix ): self {
		return new self( self::PREFIX, $prefix );
	}

	/**
	 * A domain of its own.
	 *
	 * @param string $domain Host name.
	 * @return self
	 */
	public static function domain( string $domain ): self {
		return new self( self::DOMAIN, null, $domain );
	}

	/**
	 * Build from stored data.
	 *
	 * @param array<mixed> $data Stored address.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$mode = is_string( $data['mode'] ?? null ) ? $data['mode'] : self::PREFIX;

		return new self(
			$mode,
			self::PREFIX === $mode && is_string( $data['prefix'] ?? null ) ? $data['prefix'] : null,
			self::DOMAIN === $mode && is_string( $data['domain'] ?? null ) ? $data['domain'] : null
		);
	}

	/**
	 * The address as plain data. Only the key that belongs to the mode is set.
	 *
	 * @return array{mode:string,prefix?:string,domain?:string}
	 */
	public function to_array(): array {
		$data = array( 'mode' => $this->mode );

		if ( self::PREFIX === $this->mode && null !== $this->prefix ) {
			$data['prefix'] = $this->prefix;
		}

		if ( self::DOMAIN === $this->mode && null !== $this->domain ) {
			$data['domain'] = $this->domain;
		}

		return $data;
	}

	/**
	 * Whether this is the site's own address.
	 *
	 * @return bool
	 */
	public function is_root(): bool {
		return self::ROOT === $this->mode;
	}
}
