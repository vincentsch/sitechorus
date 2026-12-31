<?php
/**
 * Rank Math's fields, translated and tracked.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

use WP_REST_Request;
use WP_Term;

/**
 * @group rank-math
 */
final class RankMathFieldsTest extends PluginFieldsTestCase {

	protected function plugin_id(): string {
		return 'rank-math';
	}

	protected function title(): string {
		return '%title% for beginners %sep% %sitename% %customfield(subtitle)%';
	}

	protected function save_in_editor( int $post_id, array $fields ): void {
		$this->as_editor();

		// Its editor sends the fields in a request of their own, without saving the post.
		$meta = array();
		foreach ( $fields as $name => $text ) {
			$meta[ 'title' === $name ? 'rank_math_title' : 'rank_math_description' ] = $text;
		}

		$request = new WP_REST_Request( 'POST', '/rankmath/v1/updateMeta' );
		$request->set_body_params(
			array(
				'objectID'   => $post_id,
				'objectType' => 'post',
				'meta'       => $meta,
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$this->finish_request();
	}

	protected function set_copy_settings( int $post_id, int $category ): void {
		update_post_meta( $post_id, 'rank_math_robots', array( 'noindex', 'nofollow' ) );
		update_post_meta( $post_id, 'rank_math_facebook_image', 'https://example.org/tomato.png' );
		update_post_meta( $post_id, 'rank_math_facebook_image_id', '17' );
		update_post_meta( $post_id, 'rank_math_primary_category', (string) $category );
		update_post_meta( $post_id, 'rank_math_canonical_url', 'https://example.org/elsewhere/' );
		update_post_meta( $post_id, 'rank_math_focus_keyword', 'water tomatoes' );
	}

	protected function assert_copy_settings( int $copy, int $category ): void {
		$this->assertSame( array( 'noindex', 'nofollow' ), get_post_meta( $copy, 'rank_math_robots', true ) );
		$this->assertSame( 'https://example.org/tomato.png', get_post_meta( $copy, 'rank_math_facebook_image', true ) );
		$this->assertSame( '17', get_post_meta( $copy, 'rank_math_facebook_image_id', true ) );
		$this->assertSame( (string) $category, (string) get_post_meta( $copy, 'rank_math_primary_category', true ) );
		$this->assertSame( '', get_post_meta( $copy, 'rank_math_canonical_url', true ) );
		$this->assertSame( '', get_post_meta( $copy, 'rank_math_focus_keyword', true ) );
	}

	protected function set_term_settings( WP_Term $term ): void {
		update_term_meta( (int) $term->term_id, 'rank_math_robots', array( 'noindex' ) );
		update_term_meta( (int) $term->term_id, 'rank_math_canonical_url', 'https://example.org/elsewhere/' );
	}

	protected function assert_term_settings( WP_Term $term ): void {
		$this->assertSame( array( 'noindex' ), get_term_meta( (int) $term->term_id, 'rank_math_robots', true ) );
		$this->assertSame( '', get_term_meta( (int) $term->term_id, 'rank_math_canonical_url', true ) );
	}
}
