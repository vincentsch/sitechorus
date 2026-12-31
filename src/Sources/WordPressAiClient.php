<?php
/**
 * WordPress's own AI client.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WP_Error;

/**
 * Calls the AI client of WordPress 7.0+: `wp_supports_ai()`,
 * `wp_ai_client_prompt()` and the prompt builder's
 * `is_supported_for_text_generation()` and `generate_text()`. Requests go
 * through the provider the site connected, with its key.
 */
final class WordPressAiClient implements AiClient {

	/**
	 * Whether this WordPress has the AI client.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return function_exists( 'wp_supports_ai' ) && function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * The version of WordPress.
	 *
	 * @return string
	 */
	public function wordpress_version(): string {
		return (string) get_bloginfo( 'version' );
	}

	/**
	 * Whether AI features are on.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->is_available() && wp_supports_ai();
	}

	/**
	 * Whether a provider can generate text. May contact the provider.
	 *
	 * @return bool
	 */
	public function supports_text_generation(): bool {
		if ( ! $this->is_enabled() ) {
			return false;
		}

		return true === wp_ai_client_prompt( 'Hello' )->is_supported_for_text_generation();
	}

	/**
	 * Generate text with the site's provider.
	 *
	 * @param string $instructions System instructions.
	 * @param string $prompt       The prompt.
	 * @param int    $timeout      Request timeout in seconds.
	 * @return string|WP_Error
	 */
	public function generate_text( string $instructions, string $prompt, int $timeout ): string|WP_Error {
		if ( ! $this->is_available() ) {
			return new WP_Error( 'prompt_prevented', 'WordPress has no AI client.', array( 'status' => 503 ) );
		}

		$builder = wp_ai_client_prompt( $prompt )->using_system_instruction( $instructions );

		if ( class_exists( RequestOptions::class ) ) {
			$options = new RequestOptions();
			$options->setTimeout( (float) $timeout );
			$builder = $builder->using_request_options( $options );
		}

		$text = $builder->generate_text();

		return is_string( $text ) || $text instanceof WP_Error ? $text : new WP_Error( 'prompt_builder_error', 'The AI client returned no text.', array( 'status' => 500 ) );
	}
}
