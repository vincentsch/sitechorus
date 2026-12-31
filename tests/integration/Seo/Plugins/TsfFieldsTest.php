<?php
/**
 * The SEO Framework's fields, translated and tracked.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

use The_SEO_Framework\Data\Admin\Post as TsfPostScreen;
use WP_Term;

/**
 * @group tsf
 */
final class TsfFieldsTest extends PluginFieldsTestCase {

	private const KEYS = array(
		'title'       => '_genesis_title',
		'description' => '_genesis_description',
	);

	protected function plugin_id(): string {
		return 'tsf';
	}

	protected function title(): string {
		return 'Watering tomatoes for beginners';
	}

	protected function save_in_editor( int $post_id, array $fields ): void {
		// The post screen's save hook, which The SEO Framework adds on admin requests.
		if ( false === has_action( 'save_post', array( TsfPostScreen::class, 'update_meta' ) ) ) {
			add_action( 'save_post', array( TsfPostScreen::class, 'update_meta' ), 1 );
		}

		$this->as_editor();

		// The editor sends every field of the post.
		$posted = array();
		foreach ( self::KEYS as $name => $key ) {
			$posted[ $key ] = $fields[ $name ] ?? (string) get_post_meta( $post_id, $key, true );
		}

		$_POST = array(
			'autodescription'     => wp_slash( $posted ),
			'tsf_post_nonce_name' => wp_create_nonce( 'tsf_post_nonce_action' ),
		);
		wp_update_post( array( 'ID' => $post_id ) );
		$_POST = array();
		$this->finish_request();
	}

	protected function set_copy_settings( int $post_id, int $category ): void {
		update_post_meta( $post_id, '_genesis_noindex', 1 );
		update_post_meta( $post_id, '_social_image_url', 'https://example.org/tomato.png' );
		update_post_meta( $post_id, '_social_image_id', 17 );
		update_post_meta( $post_id, '_primary_term_category', $category );
		update_post_meta( $post_id, '_genesis_canonical_uri', 'https://example.org/elsewhere/' );
		update_post_meta( $post_id, 'redirect', 'https://example.org/away/' );
	}

	protected function assert_copy_settings( int $copy, int $category ): void {
		$this->assertSame( '1', get_post_meta( $copy, '_genesis_noindex', true ) );
		$this->assertSame( 'https://example.org/tomato.png', get_post_meta( $copy, '_social_image_url', true ) );
		$this->assertSame( '17', get_post_meta( $copy, '_social_image_id', true ) );
		$this->assertSame( (string) $category, (string) get_post_meta( $copy, '_primary_term_category', true ) );
		$this->assertSame( '', get_post_meta( $copy, '_genesis_canonical_uri', true ) );
		$this->assertSame( '', get_post_meta( $copy, 'redirect', true ) );
	}

	protected function set_term_settings( WP_Term $term ): void {
		$meta              = tsf()->data()->plugin()->term()->get_meta( (int) $term->term_id );
		$meta['noindex']   = 1;
		$meta['canonical'] = 'https://example.org/elsewhere/';
		tsf()->data()->plugin()->term()->save_meta( (int) $term->term_id, $meta );
	}

	protected function assert_term_settings( WP_Term $term ): void {
		$meta = (array) get_term_meta( (int) $term->term_id, 'autodescription-term-settings', true );

		$this->assertSame( 1, (int) ( $meta['noindex'] ?? 0 ) );
		$this->assertEmpty( $meta['canonical'] ?? '' );
	}
}
