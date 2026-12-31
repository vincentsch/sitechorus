<?php
/**
 * Yoast SEO's fields, translated and tracked.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

use WP_Term;
use WPSEO_Metabox;
use WPSEO_Taxonomy_Meta;

/**
 * @group yoast
 */
final class YoastFieldsTest extends PluginFieldsTestCase {

	/**
	 * Its post screen box, which saves its fields.
	 *
	 * @var WPSEO_Metabox|null
	 */
	private static ?WPSEO_Metabox $metabox = null;

	protected function plugin_id(): string {
		return 'yoast';
	}

	protected function title(): string {
		return '%%title%% for beginners %%sep%% %%sitename%%';
	}

	protected function save_in_editor( int $post_id, array $fields ): void {
		// The post screen's box, which Yoast SEO creates on admin requests and which saves on `wp_insert_post`.
		self::$metabox ??= new WPSEO_Metabox();

		if ( false === has_action( 'wp_insert_post', array( self::$metabox, 'save_postdata' ) ) ) {
			add_action( 'wp_insert_post', array( self::$metabox, 'save_postdata' ) );
		}

		$this->as_editor();

		$_POST = array(
			'ID'                       => $post_id,
			'yoast_free_metabox_nonce' => wp_create_nonce( 'yoast_free_metabox' ),
		);
		foreach ( array(
			'title'       => 'title',
			'description' => 'metadesc',
		) as $name => $key ) {
			if ( isset( $fields[ $name ] ) ) {
				$_POST[ 'yoast_wpseo_' . $key ] = wp_slash( $fields[ $name ] );
			}
		}

		wp_update_post( array( 'ID' => $post_id ) );
		$_POST = array();
		$this->finish_request();
	}

	protected function set_copy_settings( int $post_id, int $category ): void {
		update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '1' );
		update_post_meta( $post_id, '_yoast_wpseo_opengraph-image', 'https://example.org/tomato.png' );
		update_post_meta( $post_id, '_yoast_wpseo_opengraph-image-id', '17' );
		update_post_meta( $post_id, '_yoast_wpseo_primary_category', (string) $category );
		update_post_meta( $post_id, '_yoast_wpseo_canonical', 'https://example.org/elsewhere/' );
		update_post_meta( $post_id, '_yoast_wpseo_focuskw', 'water tomatoes' );
		update_post_meta( $post_id, '_yoast_wpseo_redirect', 'https://example.org/away/' );
	}

	protected function assert_copy_settings( int $copy, int $category ): void {
		$this->assertSame( '1', get_post_meta( $copy, '_yoast_wpseo_meta-robots-noindex', true ) );
		$this->assertSame( 'https://example.org/tomato.png', get_post_meta( $copy, '_yoast_wpseo_opengraph-image', true ) );
		$this->assertSame( '17', get_post_meta( $copy, '_yoast_wpseo_opengraph-image-id', true ) );
		$this->assertSame( (string) $category, (string) get_post_meta( $copy, '_yoast_wpseo_primary_category', true ) );
		$this->assertSame( '', get_post_meta( $copy, '_yoast_wpseo_canonical', true ) );
		$this->assertSame( '', get_post_meta( $copy, '_yoast_wpseo_focuskw', true ) );
		$this->assertSame( '', get_post_meta( $copy, '_yoast_wpseo_redirect', true ) );
	}

	protected function set_term_settings( WP_Term $term ): void {
		$meta                    = (array) WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy );
		$meta['wpseo_noindex']   = 'noindex';
		$meta['wpseo_canonical'] = 'https://example.org/elsewhere/';
		$meta['wpseo_focuskw']   = 'tomatoes';
		WPSEO_Taxonomy_Meta::set_values( (int) $term->term_id, $term->taxonomy, $meta );
	}

	protected function assert_term_settings( WP_Term $term ): void {
		$this->assertSame( 'noindex', WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, 'noindex' ) );
		$this->assertEmpty( WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, 'canonical' ) );
		$this->assertEmpty( WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, 'focuskw' ) );
	}

	public function test_a_term_edit_keeps_the_canonical_address_it_has(): void {
		$term_id = self::factory()->category->create( array( 'name' => 'Beds' ) );
		$term    = get_term( $term_id );
		$this->assertInstanceOf( WP_Term::class, $term );
		$this->set_term_settings( $term );

		$this->plugin()->write_term( $term, array( 'title' => 'Raised beds' ) );

		$this->assertSame( 'https://example.org/elsewhere/', WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, 'canonical' ), 'Writing a field keeps the term\'s other settings.' );
		$this->assertSame( array( 'title' => 'Raised beds' ), $this->plugin()->read_term( $term ) );
	}
}
