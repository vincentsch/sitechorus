<?php
/**
 * Error raised by SiteChorus services.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Support;

use RuntimeException;

/**
 * A refusal with a stable code for programs and a plain sentence for people.
 * The API and WP-CLI pass both through unchanged.
 */
final class ServiceError extends RuntimeException {

	/**
	 * Create an error.
	 *
	 * @param string              $error_code Stable `sitechorus_*` code.
	 * @param string              $message    Plain sentence for people.
	 * @param ErrorKind           $kind       Why the request was refused.
	 * @param array<string,mixed> $details    Extra data for programs, never secrets.
	 */
	public function __construct(
		public readonly string $error_code,
		string $message,
		public readonly ErrorKind $kind,
		public readonly array $details = array()
	) {
		parent::__construct( $message );
	}

	/**
	 * The request is invalid.
	 *
	 * @param string              $code    Error code.
	 * @param string              $message Plain sentence.
	 * @param array<string,mixed> $details Extra data.
	 * @return self
	 */
	public static function invalid( string $code, string $message, array $details = array() ): self {
		return new self( $code, $message, ErrorKind::Invalid, $details );
	}

	/**
	 * A rule does not allow the request.
	 *
	 * @param string              $code    Error code.
	 * @param string              $message Plain sentence.
	 * @param array<string,mixed> $details Extra data.
	 * @return self
	 */
	public static function refused( string $code, string $message, array $details = array() ): self {
		return new self( $code, $message, ErrorKind::Refused, $details );
	}

	/**
	 * Something on the server failed; the request itself was fine.
	 *
	 * @param string              $code    Error code.
	 * @param string              $message Plain sentence.
	 * @param array<string,mixed> $details Extra data.
	 * @return self
	 */
	public static function failed( string $code, string $message, array $details = array() ): self {
		return new self( $code, $message, ErrorKind::Failed, $details );
	}

	/**
	 * Something the request names does not exist.
	 *
	 * @param string              $code    Error code.
	 * @param string              $message Plain sentence.
	 * @param array<string,mixed> $details Extra data.
	 * @return self
	 */
	public static function not_found( string $code, string $message, array $details = array() ): self {
		return new self( $code, $message, ErrorKind::NotFound, $details );
	}

	/**
	 * The acting user may not do this.
	 *
	 * @param string              $code    Error code.
	 * @param string              $message Plain sentence.
	 * @param array<string,mixed> $details Extra data.
	 * @return self
	 */
	public static function forbidden( string $code, string $message, array $details = array() ): self {
		return new self( $code, $message, ErrorKind::Forbidden, $details );
	}

	/**
	 * Validation failed on one or more fields. The first problem names the
	 * error; `details.errors` lists all of them.
	 *
	 * @param non-empty-list<array{code:string,field:string,message:string}> $errors Problems found.
	 * @return self
	 */
	public static function validation( array $errors ): self {
		return new self( $errors[0]['code'], $errors[0]['message'], ErrorKind::Invalid, array( 'errors' => $errors ) );
	}

	/**
	 * The error as plain data.
	 *
	 * @return array{code:string,message:string,kind:string,details:array<string,mixed>}
	 */
	public function to_array(): array {
		return array(
			'code'    => $this->error_code,
			'message' => $this->getMessage(),
			'kind'    => $this->kind->value,
			'details' => $this->details,
		);
	}
}
