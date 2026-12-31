<?php
/**
 * Market pages on WordPress's own screens: the classic box's rows and their
 * form, the post list's chips and row actions, the admin bar and what the
 * block editor's panel learns.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Admin\NotInMarket;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editor\AdminBar;
use SiteChorus\Editor\ClassicBox;
use SiteChorus\Editor\EditorAssets;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Editor\PostList;
use SiteChorus\Editor\TranslationRows;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\MarketScreensTestCase;
use WP_Admin_Bar;
use WP_Query;

final class MarketRowsTest extends MarketScreensTestCase {

	public function test_the_classic_box_shows_a_market_page_at_its_market_address_with_leave_out(): void {
		list( $page, $german ) = $this->page( 'Imprint' );

		$html = $this->box_html( $page );

		$this->assertStringContainsString( 'German (Austria) Market page View in German (Austria) Adapt… for German (Austria) Leave out of German (Austria)', $this->text( $html ) );
		$this->assertStringContainsString( 'sc-chip--info', $html );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/at/' . get_post_field( 'post_name', $german ) . '/' ) ) . '"', $html );
		$this->assertMatchesRegularExpression( '/<button type="submit" class="button-link" name="shown" value="0" form="(sitechorus-form-market-page-post-' . $page . '-de-at)" data-sitechorus-market="leave">/', $html );
		$this->assertStringContainsString( '<form id="sitechorus-form-market-page-post-' . $page . '-de-at" method="post"', $html );

		// The German version's box reads the same row, for the group's original.
		$this->assertStringContainsString( 'German (Austria) Market page View in German (Austria) Adapt… for German (Austria) Leave out of German (Austria)', $this->box( $german ) );
	}

	public function test_leave_out_and_show_again_through_the_form(): void {
		list( $page, $german ) = $this->page( 'Imprint' );
		$slug                  = get_post_field( 'post_name', $german );

		$back = $this->submit(
			array( EditorForms::class, 'handle_market_page' ),
			EditorForms::MARKET_PAGE,
			'post',
			$page,
			array(
				'edition' => 'de-at',
				'shown'   => '0',
				'back'    => admin_url( 'post.php?post=' . $german . '&action=edit' ),
			)
		);

		$this->assertSame( admin_url( 'post.php?post=' . $german . '&action=edit' ), $back );
		$this->assertSame( 'Left "Imprint" out of German (Austria). /at/' . $slug . '/ now leads to /de/' . $slug . '/.', $this->notice() );
		$this->assertSame( array( 'de-at' ), MarketPages::marked( $page ) );
		$this->assertStringContainsString( 'German (Austria) Not in this market Left out of German (Austria). Show in German (Austria) Adapt… for German (Austria)', $this->box( $page ) );

		// Again: nothing changes, and it says so.
		$this->submit(
			array( EditorForms::class, 'handle_market_page' ),
			EditorForms::MARKET_PAGE,
			'post',
			$page,
			array(
				'edition' => 'de-at',
				'shown'   => '0',
			)
		);
		$this->assertStringStartsWith( '"Imprint" is already left out of German (Austria).', $this->notice() );

		$this->submit(
			array( EditorForms::class, 'handle_market_page' ),
			EditorForms::MARKET_PAGE,
			'post',
			$page,
			array(
				'edition' => 'de-at',
				'shown'   => '1',
			)
		);
		$this->assertSame( 'German (Austria) shows "Imprint" again. /at/' . $slug . '/ is a market page now.', $this->notice() );
		$this->assertSame( array(), MarketPages::marked( $page ) );
		$this->assertStringContainsString( 'German (Austria) Market page View in German (Austria) Adapt… for German (Austria) Leave out of German (Austria)', $this->box( $page ) );
	}

	public function test_a_refusal_comes_back_as_an_error_notice(): void {
		list( $page ) = $this->page( 'Imprint' );

		$this->submit(
			array( EditorForms::class, 'handle_market_page' ),
			EditorForms::MARKET_PAGE,
			'post',
			$page,
			array(
				'edition' => 'de',
				'shown'   => '0',
			)
		);

		$this->assertSame( 'German has no market details, so it shows no market pages. Add market details to it first.', $this->notice() );
		$this->assertSame( array(), MarketPages::marked( $page ) );
	}

	public function test_a_kind_not_shown_as_market_pages_is_not_in_this_market_and_offers_translate(): void {
		$post = $this->post( 'Sowing beans' );
		$this->copy( $post );

		$text = $this->box( $post );

		$this->assertStringContainsString( 'German (Austria) Not in this market Posts are not chosen for market pages. Translate… into German (Austria) Choose market pages Adapt… for German (Austria)', $text );
		$this->assertStringNotContainsString( 'Show in German (Austria)', $text );
		$this->assertStringContainsString( 'href="' . esc_url( NotInMarket::card() ) . '"', $this->box_html( $post ) );

		// Only people who may change settings are sent there.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertStringContainsString( 'Posts are not chosen for market pages. Translate… into German (Austria) Adapt… for German (Austria)', $this->box( $post ) );
	}

	public function test_a_page_whose_address_is_taken_names_the_page_in_the_way(): void {
		list( $page, $german ) = $this->page( 'Contact' );
		$austrian              = $this->austrian_page( 'Kontakt "Wien"', (string) get_post_field( 'post_name', $german ) );

		$this->assertStringContainsString( 'German (Austria) Not in this market "Kontakt "Wien"" has this address in German (Austria). Open "Kontakt "Wien"" Adapt… for German (Austria)', $this->box( $page ) );
		$this->assertStringContainsString( 'href="' . esc_url( (string) get_edit_post_link( $austrian, 'raw' ) ) . '"', $this->box_html( $page ) );

		// Someone who may not see translations learns that a page has it, not which.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$text = $this->box( $page );
		$this->assertStringContainsString( 'German (Austria) Not in this market Another page has this address in German (Austria).', $text );
		$this->assertStringNotContainsString( 'Wien', $text );
	}

	public function test_a_page_of_the_market_keeps_its_list_row_and_the_others_say_why(): void {
		global $wpdb;

		$rows = array();
		foreach ( array( 'Contact', 'Prices', 'Returns' ) as $title ) {
			list( $page, $german ) = $this->page( $title );
			$this->austrian_page( $title . ' AT', (string) get_post_field( 'post_name', $german ) );
			$rows[] = $page;
		}

		$cells = $this->cells( $rows );

		$this->assertStringContainsString( 'title="German (Austria): Not in this market. &quot;Contact AT&quot; has this address in German (Austria)."', $cells[ $rows[0] ]['html'] );
		$this->assertStringContainsString( '<span class="screen-reader-text">German (Austria): Not in this market, Contact. &quot;Contact AT&quot; has this address in German (Austria).</span>', $cells[ $rows[0] ]['html'] );
		$this->assertStringContainsString( '&quot;Returns AT&quot; has this address', $cells[ $rows[2] ]['html'] );
		$this->assertSame( array( 0, 0 ), array( $cells[ $rows[1] ]['queries'], $cells[ $rows[2] ]['queries'] ), 'The pages in the way are read once for the list.' );
	}

	/**
	 * A page written for German (Austria).
	 *
	 * @param string $title Title.
	 * @param string $slug  Slug.
	 * @return int
	 */
	private function austrian_page( string $title, string $slug ): int {
		$page = $this->post( $title, array( 'post_type' => 'page' ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $page ), 'de-at' );
		wp_update_post(
			array(
				'ID'        => $page,
				'post_name' => $slug,
			)
		);
		$this->assertSame( $slug, get_post_field( 'post_name', $page ) );

		return $page;
	}

	/**
	 * The "Languages" cells of some pages in a list of them, with the
	 * queries each one took.
	 *
	 * @param list<int> $rows Page IDs.
	 * @return array<int,array{html:string,queries:int}>
	 */
	private function cells( array $rows ): array {
		global $wpdb;

		ListColumns::forget();
		MarketPages::forget();
		$GLOBALS['wp_query'] = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
			array(
				'post__in'       => $rows,
				'post_type'      => 'page',
				'posts_per_page' => -1,
				'orderby'        => 'post__in',
			)
		);
		update_post_caches( $GLOBALS['wp_query']->posts );
		get_the_title( $rows[0] );

		$cells = array();
		foreach ( $rows as $id ) {
			$before       = $wpdb->num_queries;
			$html         = $this->capture( static fn () => PostList::render_cell( ListColumns::COLUMN, $id ) );
			$cells[ $id ] = array(
				'html'    => $html,
				'queries' => $wpdb->num_queries - $before,
			);
		}

		return $cells;
	}

	public function test_a_page_without_a_version_to_show_is_missing(): void {
		$page = $this->post( 'Shipping', array( 'post_type' => 'page' ) );

		$this->assertStringContainsString( 'German (Austria) Missing Translate… into German (Austria) Adapt… for German (Austria)', $this->box( $page ) );
	}

	public function test_a_market_page_can_be_linked_as_the_markets_version(): void {
		list( $page ) = $this->page( 'Imprint' );
		$austrian     = $this->post( 'Impressum (AT)', array( 'post_type' => 'page' ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $austrian ), 'de-at' );

		$candidates = ClassicBox::candidates( get_post( $austrian ), TranslationRows::for_current_user( ObjectRef::post( $austrian ) ) );

		$this->assertArrayHasKey( $page, $candidates['English'] ?? array() );
	}

	public function test_the_post_list_marks_market_pages_and_pages_left_out_and_reads_no_more_per_row(): void {
		$rows = array();
		for ( $index = 0; $index < 4; $index++ ) {
			$rows[] = $this->page( 'Page ' . $index )[0];
		}
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $rows[1] ), 'de-at', false );

		$read   = $this->cells( $rows );
		$cells  = array_column( $read, 'html' );
		$counts = array_column( $read, 'queries' );
		$shown  = $cells[0];
		$this->assertStringContainsString( 'title="German (Austria): Market page"', $shown );
		$this->assertMatchesRegularExpression( '/<a class="sc-mini sc-mini--info" href="[^"]*\/at\/[^"]*" title="German \(Austria\): Market page"><span aria-hidden="true">DE-AT ◇<\/span>/', $shown );
		$this->assertStringNotContainsString( 'German (Austria): Missing', $shown );

		$left = $cells[1];
		$this->assertStringContainsString( 'title="German (Austria): Not in this market. Left out of German (Austria)."', $left );
		$this->assertStringContainsString( 'DE-AT ×', $left );
		$this->assertStringContainsString( 'sc-mini--dashed', $left );
		$this->assertMatchesRegularExpression( '/href="[^"]*view=translate[^"]*editions=de-at[^"]*" title="German \(Austria\): Not in this market\. Left out of German \(Austria\)\." data-sitechorus-translate=/', $left );

		// The first cell reads the page of rows; the others ask nothing more.
		$this->assertSame( array( 0, 0, 0 ), array_slice( $counts, 1 ) );
	}

	public function test_the_list_of_pages_reads_its_rows_in_one_go(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/admin.php';
		// The list's query reads the request's address, which an earlier test may have left.
		$this->reset__SERVER();
		$_GET['post_type'] = 'page';
		set_current_screen( 'edit-page' );
		PostList::on_load();

		$counts = array();
		$rows   = array();

		foreach ( array( 2, 6 ) as $more ) {
			for ( $index = 0; $index < $more; $index++ ) {
				// Every second one sits below another page.
				list( $page ) = $this->page( 'Page ' . $more . '-' . $index );
				if ( 1 === $index % 2 ) {
					wp_update_post(
						array(
							'ID'          => $page,
							'post_parent' => $rows[0],
						)
					);
				}
				array_unshift( $rows, $page );
			}

			wp_cache_flush();
			ListColumns::forget();
			MarketPages::forget();

			// As edit.php does: every page as an ID with its parent, then the rows.
			$table = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => 'edit-page' ) );
			$table->prepare_items();
			$before          = $wpdb->num_queries;
			$html            = $this->capture( static fn () => $table->display_rows() );
			$counts[ $more ] = $wpdb->num_queries - $before;

			$this->assertInstanceOf( \stdClass::class, $GLOBALS['wp_query']->posts[0] );
			// A page and its German version are a row each.
			$this->assertSame( 2 * count( $rows ), substr_count( $html, 'title="German (Austria): Market page"' ) );
		}

		$this->assertSame( $counts[2], $counts[6], 'Four times the rows, no more queries.' );
	}

	public function test_row_actions_and_bulk_translate_leave_out_market_pages(): void {
		list( $page ) = $this->page( 'Imprint' );
		$shipping     = $this->post( 'Shipping', array( 'post_type' => 'page' ) );

		$GLOBALS['wp_query'] = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
			array(
				'post__in'  => array( $page, $shipping ),
				'post_type' => 'page',
			)
		);

		$actions = PostList::row_actions( array(), get_post( $page ) );
		$this->assertStringContainsString( 'editions=fr', $actions['sitechorus_translate'] );
		$this->assertStringNotContainsString( 'de-at', $actions['sitechorus_translate'], 'German (Austria) shows it already.' );

		$actions = PostList::row_actions( array(), get_post( $shipping ) );
		$this->assertStringContainsString( 'de-at', $actions['sitechorus_translate'], 'Nothing in German to show: missing there.' );
	}

	public function test_the_admin_bar_links_a_market_page_to_its_market_address(): void {
		list( $page, $german ) = $this->page( 'Imprint' );

		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new WP_Admin_Bar();
		$this->go_to( get_permalink( $page ) );
		AdminBar::add( $bar );

		$node = $bar->get_node( AdminBar::NODE . '-de-at' );
		$this->assertSame( 'German (Austria) · Market page', $node->title );
		$this->assertSame( home_url( '/at/' . get_post_field( 'post_name', $german ) . '/' ), $node->href );

		// Left out: named so, with the way to translate it.
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $page ), 'de-at', false );
		$bar = new WP_Admin_Bar();
		AdminBar::add( $bar );
		$this->assertSame( 'German (Austria) · Not in this market · Translate…', $bar->get_node( AdminBar::NODE . '-de-at' )->title );
	}

	public function test_the_block_editor_learns_the_market_languages_and_where_their_kinds_are_chosen(): void {
		$post   = $this->post( 'Sowing beans' );
		$config = EditorAssets::config( get_post( $post ) );

		$this->assertSame( array( 'de-at' ), $config['markets'] );
		$this->assertSame( 'Posts', $config['typeName'] );
		$this->assertSame( NotInMarket::card(), $config['urls']['marketPages'] );

		// Someone who may translate but not change settings is not sent there; someone who may do neither reads the rows with the reason.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', EditorAssets::config( get_post( $post ) )['urls']['marketPages'] );
		$this->copy( $post );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$rows = array_column( EditorAssets::config( get_post( $post ) )['readOnly']['rows'], null, 'edition' );
		$this->assertSame( array( 'not_in_market', 'Posts are not chosen for market pages.' ), array( $rows['de-at']['status'], $rows['de-at']['reason'] ) );
		$this->assertSame( '', $rows['de']['reason'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		( new EditionService() )->update( Actor::system(), 'de-at', array( 'content_policy' => 'fallback' ) );
		MarketPages::forget();
		$config = EditorAssets::config( get_post( $post ) );

		$this->assertSame( array(), $config['markets'] );
		$this->assertSame( '', $config['urls']['marketPages'] );
	}
}
