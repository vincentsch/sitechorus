<?php
/**
 * Shared setup for SiteChorus on WordPress's own screens.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\PostCopier;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Security\Actor;
use WPDieException;

/**
 * An administrator at the screen, German and hidden French, posts and the
 * forms' requests, with redirects ending the request as `exit` would.
 */
abstract class EditorScreensTestCase extends EditionsTestCase {

	protected int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->set_permalink_structure( '/%postname%/' );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		ListColumns::forget();
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ), 10, 1 );
	}

	public function tear_down(): void {
		remove_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ), 10 );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		ListColumns::forget();

		parent::tear_down();
	}

	/**
	 * End the request at its redirect.
	 *
	 * @param mixed $location Target.
	 * @return never
	 * @throws RedirectSent Always.
	 */
	public function stop_at_redirect( $location ) {
		throw new RedirectSent( (string) $location );
	}

	/**
	 * A published post.
	 *
	 * @param string $title Title.
	 * @param array  $args  More fields.
	 * @phpstan-param array<string,mixed> $args
	 * @return int
	 */
	protected function post( string $title, array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_author'  => $this->admin,
				'post_content' => '<!-- wp:paragraph --><p>' . $title . ' in the garden.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Water in the morning.</p><!-- /wp:paragraph -->',
			)
		);
	}

	/**
	 * A tracked copy in a language.
	 *
	 * @param int    $source  Source post.
	 * @param string $edition Language.
	 * @param string $status  `publish` or `draft`.
	 * @return int
	 */
	protected function copy( int $source, string $edition = 'de', string $status = 'publish' ): int {
		return (int) ( new PostCopier() )->copy( Actor::system(), $source, $edition, $status )['post_id'];
	}

	/**
	 * Post a form of `EditorForms` (or another admin-post handler) as the
	 * browser would, with its nonce, and return where it redirected.
	 *
	 * @param callable             $handler The admin-post handler.
	 * @param string               $action  Admin-post action.
	 * @param string               $kind    `post` or `term`.
	 * @param int                  $id      Object ID.
	 * @param array<string,mixed>  $fields  More fields, as posted: text, or a list where a form posts a field twice or with `[]`.
	 * @return string
	 */
	protected function submit( callable $handler, string $action, string $kind, int $id, array $fields = array() ): string {
		$_POST    = $fields + array(
			'action'                 => $action,
			'kind'                   => $kind,
			'id'                     => (string) $id,
			'back'                   => admin_url( 'post.php?post=' . $id . '&action=edit' ),
			EditorForms::NONCE_FIELD => wp_create_nonce( EditorForms::nonce_action( $action, $kind, $id ) ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		try {
			$handler();
		} catch ( RedirectSent $sent ) {
			return $sent->getMessage();
		}

		$this->fail( 'The handler did not redirect.' );
	}

	/**
	 * Save quick edit as the browser does, through WordPress's own handler.
	 * The form holds what the list's row says about the post.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $changes Fields changed in the form, or added to it.
	 * @return string The row again, or the error quick edit shows.
	 */
	protected function quick_edit( int $post_id, array $changes = array() ): string {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

		$post = get_post( $post_id );
		$form = array(
			'action'         => 'inline-save',
			'_inline_edit'   => wp_create_nonce( 'inlineeditnonce' ),
			'post_ID'        => (string) $post_id,
			'post_type'      => $post->post_type,
			'screen'         => 'edit-' . $post->post_type,
			'post_view'      => 'list',
			'post_title'     => $post->post_title,
			'post_name'      => $post->post_name,
			'post_author'    => $post->post_author,
			'_status'        => $post->post_status,
			'comment_status' => $post->comment_status,
			'ping_status'    => $post->ping_status,
		);

		set_current_screen( $form['screen'] );

		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy->show_in_quick_edit ) {
				continue;
			} elseif ( ! $taxonomy->hierarchical ) {
				$form['tax_input'][ $taxonomy->name ] = str_replace( ',', ', ', (string) get_terms_to_edit( $post_id, $taxonomy->name ) );
			} elseif ( 'category' === $taxonomy->name ) {
				$form['post_category'] = array_merge( array( '0' ), array_map( 'strval', wp_list_pluck( wp_get_object_terms( $post_id, 'category' ), 'term_id' ) ) );
			}
		}

		return $this->answer_to( 'inline-save', 'wp_ajax_inline_save', $changes + $form );
	}

	/**
	 * Post a form to one of WordPress's own AJAX handlers, as the browser does.
	 *
	 * @param string               $action  AJAX action.
	 * @param callable             $handler WordPress's handler, a function of `ajax-actions.php`.
	 * @param array<string,mixed>  $form    Fields.
	 * @return string The answer.
	 */
	protected function answer_to( string $action, callable $handler, array $form ): string {
		$_POST    = wp_slash( $form );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		add_filter( 'wp_doing_ajax', '__return_true' );
		// WordPress ends AJAX requests in wp_die(); the test needs its exception instead.
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		add_action( 'wp_ajax_' . $action, $handler, 1, 0 );
		$running = $GLOBALS['wp_current_filter'];
		// Answers in XML send a header, long after the test run's first output.
		$reported = error_reporting( error_reporting() & ~E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- As WordPress's own AJAX tests do.

		try {
			return $this->capture(
				static function () use ( $action ): void {
					try {
						do_action( 'wp_ajax_' . $action ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WordPress's action.
					} catch ( WPDieException $end ) {
						echo esc_html( $end->getMessage() );
					}
				}
			);
		} finally {
			// The exception left the action in the middle, where a request would have ended.
			$GLOBALS['wp_current_filter'] = $running; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Ends the request.
			error_reporting( $reported ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Back to what it was.
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		}
	}

	/**
	 * The notice kept for the next screen.
	 *
	 * @return string
	 */
	protected function notice(): string {
		ob_start();
		EditorForms::render_notice();

		return trim( html_entity_decode( wp_strip_all_tags( (string) ob_get_clean() ), ENT_QUOTES ) );
	}

	/**
	 * Output of a callback.
	 *
	 * @param callable $render Callback.
	 * @return string
	 */
	protected function capture( callable $render ): string {
		ob_start();

		try {
			$render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Visible text of HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	protected function text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) ) );
	}
}
