<?php
/**
 * Declarations of the public APIs of the SEO plugins SiteChorus works with
 * (The SEO Framework 5.2.0, Yoast SEO 28.8, Rank Math 1.0.281), for
 * PHPStan. The adapters check for each of them before they are used.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable

namespace {
	/**
	 * @return TSF_Stub_Load
	 */
	function tsf() {}

	class TSF_Stub_Load {
		public function data(): TSF_Stub_Data {}
		public function robots(): TSF_Stub_Robots {}
	}

	class TSF_Stub_Data {
		public function plugin(): TSF_Stub_Plugin {}
	}

	class TSF_Stub_Plugin {
		public function flush_cache(): void {}
		/**
		 * @param string ...$key
		 * @return mixed
		 */
		public function get_option( ...$key ) {}
		public function post(): TSF_Stub_Meta {}
		public function term(): TSF_Stub_Meta {}
	}

	class TSF_Stub_Meta {
		/**
		 * @return array<string,mixed>
		 */
		public function get_meta( int $id ): array {}
		/**
		 * @param array<string,mixed> $data
		 */
		public function save_meta( int $id, array $data ): void {}
	}

	class TSF_Stub_Robots {
		/**
		 * @param array<string,mixed>|null $args
		 * @param list<string>|null        $get
		 * @return array<string,string>
		 */
		public function get_generated_meta( $args = null, $get = null, int $options = 0 ): array {}
	}

	/**
	 * @param string $text
	 * @param mixed  $args
	 * @return string
	 */
	function wpseo_replace_vars( $text, $args ) {}

	class WPSEO_Meta {
		/**
		 * @return string
		 */
		public static function get_value( string $key, int $postid = 0 ) {}
		/**
		 * @return bool|int
		 */
		public static function set_value( string $key, string $meta_value, int $post_id ) {}
		/**
		 * @return bool
		 */
		public static function delete( string $key, int $post_id ) {}
	}

	class WPSEO_Options {
		/**
		 * @return mixed
		 */
		public static function get( string $key, mixed $default_value = null ) {}
		public static function clear_cache(): void {}
	}

	class WPSEO_Taxonomy_Meta {
		/**
		 * @param WP_Term|int|string $term
		 * @return mixed
		 */
		public static function get_term_meta( $term, string $taxonomy, ?string $meta = null ) {}
		/**
		 * @param array<string,mixed> $meta_values
		 */
		public static function set_values( int $term_id, string $taxonomy, array $meta_values ): void {}
	}

	class WPSEO_Sitemaps_Router {
		public static function get_base_url( string $page ): string {}
	}

	interface WPSEO_Sitemap_Provider {
		/**
		 * @param string $type
		 * @return bool
		 */
		public function handles_type( $type );
		/**
		 * @param int $max_entries
		 * @return array<int,array<string,mixed>>
		 */
		public function get_index_links( $max_entries );
		/**
		 * @param string $type
		 * @param int    $max_entries
		 * @param int    $current_page
		 * @return array<int,array<string,mixed>>
		 */
		public function get_sitemap_links( $type, $max_entries, $current_page );
	}

	/**
	 * @return RankMath_Stub_Plugin
	 */
	function rank_math() {}

	class RankMath_Stub_Plugin {
		/** @var object|null */
		public $manager;
		/** @var \RankMath\Settings */
		public $settings;
	}
}

namespace Yoast\WP\SEO\Presenters {
	abstract class Abstract_Presenter {
		/**
		 * @return string
		 */
		abstract public function present();
	}

	abstract class Abstract_Indexable_Presenter extends Abstract_Presenter {
		/** @var mixed */
		public $replace_vars;
		/** @var mixed */
		public $presentation;
		/** @var mixed */
		public $helpers;
		/** @var string */
		protected $key = 'NO KEY PROVIDED';
		/**
		 * @return mixed
		 */
		abstract public function get();
	}
}

namespace RankMath {
	class Helper {
		public static function is_post_indexable( int $post_id, bool $should_check_excluded_list = true ): bool {}
		public static function is_term_indexable( \WP_Term $term ): bool {}
		public static function is_author_archive_indexable(): bool {}
		/**
		 * @return mixed
		 */
		public static function get_settings( string $field = '', mixed $default_value = false ) {}
		public static function is_module_active( string $id, bool $check_registered = true ): bool {}
	}

	class Settings {
		public function reset(): void {}
	}
}

namespace RankMath\Sitemap {
	class Router {
		public static function get_base_url( string $page ): string {}
	}
}

namespace RankMath\Sitemap\Providers {
	interface Provider {
		/**
		 * @param string $type
		 * @return bool
		 */
		public function handles_type( $type );
		/**
		 * @param int $max_entries
		 * @return array<int,array<string,mixed>>
		 */
		public function get_index_links( $max_entries );
		/**
		 * @param string $type
		 * @param int    $max_entries
		 * @param int    $current_page
		 * @return array<int,array<string,mixed>>
		 */
		public function get_sitemap_links( $type, $max_entries, $current_page );
	}
}
