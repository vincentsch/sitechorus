<?php
/**
 * Translating with WordPress AI.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Placeholders;
use WP_Error;

/**
 * WordPress AI (`wordpress-ai`): translates through the AI provider the
 * site connected in WordPress 7.0+, with the site's own key. It reports no
 * price, so it counts as paid: runs need a confirmed estimate (in words)
 * and respect the monthly cap in words.
 *
 * Readiness on reads uses local facts only (the AI client exists, AI is
 * on) and the last stored text-generation check; that check may contact
 * the provider, so it runs only when a person tests the source, asks for
 * an estimate or starts a run.
 *
 * Each call sends one chunk of parts with the glossary, the translation
 * notes and the object's title, asks for JSON keyed by part, and checks
 * every returned part against the original's placeholders and length.
 * Prompts and answers are never logged.
 */
final class WordPressAiSource implements Source {

	public const ID = 'wordpress-ai';

	/**
	 * Readiness reason of a WordPress before 7.0, which has no AI client.
	 */
	public const NEEDS_WORDPRESS_7 = 'needs_wordpress_7';

	/**
	 * Readiness reason of WordPress 7.0 or later without the AI client, so
	 * an update of WordPress would not help.
	 */
	public const AI_UNAVAILABLE = 'ai_unavailable';

	/**
	 * Readiness reasons that no setting of the source can change: it
	 * cannot run on this site as it is.
	 */
	public const CANNOT_RUN = array( self::NEEDS_WORDPRESS_7, self::AI_UNAVAILABLE );

	/**
	 * Request timeout of one call, in seconds.
	 */
	public const TIMEOUT = 60;

	/**
	 * Most parts in one call.
	 */
	public const MAX_PARTS = 40;

	/**
	 * Most characters of text in one call.
	 */
	public const MAX_CHARACTERS = 6000;

	/**
	 * The AI client.
	 *
	 * @var AiClient
	 */
	private AiClient $client;

	/**
	 * Stored checks.
	 *
	 * @var SourceChecks
	 */
	private SourceChecks $checks;

	/**
	 * Create the source.
	 *
	 * @param AiClient|null     $client AI client.
	 * @param SourceChecks|null $checks Stored checks.
	 */
	public function __construct( ?AiClient $client = null, ?SourceChecks $checks = null ) {
		$this->client = $client ?? new WordPressAiClient();
		$this->checks = $checks ?? new SourceChecks();
	}

	/**
	 * Stable ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name for people.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'WordPress AI', 'sitechorus' );
	}

	/**
	 * What the source can do.
	 *
	 * @return SourceCapabilities
	 */
	public function capabilities(): SourceCapabilities {
		return new SourceCapabilities( null, null, false, true, self::MAX_PARTS, self::MAX_CHARACTERS, true, true, 'words', true, true );
	}

	/**
	 * Whether WordPress AI can be used: the AI client exists (WordPress
	 * 7.0+), AI is on, and the text-generation check passed. Without
	 * `$verify` the last stored check counts; before the first, readiness
	 * is null ("not checked yet") and the source can still be chosen.
	 *
	 * @param bool $verify Whether to run the check, which may contact the provider.
	 * @return SourceReadiness
	 */
	public function is_ready( bool $verify = false ): SourceReadiness {
		// Only a WordPress before 7.0 is told to update; a later one without the AI client cannot run it as it is.
		if ( ! $this->client->is_available() ) {
			return version_compare( $this->client->wordpress_version(), '7.0', '<' )
				? new SourceReadiness( false, self::NEEDS_WORDPRESS_7, __( 'Update WordPress to version 7.0 or later to use WordPress AI.', 'sitechorus' ) )
				: new SourceReadiness( false, self::AI_UNAVAILABLE, __( 'WordPress AI is not available on this site.', 'sitechorus' ) );
		}

		if ( ! $this->client->is_enabled() ) {
			return new SourceReadiness( false, 'ai_disabled', __( 'Turn on AI features in WordPress, then test the source again.', 'sitechorus' ) );
		}

		if ( $verify ) {
			$ready = $this->client->supports_text_generation();
			$this->checks->store( self::ID, $ready, $ready ? '' : 'no_ai_provider' );
		}

		$check = $this->checks->get( self::ID );

		if ( null === $check ) {
			return new SourceReadiness( null, 'not_checked', __( 'Test the source, or ask for an estimate, to check that WordPress has an AI provider for text.', 'sitechorus' ) );
		}

		if ( ! $check['ready'] ) {
			return new SourceReadiness( false, 'no_ai_provider', __( 'Connect an AI provider that writes text in WordPress\'s AI settings, then test the source again.', 'sitechorus' ), $check['checked_at'] );
		}

		return new SourceReadiness( true, '', '', $check['checked_at'] );
	}

	/**
	 * The words and parts that would be sent. WordPress AI reports no price.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return Estimate
	 */
	public function estimate( TranslationBatch $batch ): Estimate {
		return new Estimate( $batch->words(), count( $batch->keys() ), null, 'words', true );
	}

	/**
	 * Translate one chunk of parts.
	 *
	 * @param TranslationBatch $batch Parts, at most one chunk.
	 * @return Submission
	 * @throws SourceFailure When the call failed or nothing usable came back.
	 */
	public function submit( TranslationBatch $batch ): Submission {
		if ( ! $this->client->is_available() || ! $this->client->is_enabled() ) {
			$failure = SourceFailure::not_charged( 'sitechorus_source_unavailable', __( 'WordPress AI is not available on this site, so nothing was sent.', 'sitechorus' ) );
			throw $failure;
		}

		if ( $batch->is_empty() ) {
			return Submission::completed( array() );
		}

		$answer = $this->client->generate_text( self::instructions( $batch ), self::prompt( $batch ), self::TIMEOUT );

		if ( $answer instanceof WP_Error ) {
			$failure = self::failure( $answer );
			throw $failure;
		}

		return self::read_answer( $batch, $answer );
	}

	/**
	 * Send a tiny prompt, for a source test a person started.
	 *
	 * @return string|null Null when it was answered, else what went wrong in a sentence.
	 */
	public function try_prompt(): ?string {
		$answer = $this->client->generate_text( 'Answer with the single word "ready".', 'Are you ready?', self::TIMEOUT );

		if ( $answer instanceof WP_Error ) {
			return self::failure( $answer )->getMessage();
		}

		return '' === trim( $answer ) ? __( 'WordPress AI answered the test prompt with no text.', 'sitechorus' ) : null;
	}

	/**
	 * WordPress AI answers at once; there is nothing to poll.
	 *
	 * @param string $reference Reference.
	 * @return Submission
	 * @throws SourceFailure Always.
	 */
	public function poll( string $reference ): Submission {
		unset( $reference );

		return self::nothing_to_collect();
	}

	/**
	 * Refuse polling: WordPress AI answers at once.
	 *
	 * @return never
	 * @throws SourceFailure Always.
	 */
	private static function nothing_to_collect(): never {
		$failure = SourceFailure::not_charged( 'sitechorus_source_failed', __( 'WordPress AI answers at once; there is no earlier request to collect.', 'sitechorus' ) );
		throw $failure;
	}

	/**
	 * The system instructions: languages, rules for markers and length, the
	 * lines of the language's translation notes and the glossary.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return string
	 */
	public static function instructions( TranslationBatch $batch ): string {
		$document = $batch->document;
		$notes    = is_array( $document['notes'] ?? null ) ? $document['notes'] : array();
		$lines    = array(
			sprintf( 'You translate website content from the language "%1$s" into the language "%2$s".', (string) ( $document['source_language'] ?? '' ), (string) ( $document['target_language'] ?? '' ) ),
			'The user message is JSON with the parts to translate. Each part has a "key" and a "text"; "before" and "after" are the neighbouring texts, for context only.',
			'Answer with one JSON object and nothing else: every key of the request mapped to its translated text.',
			'Markers such as <1>, </1> and <2/> stand for links, formatting and protected content. Keep every marker of a part exactly once, keep pairs properly nested, and translate the words between them.',
			'When a part has "max_length", its translation must not be longer.',
			'Translate meaning and tone for readers of the target language. Add nothing that the site\'s notes below do not ask for.',
		);

		// The lines of the language's notes, as the batch carries them for every source.
		$lines = array_merge( $lines, TranslationNotes::of_batch( $notes ) );

		$glossary = is_array( $document['glossary'] ?? null ) ? $document['glossary'] : array();
		if ( array() !== $glossary ) {
			$lines[] = 'Always translate these terms this way:';

			foreach ( $glossary as $entry ) {
				if ( is_array( $entry ) ) {
					$note    = (string) ( $entry['note'] ?? '' );
					$lines[] = sprintf( '- "%1$s" → "%2$s"%3$s', (string) ( $entry['source'] ?? '' ), (string) ( $entry['target'] ?? '' ), '' === $note ? '' : ' (' . $note . ')' );
				}
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * The user message: the object and the parts as JSON.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return string
	 */
	public static function prompt( TranslationBatch $batch ): string {
		$object = is_array( $batch->document['object'] ?? null ) ? $batch->document['object'] : array();
		$parts  = array();

		foreach ( $batch->document['segments'] as $item ) {
			$part = array(
				'key'  => (string) $item['key'],
				'text' => (string) $item['text'],
			);

			$context = is_array( $item['context'] ?? null ) ? $item['context'] : array();
			foreach ( array( 'before', 'after', 'max_length' ) as $field ) {
				if ( isset( $context[ $field ] ) ) {
					$part[ $field ] = $context[ $field ];
				}
			}

			$parts[] = $part;
		}

		return (string) wp_json_encode(
			array(
				'page'  => array(
					'title' => (string) ( $object['title'] ?? '' ),
					'type'  => (string) ( $object['type'] ?? '' ),
				),
				'parts' => $parts,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * Check the answer: JSON keyed by part, and every part with the
	 * original's markers and within its length. Usable parts are kept;
	 * unusable ones are reported. When nothing is usable, the call failed
	 * (and was paid for).
	 *
	 * @param TranslationBatch $batch  Parts sent.
	 * @param string           $answer The model's text.
	 * @return Submission
	 * @throws SourceFailure When the answer is not usable at all.
	 */
	public static function read_answer( TranslationBatch $batch, string $answer ): Submission {
		$json = trim( $answer );

		// Models often wrap JSON in a code fence.
		if ( 1 === preg_match( '/^```(?:json)?\s*(.*?)\s*```$/s', $json, $fenced ) ) {
			$json = $fenced[1];
		}

		$data = json_decode( $json, true );

		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			$failure = SourceFailure::charged( 'sitechorus_invalid_answer', __( 'WordPress AI answered in a form SiteChorus could not read, so nothing was applied.', 'sitechorus' ), array( 'parts' => count( $batch->keys() ) ) );
			throw $failure;
		}

		$texts    = array();
		$rejected = array();

		foreach ( $batch->segments() as $segment ) {
			$text = $data[ $segment->key ] ?? null;

			if ( ! is_string( $text ) || '' === trim( $text ) ) {
				$rejected[] = array(
					'key'     => $segment->key,
					'code'    => 'sitechorus_invalid_answer',
					/* translators: %s: Segment key. */
					'message' => sprintf( __( 'The answer had no translation for part "%s".', 'sitechorus' ), $segment->key ),
					'details' => array(),
				);
				continue;
			}

			try {
				Placeholders::check( $segment, $text );
			} catch ( ServiceError $error ) {
				$rejected[] = array(
					'key'     => $segment->key,
					'code'    => $error->error_code,
					'message' => $error->getMessage(),
					'details' => $error->details,
				);
				continue;
			}

			$texts[ $segment->key ] = $text;
		}//end foreach

		if ( array() === $texts ) {
			$first = $rejected[0] ?? null;

			$failure = SourceFailure::charged(
				null === $first ? 'sitechorus_invalid_answer' : $first['code'],
				null === $first ? __( 'WordPress AI answered without any usable translation.', 'sitechorus' ) : $first['message'],
				array( 'rejected' => $rejected )
			);
			throw $failure;
		}

		return Submission::completed( $texts, $rejected );
	}

	/**
	 * The failure for an error of the AI client, with whether it was charged.
	 *
	 * - An HTTP error answer (client or server error) was refused before any
	 *   work: `no`. Rate limits (429) and "service unavailable" (503) may be
	 *   retried.
	 * - A timeout, a lost connection or a gateway timeout may have been
	 *   processed: `unclear`. A failed connection (the request never left)
	 *   is `no`.
	 * - A cut-off answer (token limit) came back unusable: `yes`.
	 * - Anything else is treated as unclear, so it is never resubmitted.
	 *
	 * A refusal and a provider that did not answer share
	 * `sitechorus_source_failed`; `details.reason` (`refused`, `no_answer`)
	 * tells them apart. The provider's own text is never kept.
	 *
	 * @param WP_Error $error The AI client's error.
	 * @return SourceFailure
	 */
	public static function failure( WP_Error $error ): SourceFailure {
		$code    = (string) $error->get_error_code();
		$data    = $error->get_error_data();
		$status  = is_array( $data ) && is_numeric( $data['status'] ?? null ) ? (int) $data['status'] : 0;
		$message = strtolower( $error->get_error_message() );
		$details = array(
			'ai_code' => $code,
			'status'  => $status,
		);

		switch ( $code ) {
			case 'prompt_client_error':
				if ( 429 === $status ) {
					return SourceFailure::not_charged( 'sitechorus_rate_limited', __( 'WordPress AI\'s provider asked to slow down, so nothing was translated.', 'sitechorus' ), true, $details );
				}

				return SourceFailure::not_charged( 'sitechorus_source_failed', __( 'WordPress AI\'s provider refused the request, so nothing was translated.', 'sitechorus' ), false, array( 'reason' => SourceFailure::REASON_REFUSED ) + $details );

			case 'prompt_upstream_server_error':
				if ( 504 === $status ) {
					return SourceFailure::unclear( __( 'WordPress AI\'s provider did not answer in time. The translation may have been made and paid for, so it is not sent again.', 'sitechorus' ), $details );
				}

				return SourceFailure::not_charged( 'sitechorus_source_failed', __( 'WordPress AI\'s provider did not answer.', 'sitechorus' ), 503 === $status, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) + $details );

			case 'prompt_network_error':
				if ( str_contains( $message, 'curl error 6:' ) || str_contains( $message, 'curl error 7:' ) || str_contains( $message, 'could not resolve' ) || str_contains( $message, 'failed to connect' ) || str_contains( $message, 'connection refused' ) ) {
					return SourceFailure::not_charged( 'sitechorus_source_failed', __( 'SiteChorus could not reach WordPress AI\'s provider, so nothing was sent.', 'sitechorus' ), true, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) + $details );
				}

				return SourceFailure::unclear( __( 'The connection to WordPress AI\'s provider timed out or broke after the request was sent. The translation may have been made and paid for, so it is not sent again.', 'sitechorus' ), $details );

			case 'prompt_prevented':
				return SourceFailure::not_charged( 'sitechorus_source_unavailable', __( 'WordPress did not allow the AI request on this site, so nothing was sent.', 'sitechorus' ), false, $details );

			case 'prompt_invalid_argument':
				return SourceFailure::not_charged( 'sitechorus_source_failed', __( 'WordPress AI refused the request, so nothing was translated.', 'sitechorus' ), false, array( 'reason' => SourceFailure::REASON_REFUSED ) + $details );

			case 'prompt_token_limit_reached':
				return SourceFailure::charged( 'sitechorus_invalid_answer', __( 'WordPress AI\'s answer was cut off, so nothing was applied.', 'sitechorus' ), $details );

			default:
				return SourceFailure::unclear( __( 'WordPress AI failed in a way that does not say whether the request was processed, so it is not sent again.', 'sitechorus' ), $details );
		}//end switch
	}
}
