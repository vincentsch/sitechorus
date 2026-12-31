<?php
/**
 * The "Translations" box of the classic editor.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\NotInMarket;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslateButton;
use SiteChorus\Admin\TranslateDialog;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Admin\Ui;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationState;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * A server-rendered meta box in the side column of the classic editor,
 * with the rows and words of the block editor panel (`ux.md` 5.9). Its
 * actions are links to the Translate dialog's page, to the page that makes
 * an adapted version, and to side by side and What changed; changing the
 * language, linking, unlinking, changing what the post is among its
 * versions and choosing its equivalents are forms through
 * `admin-post.php` (`EditorForms`). Everything works without JavaScript.
 * The block editor shows its own panel instead.
 *
 * @phpstan-import-type Row from TranslationRows
 */
final class ClassicBox {

	/**
	 * Most link candidates listed per language.
	 */
	public const CANDIDATES = 100;

	/**
	 * Most pages listed per language to choose an equivalent from.
	 */
	public const PAGES = 200;

	/**
	 * The chips of a language without a version of the post: there, an
	 * existing page can be linked as its version.
	 */
	private const WITHOUT_VERSION = array( 'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MARKET_PAGE, TranslationsScreen::CHIP_NOT_IN_MARKET, TranslationsScreen::CHIP_ONLY_IN );

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 10, 1 );
	}

	/**
	 * Load the stylesheet and the Translate dialog on the classic editor of
	 * a translatable post type, so "Translate…" opens in place.
	 *
	 * @param string $hook Admin page.
	 */
	public static function enqueue( string $hook ): void {
		$screen = get_current_screen();

		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || null === $screen || $screen->is_block_editor() || ! ( new TranslatableTypes() )->is_post_type( (string) $screen->post_type ) ) {
			return;
		}

		Ui::enqueue_stylesheet();
		TranslateDialog::enqueue();
	}

	/**
	 * Add the box to translatable post types.
	 *
	 * @param string $post_type Post type.
	 * @param mixed  $post      Post.
	 */
	public static function add( string $post_type, mixed $post ): void {
		if ( ! $post instanceof WP_Post || ! ( new TranslatableTypes() )->is_post_type( $post_type ) ) {
			return;
		}

		add_meta_box(
			'sitechorus-translations',
			__( 'Translations', 'sitechorus' ),
			array( self::class, 'render' ),
			$post_type,
			// Below WordPress's Publish box, so its Update button stays the first one in the column.
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Render the box.
	 *
	 * @param mixed $post Post.
	 */
	public static function render( mixed $post ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		echo '<div class="sitechorus-admin sitechorus-box">';
		EditorForms::render_notice();
		self::render_body( $post, new EditionRegistry() );
		echo '</div>';
	}

	/**
	 * The box's content.
	 *
	 * @param WP_Post         $post     Post.
	 * @param EditionRegistry $registry Editions.
	 */
	public static function render_body( WP_Post $post, EditionRegistry $registry ): void {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p class="sc-muted">' . esc_html__( 'Save the post to add translations.', 'sitechorus' ) . '</p>';
			return;
		}

		$rows = TranslationRows::for_current_user( ObjectRef::post( $post->ID ), $registry );

		if ( null === $rows ) {
			echo '<p class="sc-muted">' . esc_html__( 'The translations could not be loaded. Reload the page.', 'sitechorus' ) . '</p>';
			return;
		}

		$back = (string) get_edit_post_link( $post->ID, 'raw' );

		self::render_language_line( $rows, $registry, $back );

		echo '<ul class="sc-box-rows">';

		foreach ( $rows->rows as $row ) {
			self::render_row( $rows, $row );
		}

		echo '</ul>';

		if ( ! $rows->can_translate ) {
			echo '<p class="sc-help">' . esc_html__( 'Ask an administrator to let you translate.', 'sitechorus' ) . '</p>';
			return;
		}

		$missing = $rows->missing();

		if ( count( $missing ) >= 2 ) {
			echo '<p class="sc-box-more">';
			TranslateButton::render(
				__( 'Translate all missing…', 'sitechorus' ),
				TranslateRequest::objects( array( ObjectRef::post( $rows->original ) ), array_map( static fn ( $edition ): string => $edition->id, $missing ), 'editor' ),
				'link',
				self::title( $rows->original )
			);
			echo '</p>';
		}

		// What only a site with a market offers: the role of a post among its versions, and equivalents.
		$markets = MarketPages::site_has_markets( $registry->document() );

		if ( ! $rows->linked() ) {
			self::render_link( $post, $rows, $back );
		}

		self::render_more( $post, $rows, $back, $markets ? $rows->role_change() : null );

		if ( $markets ) {
			self::render_equivalents( $post, $rows, $back );
		}
	}

	/**
	 * The language line: the post's language, "Change" for a post that is
	 * not linked, or which original a translation belongs to. A post kept
	 * only in its own language says so.
	 *
	 * @param TranslationRows $rows     Rows.
	 * @param EditionRegistry $registry Editions.
	 * @param string          $back     This screen.
	 */
	private static function render_language_line( TranslationRows $rows, EditionRegistry $registry, string $back ): void {
		$id = (int) $rows->item['id'];

		if ( $rows->is_translation() ) {
			$title = self::title( $rows->original );

			echo '<p class="sc-box-lang"><strong>' . esc_html(
				'' === $title
					/* translators: %s: Language name. */
					? sprintf( __( '%s version', 'sitechorus' ), $rows->edition->name )
					/* translators: 1: Language name, 2: Title of the original. */
					: sprintf( __( '%1$s version of "%2$s"', 'sitechorus' ), $rows->edition->name, $title )
			) . '</strong></p>';

			if ( ! $rows->can_translate ) {
				return;
			}

			$args = self::compare_args( $rows->original, $rows->edition->id ) + array( 'from' => 'editor' );
			$own  = $rows->own_chip();

			echo '<p class="sc-box-links">';
			// An original the person may not edit opens at its public address.
			self::open_link( get_edit_post_link( $rows->original, 'raw' ) ?? $rows->view_of( $rows->original ), __( 'Original', 'sitechorus' ) );
			echo ' &middot; ';
			Ui::link( Screens::url( Screens::COMPARE, $args ), __( 'Side by side', 'sitechorus' ), 'link' );
			echo '</p><p class="sc-box-links">';
			self::render_role( $own['role'] );
			Ui::chip( $own['tone'], $own['label'], '', '', 'translating' === $own['chip'] );

			if ( 'outdated' === $own['chip'] ) {
				echo ' ';
				Ui::link( Screens::url( Screens::CHANGES, $args ), __( 'What changed', 'sitechorus' ), 'link' );
			}

			echo '</p>';
			return;
		}//end if

		echo '<p class="sc-box-lang"><strong>' . esc_html( $rows->language_line( $registry ) ) . '</strong>';

		if ( GroupMeta::ROLE_MARKET_ONLY === ( $rows->item['role'] ?? null ) ) {
			echo ' ';
			Ui::chip( TranslationRows::tone( TranslationsScreen::CHIP_ONLY_IN ), Labels::only_in( $rows->edition->name ) );
		}

		$view = $rows->view_url( $rows->edition->id );
		if ( '' !== $view ) {
			echo ' &middot; ';
			Ui::link( $view, __( 'View page', 'sitechorus' ), 'link' );
		}

		echo '</p>';

		if ( $rows->linked() || ! $rows->can_translate ) {
			return;
		}

		$form   = EditorForms::form( EditorForms::SET_LANGUAGE, ObjectRef::post( $id ), $back );
		$select = 'sitechorus-language-' . $id;

		echo '<details class="sc-more sc-box-change"><summary>' . esc_html__( 'Change', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html__( 'the language', 'sitechorus' ) . '</span></summary>';
		echo '<p><label for="' . esc_attr( $select ) . '">' . esc_html__( 'Language', 'sitechorus' ) . '</label> ';
		echo '<select id="' . esc_attr( $select ) . '" name="edition" form="' . esc_attr( $form ) . '">';

		foreach ( $registry->all() as $edition ) {
			echo '<option value="' . esc_attr( $edition->id ) . '"' . selected( $edition->id, $rows->edition->id, false ) . '>' . esc_html( $edition->name ) . '</option>';
		}

		echo '</select> <button type="submit" class="button" form="' . esc_attr( $form ) . '">' . esc_html__( 'Save', 'sitechorus' ) . '</button></p>';
		echo '<p class="sc-help">' . esc_html__( 'Linked pages cannot change language. Unlink first.', 'sitechorus' ) . '</p></details>';
	}

	/**
	 * "Adapted version" before a chip: a role, so muted text and no chip.
	 *
	 * @param string $role The role's name, or an empty text.
	 */
	private static function render_role( string $role ): void {
		if ( '' !== $role ) {
			echo '<span class="sc-role">' . esc_html( $role ) . '</span> ';
		}
	}

	/**
	 * A language's name in a list of the box, marked when it is hidden.
	 *
	 * @param Edition $edition Language.
	 */
	private static function render_name( Edition $edition ): void {
		echo '<span class="sc-box-name">' . esc_html( $edition->name );

		if ( ! $edition->is_live() ) {
			echo ' ';
			Ui::pill( 'hidden', __( 'Hidden', 'sitechorus' ) );
		}

		echo '</span> ';
	}

	/**
	 * One language's row: its name, chip and one action.
	 *
	 * @param TranslationRows $rows Rows.
	 * @param array           $row  Row.
	 * @phpstan-param Row $row
	 */
	private static function render_row( TranslationRows $rows, array $row ): void {
		echo '<li class="sc-box-row">';
		self::render_name( $row['edition'] );
		self::render_role( $row['role'] );
		Ui::chip( $row['tone'], $row['label'], '', '', 'translating' === $row['chip'] );

		if ( TranslationsScreen::CHIP_NOT_IN_MARKET === $row['chip'] ) {
			NotInMarket::render_line( $rows->market_reason( $row['edition'] ) );
		}

		if ( $rows->can_translate ) {
			echo '<span class="sc-box-actions">';
			self::render_actions( $rows, $row );
			echo '</span>';
		}

		echo '</li>';
	}

	/**
	 * A row's action (`ux.md` 5.8): Translate…, Open draft, Open, Update…,
	 * Resolve or Side by side, with the secondary links; in a language that
	 * shows market pages View with "Leave out of …", or what puts a page it
	 * does not show there ("Show in …", "Choose market pages", "Open
	 * "Kontakt""); in a language with market details "Adapt…" next to the
	 * action of a page without a version there. An outdated adapted version
	 * has What changed and no "Update…", because runs leave it to the
	 * person.
	 *
	 * @param TranslationRows $rows Rows.
	 * @param array           $row  Row.
	 * @phpstan-param Row $row
	 */
	private static function render_actions( TranslationRows $rows, array $row ): void {
		$edition = $row['edition'];
		$args    = self::compare_args( $rows->original, $edition->id ) + array( 'from' => 'editor' );
		/* translators: %s: Language name. */
		$subject = sprintf( __( 'in %s', 'sitechorus' ), $edition->name );
		$request = TranslateRequest::objects( array( ObjectRef::post( $rows->original ) ), array( $edition->id ), 'editor' );
		// A version the person may not edit opens at its public address, which edit screens refuse.
		$edit = null === $row['id'] ? '' : ( get_edit_post_link( $row['id'], 'raw' ) ?? $rows->view_url( $edition->id ) );

		switch ( $row['chip'] ) {
			case TranslationState::STATUS_MARKET_PAGE:
				if ( '' !== $rows->market_url( $edition->id ) ) {
					Ui::link( $rows->market_url( $edition->id ), __( 'View', 'sitechorus' ), 'link', $subject );
					echo ' ';
				}

				self::render_adapt( $rows, $edition );
				self::render_market_button( $rows, $edition, false );
				break;
			case TranslationsScreen::CHIP_NOT_IN_MARKET:
				$why  = $rows->why_not_in( $edition->id );
				$step = $rows->market_step( $edition );

				// Left out by its mark: showing it again is the way back. Its address is another page's: that page is. Otherwise translating it gives it a version of its own.
				if ( MarketReasons::LEFT_OUT === $why ) {
					self::render_market_button( $rows, $edition, true );
				} elseif ( MarketReasons::ADDRESS !== $why || null === $step ) {
					/* translators: %s: Language name. */
					TranslateButton::render( __( 'Translate…', 'sitechorus' ), $request, 'secondary', self::title( $rows->original ), sprintf( __( 'into %s', 'sitechorus' ), $edition->name ) );
				}

				echo ' ';

				if ( null !== $step ) {
					Ui::link( $step['url'], $step['label'], 'link' );
					echo ' ';
				}

				self::render_adapt( $rows, $edition );
				break;
			case 'missing':
			case TranslationState::STATUS_LEFT_UNTRANSLATED:
			case TranslationsScreen::CHIP_ONLY_IN:
				// Left untranslated on purpose, or kept only in its own language: translating it is still a choice, and ends that.
				/* translators: %s: Language name. */
				TranslateButton::render( __( 'Translate…', 'sitechorus' ), $request, 'secondary', self::title( $rows->original ), sprintf( __( 'into %s', 'sitechorus' ), $edition->name ) );

				if ( 'missing' === $row['chip'] ) {
					echo ' ';
					self::render_adapt( $rows, $edition );
				}
				break;
			case 'draft':
				self::open_link( $edit, __( 'Open draft', 'sitechorus' ), $subject );
				break;
			case 'up_to_date':
				self::open_link( $edit, __( 'Open', 'sitechorus' ), $subject );
				echo ' ';
				Ui::link( Screens::url( Screens::COMPARE, $args ), __( 'Side by side', 'sitechorus' ), 'link', $subject );

				// Not twice when "Open" already leads to the page.
				if ( '' !== $rows->view_url( $edition->id ) && $rows->view_url( $edition->id ) !== $edit ) {
					echo ' ';
					Ui::link( $rows->view_url( $edition->id ), __( 'View page', 'sitechorus' ), 'link', $subject );
				}
				break;
			case 'outdated':
				// Runs leave an adapted version to the person, so there is no update to start.
				if ( '' !== $row['role'] ) {
					Ui::link( Screens::url( Screens::CHANGES, $args ), __( 'What changed', 'sitechorus' ), 'secondary', $subject );
					echo ' ';
					self::open_link( $edit, __( 'Open', 'sitechorus' ), $subject );
					echo ' ';
					Ui::link( Screens::url( Screens::COMPARE, $args ), __( 'Side by side', 'sitechorus' ), 'link', $subject );
					break;
				}

				TranslateButton::render( __( 'Update…', 'sitechorus' ), $request, 'secondary', self::title( $rows->original ), $subject );
				echo ' ';
				Ui::link( Screens::url( Screens::CHANGES, $args ), __( 'What changed', 'sitechorus' ), 'link', $subject );
				echo ' ';
				Ui::link( Screens::url( Screens::COMPARE, $args ), __( 'Side by side', 'sitechorus' ), 'link', $subject );
				break;
			case 'decision':
				Ui::link( Screens::url( Screens::COMPARE, $args ), __( 'Resolve', 'sitechorus' ), 'link', $subject );
				break;
			case 'unknown_baseline':
				Ui::link( Screens::url( Screens::COMPARE, $args ), __( 'Side by side', 'sitechorus' ), 'link', $subject );
				break;
			default:
				break;
		}//end switch
	}

	/**
	 * A link to a version, or its label as muted text when there is nowhere
	 * to go: a version the person may not edit that is not public either.
	 *
	 * @param string $url     Edit screen or public address, or empty.
	 * @param string $label   Label.
	 * @param string $subject Text for screen readers after the label.
	 */
	private static function open_link( string $url, string $label, string $subject = '' ): void {
		if ( '' !== $url ) {
			Ui::link( $url, $label, 'link', $subject );
			return;
		}

		echo '<span class="sc-muted">' . esc_html( $label ) . ( '' === $subject ? '' : '<span class="screen-reader-text"> ' . esc_html( $subject ) . '</span>' ) . '</span>';
	}

	/**
	 * "Adapt…" in a language with market details: the page that says what
	 * happens and makes the draft (`Admin\TranslationsScreen`), with its
	 * way back to this editor.
	 *
	 * @param TranslationRows $rows    Rows.
	 * @param Edition         $edition Market language.
	 */
	private static function render_adapt( TranslationRows $rows, Edition $edition ): void {
		if ( null === $edition->market ) {
			return;
		}

		$args = array(
			'view'    => 'adapt',
			'objects' => 'post:' . (int) $rows->item['id'],
			'edition' => $edition->id,
			'from'    => 'editor',
		);

		/* translators: %s: Language name, such as "German (Austria)". */
		Ui::link( Screens::url( Screens::TRANSLATIONS, $args ), __( 'Adapt…', 'sitechorus' ), 'link', sprintf( __( 'for %s', 'sitechorus' ), $edition->name ) );
		echo ' ';
	}

	/**
	 * "Leave out of German (Austria)" or "Show in German (Austria)": a
	 * button of a form at the end of the page (`EditorForms::MARKET_PAGE`)
	 * for the group's original, so it works without JavaScript.
	 *
	 * @param TranslationRows $rows    Rows.
	 * @param Edition         $edition Market language.
	 * @param bool            $shown   Whether it is to be shown there.
	 */
	private static function render_market_button( TranslationRows $rows, Edition $edition, bool $shown ): void {
		$form = EditorForms::form( EditorForms::MARKET_PAGE, ObjectRef::post( $rows->original ), (string) get_edit_post_link( (int) $rows->item['id'], 'raw' ), $edition->id );

		echo '<input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" form="' . esc_attr( $form ) . '" />';
		echo '<button type="submit" class="button-link" name="shown" value="' . ( $shown ? '1' : '0' ) . '" form="' . esc_attr( $form ) . '" data-sitechorus-market="' . ( $shown ? 'show' : 'leave' ) . '">' . esc_html( Labels::market_action( $edition, ! $shown ) ) . '</button>';
	}

	/**
	 * "Link to an existing page…": a select of the posts of the same type
	 * in other languages that have no version in this post's language.
	 *
	 * @param WP_Post         $post Post.
	 * @param TranslationRows $rows Rows.
	 * @param string          $back This screen.
	 */
	private static function render_link( WP_Post $post, TranslationRows $rows, string $back ): void {
		$candidates = self::candidates( $post, $rows );
		$form       = EditorForms::form( EditorForms::LINK, ObjectRef::post( $post->ID ), $back );
		$select     = 'sitechorus-link-' . $post->ID;

		echo '<details class="sc-more sc-box-link"><summary>' . esc_html__( 'Link to an existing page…', 'sitechorus' ) . '</summary>';

		if ( array() === $candidates ) {
			echo '<p class="sc-help">' . esc_html__( 'No pages in other languages can be linked. Each language can have one version.', 'sitechorus' ) . '</p></details>';
			return;
		}

		echo '<p><label for="' . esc_attr( $select ) . '">' . esc_html__( 'Version in another language', 'sitechorus' ) . '</label><br />';
		echo '<select id="' . esc_attr( $select ) . '" name="with" form="' . esc_attr( $form ) . '" class="widefat">';

		foreach ( $candidates as $language => $items ) {
			echo '<optgroup label="' . esc_attr( $language ) . '">';

			foreach ( $items as $id => $title ) {
				echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $title ) . '</option>';
			}

			echo '</optgroup>';
		}

		echo '</select></p><p><button type="submit" class="button" form="' . esc_attr( $form ) . '">' . esc_html__( 'Link', 'sitechorus' ) . '</button></p>';
		echo '<p class="sc-help">' . esc_html__( 'Both stay as they are. They become versions of each other in their languages.', 'sitechorus' ) . '</p></details>';
	}

	/**
	 * "More": the change of what the post is among its versions, when one
	 * is offered, which acts at once because the same place takes it back;
	 * then "Unlink" with its confirmation for a post that is linked.
	 * Nothing when there is neither.
	 *
	 * @param WP_Post                  $post   Post.
	 * @param TranslationRows          $rows   Rows.
	 * @param string                   $back   This screen.
	 * @param array{role:?string}|null $change The role it can get (`TranslationRows::role_change()`).
	 */
	private static function render_more( WP_Post $post, TranslationRows $rows, string $back, ?array $change ): void {
		if ( null === $change && ! $rows->linked() ) {
			return;
		}

		echo '<details class="sc-more ' . ( $rows->linked() ? 'sc-box-unlink' : 'sc-box-role' ) . '"><summary>' . esc_html__( 'More', 'sitechorus' ) . '</summary>';

		if ( null !== $change ) {
			$form = EditorForms::form( EditorForms::SET_ROLE, ObjectRef::post( $post->ID ), $back );
			$role = $change['role'] ?? EditorForms::NO_ROLE;

			echo '<p><button type="submit" class="button" name="role" value="' . esc_attr( $role ) . '" form="' . esc_attr( $form ) . '" data-sitechorus-role="' . esc_attr( $role ) . '">' . esc_html( Labels::role_action( $change['role'], $rows->edition->name ) ) . '</button></p>';
		}

		if ( $rows->linked() ) {
			$form = EditorForms::form( EditorForms::UNLINK, ObjectRef::post( $post->ID ), $back );

			echo '<p>' . esc_html__( 'Unlink this page from its translations? Both stay as they are; they only stop being versions of each other.', 'sitechorus' ) . '</p>';
			echo '<p><button type="submit" class="button" form="' . esc_attr( $form ) . '">' . esc_html__( 'Unlink', 'sitechorus' ) . '</button></p>';
		}

		echo '</details>';
	}

	/**
	 * "Equivalent in other languages": the languages where the post has
	 * neither a version nor a market page, each with the page that stands
	 * for it there. Open when one is set.
	 *
	 * @param WP_Post         $post Post.
	 * @param TranslationRows $rows Rows.
	 * @param string          $back This screen.
	 */
	private static function render_equivalents( WP_Post $post, TranslationRows $rows, string $back ): void {
		$languages = $rows->without_page();

		if ( array() === $languages ) {
			return;
		}

		$equivalents = array();

		foreach ( $languages as $row ) {
			$entry = ( (array) ( $rows->item['equivalents'] ?? array() ) )[ $row['edition']->id ] ?? null;

			$equivalents[ $row['edition']->id ] = is_array( $entry ) ? $entry : null;
		}

		echo '<details class="sc-more sc-box-equivalents"' . ( array() === array_filter( $equivalents ) ? '' : ' open' ) . '><summary>' . esc_html__( 'Equivalent in other languages', 'sitechorus' ) . '</summary>';
		echo '<p class="sc-help">' . esc_html__( 'A page that stands for this one without being a version of it, such as the review of another shop. The language switcher leads there, and search engines are not told. Translations do not take it over: each version of this page has its own.', 'sitechorus' ) . '</p>';
		echo '<ul class="sc-box-rows">';

		foreach ( $languages as $row ) {
			self::render_equivalent( $post, $row['edition'], $equivalents[ $row['edition']->id ], $back );
		}

		echo '</ul></details>';
	}

	/**
	 * One language's equivalent: its title with "Remove", and a select of
	 * the pages written in that language behind "Choose…" or "Change".
	 * Says when it is not published, because the language switcher leads
	 * only to pages visitors can open.
	 *
	 * @param WP_Post                  $post       Post.
	 * @param Edition                  $edition    Language.
	 * @param array<string,mixed>|null $equivalent Its equivalent there (`Content\Equivalents::describe()`).
	 * @param string                   $back       This screen.
	 */
	private static function render_equivalent( WP_Post $post, Edition $edition, ?array $equivalent, string $back ): void {
		$form   = EditorForms::form( EditorForms::EQUIVALENT, ObjectRef::post( $post->ID ), $back, $edition->id );
		$select = 'sitechorus-equivalent-' . $post->ID . '-' . $edition->id;
		$id     = (int) ( $equivalent['id'] ?? 0 );
		/* translators: %s: Language name, such as "German (Austria)". */
		$hint = sprintf( __( 'the equivalent in %s', 'sitechorus' ), $edition->name );

		echo '<li class="sc-box-row">';
		self::render_name( $edition );
		echo '<input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" form="' . esc_attr( $form ) . '" />';

		if ( null !== $equivalent ) {
			echo '<span class="sc-box-actions">';

			if ( null === $equivalent['title'] ) {
				/* translators: %s: ID of a page. */
				echo '<span>' . esc_html( sprintf( __( 'Page %s', 'sitechorus' ), (string) $id ) ) . '</span>';
			} else {
				// A page the person may not edit opens at its public address.
				$address = get_edit_post_link( $id, 'raw' ) ?? (string) ( $equivalent['url'] ?? '' );
				$title   = '' === $equivalent['title'] ? __( '(no title)', 'sitechorus' ) : (string) $equivalent['title'];

				if ( '' === $address ) {
					echo '<span>' . esc_html( $title ) . '</span>';
				} else {
					Ui::link( $address, $title, 'link' );
				}

				if ( 'publish' !== $equivalent['status'] ) {
					echo ' <span class="sc-muted">' . esc_html__( 'Not published yet', 'sitechorus' ) . '</span>';
				}
			}

			echo ' <button type="submit" class="button-link" name="remove" value="1" form="' . esc_attr( $form ) . '">' . esc_html__( 'Remove', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $hint ) . '</span></button></span>';
		}//end if

		echo '<details class="sc-more sc-box-choose"><summary>' . ( null === $equivalent ? esc_html__( 'Choose…', 'sitechorus' ) : esc_html__( 'Change', 'sitechorus' ) ) . '<span class="screen-reader-text"> ' . esc_html( $hint ) . '</span></summary>';

		$pages = self::pages_in( $post->post_type, $edition );

		if ( array() === $pages ) {
			/* translators: %s: Language name, such as "German (Austria)". */
			echo '<p class="sc-help">' . esc_html( sprintf( __( 'No pages in %s yet.', 'sitechorus' ), $edition->name ) ) . '</p></details></li>';
			return;
		}

		/* translators: %s: Language name, such as "German (Austria)". */
		echo '<p><label for="' . esc_attr( $select ) . '">' . esc_html( sprintf( __( 'Page in %s', 'sitechorus' ), $edition->name ) ) . '</label><br />';
		echo '<select id="' . esc_attr( $select ) . '" name="page_id" form="' . esc_attr( $form ) . '" class="widefat">';

		foreach ( $pages as $page => $title ) {
			echo '<option value="' . esc_attr( (string) $page ) . '"' . selected( $page, $id, false ) . '>' . esc_html( '' === $title ? __( '(no title)', 'sitechorus' ) : $title ) . '</option>';
		}

		echo '</select></p><p><button type="submit" class="button" form="' . esc_attr( $form ) . '">' . ( 'post' === $post->post_type ? esc_html__( 'Use this post', 'sitechorus' ) : esc_html__( 'Use this page', 'sitechorus' ) ) . '</button></p></details></li>';
	}

	/**
	 * The newest posts of a type written in a language, to choose an
	 * equivalent from.
	 *
	 * @param string  $post_type Post type.
	 * @param Edition $edition   Language.
	 * @return array<int,string> Title by post ID.
	 */
	private static function pages_in( string $post_type, Edition $edition ): array {
		try {
			return ( new ContentCatalog() )->newest( Actor::current(), $post_type, $edition->id, self::PAGES );
		} catch ( ServiceError $error ) {
			unset( $error );
			return array();
		}
	}

	/**
	 * Posts of the same type in the other languages that can become this
	 * post's versions: not linked, or linked without a version in its
	 * language. By language name, then ID.
	 *
	 * @param WP_Post         $post Post.
	 * @param TranslationRows $rows Rows.
	 * @return array<string,array<int,string>>
	 */
	public static function candidates( WP_Post $post, TranslationRows $rows ): array {
		$catalog    = new ContentCatalog();
		$actor      = Actor::current();
		$candidates = array();

		foreach ( $rows->rows as $row ) {
			if ( ! in_array( $row['chip'], self::WITHOUT_VERSION, true ) ) {
				continue;
			}

			try {
				$items = $catalog->list(
					$actor,
					array(
						'kind'      => ObjectRef::POST,
						'post_type' => $post->post_type,
						'edition'   => $row['edition']->id,
					),
					self::CANDIDATES,
					null,
					false
				)['items'];
			} catch ( ServiceError $error ) {
				unset( $error );
				continue;
			}

			foreach ( $items as $item ) {
				$there = (array) ( ( (array) $item['translations'] )[ $rows->edition->id ] ?? array() );

				if ( null === $item['group'] || in_array( $there['status'] ?? null, array( 'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MARKET_PAGE ), true ) ) {
					$candidates[ $row['edition']->name ][ (int) $item['id'] ] = '' === (string) $item['title'] ? __( '(no title)', 'sitechorus' ) : (string) $item['title'];
				}
			}
		}//end foreach

		return $candidates;
	}

	/**
	 * Arguments of side by side and What changed for an original and a language.
	 *
	 * @param int    $original Original post ID.
	 * @param string $edition  Language ID.
	 * @return array<string,string>
	 */
	public static function compare_args( int $original, string $edition ): array {
		return array(
			'kind'    => ObjectRef::POST,
			'id'      => (string) $original,
			'edition' => $edition,
		);
	}

	/**
	 * A post's title for people, empty when the person may not read the
	 * post (a draft of someone else).
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	public static function title( int $id ): string {
		if ( 'publish' !== get_post_status( $id ) && ! current_user_can( 'edit_post', $id ) ) {
			return '';
		}

		$title = get_the_title( $id );

		return '' === $title ? __( '(no title)', 'sitechorus' ) : $title;
	}
}
