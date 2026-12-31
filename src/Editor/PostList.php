<?php
/**
 * SiteChorus in WordPress's post lists.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslateButton;
use SiteChorus\Admin\TranslateDialog;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Admin\Ui;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\TranslationActions;
use stdClass;
use WP_Post;
use WP_Query;

/**
 * Every translatable post type's list (`ux.md` 5.10): the "Languages"
 * column after the title, the "All languages" filter next to the date
 * filter, the bulk actions "Translate…" and "Mark as up to date", the row
 * actions "Translate" and "Side by side", and a "Language" select in quick
 * edit for posts that are not linked. Screen Options can hide the column
 * like any other.
 *
 * @phpstan-import-type State from ListColumns
 */
final class PostList {

	/**
	 * Query argument of the language filter.
	 */
	public const FILTER = 'sitechorus_language';

	public const BULK_TRANSLATE = 'sitechorus_translate';
	public const BULK_MARK      = 'sitechorus_mark';

	/**
	 * Query argument of the result of "Mark as up to date": how many of the
	 * checked posts it left as they are were up to date already.
	 */
	private const CURRENT = 'sitechorus_current';

	/**
	 * Nonce of the quick edit field.
	 */
	public const QUICK_NONCE = 'sitechorus_quick_edit';

	/**
	 * Most posts one bulk action sends to the Translate dialog.
	 */
	public const MAX_BULK = 100;

	/**
	 * Most rows whose states are read at once.
	 */
	private const ROWS_AT_ONCE = 200;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'load-edit.php', array( self::class, 'on_load' ), 10, 0 );
		add_action( 'wp_ajax_inline-save', array( self::class, 'on_quick_edit' ), 0, 0 );
		add_action( 'pre_get_posts', array( self::class, 'filter_query' ), 10, 1 );
		add_action( 'save_post', array( self::class, 'save_quick_edit' ), 20, 2 );
		add_action( 'admin_init', array( self::class, 'register_quick_edit' ), 10, 0 );
	}

	/**
	 * On a translatable post type's list: the column, the filter, the bulk
	 * and row actions, the stylesheet and the Translate dialog.
	 */
	public static function on_load(): void {
		$type = self::list_type();

		if ( null === $type ) {
			return;
		}

		self::add_to_rows( $type );
		add_action( 'restrict_manage_posts', array( self::class, 'render_filter' ), 10, 2 );
		add_filter( 'bulk_post_updated_messages', array( self::class, 'bulk_messages' ), 10, 2 );
		add_filter( 'removable_query_args', array( self::class, 'removable_query_args' ), 10, 1 );

		if ( current_user_can( Capabilities::TRANSLATE ) ) {
			add_filter( 'bulk_actions-edit-' . $type, array( self::class, 'bulk_actions' ) );
			add_filter( 'handle_bulk_actions-edit-' . $type, array( self::class, 'handle_bulk' ), 10, 3 );
		}

		add_action(
			'admin_enqueue_scripts',
			static function (): void {
				Ui::enqueue_stylesheet();
				TranslateDialog::enqueue();
			},
			10,
			0
		);
	}

	/**
	 * Quick edit is about to be saved. WordPress answers with the post's row,
	 * which takes the place of the one in the list.
	 */
	public static function on_quick_edit(): void {
		if ( ! isset( $_POST['_inline_edit'], $_POST['post_type'] ) || false === wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_inline_edit'] ) ), 'inlineeditnonce' ) ) {
			return;
		}

		$type = sanitize_key( wp_unslash( $_POST['post_type'] ) );

		if ( ( new TranslatableTypes() )->is_post_type( $type ) ) {
			self::add_to_rows( $type );
		}
	}

	/**
	 * What a row of a list shows: the column and the row actions.
	 *
	 * @param string $type Post type of the list.
	 */
	private static function add_to_rows( string $type ): void {
		add_filter( 'manage_' . $type . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . $type . '_posts_custom_column', array( self::class, 'render_cell' ), 10, 2 );
		add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( self::class, 'row_actions' ), 10, 2 );
	}

	/**
	 * Quick edit's field, registered for the AJAX save too.
	 */
	public static function register_quick_edit(): void {
		add_action( 'quick_edit_custom_box', array( self::class, 'render_quick_edit' ), 10, 2 );
	}

	/**
	 * The post type of the list on screen, when it is translatable.
	 *
	 * @return string|null
	 */
	private static function list_type(): ?string {
		$type = Ui::query_arg( 'post_type' );
		$type = '' === $type ? 'post' : $type;

		return ( new TranslatableTypes() )->is_post_type( $type ) ? $type : null;
	}

	/**
	 * The "Languages" column after the title.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public static function columns( array $columns ): array {
		return ListColumns::add_column( $columns, 'title' );
	}

	/**
	 * A row's cell. The first one reads the whole page's states.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 */
	public static function render_cell( string $column, int $post_id ): void {
		if ( ListColumns::COLUMN !== $column ) {
			return;
		}

		self::prime_page( $post_id );

		echo wp_kses( ListColumns::cell( ObjectRef::POST, $post_id, get_the_title( $post_id ) ), ListColumns::ALLOWED_HTML );
	}

	/**
	 * Read the states of every row of the list's page in one query. The
	 * first row's actions come before its cell, so both ask for the page.
	 * For pages WordPress hands over the whole site, as IDs with their
	 * parents, and picks the rows to show itself: those are read in groups.
	 *
	 * @param int $post_id Post ID of the row.
	 */
	private static function prime_page( int $post_id ): void {
		global $wp_query;

		if ( ! $wp_query instanceof WP_Query || ! is_array( $wp_query->posts ) ) {
			return;
		}

		$rows  = array_values( array_map( static fn ( mixed $row ): int => (int) ( $row instanceof WP_Post || $row instanceof stdClass ? $row->ID : $row ), $wp_query->posts ) );
		$group = intdiv( (int) array_search( $post_id, $rows, true ), self::ROWS_AT_ONCE );

		ListColumns::prime( ObjectRef::POST, array_slice( $rows, $group * self::ROWS_AT_ONCE, self::ROWS_AT_ONCE ) );
	}

	/**
	 * "All languages" next to the date filter.
	 *
	 * @param string $post_type Post type.
	 * @param string $which     `top` or `bottom`.
	 */
	public static function render_filter( string $post_type, string $which = 'top' ): void {
		if ( 'top' !== $which || ! ( new TranslatableTypes() )->is_post_type( $post_type ) ) {
			return;
		}

		$current = Ui::query_arg( self::FILTER );

		echo '<label for="sitechorus-language-filter" class="screen-reader-text">' . esc_html__( 'Filter by language', 'sitechorus' ) . '</label>';
		echo '<select name="' . esc_attr( self::FILTER ) . '" id="sitechorus-language-filter">';
		echo '<option value="">' . esc_html__( 'All languages', 'sitechorus' ) . '</option>';

		foreach ( ( new EditionRegistry() )->all() as $edition ) {
			echo '<option value="' . esc_attr( $edition->id ) . '"' . selected( $current, $edition->id, false ) . '>' . esc_html( $edition->name ) . '</option>';
		}

		echo '</select>';
	}

	/**
	 * Limit the list to the chosen language, through the query's own
	 * `edition` argument (Query filtering).
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter_query( WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || 'edit.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return;
		}

		$edition = Ui::query_arg( self::FILTER );

		if ( '' !== $edition && null !== self::list_type() && ( new EditionRegistry() )->has( $edition ) ) {
			$query->set( 'edition', $edition );
		}
	}

	/**
	 * Bulk actions "Translate…" and "Mark as up to date".
	 *
	 * @param array<string,string> $actions Actions.
	 * @return array<string,string>
	 */
	public static function bulk_actions( array $actions ): array {
		$actions[ self::BULK_TRANSLATE ] = __( 'Translate…', 'sitechorus' );
		$actions[ self::BULK_MARK ]      = __( 'Mark as up to date', 'sitechorus' );

		return $actions;
	}

	/**
	 * Handle a bulk action: "Translate…" goes to the Translate dialog's page
	 * with the checked posts; "Mark as up to date" marks the checked
	 * translations, and the translations of checked originals that need it.
	 *
	 * @param string $redirect Address WordPress goes to.
	 * @param string $action   Bulk action.
	 * @param int[]  $post_ids Checked posts.
	 * @phpstan-param list<int|string> $post_ids
	 * @return string
	 */
	public static function handle_bulk( string $redirect, string $action, array $post_ids ): string {
		if ( ! in_array( $action, array( self::BULK_TRANSLATE, self::BULK_MARK ), true ) ) {
			return $redirect;
		}

		check_admin_referer( 'bulk-posts' );

		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to translate on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$ids = array_slice( array_values( array_filter( array_map( 'intval', $post_ids ) ) ), 0, self::MAX_BULK );

		if ( self::BULK_TRANSLATE === $action ) {
			ListColumns::prime( ObjectRef::POST, $ids );

			// Into every language one of the checked posts misses, as the row action offers.
			$registry = new EditionRegistry();
			$missing  = array();
			foreach ( $ids as $id ) {
				$missing = array_merge( $missing, self::missing_editions( $id, $registry ) );
			}

			$order   = array_map( static fn ( $edition ): string => $edition->id, $registry->all() );
			$missing = array_values( array_intersect( $order, $missing ) );

			return TranslateRequest::objects( array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), $ids ), $missing, 'posts' )->url();
		}

		return add_query_arg( self::mark( Actor::current(), $ids ), remove_query_arg( array( 'sitechorus_marked', self::CURRENT, 'updated', 'locked' ), $redirect ) );
	}

	/**
	 * Mark the checked posts' translations as up to date, as `POST
	 * /content/post/{id}/mark-up-to-date` does for each. `locked` counts the
	 * checked posts left as they are, and `CURRENT` those of them that are
	 * left because every translation they have is up to date already.
	 *
	 * @param Actor $actor Who marks them.
	 * @param int[] $ids   Checked posts.
	 * @phpstan-param list<int> $ids
	 * @return array<string,string>
	 */
	public static function mark( Actor $actor, array $ids ): array {
		ListColumns::prime( ObjectRef::POST, $ids );

		$pairs   = array();
		$left    = 0;
		$current = 0;

		foreach ( $ids as $id ) {
			$states   = ListColumns::states( ObjectRef::POST, $id );
			$original = null;
			$found    = false;

			foreach ( $states as $state ) {
				if ( 'original' === $state['role'] ) {
					$original = $state['id'];
				}
			}

			foreach ( null === $original ? array() : $states as $state ) {
				$chip = ListColumns::chip_of( ObjectRef::POST, $state );

				// A checked translation is marked; a checked original marks those that need it.
				if ( 'original' !== $chip && ( $state['id'] === $id || ( $id === $original && in_array( $chip, array( 'outdated', 'unknown_baseline' ), true ) ) ) ) {
					// Through the post it was made from, which can be another translation.
					$pairs[ $state['id'] ] = array( GroupMeta::read( ObjectRef::post( $state['id'] ) )['source_id'] ?? (int) $original, $state['edition'] );
					$found                 = true;
				}
			}

			if ( ! $found ) {
				++$left;
				$current += self::is_current( $states ) ? 1 : 0;
			}
		}//end foreach

		$actions = new TranslationActions();
		$marked  = 0;

		foreach ( $pairs as $pair ) {
			try {
				$actions->mark_up_to_date( $actor, $pair[0], $pair[1], false );
				++$marked;
			} catch ( ServiceError $error ) {
				unset( $error );
				++$left;
			}
		}

		return array(
			'sitechorus_marked' => '1',
			self::CURRENT       => (string) $current,
			'updated'           => (string) $marked,
			'locked'            => (string) $left,
		);
	}

	/**
	 * Whether a post has translations and every one of them is up to date,
	 * drafts included, so there is nothing to mark. A translation in the
	 * trash is none.
	 *
	 * @param array $states Members of the post's group.
	 * @phpstan-param list<State> $states
	 * @return bool
	 */
	private static function is_current( array $states ): bool {
		$translations = array_filter( $states, static fn ( array $state ): bool => GroupMeta::ROLE_ORIGINAL !== $state['role'] && ! $state['trashed'] );
		$open         = array_filter( $translations, static fn ( array $state ): bool => ! $state['baseline'] || $state['needs_update'] || $state['conflicts'] > 0 );

		return array() !== $translations && array() === $open;
	}

	/**
	 * The result of "Mark as up to date" in WordPress's own message under
	 * the list's header: `updated` counts the marked translations,
	 * `locked` the checked posts left as they are, with the reason: up to
	 * date already, or nothing to mark. SiteChorus adds no notice of its
	 * own to the list.
	 *
	 * @param mixed $messages Messages by post type and count key.
	 * @param mixed $counts   Counts by key.
	 * @return mixed
	 */
	public static function bulk_messages( mixed $messages, mixed $counts ): mixed {
		$type = self::list_type();

		if ( '' === Ui::query_arg( 'sitechorus_marked' ) || null === $type || ! is_array( $messages ) || ! is_array( $counts ) ) {
			return $messages;
		}

		$marked  = (int) ( $counts['updated'] ?? 0 );
		$left    = (int) ( $counts['locked'] ?? 0 );
		$current = min( $left, (int) Ui::query_arg( self::CURRENT ) );
		$others  = $left - $current;

		/* translators: %s: Number of checked posts. */
		$up_to_date = _n( '%s checked post is up to date already.', '%s checked posts are up to date already.', $current, 'sitechorus' );
		/* translators: %s: Number of checked posts. */
		$nothing = _n( '%s checked post has no translation to mark, or you may not change it. It is left as it is.', '%s checked posts have no translation to mark, or you may not change them. They are left as they are.', $others, 'sitechorus' );

		$messages[ $type ] = array(
			/* translators: %s: Number of translations. */
			'updated' => _n( 'Marked %s translation as up to date.', 'Marked %s translations as up to date.', $marked, 'sitechorus' ),
			// WordPress puts the number of all posts left as they are into the message; with both reasons each sentence has its own number already.
			'locked'  => match ( true ) {
				$current < 1 => $nothing,
				$others < 1  => $up_to_date,
				default      => sprintf( $up_to_date, number_format_i18n( $current ) ) . ' ' . sprintf( $nothing, number_format_i18n( $others ) ),
			},
		) + ( is_array( $messages[ $type ] ?? null ) ? $messages[ $type ] : array() );

		return $messages;
	}

	/**
	 * Drop the markers of SiteChorus's bulk result from the address once
	 * it was shown, as WordPress does with its own.
	 *
	 * @param mixed $args Query arguments.
	 * @return mixed
	 */
	public static function removable_query_args( mixed $args ): mixed {
		if ( is_array( $args ) ) {
			$args[] = 'sitechorus_marked';
			$args[] = self::CURRENT;
		}

		return $args;
	}

	/**
	 * Row actions: "Translate" for a post with a missing language, "Side
	 * by side" for a translation.
	 *
	 * @param array<string,string> $actions Actions.
	 * @param mixed                $post    Post.
	 * @return array<string,string>
	 */
	public static function row_actions( array $actions, mixed $post ): array {
		if ( ! $post instanceof WP_Post || ! current_user_can( Capabilities::TRANSLATE ) || ! ( new TranslatableTypes() )->is_post_type( $post->post_type ) || 'trash' === $post->post_status ) {
			return $actions;
		}

		self::prime_page( $post->ID );

		$states   = ListColumns::states( ObjectRef::POST, $post->ID );
		$own      = null;
		$original = $post->ID;

		foreach ( $states as $state ) {
			if ( $state['id'] === $post->ID ) {
				$own = $state;
			}

			if ( 'original' === $state['role'] ) {
				$original = $state['id'];
			}
		}

		$title = get_the_title( $post );

		if ( null !== $own && '' !== $own['group'] && 'original' !== $own['role'] && $original !== $post->ID ) {
			$actions['sitechorus_compare'] = sprintf(
				'<a href="%s">%s<span class="screen-reader-text"> %s</span></a>',
				esc_url( Screens::url( Screens::COMPARE, ClassicBox::compare_args( $original, $own['edition'] ) ) ),
				esc_html__( 'Side by side', 'sitechorus' ),
				esc_html( $title )
			);

			return $actions;
		}

		$missing = self::missing_editions( $post->ID, new EditionRegistry() );

		if ( array() !== $missing ) {
			$actions['sitechorus_translate'] = TranslateButton::markup( __( 'Translate', 'sitechorus' ), TranslateRequest::objects( array( ObjectRef::post( $post->ID ) ), $missing, 'posts' ), 'link', $title, $title );
		}

		return $actions;
	}

	/**
	 * The languages a post has no version in, in display order; a
	 * translation in the trash is none, an adapted version in the trash is
	 * one. A post without its language yet counts as the main language. A
	 * language that shows the post as a market page is not one of them:
	 * visitors see the page there. A post kept only in its own language
	 * misses none.
	 *
	 * @param int             $post_id  Post ID.
	 * @param EditionRegistry $registry Editions.
	 * @return list<string> Edition IDs.
	 */
	private static function missing_editions( int $post_id, EditionRegistry $registry ): array {
		$editions = array();
		$own      = null;
		$original = $post_id;

		foreach ( ListColumns::states( ObjectRef::POST, $post_id ) as $state ) {
			if ( $state['id'] === $post_id ) {
				$own = $state['edition'];
			} elseif ( ListColumns::is_trashed_version( $state ) ) {
				continue;
			}

			$editions[ $state['edition'] ] = true;

			if ( 'original' === $state['role'] ) {
				$original = $state['id'];
			}
		}

		if ( GroupMeta::is_market_only( ObjectRef::post( $original ) ) ) {
			return array();
		}

		$editions[ $own ?? $registry->main()->id ] = true;
		$missing                                   = array();

		foreach ( $registry->all() as $edition ) {
			if ( ! isset( $editions[ $edition->id ] ) && ! ListColumns::shows_as_market_page( $original, $edition ) ) {
				$missing[] = $edition->id;
			}
		}

		return $missing;
	}

	/**
	 * Quick edit's "Language" select. The admin script shows it only for
	 * posts that are not linked, with the row's language chosen.
	 *
	 * @param string $column    Column key.
	 * @param string $post_type Post type.
	 */
	public static function render_quick_edit( string $column, string $post_type ): void {
		if ( ListColumns::COLUMN !== $column || ! current_user_can( Capabilities::TRANSLATE ) || ! ( new TranslatableTypes() )->is_post_type( $post_type ) ) {
			return;
		}

		echo '<fieldset class="inline-edit-col-right sitechorus-quick-edit" hidden><div class="inline-edit-col"><label class="inline-edit-group">';
		echo '<span class="title">' . esc_html__( 'Language', 'sitechorus' ) . '</span> <select name="' . esc_attr( self::FILTER ) . '" disabled>';

		foreach ( ( new EditionRegistry() )->all() as $edition ) {
			echo '<option value="' . esc_attr( $edition->id ) . '">' . esc_html( $edition->name ) . '</option>';
		}

		echo '</select></label>';
		wp_nonce_field( self::QUICK_NONCE, self::QUICK_NONCE, false );
		echo '</div></fieldset>';

		self::quick_edit_script();
	}

	/**
	 * Fill quick edit's select from the row: the row's language, shown and
	 * sent only for a post that is not linked.
	 */
	private static function quick_edit_script(): void {
		static $printed = false;

		if ( $printed ) {
			return;
		}

		$printed = true;

		wp_add_inline_script(
			'inline-edit-post',
			"(function(){if(!window.inlineEditPost){return;}var edit=window.inlineEditPost.edit;window.inlineEditPost.edit=function(id){var result=edit.apply(this,arguments);var postId=typeof id==='object'?this.getId(id):id;var row=document.getElementById('post-'+postId);var cell=row&&row.querySelector('[data-sitechorus-language]');var form=document.getElementById('edit-'+postId);var box=form&&form.querySelector('.sitechorus-quick-edit');if(!box){return result;}var select=box.querySelector('select');var unlinked=!!cell&&cell.getAttribute('data-sitechorus-linked')==='0';box.hidden=!unlinked;select.disabled=!unlinked;if(cell){select.value=cell.getAttribute('data-sitechorus-language');}return result;};})();"
		);
	}

	/**
	 * The language quick edit's form chooses for the post it saves, or null
	 * when it chooses none. Counts only in WordPress's quick edit request,
	 * with the field's own nonce and the capability.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	public static function chosen_language( int $post_id ): ?string {
		if ( ! wp_doing_ajax() || ! isset( $_POST[ self::QUICK_NONCE ] ) ) {
			return null;
		}

		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::QUICK_NONCE ] ) ), self::QUICK_NONCE ) || ! current_user_can( Capabilities::TRANSLATE ) ) {
			return null;
		}

		if ( ! isset( $_POST['action'], $_POST['post_ID'], $_POST[ self::FILTER ] ) || 'inline-save' !== sanitize_key( wp_unslash( $_POST['action'] ) ) || absint( wp_unslash( $_POST['post_ID'] ) ) !== $post_id ) {
			return null;
		}

		return sanitize_key( wp_unslash( $_POST[ self::FILTER ] ) );
	}

	/**
	 * Save quick edit's language for a post that is not linked. Runs after
	 * WordPress's own checks. A refusal (linked, or the address is taken in
	 * that language) is shown in quick edit's error line. Other posts saved
	 * in the same request, such as the revision WordPress keeps, are left
	 * alone.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public static function save_quick_edit( int $post_id, mixed $post ): void {
		$edition = $post instanceof WP_Post ? self::chosen_language( $post_id ) : null;

		if ( null === $edition ) {
			return;
		}

		try {
			( new EditionAssignments() )->change_unlinked( Actor::current(), ObjectRef::post( $post_id ), $edition );
		} catch ( ServiceError $error ) {
			wp_die( esc_html( $error->getMessage() ) );
		}
	}
}
