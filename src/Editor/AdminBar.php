<?php
/**
 * The "Languages" node of the admin bar on the front end.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationState;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Security\Capabilities;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Targets;
use WP_Admin_Bar;
use WP_Post;
use WP_Term;

/**
 * For people who can translate (`ux.md` 5.17): the page's language, then
 * the other languages with their chips ("English · Up to date", "German
 * (Austria) · Adapted version · Outdated"), linking to
 * that version or to "Translate…". Hidden languages are marked. On pages
 * that are not one post or term, the other languages link to this page in
 * them, as the switcher does. Visitors and people without the capability
 * never get it, and it reads nothing for them: the admin bar only runs
 * for logged-in people, and the capability is checked first.
 */
final class AdminBar {

	/**
	 * ID of the node.
	 */
	public const NODE = 'sitechorus-languages';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'admin_bar_menu', array( self::class, 'add' ), 90, 1 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_style' ), 20, 0 );
	}

	/**
	 * Keep the node in the admin bar under 783 px, where WordPress folds
	 * most nodes away: a few lines added to WordPress's own admin bar
	 * stylesheet, only for people who get the node, so visitors' pages
	 * carry nothing more.
	 */
	public static function enqueue_style(): void {
		if ( ! is_admin_bar_showing() || ! current_user_can( Capabilities::TRANSLATE ) || ! wp_style_is( 'admin-bar', 'enqueued' ) ) {
			return;
		}

		$node = '#wpadminbar li#wp-admin-bar-' . self::NODE;

		wp_add_inline_style(
			'admin-bar',
			// Wide: the language icon and "Languages: English". Narrow: the icon and the code ("EN"), the name kept for screen readers.
			$node . '>.ab-item .sitechorus-ab-icon:before{content:"\\f326";font:normal 20px/1 dashicons;position:relative;top:4px;margin-inline-end:6px;color:inherit}'
			. $node . '>.ab-item .sitechorus-ab-code{display:none}'
			. '@media screen and (max-width:782px){'
			. $node . '{display:block}'
			. $node . '>.ab-item{width:auto;max-width:72px;padding:0 8px;overflow:hidden;font-size:14px;font-weight:600;line-height:46px;white-space:nowrap}'
			. $node . '>.ab-item .sitechorus-ab-icon:before{font-size:24px;top:6px;margin-inline-end:4px}'
			. $node . '>.ab-item .sitechorus-ab-name{position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}'
			. $node . '>.ab-item .sitechorus-ab-code{display:inline}'
			. $node . ' .ab-sub-wrapper{position:fixed;top:46px;inset-inline:0;width:auto;min-width:0}'
			. $node . ' .ab-sub-wrapper .ab-item{height:auto;min-height:44px;padding:10px 16px;line-height:1.5;white-space:normal}'
			. '}'
		);
	}

	/**
	 * Add the node on front-end pages.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function add( WP_Admin_Bar $bar ): void {
		if ( is_admin() || ! is_user_logged_in() || ! current_user_can( Capabilities::TRANSLATE ) ) {
			return;
		}

		$registry = new EditionRegistry();

		if ( count( $registry->all() ) < 2 ) {
			return;
		}

		$current = $registry->find( CurrentRequest::edition()->id ) ?? $registry->main();
		$object  = self::queried_object();

		$bar->add_node(
			array(
				'id'    => self::NODE,
				'title' => self::title( $current ),
				'meta'  => array( 'title' => __( 'This page in your other languages', 'sitechorus' ) ),
			)
		);

		$rows = null === $object ? null : TranslationRows::for_current_user( $object, $registry );

		if ( null !== $rows ) {
			self::add_rows( $bar, $rows );
			return;
		}

		self::add_targets( $bar, $current );
	}

	/**
	 * The node's title: the language icon, "Languages: English", and the
	 * language code ("EN") that replaces the words under 783 px, so the
	 * node never pushes the account menu out of the bar. Screen readers
	 * read the words at every width.
	 *
	 * @param Edition $current The page's language.
	 * @return string HTML.
	 */
	public static function title( Edition $current ): string {
		/* translators: %s: Language name. */
		$name = sprintf( __( 'Languages: %s', 'sitechorus' ), $current->name );

		return '<span class="sitechorus-ab-icon" aria-hidden="true"></span>'
			. '<span class="sitechorus-ab-name">' . esc_html( $name ) . '</span>'
			. '<span class="sitechorus-ab-code" aria-hidden="true">' . esc_html( strtoupper( $current->language ) ) . '</span>';
	}

	/**
	 * The current language and the other languages with their chips.
	 *
	 * @param WP_Admin_Bar    $bar  Admin bar.
	 * @param TranslationRows $rows Rows.
	 */
	private static function add_rows( WP_Admin_Bar $bar, TranslationRows $rows ): void {
		$bar->add_node(
			array(
				'parent' => self::NODE,
				'id'     => self::NODE . '-current',
				/* translators: %s: Language name. */
				'title'  => esc_html( sprintf( __( '%s · This page', 'sitechorus' ), self::name( $rows->edition ) ) ),
			)
		);

		$kind = (string) $rows->item['kind'];

		foreach ( $rows->rows as $row ) {
			$edition = $row['edition'];
			$href    = '';
			$title   = self::name( $edition ) . ' · ' . ( '' === $row['role'] ? '' : $row['role'] . ' · ' ) . $row['label'];

			if ( TranslationState::STATUS_MARKET_PAGE === $row['chip'] ) {
				// Shown there as a market page: the page at its market address.
				$href = $rows->market_url( $edition->id );
			} elseif ( in_array( $row['chip'], array( 'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationsScreen::CHIP_NOT_IN_MARKET, TranslationsScreen::CHIP_ONLY_IN ), true ) ) {
				$href   = TranslateRequest::objects( array( new ObjectRef( $kind, $rows->original ) ), array( $edition->id ), 'editor' )->url();
				$title .= ' · ' . __( 'Translate…', 'sitechorus' );
			} elseif ( null !== $row['id'] ) {
				$href = '' !== $rows->view_url( $edition->id ) ? $rows->view_url( $edition->id ) : self::edit_url( $kind, $row['id'] );
			}

			$bar->add_node(
				array(
					'parent' => self::NODE,
					'id'     => self::NODE . '-' . $edition->id,
					'title'  => esc_html( $title ),
				) + ( '' === $href ? array() : array( 'href' => $href ) )
			);
		}//end foreach
	}

	/**
	 * The other languages of a page that is not one post or term, linked
	 * as the switcher links them.
	 *
	 * @param WP_Admin_Bar $bar     Admin bar.
	 * @param Edition      $current The page's language.
	 */
	private static function add_targets( WP_Admin_Bar $bar, Edition $current ): void {
		foreach ( Targets::current( new Options() ) as $target ) {
			$bar->add_node(
				array(
					'parent' => self::NODE,
					'id'     => self::NODE . '-' . $target->edition->id,
					'title'  => esc_html( $target->is_current() || $target->edition->id === $current->id ? sprintf( /* translators: %s: Language name. */ __( '%s · This page', 'sitechorus' ), self::name( $target->edition ) ) : self::name( $target->edition ) ),
				) + ( $target->is_link() ? array( 'href' => (string) $target->url ) : array() )
			);
		}
	}

	/**
	 * The page's post or term, when it is translatable.
	 *
	 * @return ObjectRef|null
	 */
	private static function queried_object(): ?ObjectRef {
		$object = get_queried_object();
		$types  = new TranslatableTypes();

		if ( $object instanceof WP_Post && ( is_singular() || is_home() ) && $types->is_post_type( $object->post_type ) ) {
			return ObjectRef::post( $object->ID );
		}

		if ( $object instanceof WP_Term && $types->is_taxonomy( $object->taxonomy ) ) {
			return ObjectRef::term( $object->term_id );
		}

		return null;
	}

	/**
	 * A language's name, marked when it is hidden.
	 *
	 * @param Edition $edition Language.
	 * @return string
	 */
	private static function name( Edition $edition ): string {
		/* translators: %s: Language name. */
		return $edition->is_live() ? $edition->name : sprintf( __( '%s (Hidden)', 'sitechorus' ), $edition->name );
	}

	/**
	 * The edit screen of a member.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @return string
	 */
	private static function edit_url( string $kind, int $id ): string {
		return ObjectRef::TERM === $kind ? admin_url( 'term.php?tag_ID=' . $id ) : (string) get_edit_post_link( $id, 'raw' );
	}
}
