<?php
/**
 * The SiteChorus admin menu.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Auth\Metadata;
use SiteChorus\Security\Capabilities;
use SiteChorus\Sources\UnSpar\OAuthFlow;

/**
 * One top menu, "SiteChorus", with its screens in the order of `ux.md`
 * 4.1: Overview (the landing page), Languages, Translations, Strings,
 * Jobs, Activity (manage only), Settings (everyone who translates or
 * manages; people who only translate see their own connected tools). A screen is added here together with the code
 * behind it, so the menu never shows an entry without a screen. Hidden
 * screens keep their parent's entry highlighted.
 */
final class Menu {

	/**
	 * Hidden screens and the menu entry that stays highlighted for them.
	 */
	private const HIDDEN_PARENTS = array(
		Metadata::CONNECT_PAGE   => Screens::SETTINGS,
		Metadata::AUTHORIZE_PAGE => Screens::SETTINGS,
		Screens::COMPARE         => Screens::TRANSLATIONS,
		Screens::CHANGES         => Screens::TRANSLATIONS,
		OAuthFlow::CALLBACK_PAGE => Screens::SETTINGS,
	);

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'admin_menu', array( self::class, 'register' ), 10, 0 );
		add_filter( 'parent_file', array( self::class, 'parent_file' ), 10, 1 );
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ), 10, 1 );
	}

	/**
	 * Add the menu and its screens.
	 */
	public static function register(): void {
		// People who translate see the screens; people who manage can change languages.
		$capability = current_user_can( Capabilities::MANAGE ) ? Capabilities::MANAGE : Capabilities::TRANSLATE;

		$hook = add_menu_page(
			__( 'SiteChorus', 'sitechorus' ),
			__( 'SiteChorus', 'sitechorus' ),
			$capability,
			Screens::OVERVIEW,
			array( OverviewScreen::class, 'render' ),
			'dashicons-translation',
			81
		);

		add_action( 'load-' . $hook, array( OverviewScreen::class, 'on_load' ), 10, 0 );

		add_submenu_page(
			Screens::OVERVIEW,
			__( 'Overview', 'sitechorus' ),
			__( 'Overview', 'sitechorus' ),
			$capability,
			Screens::OVERVIEW,
			array( OverviewScreen::class, 'render' )
		);

		$hook = add_submenu_page(
			Screens::OVERVIEW,
			__( 'Languages', 'sitechorus' ),
			__( 'Languages', 'sitechorus' ),
			$capability,
			Screens::LANGUAGES,
			array( LanguagesScreen::class, 'render' )
		);

		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( LanguagesScreen::class, 'on_load' ), 10, 0 );
		}

		$hook = add_submenu_page(
			Screens::OVERVIEW,
			__( 'Translations', 'sitechorus' ),
			__( 'Translations', 'sitechorus' ),
			Capabilities::TRANSLATE,
			Screens::TRANSLATIONS,
			array( TranslationsScreen::class, 'render' )
		);

		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( TranslationsScreen::class, 'on_load' ), 10, 0 );
		}

		$hook = add_submenu_page(
			Screens::OVERVIEW,
			__( 'Strings', 'sitechorus' ),
			__( 'Strings', 'sitechorus' ),
			$capability,
			Screens::STRINGS,
			array( StringsScreen::class, 'render' )
		);

		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( StringsScreen::class, 'on_load' ), 10, 0 );
		}

		// Side by side and What changed have no menu entry; Translations stays highlighted.
		foreach ( array(
			Screens::COMPARE => array( __( 'Side by side', 'sitechorus' ), CompareScreen::class ),
			Screens::CHANGES => array( __( 'What changed', 'sitechorus' ), ChangesScreen::class ),
		) as $page => $screen ) {
			$hook = add_submenu_page( '', $screen[0], '', Capabilities::TRANSLATE, $page, array( $screen[1], 'render' ) );

			if ( is_string( $hook ) ) {
				add_action( 'load-' . $hook, array( $screen[1], 'on_load' ), 10, 0 );
			}
		}

		$hook = add_submenu_page(
			Screens::OVERVIEW,
			__( 'Jobs', 'sitechorus' ),
			__( 'Jobs', 'sitechorus' ),
			Capabilities::TRANSLATE,
			Screens::JOBS,
			array( JobsScreen::class, 'render' )
		);

		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( JobsScreen::class, 'on_load' ), 10, 0 );
		}

		add_submenu_page(
			Screens::OVERVIEW,
			__( 'Activity', 'sitechorus' ),
			__( 'Activity', 'sitechorus' ),
			Capabilities::MANAGE,
			Screens::ACTIVITY,
			array( ActivityScreen::class, 'render' )
		);

		// Everyone who can translate opens Settings for their own connected tools.
		$hook = add_submenu_page(
			Screens::OVERVIEW,
			__( 'Settings', 'sitechorus' ),
			__( 'Settings', 'sitechorus' ),
			$capability,
			SettingsScreen::PAGE,
			array( SettingsScreen::class, 'render' )
		);

		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( SettingsScreen::class, 'on_load' ), 10, 0 );
		}

		// UnSpar sends people back here after they approved (finishing needs the manage rights, checked there) and after a purchase (anyone who may translate started it).
		$hook = add_submenu_page( '', __( 'Connect UnSpar', 'sitechorus' ), '', Capabilities::TRANSLATE, OAuthFlow::CALLBACK_PAGE, array( UnSparCallbackScreen::class, 'render' ) );

		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( UnSparCallbackScreen::class, 'on_load' ), 10, 0 );
		}

		// The approval screens have no menu entry. Every logged-in user can
		// open them; they explain when an account cannot connect tools.
		foreach ( array(
			Metadata::CONNECT_PAGE   => ConnectScreen::class,
			Metadata::AUTHORIZE_PAGE => AuthorizeScreen::class,
		) as $page => $screen ) {
			$hook = add_submenu_page( '', __( 'Connect a tool', 'sitechorus' ), '', 'read', $page, array( $screen, 'render' ) );

			if ( is_string( $hook ) ) {
				add_action( 'load-' . $hook, array( $screen, 'on_load' ), 10, 0 );
			}
		}
	}

	/**
	 * Keep the SiteChorus menu open on its hidden screens.
	 *
	 * @param mixed $parent_file Parent menu file.
	 * @return mixed
	 */
	public static function parent_file( mixed $parent_file ): mixed {
		return null === self::highlighted_parent() ? $parent_file : Screens::OVERVIEW;
	}

	/**
	 * Highlight the parent entry of a hidden screen. Right after this
	 * filter WordPress looks the screen up among the submenus once more
	 * and takes the parent it is registered under, which is none, so the
	 * menu would close again: the hidden entry goes first. Nothing needs it
	 * any more, since the access check and the screen's title came before.
	 *
	 * @param mixed $submenu_file Submenu file.
	 * @return mixed
	 */
	public static function submenu_file( mixed $submenu_file ): mixed {
		$highlighted = self::highlighted_parent();

		if ( null === $highlighted ) {
			return $submenu_file;
		}

		remove_submenu_page( '', Ui::query_arg( 'page' ) );

		return $highlighted;
	}

	/**
	 * The menu entry a hidden screen keeps highlighted, when the person
	 * sees that entry: people who translate or manage see Settings,
	 * Translations needs translate.
	 *
	 * @return string|null
	 */
	private static function highlighted_parent(): ?string {
		$parent = self::HIDDEN_PARENTS[ Ui::query_arg( 'page' ) ] ?? null;

		if ( null === $parent ) {
			return null;
		}

		$visible = Screens::SETTINGS === $parent
			? current_user_can( Capabilities::MANAGE ) || current_user_can( Capabilities::TRANSLATE )
			: current_user_can( Capabilities::TRANSLATE );

		return $visible ? $parent : null;
	}
}
