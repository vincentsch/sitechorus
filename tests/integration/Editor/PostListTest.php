<?php
/**
 * SiteChorus in WordPress's post lists: the column, the language filter,
 * bulk actions, row actions and quick edit.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Admin\TranslateButton;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Editor\PostList;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\EditorScreensTestCase;
use WP_Query;
use WPDieException;

final class PostListTest extends EditorScreensTestCase {

	public function tear_down(): void {
		remove_all_filters( 'wp_doing_ajax' );
		remove_action( 'pre_get_posts', array( PostList::class, 'filter_query' ) );
		set_current_screen( 'front' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		unset( $GLOBALS['pagenow'] );

		parent::tear_down();
	}

	/**
	 * Originals with a German translation in each state, and one without.
	 *
	 * @return array<string,int>
	 */
	private function fixture(): array {
		$posts = array(
			'missing'  => $this->post( 'Pruning roses' ),
			'current'  => $this->post( 'Sowing beans' ),
			'outdated' => $this->post( 'Watering tomatoes' ),
			'draft'    => $this->post( 'Mulching beds' ),
		);

		$posts['current_de']  = $this->copy( $posts['current'] );
		$posts['outdated_de'] = $this->copy( $posts['outdated'] );
		$posts['draft_de']    = $this->copy( $posts['draft'], 'de', 'draft' );

		wp_update_post(
			array(
				'ID'           => $posts['outdated'],
				'post_content' => '<!-- wp:paragraph --><p>Watering tomatoes in the greenhouse.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Water in the morning.</p><!-- /wp:paragraph -->',
			)
		);

		return $posts;
	}

	/**
	 * The cells of a page of rows, as the list prints them.
	 *
	 * @param list<int> $ids Rows.
	 * @return array<int,string>
	 */
	private function cells( array $ids ): array {
		$GLOBALS['wp_query'] = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
			array(
				'post__in'    => $ids,
				'post_type'   => 'post',
				'post_status' => 'any',
				'orderby'     => 'post__in',
			)
		);

		$cells = array();

		foreach ( $ids as $id ) {
			$cells[ $id ] = $this->capture( static fn () => PostList::render_cell( ListColumns::COLUMN, $id ) );
		}

		return $cells;
	}

	public function test_the_column_shows_a_mini_chip_per_language_and_links_like_translations(): void {
		$posts = $this->fixture();
		$cells = $this->cells( array( $posts['missing'], $posts['current'], $posts['outdated'], $posts['draft'], $posts['current_de'] ) );

		$this->assertStringContainsString( 'DE ·', $cells[ $posts['missing'] ] );
		$this->assertStringContainsString( 'title="German: Missing"', $cells[ $posts['missing'] ] );
		$this->assertStringContainsString( 'data-sitechorus-translate=', $cells[ $posts['missing'] ] );
		$this->assertStringContainsString( 'DE ✓', $cells[ $posts['current'] ] );
		$this->assertStringContainsString( '<span class="screen-reader-text">German: Up to date, Sowing beans</span>', $cells[ $posts['current'] ] );
		$this->assertStringContainsString( 'page=sitechorus-compare&amp;kind=post&amp;id=' . $posts['current'] . '&amp;edition=de', self::ampersands( $cells[ $posts['current'] ] ) );
		$this->assertStringContainsString( 'DE ↻', $cells[ $posts['outdated'] ] );
		$this->assertStringContainsString( 'page=sitechorus-changes&amp;kind=post&amp;id=' . $posts['outdated'], self::ampersands( $cells[ $posts['outdated'] ] ) );
		$this->assertStringContainsString( 'DE ◌', $cells[ $posts['draft'] ] );
		$this->assertStringContainsString( 'post.php?post=' . $posts['draft_de'] . '&amp;action=edit', self::ampersands( $cells[ $posts['draft'] ] ) );
		$this->assertStringContainsString( 'FR ·', $cells[ $posts['current'] ], 'Hidden languages are listed in the admin.' );

		// A translation's own row starts with its language.
		$this->assertMatchesRegularExpression( '/^<div[^>]*><span class="sc-muted sc-small">German version<\/span> <a [^>]*title="English: Original"/', $cells[ $posts['current_de'] ] );
		$this->assertStringContainsString( 'data-sitechorus-linked="1"', $cells[ $posts['current_de'] ] );
		$this->assertMatchesRegularExpression( '/<a class="sc-mini sc-mini--original"[^>]*title="English: Original"><span aria-hidden="true">EN ◆<\/span>/', $cells[ $posts['current_de'] ], 'The original has its own symbol and tone, unlike a missing language.' );
		$this->assertStringContainsString( 'FR ·', $cells[ $posts['current_de'] ] );
		$this->assertStringContainsString( 'sc-mini--idle', $cells[ $posts['current_de'] ] );
		$this->assertStringContainsString( 'data-sitechorus-linked="0"', $cells[ $posts['missing'] ] );
	}

	public function test_the_printed_cell_and_button_keep_every_part_of_their_markup(): void {
		$posts = $this->fixture();
		$ids   = array( $posts['missing'], $posts['current'], $posts['outdated'], $posts['draft'], $posts['current_de'] );

		// What `wp_kses()` lets through where the cell is printed is the cell as built: links, dialogs and screen-reader texts.
		foreach ( $this->cells( $ids ) as $id => $printed ) {
			$this->assertSame( self::ampersands( ListColumns::cell( ObjectRef::POST, $id, get_the_title( $id ) ) ), self::ampersands( $printed ), get_the_title( $id ) );
		}

		// Without the right to translate, the chips are texts with a title.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		ListColumns::forget();
		foreach ( $this->cells( $ids ) as $id => $printed ) {
			$this->assertStringNotContainsString( '<a ', $printed );
			$this->assertSame( ListColumns::cell( ObjectRef::POST, $id, get_the_title( $id ) ), $printed, get_the_title( $id ) );
		}

		$request = TranslateRequest::objects( array( ObjectRef::post( $posts['missing'] ) ), array( 'de' ), 'posts' );
		foreach ( array( 'primary', 'secondary', 'link' ) as $style ) {
			$args    = array( 'Translate…', $request, $style, 'Roses & "beds"', 'Pruning roses into German', admin_url( 'edit.php?post_type=post&lang=de' ) );
			$printed = $this->capture( static fn () => TranslateButton::render( ...$args ) );

			$this->assertStringContainsString( 'data-sitechorus-translate=', $printed );
			$this->assertSame( self::ampersands( TranslateButton::markup( ...$args ) ), self::ampersands( $printed ), $style );
		}
	}

	public function test_a_version_in_the_trash_shows_as_missing_and_the_row_offers_to_translate(): void {
		$posts = $this->fixture();
		$this->assertStringNotContainsString( 'editions=de', PostList::row_actions( array(), get_post( $posts['draft'] ) )['sitechorus_translate'] );

		wp_trash_post( $posts['draft_de'] );
		ListColumns::forget();

		$cell = $this->cells( array( $posts['draft'] ) )[ $posts['draft'] ];
		$this->assertStringContainsString( 'DE ·', $cell );
		$this->assertStringContainsString( 'title="German: Missing"', $cell );
		$this->assertStringContainsString( 'data-sitechorus-translate=', $cell );
		$this->assertStringContainsString( 'data-sitechorus-linked="1"', $cell, 'It is still linked, so Quick Edit does not offer another language.' );
		$this->assertStringContainsString( 'editions=de,fr', rawurldecode( PostList::row_actions( array(), get_post( $posts['draft'] ) )['sitechorus_translate'] ) );

		// The version's own row keeps its language and names its original.
		$own = $this->capture( static fn () => PostList::render_cell( ListColumns::COLUMN, $posts['draft_de'] ) );
		$this->assertStringContainsString( 'German version', $own );
		$this->assertStringContainsString( 'title="English: Original"', $own );

		wp_untrash_post( $posts['draft_de'] );
		ListColumns::forget();
		$this->assertStringContainsString( 'DE ◌', $this->cells( array( $posts['draft'] ) )[ $posts['draft'] ], 'Restored, it is the page\'s version again.' );
	}

	public function test_a_decision_shows_an_exclamation_mark(): void {
		$original = $this->post( 'Raised beds' );
		$german   = $this->copy( $original );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'sitechorus_records', array( 'conflicts' => 1 ), array( 'target_id' => $german ) );

		$cells = $this->cells( array( $original ) );
		$this->assertStringContainsString( 'DE !', $cells[ $original ] );
		$this->assertStringContainsString( 'sc-mini--bad', $cells[ $original ] );
	}

	public function test_the_row_actions_and_the_column_read_a_page_of_rows_in_one_query(): void {
		global $wpdb;

		$counts = array();

		foreach ( array( 4, 12 ) as $size ) {
			$ids = array();

			for ( $index = 0; $index < $size; $index++ ) {
				$ids[] = $this->post( 'Note ' . $size . '-' . $index );
				$this->copy( end( $ids ) );
			}

			ListColumns::forget();
			$GLOBALS['wp_query'] = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
				array(
					'post__in'       => $ids,
					'post_type'      => 'post',
					'posts_per_page' => -1,
				)
			);
			// The list table loads these anyway.
			update_post_caches( $GLOBALS['wp_query']->posts );
			get_the_title( $ids[0] );

			$before = $wpdb->num_queries;
			// As the list prints a row: its actions in the title cell, then its Languages cell.
			foreach ( $ids as $id ) {
				PostList::row_actions( array(), get_post( $id ) );
				$this->capture( static fn () => PostList::render_cell( ListColumns::COLUMN, $id ) );
			}
			$counts[ $size ] = $wpdb->num_queries - $before;
		}

		$this->assertSame(
			array(
				4  => 1,
				12 => 1,
			),
			$counts
		);
	}

	public function test_the_language_filter_limits_the_list(): void {
		$posts = $this->fixture();

		// The plugin wires its admin hooks on admin requests only.
		add_action( 'pre_get_posts', array( PostList::class, 'filter_query' ) );
		$GLOBALS['pagenow'] = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
		set_current_screen( 'edit-post' );
		$_GET[ PostList::FILTER ] = 'de';

		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
		$found                   = $query->query(
			array(
				'post_type'   => 'post',
				'post_status' => 'any',
				'fields'      => 'ids',
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);

		$this->assertSame( array( $posts['current_de'], $posts['outdated_de'], $posts['draft_de'] ), array_map( 'intval', $found ) );

		$html = $this->capture( static fn () => PostList::render_filter( 'post', 'top' ) );
		$this->assertStringContainsString( '<option value="">All languages</option>', $html );
		$this->assertStringContainsString( '<option value="de" selected=\'selected\'>German</option>', $html );

		// The default lists every language.
		$_GET  = array();
		$query = new WP_Query();

		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
		$this->assertCount(
			7,
			$query->query(
				array(
					'post_type'   => 'post',
					'post_status' => 'any',
					'fields'      => 'ids',
				)
			)
		);
	}

	public function test_bulk_translate_goes_to_the_dialog_with_the_checked_posts(): void {
		$posts = $this->fixture();

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );

		$url = PostList::handle_bulk( admin_url( 'edit.php' ), PostList::BULK_TRANSLATE, array( $posts['missing'], (string) $posts['draft'] ) );

		$this->assertStringContainsString( 'page=sitechorus-translations', $url );
		$this->assertStringContainsString( 'view=translate', $url );
		$this->assertStringContainsString( 'objects=post%3A' . $posts['missing'] . '%2Cpost%3A' . $posts['draft'], $url );
		$this->assertStringContainsString( 'from=posts', $url );
		$this->assertStringContainsString( 'editions=de%2Cfr', $url, 'Into every language one of the checked posts misses, so the dialog can start.' );

		$this->assertSame( admin_url( 'edit.php' ), PostList::handle_bulk( admin_url( 'edit.php' ), 'trash', array( $posts['missing'] ) ), 'Other actions are left alone.' );
	}

	public function test_bulk_mark_marks_checked_translations_and_what_checked_originals_need(): void {
		$posts = $this->fixture();

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );

		$url = PostList::handle_bulk( admin_url( 'edit.php' ), PostList::BULK_MARK, array( $posts['outdated'], $posts['missing'] ) );

		$this->assertStringContainsString( 'sitechorus_marked=1', $url );
		$this->assertStringContainsString( 'updated=1', $url );
		$this->assertStringContainsString( 'locked=1', $url, 'The post without a translation is left as it is.' );
		$this->assertSame( 'up_to_date', ( new Sync() )->state( Actor::system(), $posts['outdated_de'] )->status );

		// WordPress's own message under the list's header says what happened.
		$_GET     = array(
			'post_type'         => 'post',
			'sitechorus_marked' => '1',
		);
		$messages = PostList::bulk_messages(
			array( 'post' => array( 'updated' => '%s post updated.' ) ),
			array(
				'updated' => 1,
				'locked'  => 1,
			)
		);
		$this->assertSame( 'Marked %s translation as up to date.', $messages['post']['updated'] );
		$this->assertSame( '%s checked post has no translation to mark, or you may not change it. It is left as it is.', $messages['post']['locked'] );
		$this->assertContains( 'sitechorus_marked', PostList::removable_query_args( array() ) );

		$_GET = array( 'post_type' => 'post' );
		$this->assertSame( array( 'post' => array( 'updated' => '%s post updated.' ) ), PostList::bulk_messages( array( 'post' => array( 'updated' => '%s post updated.' ) ), array( 'updated' => 1 ) ), 'Other bulk results keep WordPress\'s words.' );
	}

	/**
	 * What WordPress prints under the list's header for the counts in an
	 * address, as `wp-admin/edit.php` puts it together.
	 *
	 * @param string $url Address after a bulk action.
	 * @return string
	 */
	private function bulk_result( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$_GET = array( 'post_type' => 'post' ) + $args;

		$counts = array_filter(
			array(
				'updated' => absint( $args['updated'] ?? 0 ),
				'locked'  => absint( $args['locked'] ?? 0 ),
			)
		);

		$messages = PostList::bulk_messages( array(), $counts );
		$printed  = array();

		foreach ( $counts as $key => $count ) {
			$printed[] = sprintf( $messages['post'][ $key ], number_format_i18n( $count ) );
		}

		return implode( ' ', $printed );
	}

	public function test_bulk_mark_says_which_checked_posts_are_up_to_date_already(): void {
		$posts  = $this->fixture();
		$second = $this->post( 'Raking leaves' );
		$this->copy( $second );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );
		$mark                 = fn ( array $ids ): string => $this->bulk_result( PostList::handle_bulk( admin_url( 'edit.php' ), PostList::BULK_MARK, $ids ) );

		$this->assertSame( '1 checked post is up to date already.', $mark( array( $posts['current'] ) ) );
		$this->assertSame( '2 checked posts are up to date already.', $mark( array( $posts['current'], $second ) ) );
		$this->assertSame( '1 checked post is up to date already.', $mark( array( $posts['draft'] ) ), 'A draft translation is up to date like any other.' );
		$this->assertSame( '1 checked post has no translation to mark, or you may not change it. It is left as it is.', $mark( array( $posts['missing'] ) ) );
		$this->assertSame(
			'Marked 1 translation as up to date. 2 checked posts are up to date already. 1 checked post has no translation to mark, or you may not change it. It is left as it is.',
			$mark( array( $posts['outdated'], $posts['current'], $posts['missing'], $second ) ),
			'Each reason has its own number.'
		);

		// A translation in the trash is none.
		wp_trash_post( $posts['current_de'] );
		ListColumns::forget();
		$this->assertSame( '1 checked post has no translation to mark, or you may not change it. It is left as it is.', $mark( array( $posts['current'] ) ) );

		$this->assertContains( 'sitechorus_current', PostList::removable_query_args( array() ) );
	}

	public function test_bulk_mark_marks_a_version_made_from_another_translation(): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
			)
		);
		$post    = $this->post( 'Sowing beans' );
		$german  = $this->copy( $post );
		$adapted = (int) ( new PostCopier() )->copy( Actor::system(), $post, 'de-at', 'publish', false, false, '', GroupMeta::ROLE_ADAPTATION )['post_id'];
		$status  = static fn (): string => ( new Sync() )->state( Actor::system(), $adapted )->status;
		( new Sync() )->mark_up_to_date( Actor::system(), $adapted );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );

		// With the original's row checked, and with its own.
		foreach ( array( $post, $adapted ) as $checked ) {
			wp_update_post(
				array(
					'ID'           => $german,
					'post_content' => "<!-- wp:paragraph --><p>Bohnen kommen im Mai in die Erde, sagt Beitrag {$checked}.</p><!-- /wp:paragraph -->",
				)
			);
			$this->assertSame( 'outdated', $status() );
			$this->assertStringContainsString( 'updated=1&locked=0', PostList::handle_bulk( admin_url( 'edit.php' ), PostList::BULK_MARK, array( $checked ) ) );
			$this->assertSame( 'up_to_date', $status() );
		}
	}

	public function test_bulk_actions_need_the_right_to_translate(): void {
		$posts = $this->fixture();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );

		$this->expectException( WPDieException::class );
		PostList::handle_bulk( admin_url( 'edit.php' ), PostList::BULK_MARK, array( $posts['outdated'] ) );
	}

	public function test_row_actions_translate_originals_and_compare_translations(): void {
		$posts = $this->fixture();

		$original = PostList::row_actions( array(), get_post( $posts['current'] ) );
		$this->assertStringContainsString( 'editions=fr', $original['sitechorus_translate'], 'French is missing.' );
		$this->assertArrayNotHasKey( 'sitechorus_compare', $original );

		$translation = PostList::row_actions( array(), get_post( $posts['current_de'] ) );
		$this->assertStringContainsString( 'page=sitechorus-compare&#038;kind=post&#038;id=' . $posts['current'] . '&#038;edition=de', $translation['sitechorus_compare'] );
		$this->assertArrayNotHasKey( 'sitechorus_translate', $translation );
	}

	public function test_quick_edit_changes_the_language_of_unlinked_posts_only(): void {
		$posts = $this->fixture();

		$html = $this->capture( static fn () => PostList::render_quick_edit( ListColumns::COLUMN, 'post' ) );
		$this->assertStringContainsString( '<select name="sitechorus_language" disabled>', $html, 'Shown and sent only for unlinked posts.' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		// WordPress stops AJAX requests in wp_die(); the test needs its exception instead.
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		$_POST = array(
			'action'              => 'inline-save',
			PostList::QUICK_NONCE => wp_create_nonce( PostList::QUICK_NONCE ),
			PostList::FILTER      => 'de',
			'post_ID'             => (string) $posts['missing'],
		);

		PostList::save_quick_edit( $posts['missing'], get_post( $posts['missing'] ) );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $posts['missing'] ) ) );

		$_POST[ PostList::FILTER ] = 'fr';
		$_POST['post_ID']          = (string) $posts['current_de'];

		try {
			PostList::save_quick_edit( $posts['current_de'], get_post( $posts['current_de'] ) );
			$this->fail( 'A linked post changed its language.' );
		} catch ( WPDieException $refused ) {
			$this->assertStringContainsString( 'Unlink it first.', $refused->getMessage() );
		}

		// Without the nonce nothing changes.
		$_POST[ PostList::QUICK_NONCE ] = 'wrong';
		$_POST['post_ID']               = (string) $posts['missing'];
		PostList::save_quick_edit( $posts['missing'], get_post( $posts['missing'] ) );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $posts['missing'] ) ) );
	}

	public function test_quick_edit_changes_the_language_when_wordpress_keeps_a_revision(): void {
		$post = $this->post( 'Pruning roses' );
		PostList::register_hooks();

		$answer = $this->quick_edit(
			$post,
			array(
				'post_title'          => 'Pruning old roses',
				PostList::FILTER      => 'de',
				PostList::QUICK_NONCE => wp_create_nonce( PostList::QUICK_NONCE ),
			)
		);

		$this->assertNotEmpty( wp_get_post_revisions( $post ) );
		$this->assertStringContainsString( '<tr id="post-' . $post . '"', $answer );
		$this->assertStringNotContainsString( 'are not translated', $answer );
		$this->assertSame( 'Pruning old roses', get_the_title( $post ) );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $post ) ) );
	}

	public function test_quick_edit_answers_with_the_row_as_the_list_prints_it(): void {
		// A type of its own: WordPress remembers a list's columns for as long as PHP runs.
		register_post_type(
			'garden_note',
			array(
				'public'     => true,
				'supports'   => array( 'title', 'editor', 'revisions' ),
				'taxonomies' => array( 'category' ),
			)
		);
		$note = $this->post( 'Pruning roses', array( 'post_type' => 'garden_note' ) );
		PostList::register_hooks();

		$answer = $this->quick_edit(
			$note,
			array(
				PostList::FILTER      => 'de',
				PostList::QUICK_NONCE => wp_create_nonce( PostList::QUICK_NONCE ),
			)
		);

		$this->assertStringContainsString( 'column-' . ListColumns::COLUMN, $answer );
		$this->assertStringContainsString( 'data-sitechorus-language="de"', $answer, 'The language just chosen.' );
		$this->assertStringContainsString( "<span class='sitechorus_translate'>", $answer );

		// The same post in the list itself.
		ListColumns::forget();
		$_POST             = array();
		$_REQUEST          = array();
		$_GET['post_type'] = 'garden_note';
		PostList::on_load();
		$list = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => 'edit-garden_note' ) );

		$this->assertSame( trim( $this->capture( static fn () => $list->display_rows( array( get_post( $note ) ) ) ) ), trim( $answer ) );
	}

	public function test_a_term_list_shows_missing_and_linked(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $garden ),
				array(
					'id'      => $garten,
					'edition' => 'de',
				),
			)
		);

		$cell = ListColumns::cell( ObjectRef::TERM, $garden, 'Garden' );

		$this->assertStringContainsString( 'DE ✓', $cell );
		$this->assertStringContainsString( 'title="German: Linked"', $cell );
		$this->assertStringContainsString( 'term.php?tag_ID=' . $garten, $cell );
		$this->assertStringContainsString( 'title="French: Missing"', $cell );
	}
}
