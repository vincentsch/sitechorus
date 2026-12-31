<?php
/**
 * Categories and tags in the classic editor, quick edit and the post lists.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editor\PostList;
use SiteChorus\Editor\PostTermBoxes;
use SiteChorus\Tests\Support\EditorScreensTestCase;
use SiteChorus\Tests\Support\PostTermsFixture;
use WP_Post;
use WPDieException;

final class PostTermBoxesTest extends EditorScreensTestCase {

	use PostTermsFixture;

	private int $german;

	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
		PostTermBoxes::register_hooks();
		$this->german = $this->copy( $this->post( 'Watering tomatoes' ) );
		wp_set_object_terms( $this->german, array(), 'category' );
	}

	public function tear_down(): void {
		remove_all_filters( 'wp_doing_ajax' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		set_current_screen( 'front' );
		wp_dequeue_script( PostTermBoxes::SCRIPT );
		wp_deregister_script( PostTermBoxes::SCRIPT );
		unset( $GLOBALS['post'] );

		parent::tear_down();
	}

	/**
	 * What WordPress answers to an AJAX request.
	 *
	 * @param string               $action Action.
	 * @param array<string,string> $fields Fields.
	 * @return string
	 */
	private function ajax( string $action, array $fields ): string {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		PostTermBoxes::on_admin_init();
		add_action( 'wp_ajax_ajax-tag-search', 'wp_ajax_ajax_tag_search', 1, 0 );
		add_action( 'wp_ajax_get-tagcloud', 'wp_ajax_get_tagcloud', 1, 0 );

		$_GET     = $fields;
		$_POST    = $fields;
		$_REQUEST = $fields;
		set_current_screen( 'edit-post' );

		return $this->capture(
			static function () use ( $action ): void {
				// WordPress's answer sends headers, which the tests' output is too late for.
				$level   = error_reporting( error_reporting() & ~E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions, WordPress.PHP.DiscouragedPHPFunctions -- As WordPress's own tests of AJAX requests do.
				$running = $GLOBALS['wp_current_filter'];

				try {
					do_action( 'wp_ajax_' . $action );
				} catch ( WPDieException $end ) {
					echo esc_html( $end->getMessage() );
				} finally {
					error_reporting( $level ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Back to the tests' own.
					$GLOBALS['wp_current_filter'] = $running; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The exception that stands for the end of the request left the action running.

					// The first thing that happens once WordPress has answered.
					foreach ( $GLOBALS['wp_filter']['shutdown']->callbacks[ PHP_INT_MIN ] ?? array() as $callback ) {
						( $callback['function'] )();
					}
				}
			}
		);
	}

	public function test_the_classic_boxes_have_the_terms_of_the_posts_language(): void {
		$this->term( 'en', 'Garden', 'category' );
		$tools = $this->term( 'en', 'Tools', 'category' );
		$this->term( 'de', 'Garten', 'category' );
		wp_set_object_terms( $this->german, array( $tools ), 'category' );
		set_current_screen( 'post' );
		$draw = fn ( ?WP_Post $post ): string => $this->capture(
			static function () use ( $post ): void {
				do_action( 'edit_form_top', $post );
				post_categories_meta_box(
					$post,
					array(
						'id'    => 'categorydiv',
						'title' => 'Categories',
						'args'  => array( 'taxonomy' => 'category' ),
					)
				);
				do_action( 'dbx_post_sidebar', $post );
			}
		);

		$box = $draw( get_post( $this->german ) );
		$this->assertSame( 2, preg_match_all( '/value="(\d+)" type="checkbox" name="post_category\[\]"/', $box, $offered ) );
		$this->assertSame( array( 'Garten (de)', 'Tools (en)' ), $this->named( array_map( 'intval', $offered[1] ) ) );
		$this->assertStringContainsString( "checked='checked' /> Tools</label>", $box, 'The English one it has can be taken off.' );
		$this->assertStringContainsString( 'Garten</option>', $box, 'The parent of a new category.' );
		$this->assertStringNotContainsString( 'Garden', $box );
		$this->assertStringNotContainsString( 'Uncategorized', $box );
		$this->assert_nothing_entered();

		$this->assertStringNotContainsString( 'Garten', $draw( get_post( $this->post( 'Mulching' ) ) ) );
	}

	public function test_what_the_boxes_load_is_in_the_posts_language(): void {
		$tomato = $this->term( 'en', 'Tomato' );
		$tomate = $this->term( 'de', 'Tomate' );
		wp_set_object_terms( $this->german, array( $tomate ), 'post_tag' );
		wp_set_object_terms( $this->post( 'Watering' ), array( $tomato ), 'post_tag' );
		$search = array(
			'tax' => 'post_tag',
			'q'   => 'toma',
		);
		$post   = array( 'sitechorus_post' => (string) $this->german );

		$this->assertSame( "Tomate\nTomato", $this->ajax( 'ajax-tag-search', $search ) );
		$this->assertSame( 'Tomate', $this->ajax( 'ajax-tag-search', $search + $post ) );
		$this->assert_nothing_entered();
		$this->assertStringNotContainsString( 'Tomato', $this->ajax( 'get-tagcloud', $search + $post ) );
		$this->assertStringContainsString( 'Tomate', $this->ajax( 'get-tagcloud', $search + $post ) );

		// Quick edit is about to make it an English post.
		$this->assertSame( 'Tomato', $this->ajax( 'ajax-tag-search', $search + $post + array( PostList::FILTER => 'en' ) ) );

		// Someone who may not edit the post gets the answer without it.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertSame( "Tomate\nTomato", $this->ajax( 'ajax-tag-search', $search + $post ) );
	}

	public function test_a_category_added_in_the_box_gets_the_posts_language(): void {
		$this->term( 'en', 'Balkon', 'category' );
		$answer = $this->ajax(
			'add-category',
			array(
				'action'                   => 'add-category',
				'newcategory'              => 'Balkon',
				'_ajax_nonce-add-category' => wp_create_nonce( 'add-category' ),
				'sitechorus_post'          => (string) $this->german,
			)
		);

		$this->assertStringContainsString( 'Balkon', $answer );
		$this->assertSame( array( 'Balkon (de)', 'Balkon (en)', 'Uncategorized (en)' ), $this->all_terms( 'category' ) );
	}

	/**
	 * The fields of a post's form with its tags typed in.
	 *
	 * @param string $tags Tags.
	 * @return array<string,mixed>
	 */
	private function form( string $tags ): array {
		return array(
			'post_ID'    => (string) $this->german,
			'post_type'  => 'post',
			'post_title' => 'Tomaten giessen',
			'content'    => 'Morgens.',
			'tax_input'  => array( 'post_tag' => $tags ),
		);
	}

	public function test_tags_typed_in_the_classic_editor_are_in_the_posts_language(): void {
		$this->term( 'en', 'News' );
		$sale = $this->term( 'en', 'Sale' );
		$this->term( 'de', 'Sale' );
		wp_set_object_terms( $this->german, array( $sale ), 'post_tag' );

		$_POST    = array( '_wpnonce' => wp_create_nonce( 'update-post_' . $this->german ) ) + $this->form( 'Sale, News, Beete' );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		do_action( 'admin_action_editpost' );
		edit_post();

		$this->assertSame( array( 'Beete (de)', 'News (de)', 'Sale (en)' ), $this->terms_of( $this->german ) );
		$this->assert_nothing_entered();
	}

	public function test_tags_typed_in_quick_edit_follow_the_language_chosen_there(): void {
		$this->term( 'en', 'News' );
		add_action( 'save_post', array( PostList::class, 'save_quick_edit' ), 20, 2 );
		$save = function ( array $fields ): void {
			$_POST    = $fields + array(
				'action'       => 'inline-save',
				'_inline_edit' => wp_create_nonce( 'inlineeditnonce' ),
			);
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
			add_filter( 'wp_doing_ajax', '__return_true' );
			do_action( 'wp_ajax_inline-save' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress's action.
			edit_post();
			$this->assert_nothing_entered();
		};

		$save( $this->form( 'News' ) );
		$this->assertSame( array( 'News (de)' ), $this->terms_of( $this->german ) );

		$single = $this->post( 'Mulching' );
		$save(
			array(
				'post_ID'             => (string) $single,
				PostList::FILTER      => 'de',
				PostList::QUICK_NONCE => wp_create_nonce( PostList::QUICK_NONCE ),
			) + $this->form( 'News, Mulch' )
		);
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $single ) ) );
		$this->assertSame( array( 'Mulch (de)', 'News (de)' ), $this->terms_of( $single ) );
	}

	public function test_tags_typed_in_quick_edit_keep_the_language_when_its_change_is_refused(): void {
		PostList::register_hooks();
		$fields = array(
			'tax_input'           => array( 'post_tag' => 'Mulch' ),
			PostList::QUICK_NONCE => wp_create_nonce( PostList::QUICK_NONCE ),
		);

		// A linked post keeps its language.
		$this->assertStringContainsString( 'Unlink it first.', $this->quick_edit( $this->german, array( PostList::FILTER => 'fr' ) + $fields ) );
		$this->assertSame( array( 'Mulch (de)' ), $this->terms_of( $this->german ) );

		// The address is taken in the chosen language.
		$single = $this->post( 'Mulching' );
		$taken  = EditionContext::creating_in( 'de', fn (): int => $this->post( 'Mulching' ) );
		$this->assertSame( get_post( $taken )->post_name, get_post( $single )->post_name );
		$this->assertStringNotContainsString( '<tr', $this->quick_edit( $single, array( PostList::FILTER => 'de' ) + $fields ) );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $single ) ) );
		$this->assertSame( array( 'Mulch (en)' ), $this->terms_of( $single ) );

		// Without the field's own nonce it chooses nothing.
		$this->quick_edit( $single, array( 'tax_input' => array( 'post_tag' => 'Beds' ) ) + array( PostList::FILTER => 'fr' ) );
		$this->assertSame( array( 'Beds (en)' ), $this->terms_of( $single ) );
		$this->assertSame( array( 'Beds (en)', 'Mulch (de)', 'Mulch (en)' ), $this->all_terms() );
	}

	/**
	 * The configuration printed with the script, or null when it is not loaded.
	 *
	 * @return array<string,mixed>|null
	 */
	private function printed(): ?array {
		wp_dequeue_script( PostTermBoxes::SCRIPT );
		wp_deregister_script( PostTermBoxes::SCRIPT );
		PostTermBoxes::enqueue();

		if ( ! wp_script_is( PostTermBoxes::SCRIPT ) ) {
			return null;
		}

		$script = implode( "\n", array_filter( (array) wp_scripts()->get_data( PostTermBoxes::SCRIPT, 'before' ), 'is_string' ) );

		return json_decode( substr( $script, strlen( 'window.sitechorusPostTerms = ' ), -1 ), true );
	}

	public function test_the_script_knows_the_post_or_the_languages_of_a_lists_terms(): void {
		$garten = $this->term( 'de', 'Garten', 'category' );
		$this->term( 'en', 'Garden', 'category' );
		$jardin = $this->term( 'fr', 'Jardin', 'category' );
		$this->term( 'de', 'Tomate' );

		// WordPress prints no list of these on the post list, however many there are.
		register_taxonomy(
			'place',
			'post',
			array(
				'hierarchical'       => true,
				'show_in_quick_edit' => false,
			)
		);
		$this->term( 'de', 'Berlin', 'place' );

		set_current_screen( 'edit-post' );
		$this->assertSame(
			array(
				'taxonomies' => array( 'category', 'post_tag', 'place' ),
				'main'       => 'en',
				'terms'      => array(
					'de' => array( $garten ),
					'fr' => array( $jardin ),
				),
			),
			$this->printed()
		);
		add_filter( 'quick_edit_show_taxonomy', '__return_false' );
		$this->assertSame( array(), $this->printed()['terms'] );
		unregister_taxonomy( 'place' );

		set_current_screen( 'post' );
		get_current_screen()->is_block_editor( false );
		$GLOBALS['post'] = get_post( $this->german ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The post the classic editor edits.
		$this->assertSame(
			array(
				'taxonomies' => array( 'category', 'post_tag' ),
				'post'       => $this->german,
			),
			$this->printed()
		);

		get_current_screen()->is_block_editor( true );
		$this->assertNull( $this->printed(), 'The block editor has its own script.' );
		get_current_screen()->is_block_editor( false );

		set_current_screen( 'edit-page' );
		$this->assertNull( $this->printed(), 'Pages have no categories or tags.' );
	}
}
