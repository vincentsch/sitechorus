<?php
/**
 * SiteChorus on WordPress's term screens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\NotInMarket;
use SiteChorus\Admin\Ui;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationState;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use WP_Term;

/**
 * Term edit screens of every translatable taxonomy get a "Translations"
 * section under the term's fields (`ux.md` 5.9): the term's language (a
 * select for terms that are not linked), then one row per other language:
 * "English · Missing" with "Add the English version" and "Link an existing
 * category…", or "English · Blumen" linking to that term. In a language that
 * shows market pages the chip of a term without a version is "Market page",
 * linked to the archive there, or "Not in this market" with the line that
 * says why and its step. Term lists get the "Languages" column
 * (`ListColumns`).
 *
 * @phpstan-import-type Row from TranslationRows
 */
final class TermScreen {

	/**
	 * Most terms listed per language in "Link an existing …".
	 */
	public const CANDIDATES = 200;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'load-term.php', array( self::class, 'on_load' ), 10, 0 );
		add_action( 'load-edit-tags.php', array( self::class, 'on_load' ), 10, 0 );
		add_action( 'wp_ajax_inline-save-tax', array( self::class, 'on_row_answer' ), 0, 0 );
		add_action( 'wp_ajax_add-tag', array( self::class, 'on_row_answer' ), 0, 0 );
	}

	/**
	 * On a translatable taxonomy's screens: the section, the column and the
	 * stylesheet.
	 */
	public static function on_load(): void {
		$taxonomy = Ui::query_arg( 'taxonomy' );
		$taxonomy = '' === $taxonomy ? 'post_tag' : $taxonomy;

		if ( ! ( new TranslatableTypes() )->is_taxonomy( $taxonomy ) ) {
			return;
		}

		add_action( $taxonomy . '_edit_form', array( self::class, 'render' ), 10, 2 );
		self::add_to_rows( $taxonomy );
		add_action( 'admin_enqueue_scripts', array( Ui::class, 'enqueue_stylesheet' ), 10, 0 );
	}

	/**
	 * Quick edit is about to be saved, or a term added on the list's screen.
	 * WordPress answers with the term's row, which goes into the list.
	 */
	public static function on_row_answer(): void {
		$quick_edit = isset( $_POST['_inline_edit'] ) && false !== wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_inline_edit'] ) ), 'taxinlineeditnonce' );
		$added      = isset( $_POST['_wpnonce_add-tag'] ) && false !== wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce_add-tag'] ) ), 'add-tag' );

		if ( ! $quick_edit && ! $added ) {
			return;
		}

		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : 'post_tag';

		if ( ( new TranslatableTypes() )->is_taxonomy( $taxonomy ) ) {
			self::add_to_rows( $taxonomy );
		}
	}

	/**
	 * What a row of a list shows: the column.
	 *
	 * @param string $taxonomy Taxonomy of the list.
	 */
	private static function add_to_rows( string $taxonomy ): void {
		add_filter( 'manage_edit-' . $taxonomy . '_columns', array( self::class, 'columns' ) );
		add_filter( 'manage_' . $taxonomy . '_custom_column', array( self::class, 'cell' ), 10, 3 );
	}

	/**
	 * The "Languages" column after the name.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public static function columns( array $columns ): array {
		return ListColumns::add_column( $columns, 'name' );
	}

	/**
	 * A row's cell. The first one reads the whole page's states.
	 *
	 * @param string $content Content so far.
	 * @param string $column  Column key.
	 * @param int    $term_id Term ID.
	 * @return string
	 */
	public static function cell( string $content, string $column, int $term_id ): string {
		if ( ListColumns::COLUMN !== $column ) {
			return $content;
		}

		global $wp_list_table;

		if ( is_object( $wp_list_table ) && isset( $wp_list_table->items ) && is_array( $wp_list_table->items ) ) {
			ListColumns::prime( ObjectRef::TERM, array_values( array_map( static fn ( mixed $term ): int => $term instanceof WP_Term ? $term->term_id : (int) $term, $wp_list_table->items ) ) );
		}

		$term = get_term( $term_id );

		return $content . ListColumns::cell( ObjectRef::TERM, $term_id, $term instanceof WP_Term ? $term->name : '' );
	}

	/**
	 * The "Translations" section.
	 *
	 * @param mixed  $term     Term.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function render( mixed $term, string $taxonomy ): void {
		if ( ! $term instanceof WP_Term ) {
			return;
		}

		$registry = new EditionRegistry();
		$rows     = TranslationRows::for_current_user( ObjectRef::term( $term->term_id ), $registry );

		echo '<div class="sitechorus-admin sitechorus-term-translations"><h2>' . esc_html__( 'Translations', 'sitechorus' ) . '</h2>';
		EditorForms::render_notice();

		if ( null === $rows ) {
			echo '<p class="sc-muted">' . esc_html__( 'The translations could not be loaded. Reload the page.', 'sitechorus' ) . '</p></div>';
			return;
		}

		$back = admin_url( 'term.php?taxonomy=' . rawurlencode( $taxonomy ) . '&tag_ID=' . $term->term_id );

		self::render_language( $term, $rows, $registry, $back );

		echo '<table class="form-table sc-term-rows" role="presentation"><tbody>';

		foreach ( $rows->rows as $row ) {
			self::render_row( $term, $rows, $row, $back );
		}

		echo '</tbody></table>';

		if ( ! $rows->can_translate ) {
			echo '<p class="sc-help">' . esc_html__( 'Ask an administrator to let you translate.', 'sitechorus' ) . '</p>';
		} elseif ( $rows->linked() ) {
			$form = EditorForms::form( EditorForms::UNLINK, ObjectRef::term( $term->term_id ), $back );

			echo '<details class="sc-more"><summary>' . esc_html__( 'More', 'sitechorus' ) . '</summary>';
			echo '<p>' . esc_html__( 'Unlink this term from its translations? Both stay as they are; they only stop being versions of each other.', 'sitechorus' ) . '</p>';
			echo '<p><button type="submit" class="button" form="' . esc_attr( $form ) . '">' . esc_html__( 'Unlink', 'sitechorus' ) . '</button></p></details>';
		}

		echo '</div>';
	}

	/**
	 * The term's language, with a select for a term that is not linked.
	 *
	 * @param WP_Term         $term     Term.
	 * @param TranslationRows $rows     Rows.
	 * @param EditionRegistry $registry Editions.
	 * @param string          $back     This screen.
	 */
	private static function render_language( WP_Term $term, TranslationRows $rows, EditionRegistry $registry, string $back ): void {
		if ( $rows->linked() || ! $rows->can_translate ) {
			echo '<p><strong>' . esc_html( $rows->is_translation() ? sprintf( /* translators: %s: Language name. */ __( '%s version', 'sitechorus' ), $rows->edition->name ) : $rows->language_line( $registry ) ) . '</strong></p>';
			return;
		}

		$form   = EditorForms::form( EditorForms::SET_LANGUAGE, ObjectRef::term( $term->term_id ), $back );
		$select = 'sitechorus-term-language-' . $term->term_id;

		echo '<p><label for="' . esc_attr( $select ) . '">' . esc_html__( 'Language', 'sitechorus' ) . '</label> ';
		echo '<select id="' . esc_attr( $select ) . '" name="edition" form="' . esc_attr( $form ) . '">';

		foreach ( $registry->all() as $edition ) {
			echo '<option value="' . esc_attr( $edition->id ) . '"' . selected( $edition->id, $rows->edition->id, false ) . '>' . esc_html( $edition->name ) . '</option>';
		}

		echo '</select> <button type="submit" class="button" form="' . esc_attr( $form ) . '">' . esc_html__( 'Save language', 'sitechorus' ) . '</button></p>';
		echo '<p class="sc-help">' . esc_html__( 'Linked terms cannot change language. Unlink first.', 'sitechorus' ) . '</p>';
	}

	/**
	 * One language's row.
	 *
	 * @param WP_Term         $term Term.
	 * @param TranslationRows $rows Rows.
	 * @param array           $row  Row.
	 * @phpstan-param Row $row
	 * @param string          $back This screen.
	 */
	private static function render_row( WP_Term $term, TranslationRows $rows, array $row, string $back ): void {
		$edition = $row['edition'];

		echo '<tr><th scope="row">' . esc_html( $edition->name );

		if ( ! $edition->is_live() ) {
			echo ' ';
			Ui::pill( 'hidden', __( 'Hidden', 'sitechorus' ) );
		}

		echo '</th><td>';

		if ( null !== $row['id'] ) {
			$other = get_term( $row['id'] );
			$name  = $other instanceof WP_Term ? $other->name : '';

			if ( 'original' === $row['chip'] ) {
				echo '<span class="sc-muted">' . esc_html__( 'Original', 'sitechorus' ) . '</span> ';
			}

			Ui::link( admin_url( 'term.php?taxonomy=' . rawurlencode( $term->taxonomy ) . '&tag_ID=' . $row['id'] ), '' === $name ? __( '(no name)', 'sitechorus' ) : $name, 'link' );
			echo '</td></tr>';
			return;
		}

		Ui::chip( $row['tone'], $row['label'], $rows->market_url( $edition->id ), '' === $rows->market_url( $edition->id ) ? '' : $term->name );
		NotInMarket::render_line( $rows->market_reason( $edition ) );

		if ( $rows->can_translate ) {
			$step = $rows->market_step( $edition );

			if ( null !== $step ) {
				echo ' ';
				Ui::link( $step['url'], $step['label'], 'link' );
			}

			self::render_missing_actions( $term, $rows, $edition, $back );
		}

		echo '</td></tr>';
	}

	/**
	 * "Add the English version" and "Link an existing category…".
	 *
	 * @param WP_Term         $term    Term.
	 * @param TranslationRows $rows    Rows.
	 * @param Edition         $edition The missing language.
	 * @param string          $back    This screen.
	 */
	private static function render_missing_actions( WP_Term $term, TranslationRows $rows, Edition $edition, string $back ): void {
		$ref      = ObjectRef::term( $rows->original );
		$add      = EditorForms::form( EditorForms::ADD_TERM, $ref, $back );
		$singular = self::singular( $term->taxonomy );

		echo ' <button type="submit" class="button" name="edition" value="' . esc_attr( $edition->id ) . '" form="' . esc_attr( $add ) . '">';
		/* translators: %s: Language name. */
		echo esc_html( sprintf( __( 'Add the %s version', 'sitechorus' ), $edition->name ) ) . '</button>';

		$candidates = self::candidates( $term, $rows, $edition );

		/* translators: %s: Singular name of the taxonomy, such as "category". */
		echo ' <details class="sc-more sc-term-link"><summary>' . esc_html( sprintf( __( 'Link an existing %s…', 'sitechorus' ), $singular ) ) . '</summary>';

		// As on posts: always offered, and it says why when nothing can be linked.
		if ( array() === $candidates ) {
			/* translators: 1: Plural name of the taxonomy, such as "categories", 2: Language name. */
			echo '<p class="sc-help">' . esc_html( sprintf( __( 'No %1$s in %2$s can be linked. Each language can have one version.', 'sitechorus' ), self::plural( $term->taxonomy ), $edition->name ) ) . '</p></details>';
			return;
		}

		$link   = EditorForms::form( EditorForms::LINK, ObjectRef::term( $term->term_id ), $back, $edition->id );
		$select = 'sitechorus-term-link-' . $term->term_id . '-' . $edition->id;

		echo '<p>';
		/* translators: 1: Singular name of the taxonomy, 2: Language name. */
		echo '<label for="' . esc_attr( $select ) . '">' . esc_html( sprintf( __( '%1$s in %2$s', 'sitechorus' ), ucfirst( $singular ), $edition->name ) ) . '</label> ';
		echo '<select id="' . esc_attr( $select ) . '" name="with" form="' . esc_attr( $link ) . '">';

		foreach ( $candidates as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $name ) . '</option>';
		}

		echo '</select> <button type="submit" class="button" form="' . esc_attr( $link ) . '">' . esc_html__( 'Link', 'sitechorus' ) . '</button></p></details>';
	}

	/**
	 * Terms of the taxonomy in a language that can become this term's
	 * version: not linked, or linked without a version in its language,
	 * whether or not that language shows their archives.
	 *
	 * @param WP_Term         $term    Term.
	 * @param TranslationRows $rows    Rows.
	 * @param Edition         $edition Language.
	 * @return array<int,string>
	 */
	private static function candidates( WP_Term $term, TranslationRows $rows, Edition $edition ): array {
		try {
			$items = ( new ContentCatalog() )->list(
				Actor::current(),
				array(
					'kind'     => ObjectRef::TERM,
					'taxonomy' => $term->taxonomy,
					'edition'  => $edition->id,
				),
				self::CANDIDATES
			)['items'];
		} catch ( ServiceError $error ) {
			unset( $error );
			return array();
		}

		$candidates = array();

		foreach ( $items as $item ) {
			$there = (array) ( ( (array) $item['translations'] )[ $rows->edition->id ] ?? array() );

			if ( null === $item['group'] || in_array( $there['status'] ?? null, array( 'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MARKET_PAGE ), true ) ) {
				$candidates[ (int) $item['id'] ] = (string) $item['title'];
			}
		}

		return $candidates;
	}

	/**
	 * The taxonomy's singular name in lower case: "category", "tag".
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	private static function singular( string $taxonomy ): string {
		$object = get_taxonomy( $taxonomy );
		$name   = false !== $object && is_string( $object->labels->singular_name ?? null ) ? $object->labels->singular_name : __( 'term', 'sitechorus' );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
	}

	/**
	 * Plural name of a taxonomy in lowercase, for sentences: "categories".
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	private static function plural( string $taxonomy ): string {
		$object = get_taxonomy( $taxonomy );
		$name   = false !== $object && is_string( $object->labels->name ?? null ) ? $object->labels->name : __( 'categories or tags', 'sitechorus' );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
	}
}
