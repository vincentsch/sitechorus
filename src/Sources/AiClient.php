<?php
/**
 * The seam to WordPress's AI client.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use WP_Error;

/**
 * What the WordPress AI source needs from WordPress's AI client (7.0+).
 * `WordPressAiClient` calls the real functions; tests use a fake client
 * that answers with the same shapes (text, or a `WP_Error`).
 */
interface AiClient {

	/**
	 * Whether this WordPress has the AI client (`wp_ai_client_prompt()`).
	 *
	 * @return bool
	 */
	public function is_available(): bool;

	/**
	 * The version of WordPress, such as "6.9.4": it tells a WordPress
	 * before 7.0, which has no AI client yet, from a later one without it.
	 *
	 * @return string
	 */
	public function wordpress_version(): string;

	/**
	 * Whether AI features are on (`wp_supports_ai()`). Local only.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool;

	/**
	 * Whether a provider can generate text. May contact the provider.
	 *
	 * @return bool
	 */
	public function supports_text_generation(): bool;

	/**
	 * Generate text.
	 *
	 * @param string $instructions System instructions.
	 * @param string $prompt       The prompt.
	 * @param int    $timeout      Request timeout in seconds.
	 * @return string|WP_Error The text, or WordPress's error.
	 */
	public function generate_text( string $instructions, string $prompt, int $timeout ): string|WP_Error;
}
