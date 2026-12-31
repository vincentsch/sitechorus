<?php
/**
 * A failed call to a translation source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use RuntimeException;

/**
 * Every failed call to a source ends in a SourceFailure: a stable catalogue
 * code, a plain sentence, and whether the work was paid for.
 *
 * - `no`: refused before any work (no provider, a rate limit, an error
 *   answer from the service). Rate limits and "service unavailable" may be
 *   retried; nothing else is.
 * - `unclear`: the request may have been processed (a timeout, a connection
 *   lost after sending). It counts as spent and is never resubmitted.
 * - `yes`: an answer came back but was unusable (malformed JSON, broken
 *   placeholders). The work was paid for.
 *
 * `sitechorus_source_failed` covers four cases, told apart by
 * `details.reason`: the provider refused the request (`refused`; check the
 * source's settings), did not answer (`no_answer`; retry), its server
 * did not accept a request body that large (`too_large`, HTTP 413: nothing
 * was accepted or charged; retry, and the retry is estimated anew), or the
 * plan the site pays for has nothing left (`quota_exceeded`, DeepL's 456:
 * retry when the plan has room again). The code stays the same for API
 * clients.
 */
final class SourceFailure extends RuntimeException {

	public const CHARGED_NO      = 'no';
	public const CHARGED_UNCLEAR = 'unclear';
	public const CHARGED_YES     = 'yes';

	/**
	 * `details.reason` of a `sitechorus_source_failed` the provider refused.
	 */
	public const REASON_REFUSED = 'refused';

	/**
	 * `details.reason` of a `sitechorus_source_failed` the provider did not answer.
	 */
	public const REASON_NO_ANSWER = 'no_answer';

	/**
	 * `details.reason` of a `sitechorus_source_failed` whose request body
	 * the provider's server refused as too large (HTTP 413).
	 */
	public const REASON_TOO_LARGE = 'too_large';

	/**
	 * `details.reason` of a `sitechorus_source_failed` whose provider said
	 * the site's plan has nothing left to translate with (DeepL's 456).
	 */
	public const REASON_QUOTA_EXCEEDED = 'quota_exceeded';

	/**
	 * Create a failure.
	 *
	 * @param string              $error_code Stable catalogue code.
	 * @param string              $message    Plain sentence; never the provider's raw answer.
	 * @param string              $charged    `no`, `unclear` or `yes`.
	 * @param bool                $retryable  Whether it may be retried automatically (only uncharged rate limits and "service unavailable").
	 * @param array<string,mixed> $details    IDs and values, never texts.
	 */
	public function __construct(
		public readonly string $error_code,
		string $message,
		public readonly string $charged,
		public readonly bool $retryable = false,
		public readonly array $details = array()
	) {
		parent::__construct( $message );
	}

	/**
	 * Refused before any work.
	 *
	 * @param string              $code      Code.
	 * @param string              $message   Sentence.
	 * @param bool                $retryable Whether it may be retried.
	 * @param array<string,mixed> $details   Details.
	 * @return self
	 */
	public static function not_charged( string $code, string $message, bool $retryable = false, array $details = array() ): self {
		return new self( $code, $message, self::CHARGED_NO, $retryable, $details );
	}

	/**
	 * The outcome is unknown: may have been processed.
	 *
	 * @param string              $message Sentence.
	 * @param array<string,mixed> $details Details.
	 * @return self
	 */
	public static function unclear( string $message, array $details = array() ): self {
		return new self( 'sitechorus_outcome_unclear', $message, self::CHARGED_UNCLEAR, false, $details );
	}

	/**
	 * An answer came back but was unusable.
	 *
	 * @param string              $code    Code.
	 * @param string              $message Sentence.
	 * @param array<string,mixed> $details Details.
	 * @return self
	 */
	public static function charged( string $code, string $message, array $details = array() ): self {
		return new self( $code, $message, self::CHARGED_YES, false, $details );
	}

	/**
	 * Why the source failed, `details.reason` (`refused`, `no_answer`,
	 * `too_large`, `quota_exceeded`), or an empty string when the failure
	 * does not say.
	 *
	 * @return string
	 */
	public function reason(): string {
		return is_string( $this->details['reason'] ?? null ) ? $this->details['reason'] : '';
	}

	/**
	 * Whether the source is down: it did not answer or could not be
	 * reached, and nothing was charged. A run pauses on it instead of
	 * failing its items.
	 *
	 * @return bool
	 */
	public function is_unavailable(): bool {
		return self::CHARGED_NO === $this->charged && self::REASON_NO_ANSWER === $this->reason();
	}

	/**
	 * Whether the work may have been paid for.
	 *
	 * @return bool
	 */
	public function counts_as_spent(): bool {
		return self::CHARGED_NO !== $this->charged;
	}
}
