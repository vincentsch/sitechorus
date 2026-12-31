<?php
/**
 * The forms of the classic editor box and the term screens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TermCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;

/**
 * The classic editor box and the term screens sit inside WordPress's own
 * forms, which cannot hold another form. Their controls belong to forms
 * printed at the end of the page instead (the HTML `form` attribute), so
 * they post through `admin-post.php` without JavaScript and leave the
 * post's or term's own form alone.
 *
 * Each handler checks its nonce and the capability before it reads any
 * input, calls the service the API calls (`PATCH /content/{kind}/{id}`,
 * `POST /groups`, `DELETE /groups/…`, `POST /content/term/{id}/translations`,
 * `POST /content/post/{id}/market-page`, `POST /content/post/{id}/role`,
 * `PUT /content/post/{id}/equivalents`) and goes back with a notice that
 * leads with the outcome.
 */
final class EditorForms {

	public const SET_LANGUAGE = 'sitechorus_set_language';
	public const LINK         = 'sitechorus_link';
	public const UNLINK       = 'sitechorus_unlink';
	public const ADD_TERM     = 'sitechorus_add_term_version';
	public const MARKET_PAGE  = 'sitechorus_market_page';
	public const SET_ROLE     = 'sitechorus_set_role';
	public const EQUIVALENT   = 'sitechorus_equivalent';

	/**
	 * The role field's value that ends "Only in …", as for `wp sitechorus
	 * set-role`.
	 */
	public const NO_ROLE = 'none';

	/**
	 * Name of the nonce field.
	 */
	public const NONCE_FIELD = 'sitechorus_nonce';

	/**
	 * User meta holding the notice for the next screen.
	 */
	public const NOTICE_META = '_sitechorus_editor_notice';

	/**
	 * Forms to print at the end of the page, by ID.
	 *
	 * @var array<string,array{action:string,fields:array<string,string>}>
	 */
	private static array $forms = array();

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'admin_post_' . self::SET_LANGUAGE, array( self::class, 'handle_set_language' ), 10, 0 );
		add_action( 'admin_post_' . self::LINK, array( self::class, 'handle_link' ), 10, 0 );
		add_action( 'admin_post_' . self::UNLINK, array( self::class, 'handle_unlink' ), 10, 0 );
		add_action( 'admin_post_' . self::ADD_TERM, array( self::class, 'handle_add_term' ), 10, 0 );
		add_action( 'admin_post_' . self::MARKET_PAGE, array( self::class, 'handle_market_page' ), 10, 0 );
		add_action( 'admin_post_' . self::SET_ROLE, array( self::class, 'handle_set_role' ), 10, 0 );
		add_action( 'admin_post_' . self::EQUIVALENT, array( self::class, 'handle_equivalent' ), 10, 0 );
		add_action( 'admin_footer', array( self::class, 'print_forms' ), 10, 0 );
	}

	/**
	 * A form printed at the end of the page, for controls inside another
	 * form. Returns its ID for their `form` attribute.
	 *
	 * @param string    $action Admin-post action.
	 * @param ObjectRef $ref    The post or term it changes.
	 * @param string    $back   Where to go afterwards.
	 * @param string    $suffix Tells apart several forms of one action and object, such as one per language.
	 * @return string
	 */
	public static function form( string $action, ObjectRef $ref, string $back, string $suffix = '' ): string {
		$id = 'sitechorus-form-' . str_replace( '_', '-', substr( $action, strlen( 'sitechorus_' ) ) ) . '-' . $ref->kind . '-' . $ref->id . ( '' === $suffix ? '' : '-' . sanitize_key( $suffix ) );

		self::$forms[ $id ] = array(
			'action' => $action,
			'fields' => array(
				'kind' => $ref->kind,
				'id'   => (string) $ref->id,
				'back' => $back,
			),
		);

		return $id;
	}

	/**
	 * Print the forms collected for this page.
	 */
	public static function print_forms(): void {
		foreach ( self::$forms as $id => $form ) {
			echo '<form id="' . esc_attr( $id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" hidden>';
			echo '<input type="hidden" name="action" value="' . esc_attr( $form['action'] ) . '" />';
			wp_nonce_field( self::nonce_action( $form['action'], $form['fields']['kind'], (int) $form['fields']['id'] ), self::NONCE_FIELD, false );

			foreach ( $form['fields'] as $name => $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
			}

			echo '</form>';
		}

		self::$forms = array();
	}

	/**
	 * The nonce action of a form for one object.
	 *
	 * @param string $action Admin-post action.
	 * @param string $kind   `post` or `term`.
	 * @param int    $id     Object ID.
	 * @return string
	 */
	public static function nonce_action( string $action, string $kind, int $id ): string {
		return $action . '|' . $kind . '|' . $id;
	}

	/**
	 * "Change" the language of an object that is not linked.
	 */
	public static function handle_set_language(): void {
		$input   = self::input( self::SET_LANGUAGE, array( 'edition' => 'key' ) );
		$ref     = $input['ref'];
		$edition = (string) $input['fields']['edition'];

		self::finish(
			$input['back'],
			static function () use ( $ref, $edition ): string {
				$report = ( new EditionAssignments() )->change_unlinked( Actor::current(), $ref, $edition );
				$name   = ( new EditionRegistry() )->find( (string) $report['to'] )->name ?? (string) $report['to'];

				return $report['changed']
					/* translators: %s: Language name. */
					? sprintf( __( 'Changed the language to %s.', 'sitechorus' ), $name )
					/* translators: %s: Language name. */
					: sprintf( __( 'The language stays %s.', 'sitechorus' ), $name );
			}
		);
	}

	/**
	 * "Link to an existing page" or "Link an existing category".
	 */
	public static function handle_link(): void {
		$input = self::input( self::LINK, array( 'with' => 'id' ) );
		$ref   = $input['ref'];
		$with  = (int) $input['fields']['with'];

		self::finish(
			$input['back'],
			static function () use ( $ref, $with ): string {
				if ( $with < 1 ) {
					$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Choose what to link first.', 'sitechorus' ), array( 'field' => 'with' ) );
					throw $refusal;
				}

				( new TranslationGroups() )->link(
					Actor::current(),
					$ref->kind,
					array(
						array( 'id' => $ref->id ),
						array( 'id' => $with ),
					)
				);

				return ObjectRef::TERM === $ref->kind
					? __( 'Linked. The two are now translations of each other.', 'sitechorus' )
					: __( 'Linked. The two pages are now translations of each other.', 'sitechorus' );
			}
		);
	}

	/**
	 * "Unlink" after its confirmation.
	 */
	public static function handle_unlink(): void {
		$input = self::input( self::UNLINK );
		$ref   = $input['ref'];

		self::finish(
			$input['back'],
			static function () use ( $ref ): string {
				( new TranslationGroups() )->unlink( Actor::current(), $ref );

				return __( 'Unlinked. Both stay as they are; they are no longer versions of each other.', 'sitechorus' );
			}
		);
	}

	/**
	 * "Add the English version" of a term: a linked copy with the same
	 * name, then its edit screen.
	 */
	public static function handle_add_term(): void {
		$input   = self::input( self::ADD_TERM, array( 'edition' => 'key' ) );
		$ref     = $input['ref'];
		$edition = (string) $input['fields']['edition'];

		try {
			$report = ( new TermCopier() )->copy( Actor::current(), $ref->id, $edition );
		} catch ( ServiceError $error ) {
			self::flash( 'error', $error->getMessage() );
			self::go_back( $input['back'] );
		}

		$name = ( new EditionRegistry() )->find( $edition )->name ?? $edition;

		/* translators: %s: Language name. */
		self::flash( 'success', sprintf( __( 'Added the %s version. Translate its name and description here.', 'sitechorus' ), $name ) );
		self::redirect( admin_url( 'term.php?taxonomy=' . rawurlencode( (string) $report['taxonomy'] ) . '&tag_ID=' . (int) $report['term_id'] ) );
	}

	/**
	 * "Leave out of German (Austria)" or "Show in German (Austria)" for the
	 * group's original, as `POST /content/post/{id}/market-page` does. The
	 * notice leads with the outcome, then says what visitors get.
	 */
	public static function handle_market_page(): void {
		$input   = self::input(
			self::MARKET_PAGE,
			array(
				'edition' => 'key',
				'shown'   => 'key',
			)
		);
		$ref     = $input['ref'];
		$edition = (string) $input['fields']['edition'];
		$shown   = '1' === $input['fields']['shown'];

		self::finish(
			$input['back'],
			static function () use ( $ref, $edition, $shown ): string {
				$report = ( new MarketPages() )->set_shown( Actor::current(), $ref, $edition, $shown );
				$name   = ( new EditionRegistry() )->find( $report['edition'] )->name ?? $report['edition'];
				$title  = ClassicBox::title( $ref->id );
				$lead   = match ( true ) {
					/* translators: 1: Language name, 2: Title. */
					$shown && $report['changed'] => sprintf( __( '%1$s shows "%2$s" again.', 'sitechorus' ), $name, $title ),
					/* translators: 1: Language name, 2: Title. */
					$shown => sprintf( __( '%1$s already shows "%2$s".', 'sitechorus' ), $name, $title ),
					/* translators: 1: Title, 2: Language name. */
					$report['changed'] => sprintf( __( 'Left "%1$s" out of %2$s.', 'sitechorus' ), $title, $name ),
					/* translators: 1: Title, 2: Language name. */
					default => sprintf( __( '"%1$s" is already left out of %2$s.', 'sitechorus' ), $title, $name ),
				};

				return trim( $lead . ' ' . implode( ' ', $report['summary'] ) );
			}
		);
	}

	/**
	 * "Make it an adapted version", "Keep only in German (Austria)" and
	 * their ways back, as `POST /content/post/{id}/role` does. The notice
	 * is the answer's sentences.
	 */
	public static function handle_set_role(): void {
		$input = self::input( self::SET_ROLE, array( 'role' => 'key' ) );
		$ref   = $input['ref'];
		$role  = (string) $input['fields']['role'];

		self::finish(
			$input['back'],
			static function () use ( $ref, $role ): string {
				$report = ( new PostRoles() )->set( Actor::current(), $ref, self::NO_ROLE === $role ? null : $role );

				return implode( ' ', $report['summary'] );
			}
		);
	}

	/**
	 * "Use this page" or "Remove" for the equivalent in one language, as
	 * `PUT /content/post/{id}/equivalents` does. The notice is the answer's
	 * sentences.
	 */
	public static function handle_equivalent(): void {
		$input   = self::input(
			self::EQUIVALENT,
			array(
				'edition' => 'key',
				'page_id' => 'id',
				'remove'  => 'flag',
			)
		);
		$ref     = $input['ref'];
		$edition = (string) $input['fields']['edition'];
		$page    = (int) $input['fields']['page_id'];
		$remove  = true === $input['fields']['remove'];

		self::finish(
			$input['back'],
			static function () use ( $ref, $edition, $page, $remove ): string {
				if ( ! $remove && $page < 1 ) {
					$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Choose a page first.', 'sitechorus' ), array( 'field' => 'page_id' ) );
					throw $refusal;
				}

				$report = ( new Equivalents() )->set( Actor::current(), $ref, array( $edition => $remove ? null : $page ) );

				return implode( ' ', $report['summary'] );
			}
		);
	}

	/**
	 * A form's input, read in one place: the object it names, which its
	 * nonce is for, then the nonce and the capability, and only then its
	 * other fields and the address to go back to.
	 *
	 * @param string               $action Admin-post action.
	 * @param array<string,string> $fields The form's other fields, each with how it is read: `key` (`sanitize_key()`), `id` (`absint()`) or `flag` (whether it was sent).
	 * @return array{ref:ObjectRef,back:string,fields:array<string,string|int|bool>}
	 */
	private static function input( string $action, array $fields = array() ): array {
		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;

		check_admin_referer( self::nonce_action( $action, $kind, $id ), self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to translate on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		if ( ! in_array( $kind, ObjectRef::KINDS, true ) || $id < 1 ) {
			wp_die( esc_html__( 'This form names no post or term.', 'sitechorus' ), '', array( 'response' => 400 ) );
		}

		$values = array();

		foreach ( $fields as $name => $type ) {
			$values[ $name ] = match ( $type ) {
				'id'    => isset( $_POST[ $name ] ) ? absint( wp_unslash( $_POST[ $name ] ) ) : 0,
				'flag'  => isset( $_POST[ $name ] ),
				default => isset( $_POST[ $name ] ) ? sanitize_key( wp_unslash( $_POST[ $name ] ) ) : '',
			};
		}

		return array(
			'ref'    => new ObjectRef( $kind, $id ),
			// A field posted as a list (`back[]=`) names no address, so the form goes back to the dashboard.
			'back'   => isset( $_POST['back'] ) && is_string( $_POST['back'] ) ? esc_url_raw( wp_unslash( $_POST['back'] ) ) : '',
			'fields' => $values,
		);
	}

	/**
	 * Run a change and go back with its sentence, or with the refusal's.
	 *
	 * @param string   $back   The address the form came from.
	 * @param callable $change Returns the success sentence.
	 * @phpstan-param callable(): string $change
	 */
	private static function finish( string $back, callable $change ): void {
		try {
			self::flash( 'success', $change() );
		} catch ( ServiceError $error ) {
			self::flash( 'error', $error->getMessage() );
		}

		self::go_back( $back );
	}

	/**
	 * Keep the result of a change for the SiteChorus box or section the
	 * person returns to.
	 *
	 * @param string $type    `success` or `error`.
	 * @param string $message Sentence.
	 */
	public static function flash( string $type, string $message ): void {
		update_user_meta(
			get_current_user_id(),
			self::NOTICE_META,
			array(
				'type'    => $type,
				'message' => $message,
			)
		);
	}

	/**
	 * Show the kept result once, inside the SiteChorus box or section that
	 * renders it (the classic editor box, a term's Translations, an
	 * image's Languages, the menu's Languages), where the change was made.
	 * SiteChorus adds no notices to WordPress's own screens.
	 */
	public static function render_notice(): void {
		$user   = get_current_user_id();
		$notice = $user > 0 ? get_user_meta( $user, self::NOTICE_META, true ) : '';

		if ( ! is_array( $notice ) || ! is_string( $notice['message'] ?? null ) ) {
			return;
		}

		delete_user_meta( $user, self::NOTICE_META );

		$type = 'error' === ( $notice['type'] ?? '' ) ? 'error' : 'success';

		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline sitechorus-notice" role="' . ( 'error' === $type ? 'alert' : 'status' ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
	}

	/**
	 * Go back to the screen the form came from, or to the dashboard when
	 * the form named no address on this site.
	 *
	 * @param string $back The address the form came from, as `input()` read it.
	 * @return never
	 */
	private static function go_back( string $back ): never {
		// An empty address passes WordPress's check as it is, and a redirect to it would leave a blank page.
		self::redirect( '' === $back ? admin_url() : wp_validate_redirect( $back, admin_url() ) );
	}

	/**
	 * Redirect and stop.
	 *
	 * @param string $url Address.
	 * @return never
	 */
	private static function redirect( string $url ): never {
		wp_safe_redirect( $url );
		exit;
	}
}
