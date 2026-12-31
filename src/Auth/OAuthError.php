<?php
/**
 * An OAuth protocol error.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use RuntimeException;
use WP_REST_Response;

/**
 * An error of the OAuth protocol endpoints in the RFC format:
 * `{ "error": "authorization_pending", "error_description": "..." }`.
 */
final class OAuthError extends RuntimeException {

	/**
	 * Create an error.
	 *
	 * @param string               $error       RFC error code.
	 * @param string               $description Sentence for developers.
	 * @param int                  $status      HTTP status.
	 * @param array<string,string> $headers     Extra headers.
	 */
	public function __construct(
		public readonly string $error,
		string $description,
		public readonly int $status = 400,
		public readonly array $headers = array()
	) {
		parent::__construct( $description );
	}

	/**
	 * The error as a response. Errors of the protocol endpoints are never cached.
	 *
	 * @return WP_REST_Response
	 */
	public function to_response(): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'error'             => $this->error,
				'error_description' => $this->getMessage(),
			),
			$this->status
		);

		foreach ( $this->headers + OAuthServer::NO_STORE_HEADERS as $name => $value ) {
			$response->header( $name, $value );
		}

		return $response;
	}
}
