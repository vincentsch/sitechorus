<?php
/**
 * A fake of WordPress's AI client.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use RuntimeException;
use SiteChorus\Sources\AiClient;
use WP_Error;

/**
 * Answers like WordPress 7's AI client, without any provider: a text, or a
 * `WP_Error` with the codes and data the real prompt builder uses (an HTTP
 * error answer, a rate limit, an unavailable service, a timeout). The
 * default answer translates every part of the prompt as JSON keyed by part,
 * with "DE " in front, every marker kept and line breaks as "\n", as a
 * model writes them.
 *
 * Answers can be queued per call: `text`, `http_error`, `rate_limit`,
 * `unavailable`, `timeout`, `malformed`, `drop_placeholders`, or `crash`
 * (a PHP error while the request is out, as when the process dies).
 */
final class FakeAiClient implements AiClient {

	/**
	 * Whether WordPress has the AI client.
	 *
	 * @var bool
	 */
	public bool $available = true;

	/**
	 * The version of WordPress it reports; null for the site's own.
	 *
	 * @var string|null
	 */
	public ?string $version = null;

	/**
	 * Whether AI is on.
	 *
	 * @var bool
	 */
	public bool $enabled = true;

	/**
	 * Whether a provider can write text.
	 *
	 * @var bool
	 */
	public bool $text_generation = true;

	/**
	 * Answers to give, in order; after them, `text`.
	 *
	 * @var list<string>
	 */
	public array $queue = array();

	/**
	 * Prefix of every translation.
	 *
	 * @var string
	 */
	public string $prefix = 'DE ';

	/**
	 * When set, answers each part instead of the prefix and its text: called
	 * with the part's text and key, as a source with answers of its own.
	 *
	 * @var (callable(string, string): string)|null
	 */
	public $answer_part = null;

	/**
	 * Prompts sent, in order.
	 *
	 * @var list<array{instructions:string,prompt:string,timeout:int}>
	 */
	public array $calls = array();

	/**
	 * Called before each answer, as when something happens while a request is out.
	 *
	 * @var (callable(): void)|null
	 */
	public $while_out = null;

	/**
	 * Times the text-generation check ran.
	 *
	 * @var int
	 */
	public int $checks = 0;

	/**
	 * Whether this WordPress has the AI client.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return $this->available;
	}

	/**
	 * The version of WordPress.
	 *
	 * @return string
	 */
	public function wordpress_version(): string {
		return $this->version ?? (string) get_bloginfo( 'version' );
	}

	/**
	 * Whether AI features are on.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->available && $this->enabled;
	}

	/**
	 * Whether a provider can write text.
	 *
	 * @return bool
	 */
	public function supports_text_generation(): bool {
		++$this->checks;

		return $this->is_enabled() && $this->text_generation;
	}

	/**
	 * Answer a prompt.
	 *
	 * @param string $instructions System instructions.
	 * @param string $prompt       Prompt.
	 * @param int    $timeout      Timeout.
	 * @return string|WP_Error
	 * @throws RuntimeException For `crash`.
	 */
	public function generate_text( string $instructions, string $prompt, int $timeout ): string|WP_Error {
		$this->calls[] = array(
			'instructions' => $instructions,
			'prompt'       => $prompt,
			'timeout'      => $timeout,
		);

		$answer = array() === $this->queue ? 'text' : array_shift( $this->queue );

		if ( null !== $this->while_out ) {
			$while_out       = $this->while_out;
			$this->while_out = null;
			$while_out();
		}

		switch ( $answer ) {
			case 'http_error':
				return new WP_Error( 'prompt_client_error', 'Bad request', array( 'status' => 400 ) );
			case 'rate_limit':
				return new WP_Error( 'prompt_client_error', 'Too many requests', array( 'status' => 429 ) );
			case 'unavailable':
				return new WP_Error( 'prompt_upstream_server_error', 'Service unavailable', array( 'status' => 503 ) );
			case 'timeout':
				return new WP_Error( 'prompt_network_error', 'Network error occurred while sending request to https://api.example.test/v1/responses: cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received', array( 'status' => 503 ) );
			case 'malformed':
				return 'Sure! Here are the translations you asked for.';
			case 'crash':
				throw new RuntimeException( 'The process died while the request was out.' );
		}

		$data  = json_decode( $prompt, true );
		$texts = array();

		foreach ( is_array( $data['parts'] ?? null ) ? $data['parts'] : array() as $part ) {
			// Like a real model, the answer writes line breaks as "\n" whatever the source used.
			$text = null === $this->answer_part ? $this->prefix . str_replace( "\r\n", "\n", $part['text'] ) : (string) ( $this->answer_part )( (string) $part['text'], (string) $part['key'] );

			if ( 'drop_placeholders' === $answer ) {
				$text = (string) preg_replace( '#</?[1-9][0-9]*/?>#', '', $text );
			}

			$texts[ $part['key'] ] = 'slug' === $part['key'] ? 'de-' . $part['text'] : $text;
		}

		if ( array() === $texts ) {
			return 'ready';
		}

		return "```json\n" . (string) wp_json_encode( $texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n```";
	}

	/**
	 * Parts sent over every call, by key.
	 *
	 * @return list<string>
	 */
	public function keys_sent(): array {
		$keys = array();

		foreach ( $this->calls as $call ) {
			$data = json_decode( $call['prompt'], true );

			foreach ( is_array( $data['parts'] ?? null ) ? $data['parts'] : array() as $part ) {
				$keys[] = (string) $part['key'];
			}
		}

		return $keys;
	}
}
