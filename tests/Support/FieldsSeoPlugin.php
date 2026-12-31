<?php
/**
 * An SEO plugin for tests that stores its fields as plain meta.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Seo\Integrations\SeoPlugin;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Keeps its title and description fields in post and term meta
 * (`_test_seo_title`, `_test_seo_description`) with variables such as
 * `{{title}}`, and copies like the real adapters: robots and image
 * copied, primary term mapped, canonical and redirect never. An object
 * whose `_test_seo_noindex` is `1` stays out of search engines. It hooks
 * nothing and leaves the head to SiteChorus. Given a `lookup`, reading a
 * post's fields also looks up posts with `get_posts()`, as SEO plugins
 * look up related pages, and keeps what it found in `found`.
 */
class FieldsSeoPlugin implements SeoPlugin {

	public const FIELDS = array(
		'title'       => '_test_seo_title',
		'description' => '_test_seo_description',
	);

	/**
	 * How often a post's fields were written, by post ID.
	 *
	 * @var array<int,int>
	 */
	public array $writes = array();

	/**
	 * Arguments of `get_posts()` for a lookup each time a post's fields are
	 * read, or null for none.
	 *
	 * @var array<string,mixed>|null
	 */
	public ?array $lookup = null;

	/**
	 * The post IDs each lookup found.
	 *
	 * @var list<list<int>>
	 */
	public array $found = array();

	public function id(): string {
		return 'tsf';
	}

	public function name(): string {
		return 'Test SEO';
	}

	public function version(): string {
		return '1.0';
	}

	public function missing(): array {
		return array();
	}

	public function register_hooks(): void {
	}

	public function fields(): array {
		return array_keys( self::FIELDS );
	}

	public function tracked_meta_keys(): array {
		return array_values( self::FIELDS );
	}

	public function read_post( int $post_id ): array {
		if ( null !== $this->lookup ) {
			$this->found[] = array_map( 'intval', get_posts( array( 'fields' => 'ids' ) + $this->lookup ) );
		}

		$found = array();

		foreach ( self::FIELDS as $name => $key ) {
			$value = get_post_meta( $post_id, $key, true );

			if ( is_string( $value ) && '' !== $value ) {
				$found[ $name ] = $value;
			}
		}

		return $found;
	}

	public function write_post( int $post_id, array $values ): void {
		$this->writes[ $post_id ] = ( $this->writes[ $post_id ] ?? 0 ) + 1;

		foreach ( $values as $name => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, self::FIELDS[ $name ] );
			} else {
				update_post_meta( $post_id, self::FIELDS[ $name ], wp_slash( $value ) );
			}
		}
	}

	public function read_term( WP_Term $term ): array {
		$found = array();

		foreach ( self::FIELDS as $name => $key ) {
			$value = get_term_meta( (int) $term->term_id, $key, true );

			if ( is_string( $value ) && '' !== $value ) {
				$found[ $name ] = $value;
			}
		}

		return $found;
	}

	public function write_term( WP_Term $term, array $values ): void {
		foreach ( $values as $name => $value ) {
			update_term_meta( (int) $term->term_id, self::FIELDS[ $name ], wp_slash( $value ) );
		}
	}

	public function post_copy_rules(): array {
		return array(
			'copied'       => array( '_test_seo_noindex', '_test_seo_image' ),
			'primary_term' => '_test_seo_primary_',
			'never'        => array( '_test_seo_canonical', '_test_seo_redirect' ),
		);
	}

	public function copy_term( WP_Term $source, WP_Term $copy, array $texts ): void {
		$noindex = get_term_meta( (int) $source->term_id, '_test_seo_noindex', true );

		if ( '' !== $noindex ) {
			update_term_meta( (int) $copy->term_id, '_test_seo_noindex', $noindex );
		}

		$this->write_term( $copy, $texts );
	}

	public function canonical( WP_Post|WP_Term $item ): string {
		return self::address( $item, '_test_seo_canonical' );
	}

	public function redirect( WP_Post|WP_Term $item ): string {
		return self::address( $item, '_test_seo_redirect' );
	}

	public function language_link_keys(): array {
		return array(
			'canonical' => '_test_seo_canonical',
			'redirect'  => '_test_seo_redirect',
			'noindex'   => '_test_seo_noindex',
		);
	}

	private static function address( WP_Post|WP_Term $item, string $key ): string {
		$value = $item instanceof WP_Post ? get_post_meta( (int) $item->ID, $key, true ) : get_term_meta( (int) $item->term_id, $key, true );

		return is_string( $value ) ? $value : '';
	}

	public function variables(): ?string {
		return '/\{\{[a-z_]+\}\}/';
	}

	public function site_texts(): array {
		return array(
			array(
				'key'   => 'test_seo/home_title',
				'label' => 'Homepage title',
			),
		);
	}

	public function excludes_post( int $post_id ): bool {
		return '1' === get_post_meta( $post_id, '_test_seo_noindex', true );
	}

	public function excludes_term( int $term_id ): bool {
		return '1' === get_term_meta( $term_id, '_test_seo_noindex', true );
	}

	public function excludes_page( WP_Query $query ): bool {
		return false;
	}

	public function prints_canonical(): bool {
		return false;
	}

	public function prints_open_graph(): bool {
		return false;
	}
}
