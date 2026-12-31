<?php
/**
 * Declarations of the classes of WP Githuber MD that SiteChorus works with
 * (`Controller\Markdown` of version 1, the others of version 2), for
 * PHPStan. `Sync\GithuberMarkdown` checks which of them there are before it
 * uses them.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable

namespace {
	function githuber_get_option( string $option, string $section, mixed $default = '' ): mixed {}
}

namespace Githuber {
	class Settings {}
}

namespace Githuber\Controller {
	class Markdown {
		/** @param array<string,mixed> $args */
		public function transform( string $text, array $args = array() ): ?string {}
		public function preserve_code_blocks( string $text ): ?string {}
		public function detect_code_languages( int $post_id, string $post_content ): void {}
	}
}

namespace Githuber\Markdown {
	class Converter {
		public function __construct( \Githuber\Settings $settings ) {}
		public static function reset(): void {}
		/** @param array<string,mixed> $args */
		public function to_html( string $text, array $args = array() ): ?string {}
		public function preserve_code_blocks( string $text ): ?string {}
	}

	class Feature_Detector {
		public function __construct( \Githuber\Settings $settings ) {}
		/** @return array<string,mixed> */
		public function detect( string $html ): array {}
	}
}

namespace Githuber\Post {
	class Post_Meta {
		/** @param array<string,mixed> $values */
		public static function store_features( int $post_id, array $values ): void {}
		/** @return list<string> */
		public static function supported_post_types( \Githuber\Settings $settings ): array {}
	}

	class Save_Handler {}
}
