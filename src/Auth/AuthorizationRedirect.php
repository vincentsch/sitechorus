<?php
/**
 * An authorization error sent back to the tool.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use RuntimeException;

/**
 * A consent request that is wrong in a way the tool must hear about: the
 * person is sent back to the tool's redirect URI with an `error`.
 */
final class AuthorizationRedirect extends RuntimeException {

	/**
	 * Create the redirect.
	 *
	 * @param string $location Redirect URI with the error parameters.
	 */
	public function __construct( public readonly string $location ) {
		parent::__construct( 'The authorization request was refused.' );
	}
}
