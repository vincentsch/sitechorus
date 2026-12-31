<?php
/**
 * Declarations of WordPress 7.0's AI client for PHPStan. The pinned
 * WordPress stubs describe 6.9, which has no AI client; SiteChorus checks
 * for these functions before it calls them.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable

namespace WordPress\AiClient\Providers\Http\DTO {
	class RequestOptions {
		public function setTimeout( ?float $timeout ): void {}
	}
}

namespace {
	/**
	 * @return bool
	 */
	function wp_supports_ai(): bool {}

	/**
	 * @param mixed $prompt
	 * @return WP_AI_Client_Prompt_Builder
	 */
	function wp_ai_client_prompt( $prompt = null ): WP_AI_Client_Prompt_Builder {}

	class WP_AI_Client_Prompt_Builder {
		/** @return static */
		public function using_system_instruction( string $instruction ) {}

		/** @return static */
		public function using_request_options( \WordPress\AiClient\Providers\Http\DTO\RequestOptions $options ) {}

		/** @return bool */
		public function is_supported_for_text_generation() {}

		/** @return string|WP_Error */
		public function generate_text() {}
	}
}
