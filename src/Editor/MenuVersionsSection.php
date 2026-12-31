<?php
/**
 * The menu versions on Appearance → Menus.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\Ui;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;
use WP_Term;

/**
 * A "Languages" section inside the SiteChorus box that the switcher's menu
 * item already adds to Appearance → Menus (`ux.md` 5.9): for the selected
 * menu, each language's version with "Edit" and "Unlink" (behind its
 * confirmation), or "Make the German version", which copies the menu with
 * its items pointing to their German translations and reports the items
 * it left off and the texts it copied as they are, as
 * `POST /menus/{id}/translations` does. A version names the menu it belongs
 * to and lists its texts that are still the same as in that menu.
 *
 * The box sits inside WordPress's own form, so the buttons belong to forms
 * printed at the end of the page (`EditorForms`) and post through
 * `admin-post.php`.
 */
final class MenuVersionsSection {

	public const TRANSLATE = 'sitechorus_menu_version';
	public const UNLINK    = 'sitechorus_menu_unlink';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'admin_post_' . self::TRANSLATE, array( self::class, 'handle_translate' ), 10, 0 );
		add_action( 'admin_post_' . self::UNLINK, array( self::class, 'handle_unlink' ), 10, 0 );
		add_action(
			'load-nav-menus.php',
			static function (): void {
				add_action( 'admin_enqueue_scripts', array( Ui::class, 'enqueue_stylesheet' ), 10, 0 );
			},
			10,
			0
		);
	}

	/**
	 * Render the section for the menu Appearance → Menus has selected.
	 */
	public static function render(): void {
		$menu_id = isset( $GLOBALS['nav_menu_selected_id'] ) ? (int) $GLOBALS['nav_menu_selected_id'] : 0;
		$menu    = $menu_id > 0 ? get_term( $menu_id, MenuVersions::TAXONOMY ) : null;

		if ( ! $menu instanceof WP_Term || ! current_user_can( Capabilities::TRANSLATE ) || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		$registry = new EditionRegistry();

		if ( count( $registry->all() ) < 2 ) {
			return;
		}

		$service = new MenuVersionService( $registry );
		$view    = $service->view( Actor::current(), $menu );
		$back    = admin_url( 'nav-menus.php?action=edit&menu=' . $menu_id );

		echo '<div class="sitechorus-admin sitechorus-menu-versions"><h4>' . esc_html__( 'Languages', 'sitechorus' ) . '</h4>';
		EditorForms::render_notice();

		if ( null !== $view['of'] ) {
			self::render_version( $view, $registry, $back, $service->untranslated_texts( $menu_id ) );
			echo '</div>';
			return;
		}

		/* translators: %s: Menu name. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Versions of "%s" in your other languages. Pages in a language show its version.', 'sitechorus' ), $menu->name ) ) . '</p><ul>';

		foreach ( (array) $view['versions'] as $edition_id => $version ) {
			$edition = $registry->find( (string) $edition_id );

			if ( null === $edition ) {
				continue;
			}

			echo '<li><strong>' . esc_html( $edition->name ) . '</strong>' . ( $edition->is_live() ? '' : ' <span class="sc-muted">' . esc_html__( '(Hidden)', 'sitechorus' ) . '</span>' ) . '<br />';

			if ( null === $version ) {
				$form = EditorForms::form( self::TRANSLATE, ObjectRef::term( $menu_id ), $back, $edition->id );

				echo '<span class="sc-muted">' . esc_html__( 'No version yet.', 'sitechorus' ) . '</span> ';
				echo '<button type="submit" class="button button-small" name="edition" value="' . esc_attr( $edition->id ) . '" form="' . esc_attr( $form ) . '">';
				/* translators: %s: Language name. */
				echo esc_html( sprintf( __( 'Make the %s version', 'sitechorus' ), $edition->name ) ) . '</button></li>';
				continue;
			}

			$term = get_term( (int) $version, MenuVersions::TAXONOMY );
			$name = $term instanceof WP_Term ? $term->name : '';
			$form = EditorForms::form( self::UNLINK, ObjectRef::term( $menu_id ), $back, $edition->id );

			echo esc_html( $name ) . ' &middot; <a href="' . esc_url( admin_url( 'nav-menus.php?action=edit&menu=' . (int) $version ) ) . '">' . esc_html__( 'Edit', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></a>';
			echo '<details class="sc-more"><summary>' . esc_html__( 'Unlink', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></summary>';
			/* translators: %s: Language name. */
			echo '<p>' . esc_html( sprintf( __( 'Unlink the %1$s version? Both menus stay. %1$s pages then show the main menu, with its links pointing to their translations.', 'sitechorus' ), $edition->name ) ) . '</p>';
			echo '<p><button type="submit" class="button button-small" name="edition" value="' . esc_attr( $edition->id ) . '" form="' . esc_attr( $form ) . '">' . esc_html__( 'Unlink', 'sitechorus' ) . '</button></p></details></li>';
		}//end foreach

		echo '</ul></div>';
	}

	/**
	 * A version: which menu it belongs to, its texts that are still the
	 * same as in that menu, and "Unlink".
	 *
	 * @param array<string,mixed>                                              $view     The menu as `GET /menus` lists it.
	 * @param EditionRegistry                                                  $registry Editions.
	 * @param string                                                           $back     This screen.
	 * @param array<int,array{item:int,field:string,text:string,label:string}> $texts    Its texts still the same as in the main menu.
	 */
	private static function render_version( array $view, EditionRegistry $registry, string $back, array $texts ): void {
		$main      = get_term( (int) $view['of'], MenuVersions::TAXONOMY );
		$main_name = $main instanceof WP_Term ? $main->name : '';
		$edition   = $registry->find( (string) $view['edition'] );
		$name      = null === $edition ? (string) $view['edition'] : $edition->name;
		$form      = EditorForms::form( self::UNLINK, ObjectRef::term( (int) $view['id'] ), $back, (string) $view['edition'] );

		/* translators: 1: Language name, 2: Menu name. */
		echo '<p>' . esc_html( sprintf( __( 'This is the %1$s version of "%2$s".', 'sitechorus' ), $name, $main_name ) ) . ' ';
		echo '<a href="' . esc_url( admin_url( 'nav-menus.php?action=edit&menu=' . (int) $view['of'] ) ) . '">' . esc_html__( 'Edit the main menu', 'sitechorus' ) . '</a></p>';

		if ( array() !== $texts ) {
			/* translators: %s: Name of the main menu. */
			echo '<p>' . esc_html( sprintf( _n( 'This text is the same as in "%s":', 'These texts are the same as in "%s":', count( $texts ), 'sitechorus' ), $main_name ) ) . '</p><ul class="ul-disc">';

			foreach ( MenuVersionService::text_phrases( $texts ) as $phrase ) {
				echo '<li>' . esc_html( $phrase ) . '</li>';
			}

			/* translators: %s: Language name, such as "English". */
			echo '</ul><p class="description">' . esc_html( sprintf( _n( 'Change it in this menu if it needs a version in %s.', 'Change them in this menu if they need a version in %s.', count( $texts ), 'sitechorus' ), $name ) ) . '</p>';
		}

		echo '<details class="sc-more"><summary>' . esc_html__( 'Unlink', 'sitechorus' ) . '</summary>';
		echo '<p>' . esc_html__( 'Unlink this version? Both menus stay. This menu becomes an ordinary menu.', 'sitechorus' ) . '</p>';
		echo '<p><button type="submit" class="button button-small" name="edition" value="' . esc_attr( (string) $view['edition'] ) . '" form="' . esc_attr( $form ) . '">' . esc_html__( 'Unlink', 'sitechorus' ) . '</button></p></details>';
	}

	/**
	 * "Make the German version".
	 */
	public static function handle_translate(): void {
		[ $menu, $edition, $back ] = self::input( self::TRANSLATE );

		try {
			$report = ( new MenuVersionService() )->translate( Actor::current(), $menu, $edition );
			EditorForms::flash( 'success', self::translated_sentence( $report ) );
		} catch ( ServiceError $error ) {
			EditorForms::flash( 'error', $error->getMessage() );
		}

		self::go_back( $back );
	}

	/**
	 * "Unlink" after its confirmation.
	 */
	public static function handle_unlink(): void {
		[ $menu, $edition, $back ] = self::input( self::UNLINK );

		try {
			( new MenuVersionService() )->unlink( Actor::current(), $menu, $edition );
			EditorForms::flash( 'success', __( 'Unlinked. Both menus stay as they are.', 'sitechorus' ) );
		} catch ( ServiceError $error ) {
			EditorForms::flash( 'error', $error->getMessage() );
		}

		self::go_back( $back );
	}

	/**
	 * What making a version did, with the items it left off and how many
	 * texts it copied as they are.
	 *
	 * @param array<string,mixed> $report The report of `POST /menus/{id}/translations`.
	 * @return string
	 */
	public static function translated_sentence( array $report ): string {
		$name = ( new EditionRegistry() )->find( (string) ( $report['menu']['edition'] ?? '' ) )->name ?? '';
		/* translators: %s: Language name. */
		$sentence = sprintf( __( 'Made the %s version. Its links point to the translations.', 'sitechorus' ), $name );
		$left     = is_array( $report['items']['left_off'] ?? null ) ? $report['items']['left_off'] : array();
		$same     = is_array( $report['items']['untranslated'] ?? null ) ? count( $report['items']['untranslated'] ) : 0;

		if ( array() !== $left ) {
			$titles    = array_map( static fn ( mixed $item ): string => '"' . ( is_array( $item ) ? (string) ( $item['title'] ?? '' ) : '' ) . '"', $left );
			$sentence .= ' ' . sprintf(
				/* translators: 1: Number of items, 2: Item titles, 3: Language name. */
				_n( '%1$s item was left off because its page has no %3$s version yet: %2$s.', '%1$s items were left off because their pages have no %3$s version yet: %2$s.', count( $left ), 'sitechorus' ),
				number_format_i18n( count( $left ) ),
				wp_sprintf_l( '%l', $titles ),
				$name
			);
		}

		if ( $same > 0 ) {
			$sentence .= ' ' . sprintf(
				/* translators: 1: Number of texts, 2: Language name. */
				_n( '%1$s text was copied as it is. Edit the %2$s version to change it.', '%1$s texts were copied as they are. Edit the %2$s version to change them.', $same, 'sitechorus' ),
				number_format_i18n( $same ),
				$name
			);
		}

		return $sentence;
	}

	/**
	 * A form's input, read in one place: the menu, which its nonce is for,
	 * then the nonce and the capability, and only then the language and
	 * the address to go back to.
	 *
	 * @param string $action Admin-post action.
	 * @return array{0:int,1:string,2:string} Menu ID, language and the address the form came from.
	 */
	private static function input( string $action ): array {
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;

		check_admin_referer( EditorForms::nonce_action( $action, ObjectRef::TERM, $id ), EditorForms::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::TRANSLATE ) || ! current_user_can( 'edit_theme_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change the menus of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$edition = isset( $_POST['edition'] ) ? sanitize_key( wp_unslash( $_POST['edition'] ) ) : '';
		// A field posted as a list (`back[]=`) names no address, so the form goes back to the menus.
		$back = isset( $_POST['back'] ) && is_string( $_POST['back'] ) ? esc_url_raw( wp_unslash( $_POST['back'] ) ) : '';

		return array( $id, $edition, $back );
	}

	/**
	 * Go back to the screen the form came from, or to Appearance → Menus
	 * when the form named no address on this site.
	 *
	 * @param string $back The address the form came from, as `input()` read it.
	 * @return never
	 */
	private static function go_back( string $back ): never {
		$menus = admin_url( 'nav-menus.php' );

		// An empty address passes WordPress's check as it is, and a redirect to it would leave a blank page.
		wp_safe_redirect( '' === $back ? $menus : wp_validate_redirect( $back, $menus ) );
		exit;
	}
}
