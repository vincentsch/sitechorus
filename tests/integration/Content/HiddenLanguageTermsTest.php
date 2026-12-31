<?php
/**
 * What people who may not see hidden languages keep when they save a post.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Editor\PostTermBoxes;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Tests\Support\EditorScreensTestCase;
use SiteChorus\Tests\Support\PostTermsFixture;
use WP_REST_Request;

/**
 * An author has a post in French, which is hidden, with two French
 * categories and a French tag. English has a tag of the same name.
 */
final class HiddenLanguageTermsTest extends EditorScreensTestCase {

	use PostTermsFixture;

	private int $french;

	public function set_up(): void {
		parent::set_up();

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$terms  = array(
			'category' => array( $this->term( 'fr', 'Jardin', 'category' ), $this->term( 'fr', 'Outils', 'category' ) ),
			'post_tag' => array( $this->term( 'fr', 'Compost' ) ),
		);
		$this->term( 'en', 'Compost' );
		$this->french = $this->copy( $this->post( 'Making compost' ), 'fr' );
		wp_update_post(
			array(
				'ID'          => $this->french,
				'post_author' => $author,
			)
		);

		foreach ( $terms as $taxonomy => $ids ) {
			wp_set_object_terms( $this->french, $ids, $taxonomy );
		}

		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'edit_post', $this->french ) );
		$this->assertFalse( RequestContext::can_see_hidden() );
	}

	public function tear_down(): void {
		set_current_screen( 'front' );

		parent::tear_down();
	}

	/**
	 * The post has the terms it had.
	 */
	private function assert_terms_kept(): void {
		$this->assertSame( array( 'Jardin (fr)', 'Outils (fr)' ), $this->terms_of( $this->french, 'category' ) );
		$this->assertSame( array( 'Compost (fr)' ), $this->terms_of( $this->french ) );
	}

	/**
	 * Save the post as the block editor does.
	 *
	 * @param array<string,mixed> $changes What changed.
	 */
	private function save_in_block_editor( array $changes ): void {
		set_current_screen( 'front' );
		$request = new WP_REST_Request( 'PUT', '/wp/v2/posts/' . $this->french );
		$request->set_body_params( $changes );
		$answer = rest_do_request( $request );
		$this->assertSame( 200, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
	}

	public function test_the_block_editor_keeps_them(): void {
		$this->save_in_block_editor( array( 'title' => 'Faire du compost' ) );
		$this->assert_terms_kept();

		// The editor sends every term's ID when one is added.
		$garden = $this->term( 'en', 'Garden', 'category' );
		$this->save_in_block_editor(
			array(
				'categories' => array_merge( wp_get_object_terms( $this->french, 'category', array( 'fields' => 'ids' ) ), array( $garden ) ),
				'tags'       => wp_get_object_terms( $this->french, 'post_tag', array( 'fields' => 'ids' ) ),
			)
		);
		$this->assertSame( array( 'Garden (en)', 'Jardin (fr)', 'Outils (fr)' ), $this->terms_of( $this->french, 'category' ) );
		$this->assertSame( array( 'Compost (fr)' ), $this->terms_of( $this->french ) );
	}

	public function test_the_classic_editor_keeps_them(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		PostTermBoxes::register_hooks();
		set_current_screen( 'post' );
		$_POST    = array(
			'_wpnonce'      => wp_create_nonce( 'update-post_' . $this->french ),
			'post_ID'       => (string) $this->french,
			'post_type'     => 'post',
			'post_title'    => 'Faire du compost',
			'content'       => 'Le matin.',
			'post_category' => array_map( 'strval', wp_get_object_terms( $this->french, 'category', array( 'fields' => 'ids' ) ) ),
			'tax_input'     => array( 'post_tag' => 'Compost' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		do_action( 'admin_action_editpost' );
		edit_post();
		$this->assert_terms_kept();
	}

	public function test_quick_edit_keeps_them_and_adds_none(): void {
		PostTermBoxes::register_hooks();

		$this->assertStringContainsString( '<tr id="post-' . $this->french . '"', $this->quick_edit( $this->french, array( 'post_title' => 'Faire du compost' ) ) );
		$this->assert_terms_kept();
		$this->assertSame( array( 'Compost (en)', 'Compost (fr)' ), $this->all_terms() );

		// Taking a category off and typing a tag work as in the classic editor.
		$this->quick_edit(
			$this->french,
			array(
				'post_category' => array( '0', (string) get_term_by( 'name', 'Outils', 'category' )->term_id ),
				'tax_input'     => array( 'post_tag' => 'Compost, Semis' ),
			)
		);
		$this->assertSame( array( 'Outils (fr)' ), $this->terms_of( $this->french, 'category' ) );
		$this->assertSame( array( 'Compost (fr)', 'Semis (fr)' ), $this->terms_of( $this->french ) );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertTrue( RequestContext::hides_hidden_editions(), 'Other AJAX requests leave hidden languages out.' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
	}

	public function test_an_update_in_code_keeps_them(): void {
		set_current_screen( 'front' );
		wp_update_post(
			array(
				'ID'         => $this->french,
				'post_title' => 'Faire du compost',
			)
		);
		$this->assert_terms_kept();

		// Tags given by name: those the post has stay the same ones, any other is WordPress's lookup.
		wp_update_post(
			array(
				'ID'         => $this->french,
				'tags_input' => array( 'Compost', 'Semis' ),
			)
		);
		$this->assertSame( array( 'Compost (fr)', 'Semis (en)' ), $this->terms_of( $this->french ) );
		$this->assert_nothing_entered();

		// The same on a post everyone may see.
		$english = $this->post( 'Watering' );
		$author  = get_current_user_id();
		wp_set_current_user( $this->admin );
		wp_set_object_terms( $english, wp_get_object_terms( $this->french, 'post_tag', array( 'fields' => 'ids' ) ), 'post_tag' );
		wp_set_current_user( $author );
		wp_update_post(
			array(
				'ID'        => $english,
				'tax_input' => array( 'post_tag' => array( 'Semis', 'Compost' ) ),
			)
		);
		$this->assertSame( array( 'Compost (fr)', 'Semis (en)' ), $this->terms_of( $english ) );
	}
}
