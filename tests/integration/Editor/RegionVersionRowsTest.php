<?php
/**
 * Adapted versions, posts kept only in one region and equivalents on
 * WordPress's own screens: the classic box with its forms, the post list,
 * the admin bar and what the block editor's panel learns.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editor\AdminBar;
use SiteChorus\Editor\EditorAssets;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Editor\PostList;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\MarketScreensTestCase;
use WP_Admin_Bar;
use WP_Query;
use WPDieException;

final class RegionVersionRowsTest extends MarketScreensTestCase {

	/**
	 * A page with a German version and a published adapted version for
	 * German (Austria), made from the German one.
	 *
	 * @param string $title Title.
	 * @return array{0:int,1:int,2:int} The page, its German version and its adapted version.
	 */
	private function adapted_page( string $title ): array {
		list( $page, $german ) = $this->page( $title );

		$adapted = (int) ( new PostCopier() )->copy( Actor::system(), $page, 'de-at', 'publish', false, true, '', GroupMeta::ROLE_ADAPTATION )['post_id'];

		return array( $page, $german, $adapted );
	}

	/**
	 * A published post written in a language.
	 *
	 * @param string              $edition Language.
	 * @param string              $title   Title.
	 * @param array<string,mixed> $args    More fields.
	 * @return int
	 */
	private function post_in( string $edition, string $title, array $args = array() ): int {
		$id = $this->post( $title, $args );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $id ), $edition );

		return $id;
	}

	/**
	 * Change a post's second paragraph, as its author would.
	 *
	 * @param int $id Post.
	 */
	private function change_text( int $id ): void {
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => str_replace( 'Water in the morning.', 'Water in the evening.', (string) get_post( $id )->post_content ),
			)
		);
	}

	/**
	 * Send the classic box's role button.
	 *
	 * @param int    $id   Post.
	 * @param string $role The button's value.
	 * @return string The notice.
	 */
	private function send_role( int $id, string $role ): string {
		$back = $this->submit( array( EditorForms::class, 'handle_set_role' ), EditorForms::SET_ROLE, 'post', $id, array( 'role' => $role ) );
		$this->assertSame( admin_url( 'post.php?post=' . $id . '&action=edit' ), $back );
		Counterparts::forget();

		return $this->notice();
	}

	/**
	 * Send the form of one language's equivalent.
	 *
	 * @param int                  $id     Post.
	 * @param array<string,string> $fields Its fields.
	 * @return string The notice.
	 */
	private function send_equivalent( int $id, array $fields ): string {
		$this->submit( array( EditorForms::class, 'handle_equivalent' ), EditorForms::EQUIVALENT, 'post', $id, $fields );
		Counterparts::forget();

		return $this->notice();
	}

	/**
	 * The post list's cells and row actions of some posts.
	 *
	 * @param int ...$ids Post IDs.
	 * @return array<int,array{cell:string,actions:array<string,string>}>
	 */
	private function list_rows( int ...$ids ): array {
		ListColumns::forget();
		$GLOBALS['wp_query'] = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
			array(
				'post__in'       => $ids,
				'post_type'      => array( 'page', 'post' ),
				'posts_per_page' => -1,
			)
		);

		$rows = array();
		foreach ( $ids as $id ) {
			$rows[ $id ] = array(
				'cell'    => $this->capture( static fn () => PostList::render_cell( ListColumns::COLUMN, $id ) ),
				'actions' => PostList::row_actions( array(), get_post( $id ) ),
			);
		}

		return $rows;
	}

	public function test_the_box_offers_adapt_for_a_language_with_market_details_only(): void {
		list( $page, $german ) = $this->page( 'Buying guide' );

		$html = $this->box_html( $german );

		$this->assertSame( 1, substr_count( $this->text( $html ), 'Adapt…' ), 'French has no market details.' );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*page=sitechorus-translations&#038;view=adapt&#038;objects=post%3A' . $german . '&#038;edition=de-at&#038;from=editor">Adapt…<span class="screen-reader-text"> for German \(Austria\)<\/span>/', $html );

		// Marked as left in its language for that market: the way to its own version is "Translate…", as everywhere.
		$left = $this->post( 'Sowing beans', array( 'post_type' => 'page' ) );
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::post( $left ), 'de-at', true );
		$this->assertStringNotContainsString( 'Adapt…', $this->box( $left ) );

		// Once it is adapted there is nothing left to adapt.
		( new PostCopier() )->copy( Actor::system(), $page, 'de-at', 'draft', false, true, '', GroupMeta::ROLE_ADAPTATION );
		$this->assertStringContainsString( 'German (Austria) Adapted version Draft Open draft in German (Austria)', $this->box( $page ) );
		$this->assertStringNotContainsString( 'Adapt…', $this->box( $page ) );
	}

	public function test_an_outdated_adapted_version_leads_to_what_changed_and_never_offers_an_update(): void {
		list( $page, $german, $adapted ) = $this->adapted_page( 'Buying guide' );

		$this->assertStringContainsString( 'German (Austria) Adapted version Up to date Open in German (Austria) Side by side in German (Austria)', $this->box( $page ) );

		$this->change_text( $german );

		$text = $this->box( $page );
		$this->assertStringContainsString( 'German (Austria) Adapted version Outdated · 1 part What changed in German (Austria) Open in German (Austria) Side by side in German (Austria)', $text );
		$this->assertStringNotContainsString( 'Update… in German (Austria)', $text );

		// Its own box says the role next to the state, and how to make it a translation.
		$own = $this->box( $adapted );
		$this->assertStringContainsString( 'German (Austria) version of "Buying guide" Original · Side by side Adapted version Outdated · 1 part What changed', $own );
		$this->assertStringContainsString( 'More Make it a translation Unlink this page from its translations?', $own );
	}

	public function test_a_version_changes_its_role_and_back_through_the_form(): void {
		list( $page, , $adapted ) = $this->adapted_page( 'Buying guide' );

		$html = $this->box_html( $adapted );
		$form = 'sitechorus-form-set-role-post-' . $adapted;
		$this->assertStringContainsString( '<button type="submit" class="button" name="role" value="translation" form="' . $form . '" data-sitechorus-role="translation">Make it a translation</button>', $html );
		$this->assertStringContainsString( '<form id="' . $form . '" method="post"', $html );

		$this->assertSame( 'Made it a translation again. It was made from the German page. Runs of that page update it from now on, and automatic updates do when someone edits that page. Runs of the original leave it out. Parts edited by hand stay as they are.', $this->send_role( $adapted, 'translation' ) );
		$this->assertSame( GroupMeta::ROLE_TRANSLATION, $this->group_meta( ObjectRef::post( $adapted ) )['role'] );
		$this->assertStringContainsString( 'More Make it an adapted version Unlink', $this->box( $adapted ) );

		$this->assertSame( 'Made the German (Austria) version of "Buying guide" an adapted version. Runs no longer update it.', $this->send_role( $adapted, 'adaptation' ) );
		$this->assertTrue( GroupMeta::is_adaptation( ObjectRef::post( $adapted ) ) );

		// An original with versions has no role to change, and a form sent for it is refused.
		$this->assertStringNotContainsString( 'data-sitechorus-role', $this->box_html( $page ) );
		$this->assertSame( 'The page "Buying guide" has versions in other languages. Unlink them first, or leave it out of single languages instead.', $this->send_role( $page, 'market_only' ) );
		$this->assertSame( GroupMeta::ROLE_ORIGINAL, $this->group_meta( ObjectRef::post( $page ) )['role'] );
	}

	public function test_a_post_is_kept_only_in_its_language_and_given_back_through_the_form(): void {
		$imprint = $this->post_in( 'de-at', 'Impressum', array( 'post_type' => 'page' ) );

		$this->assertStringContainsString( 'More Keep only in German (Austria)', $this->box( $imprint ) );
		$this->assertSame( '"Impressum" is only in German (Austria) now. No other language counts it as missing or shows it, and runs leave it alone unless they name it.', $this->send_role( $imprint, 'market_only' ) );

		$text = $this->box( $imprint );
		$this->assertStringStartsWith( 'German (Austria) Only in German (Austria) · View page Change the language', $text );
		$this->assertStringContainsString( 'English Only in German (Austria) Translate… into English German Only in German (Austria) Translate… into German', $text );
		$this->assertStringNotContainsString( 'Translate all missing…', $text, 'No language misses it.' );
		$this->assertStringContainsString( 'More Allow other languages again', $text );

		$this->assertSame( '"Impressum" is no longer only in German (Austria). Other languages treat it like any other page again.', $this->send_role( $imprint, EditorForms::NO_ROLE ) );
		$this->assertStringContainsString( 'English Missing Translate… into English', $this->box( $imprint ) );
	}

	public function test_an_equivalent_is_chosen_from_the_posts_of_its_language_and_removed(): void {
		$german   = $this->post_in( 'de', 'Händler A im Test' );
		$austrian = $this->post_in( 'de-at', 'Händler B im Test' );
		$newer    = $this->post_in( 'de-at', 'Händler C im Test', array( 'post_status' => 'draft' ) );
		$this->post_in( 'de-at', 'Impressum', array( 'post_type' => 'page' ) );

		$html = $this->box_html( $german );
		$this->assertStringContainsString( '<details class="sc-more sc-box-equivalents"><summary>Equivalent in other languages</summary>', $html, 'Closed while none is set.' );
		$this->assertStringContainsString( 'English Choose… the equivalent in English No pages in English yet.', $this->text( $html ) );
		$this->assertStringContainsString(
			'<select id="sitechorus-equivalent-' . $german . '-de-at" name="page_id" form="sitechorus-form-equivalent-post-' . $german . '-de-at" class="widefat"><option value="' . $newer . '">Händler C im Test</option><option value="' . $austrian . '">Händler B im Test</option></select>',
			$html,
			'The posts of the same type in that language, the newest first.'
		);
		$this->assertStringContainsString( '>Use this post</button>', $html );

		$this->assertSame(
			'Set "Händler B im Test" as the equivalent of "Händler A im Test" in German (Austria). "Händler B im Test" now has "Händler A im Test" as its equivalent in German.',
			$this->send_equivalent(
				$german,
				array(
					'edition' => 'de-at',
					'page_id' => (string) $austrian,
				)
			)
		);
		$this->assertSame( array( 'de-at' => $austrian ), Equivalents::of( $german ) );
		$this->assertSame( array( 'de' => $german ), Equivalents::of( $austrian ) );

		$html = $this->box_html( $german );
		$this->assertStringContainsString( '<details class="sc-more sc-box-equivalents" open>', $html );
		$this->assertStringContainsString( 'German (Austria) Händler B im Test Remove the equivalent in German (Austria) Change the equivalent in German (Austria)', $this->text( $html ) );
		$this->assertStringContainsString( '<option value="' . $austrian . '" selected=\'selected\'>', $html );
		$this->assertStringContainsString( 'German Händler A im Test Remove the equivalent in German', $this->box( $austrian ), 'The other post leads back.' );

		$this->assertStringStartsWith(
			'Removed the equivalent of "Händler A im Test" in German (Austria).',
			$this->send_equivalent(
				$german,
				array(
					'edition' => 'de-at',
					'page_id' => (string) $austrian,
					'remove'  => '1',
				)
			)
		);
		$this->assertSame( array(), Equivalents::of( $german ) );
		$this->assertSame( array(), Equivalents::of( $austrian ) );

		// A draft can be named, and the box says that visitors do not see it yet.
		$this->send_equivalent(
			$german,
			array(
				'edition' => 'de-at',
				'page_id' => (string) $newer,
			)
		);
		$this->assertStringContainsString( 'Händler C im Test Not published yet Remove', $this->box( $german ) );
	}

	public function test_an_equivalent_someone_else_edits_links_to_the_page_visitors_see(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );
		$german   = $this->post_in( 'de', 'Händler A im Test', array( 'post_author' => $author ) );
		$austrian = $this->post_in( 'de-at', 'Händler B im Test' );
		update_post_meta( $german, Equivalents::META, array( 'de-at' => $austrian ) );

		$this->assertStringContainsString( 'post=' . $austrian . '&#038;action=edit">Händler B im Test</a>', $this->box_html( $german ) );

		wp_set_current_user( $author );
		$html = $this->box_html( $german );
		$this->assertStringContainsString( 'href="' . esc_url( (string) get_permalink( $austrian ) ) . '">Händler B im Test</a>', $html );
		$this->assertStringNotContainsString( 'href=""', $html );
	}

	public function test_a_refused_equivalent_comes_back_with_the_reason(): void {
		$german = $this->post_in( 'de', 'Händler A im Test' );
		$other  = $this->post_in( 'de', 'Händler D im Test' );

		$this->assertSame( 'Choose a page first.', $this->send_equivalent( $german, array( 'edition' => 'de-at' ) ) );
		$this->assertSame(
			'Post ' . $other . ' is in German, not German (Austria).',
			$this->send_equivalent(
				$german,
				array(
					'edition' => 'de-at',
					'page_id' => (string) $other,
				)
			)
		);
		$this->assertSame( array(), Equivalents::of( $german ) );
	}

	public function test_a_language_with_a_version_or_a_market_page_needs_no_equivalent(): void {
		list( $page ) = $this->page( 'Imprint' );
		$html         = $this->box_html( $page );

		$this->assertStringContainsString( 'id="sitechorus-form-equivalent-post-' . $page . '-fr"', $html );
		$this->assertStringNotContainsString( 'sitechorus-form-equivalent-post-' . $page . '-de"', $html, 'It has a German version.' );
		$this->assertStringNotContainsString( 'sitechorus-form-equivalent-post-' . $page . '-de-at"', $html, 'German (Austria) shows the German version.' );

		// With a version in every language the section has nothing to offer.
		$this->copy( $page, 'fr' );
		$this->assertStringNotContainsString( 'Equivalent in other languages', $this->box( $page ) );
	}

	public function test_the_forms_check_the_nonce_and_the_rights(): void {
		$post   = $this->post_in( 'de', 'Händler A im Test' );
		$other  = $this->post_in( 'de-at', 'Händler B im Test' );
		$fields = array(
			'edition' => 'de-at',
			'page_id' => (string) $other,
		);

		foreach ( array(
			EditorForms::SET_ROLE   => array( 'handle_set_role', array( 'role' => 'market_only' ) ),
			EditorForms::EQUIVALENT => array( 'handle_equivalent', $fields ),
		) as $action => $form ) {
			try {
				$this->submit( array( EditorForms::class, $form[0] ), $action, 'post', $post, $form[1] + array( EditorForms::NONCE_FIELD => wp_create_nonce( 'another' ) ) );
				$this->fail( 'A nonce of another form was accepted.' );
			} catch ( WPDieException $refused ) {
				$this->assertFalse( GroupMeta::is_market_only( ObjectRef::post( $post ) ) );
				$this->assertSame( array(), Equivalents::of( $post ) );
			}
		}

		// Someone who may translate but not edit the post is refused by the service.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );
		wp_set_current_user( $author );

		$this->assertStringContainsString( 'allowed to edit', $this->send_role( $post, 'market_only' ) );
		$this->assertStringContainsString( 'allowed to edit', $this->send_equivalent( $post, $fields ) );
		$this->assertFalse( GroupMeta::is_market_only( ObjectRef::post( $post ) ) );
		$this->assertSame( array(), Equivalents::of( $post ) );
	}

	public function test_the_newest_posts_of_a_language_leave_out_what_the_person_may_not_read(): void {
		$first  = $this->post_in( 'de', 'One' );
		$second = $this->post_in( 'de', 'Two' );
		$draft  = $this->post_in( 'de', 'Three', array( 'post_status' => 'draft' ) );
		$this->post_in( 'de-at', 'Elsewhere' );

		$catalog = new ContentCatalog();
		$this->assertSame(
			array(
				$draft  => 'Three',
				$second => 'Two',
			),
			$catalog->newest( Actor::current(), 'post', 'de', 2 )
		);

		// A draft of someone else is not listed, and older posts take its place.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );
		wp_set_current_user( $author );
		$this->assertSame(
			array(
				$second => 'Two',
				$first  => 'One',
			),
			$catalog->newest( Actor::current(), 'post', 'de', 2 )
		);

		$this->expectException( ServiceError::class );
		$catalog->newest( Actor::current(), 'post', 'xx', 2 );
	}

	public function test_the_post_list_names_adapted_versions_and_posts_kept_in_one_language(): void {
		list( $page, $german, $adapted ) = $this->adapted_page( 'Buying guide' );
		$this->change_text( $german );
		$imprint = $this->post_in( 'de-at', 'Impressum', array( 'post_type' => 'page' ) );
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $imprint ), GroupMeta::ROLE_MARKET_ONLY );

		$rows = $this->list_rows( $page, $adapted, $imprint );

		$this->assertMatchesRegularExpression( '/<a class="sc-mini sc-mini--warn" href="[^"]*page=sitechorus-changes[^"]*" title="German \(Austria\): Adapted version, Outdated"><span aria-hidden="true">DE-AT ↻<\/span>/', $rows[ $page ]['cell'] );
		$this->assertStringContainsString( '<span class="sc-muted sc-small">German (Austria), adapted version</span>', $rows[ $adapted ]['cell'] );

		$this->assertMatchesRegularExpression( '/<a class="sc-mini sc-mini--dashed" href="[^"]*view=translate[^"]*editions=en[^"]*" title="English: Only in German \(Austria\)" data-sitechorus-translate=/', $rows[ $imprint ]['cell'] );
		$this->assertStringContainsString( '<span aria-hidden="true">EN ·</span>', $rows[ $imprint ]['cell'] );
		$this->assertArrayNotHasKey( 'sitechorus_translate', $rows[ $imprint ]['actions'], 'No language misses a page kept only in its own.' );
		$this->assertArrayHasKey( 'sitechorus_compare', $rows[ $adapted ]['actions'] );
	}

	public function test_the_admin_bar_says_the_role_and_where_a_post_is_kept(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';

		list( $page, $german ) = $this->adapted_page( 'Buying guide' );
		$this->change_text( $german );

		$bar = new WP_Admin_Bar();
		$this->go_to( get_permalink( $page ) );
		AdminBar::add( $bar );
		$this->assertSame( 'German (Austria) · Adapted version · Outdated · 1 part', $bar->get_node( AdminBar::NODE . '-de-at' )->title );

		$imprint = $this->post( 'Imprint', array( 'post_type' => 'page' ) );
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $imprint ), GroupMeta::ROLE_MARKET_ONLY );

		$bar = new WP_Admin_Bar();
		$this->go_to( get_permalink( $imprint ) );
		AdminBar::add( $bar );
		$node = $bar->get_node( AdminBar::NODE . '-de' );
		$this->assertSame( 'German · Only in English · Translate…', $node->title );
		$this->assertStringContainsString( 'view=translate', $node->href );
	}

	public function test_the_block_editor_learns_where_pages_can_be_adapted(): void {
		list( , , $adapted ) = $this->adapted_page( 'Buying guide' );

		$config = EditorAssets::config( get_post( $adapted ) );
		$this->assertTrue( $config['hasMarkets'] );
		$this->assertSame(
			array(
				'en'    => false,
				'de'    => false,
				'fr'    => false,
				'de-at' => true,
			),
			array_column( $config['editions'], 'market', 'id' )
		);

		// People who may not translate see the role and the state, without actions.
		$unlinked = $this->post_in( 'de', 'Zubehör' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$rows = array_column( EditorAssets::config( get_post( $unlinked ) )['readOnly']['rows'], null, 'edition' );
		$this->assertSame( 'German', $rows['de-at']['original'] );

		$rows = array_column( EditorAssets::config( get_post( $adapted ) )['readOnly']['rows'], null, 'edition' );
		$this->assertSame( GroupMeta::ROLE_TRANSLATION, $rows['de']['role'] );
		$this->assertSame( array( 'edition', 'status', 'role', 'reason', 'original' ), array_keys( $rows['de'] ) );
	}
}
