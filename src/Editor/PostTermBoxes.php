<?php
/**
 * The terms of a post's own language in WordPress's classic screens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostTermNames;
use SiteChorus\Content\PostTerms;
use SiteChorus\CoreRest\PostTermRequests;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_Screen;

/**
 * In the classic editor, quick edit and bulk edit, categories and tags are
 * offered, made and looked up by name in the post's language
 * (`Content\PostTerms`):
 *
 * - the classic editor's boxes are drawn between `edit_form_top` and
 *   `dbx_post_sidebar`, so the post is entered in between;
 * - what the boxes and the tag fields load and add afterwards comes through
 *   WordPress's own AJAX actions, which do not know the post. The
 *   `post-terms` script adds its ID to them;
 * - saving the classic editor's form and quick edit enters the post before
 *   WordPress looks the typed names up. Bulk edit saves each post through
 *   `wp_update_post()`, where `PostTermNames` does;
 * - the post list prints one set of category lists for every row, so the
 *   script shows those of the post's language, or of the language all posts
 *   of a bulk edit share, and those already checked.
 */
final class PostTermBoxes {

	/**
	 * Handle of the script.
	 */
	public const SCRIPT = 'sitechorus-post-terms';

	/**
	 * What leaves the post of the form being drawn, or null.
	 *
	 * @var int|null
	 */
	private static ?int $form = null;

	/**
	 * Register hooks. WordPress's own AJAX callbacks run at priority 1, those
	 * that add a term at 10.
	 */
	public static function register_hooks(): void {
		add_action( 'edit_form_top', array( self::class, 'enter_form' ), 1, 1 );
		add_action( 'dbx_post_sidebar', array( self::class, 'leave_form' ), PHP_INT_MAX, 0 );
		add_action( 'admin_action_editpost', array( self::class, 'save_form' ), 10, 0 );
		add_action( 'wp_ajax_inline-save', array( self::class, 'save_quick_edit' ), 0, 0 );
		add_action( 'wp_ajax_ajax-tag-search', array( self::class, 'enter_request' ), 0, 0 );
		add_action( 'wp_ajax_get-tagcloud', array( self::class, 'enter_request' ), 0, 0 );
		add_action( 'admin_init', array( self::class, 'on_admin_init' ), 10, 0 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 10, 0 );
	}

	/**
	 * "Add new category" has an AJAX action per taxonomy.
	 */
	public static function on_admin_init(): void {
		if ( ! wp_doing_ajax() ) {
			return;
		}

		foreach ( get_taxonomies( array( 'hierarchical' => true ) ) as $taxonomy ) {
			add_action( 'wp_ajax_add-' . $taxonomy, array( self::class, 'enter_request' ), 0, 0 );
		}
	}

	/**
	 * The classic editor's form starts.
	 *
	 * @param mixed $post Post.
	 */
	public static function enter_form( mixed $post ): void {
		$edition = $post instanceof WP_Post ? PostTerms::edition_for( $post ) : null;

		if ( null !== $edition ) {
			self::$form = PostTerms::enter( $post->ID, PostTerms::taxonomies( $post->post_type ), $edition );
		}
	}

	/**
	 * The classic editor's boxes are drawn.
	 */
	public static function leave_form(): void {
		if ( null !== self::$form ) {
			EditionContext::leave_creating( self::$form );
			self::$form = null;
		}
	}

	/**
	 * The classic editor's form is about to be saved.
	 */
	public static function save_form(): void {
		$post = self::post_from( 'post_ID' );

		if ( null !== $post && isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'update-post_' . $post->ID ) ) {
			PostTermNames::expect( $post, PostTerms::edition_for( $post ) );
		}
	}

	/**
	 * Quick edit is about to be saved. When it also changes the post's
	 * language, its tags are meant in the new one. A change that will be
	 * refused (`PostList::save_quick_edit()`) makes no tags in it.
	 */
	public static function save_quick_edit(): void {
		$post = self::post_from( 'post_ID' );

		if ( null !== $post && isset( $_POST['_inline_edit'] ) && false !== wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_inline_edit'] ) ), 'inlineeditnonce' ) ) {
			$edition = PostTerms::edition_for( $post );
			$chosen  = null === $edition ? null : PostList::chosen_language( $post->ID );

			PostTermNames::expect( $post, null !== $chosen && self::may_change( $post, $chosen ) ? $chosen : $edition );
		}
	}

	/**
	 * An AJAX request lists terms or adds one, for the post it names if it
	 * names one the user may edit. WordPress ends the request as soon as it
	 * has answered, so what other code does afterwards is not for the post.
	 */
	public static function enter_request(): void {
		$post    = self::post_from( PostTermRequests::PARAMETER );
		$edition = null === $post ? null : self::suggested_edition( $post );

		if ( null !== $post && null !== $edition ) {
			$entry = PostTerms::enter( $post->ID, PostTerms::taxonomies( $post->post_type ), $edition );

			add_action(
				'shutdown',
				static function () use ( $entry ): void {
					EditionContext::leave_creating( $entry );
				},
				PHP_INT_MIN,
				0
			);
		}
	}

	/**
	 * On the classic editor and the post lists, load the script that names
	 * the post in WordPress's requests.
	 */
	public static function enqueue(): void {
		$screen = get_current_screen();
		$config = $screen instanceof WP_Screen ? self::config( $screen ) : null;

		if ( null === $config ) {
			return;
		}

		$asset_file = SITECHORUS_DIR . '/assets/build/post-terms.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();
		$asset      = is_array( $asset ) ? $asset : array();

		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/build/post-terms.js', SITECHORUS_FILE ),
			array_merge( is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array(), array( 'edit' === $screen->base ? 'inline-edit-post' : 'jquery' ) ),
			is_string( $asset['version'] ?? null ) ? $asset['version'] : SITECHORUS_VERSION,
			array( 'in_footer' => true )
		);
		wp_add_inline_script( self::SCRIPT, 'window.sitechorusPostTerms = ' . (string) wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * What the script needs to know: the post on its own screen, and on a
	 * post list which of the listed terms are not in the main language.
	 *
	 * @param WP_Screen $screen Screen.
	 * @return array{taxonomies:list<string>,post?:int,main?:string,terms?:object}|null Null on other screens and where nothing is limited.
	 */
	private static function config( WP_Screen $screen ): ?array {
		$taxonomies = PostTerms::taxonomies( $screen->post_type );

		if ( array() === $taxonomies || ! PostTerms::applies_to( $screen->post_type ) ) {
			return null;
		}

		if ( 'post' === $screen->base && ! $screen->is_block_editor() ) {
			$post = get_post();

			return $post instanceof WP_Post && null !== PostTerms::edition_for( $post ) ? array(
				'taxonomies' => $taxonomies,
				'post'       => $post->ID,
			) : null;
		}

		if ( 'edit' !== $screen->base ) {
			return null;
		}

		$main = ( new EditionRegistry() )->main()->id;

		return array(
			'taxonomies' => $taxonomies,
			'main'       => $main,
			'terms'      => (object) ( new IndexTable() )->terms_by_edition( self::checklists( $taxonomies, $screen->post_type ), $main ),
		);
	}

	/**
	 * The taxonomies for which a post list prints a list of all terms, for
	 * quick edit and bulk edit, by the rule WordPress prints them by.
	 *
	 * @param string[] $taxonomies Taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @param string   $post_type  Post type of the list.
	 * @return list<string>
	 */
	private static function checklists( array $taxonomies, string $post_type ): array {
		$printed = array();

		foreach ( $taxonomies as $name ) {
			$taxonomy = get_taxonomy( $name );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, asked as WordPress does.
			if ( false !== $taxonomy && $taxonomy->hierarchical && apply_filters( 'quick_edit_show_taxonomy', $taxonomy->show_in_quick_edit, $name, $post_type ) ) {
				$printed[] = $name;
			}
		}

		return $printed;
	}

	/**
	 * Whether quick edit's change of language will be made: the post is not
	 * linked and its address is free in that language.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $edition The chosen language.
	 * @return bool
	 */
	private static function may_change( WP_Post $post, string $edition ): bool {
		try {
			( new EditionAssignments() )->change_unlinked( Actor::current(), ObjectRef::post( $post->ID ), $edition, true );
		} catch ( ServiceError $refusal ) {
			unset( $refusal );

			return false;
		}

		return true;
	}

	/**
	 * The language terms are suggested in: the one chosen in the open quick
	 * edit form, when the user may choose one; the post's own otherwise.
	 *
	 * @param WP_Post $post Post.
	 * @return string|null
	 */
	private static function suggested_edition( WP_Post $post ): ?string {
		$edition = PostTerms::edition_for( $post );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only which language's terms are suggested; WordPress checks its own nonce before it adds one.
		$chosen = isset( $_REQUEST[ PostList::FILTER ] ) ? sanitize_key( wp_unslash( $_REQUEST[ PostList::FILTER ] ) ) : '';

		return null !== $edition && current_user_can( Capabilities::TRANSLATE ) && ( new EditionRegistry() )->has( $chosen ) ? $chosen : $edition;
	}

	/**
	 * The post a request names, when the user may edit it.
	 *
	 * @param string $field Field with its ID.
	 * @return WP_Post|null
	 */
	private static function post_from( string $field ): ?WP_Post {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only which post is meant; the forms that change something check their own nonce.
		$post = isset( $_REQUEST[ $field ] ) ? get_post( absint( wp_unslash( $_REQUEST[ $field ] ) ) ) : null;

		return $post instanceof WP_Post && current_user_can( 'edit_post', $post->ID ) ? $post : null;
	}
}
