<?php
/**
 * Kinds of service errors.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Support;

/**
 * Why a service refused a request, or that it failed. Front ends map the
 * kind to their own signal: an HTTP status for the API, an exit code for
 * WP-CLI.
 */
enum ErrorKind: string {

	/**
	 * The request itself is invalid, for example a malformed language tag.
	 */
	case Invalid = 'invalid';

	/**
	 * The request is valid but a SiteChorus rule does not allow it.
	 */
	case Refused = 'refused';

	/**
	 * A language, post or term the request names does not exist.
	 */
	case NotFound = 'not_found';

	/**
	 * The acting user may not do this.
	 */
	case Forbidden = 'forbidden';

	/**
	 * Something on the server failed, for example the database did not
	 * answer: nothing about the request was wrong, and trying again later
	 * may work.
	 */
	case Failed = 'failed';

	/**
	 * HTTP status the API answers with.
	 *
	 * @return int
	 */
	public function http_status(): int {
		return match ( $this ) {
			self::Invalid   => 400,
			self::Refused   => 409,
			self::NotFound  => 404,
			self::Forbidden => 403,
			self::Failed    => 500,
		};
	}
}
