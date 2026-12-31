<?php
/**
 * The edition a request was made for.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

/**
 * What edition detection found for a request, and how: by the request's
 * domain, by the first path segment, by the `edition` (or `lang`) URL
 * argument, or by falling back to the main edition. Immutable.
 */
final class RequestEdition {

	public const DOMAIN = 'domain';
	public const PREFIX = 'prefix';
	public const QUERY  = 'query';
	public const MAIN   = 'main';

	/**
	 * Create the detection result.
	 *
	 * @param string $edition Edition ID.
	 * @param string $source  How it was found: `domain`, `prefix`, `query` or `main`.
	 * @param bool   $at_home Whether the request path is the home address itself, without anything after it.
	 */
	public function __construct(
		public readonly string $edition,
		public readonly string $source,
		public readonly bool $at_home = false
	) {
	}

	/**
	 * Whether the request came in under an edition's own domain or prefix.
	 *
	 * @return bool
	 */
	public function matched_address(): bool {
		return self::DOMAIN === $this->source || self::PREFIX === $this->source;
	}
}
